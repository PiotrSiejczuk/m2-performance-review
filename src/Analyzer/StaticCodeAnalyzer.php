<?php

declare(strict_types=1);

namespace M2Performance\Analyzer;

use M2Performance\Contract\AnalyzerInterface;
use M2Performance\Helper\RecommendationCollector;
use M2Performance\Model\Recommendation;
use M2Performance\Service\ControllerUrlFetchScanner;

/**
 * Static analysis of custom PHP in app/code for performance anti-patterns
 * that are invisible to configuration inspection.
 *
 * Detects (line-accurate, so findings carry file:line for SARIF):
 *   - N+1: batch method called with a single-element array inside a loop
 *   - N+1: per-item repository->get()/getById() inside a loop
 *   - cache->save() with no TTL/lifetime argument
 *   - int-typed parameters whose name implies a VARCHAR-keyed domain concept
 *     (index-bypass risk, e.g. getById(int $sourceCode))
 *
 * These are heuristics (regex over source, loop-scope tracked by brace depth),
 * not a full AST. False positives are possible; each finding names the file
 * and line so a human can confirm quickly. Scanning is capped and skips
 * generated/vendor/test paths to keep runtime bounded on large stores.
 */
class StaticCodeAnalyzer implements AnalyzerInterface
{
    private const MAX_FILES = 5000;
    private const MAX_FILE_BYTES = 500000;

    /** Parameter names that are VARCHAR-keyed domain concepts in Magento. */
    private const STRING_KEYED_PARAMS = [
        'sourceCode', 'sku', 'storeCode', 'websiteCode', 'attributeCode',
    ];

    private string $magentoRoot;

    private RecommendationCollector $collector;

    private bool $isSecurityOnly = false;

    /** @var array<string, array<int, int>> area => [high, medium, low counts] (unused placeholder for grouping) */
    private array $stats = [];

    public function __construct(string $magentoRoot, RecommendationCollector $collector)
    {
        $this->magentoRoot = rtrim($magentoRoot, '/');
        $this->collector = $collector;
    }

    /** Security profile: run the controller URL-fetch check only, not the performance patterns. */
    public function setSecurityOnly(bool $isSecurityOnly): void
    {
        $this->isSecurityOnly = $isSecurityOnly;
    }

    public function analyze(): void
    {
        if ($this->isSecurityOnly === false) {
            $this->analyzePerformancePatterns();
        }

        $this->reportUrlFetches((new ControllerUrlFetchScanner($this->magentoRoot))->scan());
    }

    private function analyzePerformancePatterns(): void
    {
        $appCode = $this->magentoRoot . '/app/code';
        if (is_dir($appCode) === false) {
            return;
        }

        $files = $this->collectPhpFiles($appCode);

        $n1Batch = [];
        $n1RepoGet = [];
        $saveNoTtl = [];
        $typeMismatch = [];

        foreach ($files as $file) {
            if (filesize($file) > self::MAX_FILE_BYTES) {
                continue;
            }
            $source = file_get_contents($file);
            if ($source === false) {
                continue;
            }
            $lines = preg_split('/\r\n|\r|\n/', $source);
            if (is_array($lines) === false) {
                continue;
            }

            $this->scanFile($file, $lines, $n1Batch, $n1RepoGet, $saveNoTtl, $typeMismatch);
        }

        $this->reportN1Batch($n1Batch);
        $this->reportN1RepoGet($n1RepoGet);
        $this->reportSaveNoTtl($saveNoTtl);
        $this->reportTypeMismatch($typeMismatch);
    }

    /**
     * @param string[] $lines
     * @param array<int, array{file: string, line: int, code: string}> $n1Batch
     * @param array<int, array{file: string, line: int, code: string}> $n1RepoGet
     * @param array<int, array{file: string, line: int, code: string}> $saveNoTtl
     * @param array<int, array{file: string, line: int, code: string}> $typeMismatch
     */
    private function scanFile(
        string $file,
        array $lines,
        array &$n1Batch,
        array &$n1RepoGet,
        array &$saveNoTtl,
        array &$typeMismatch
    ): void {
        $relative = $this->relative($file);
        $source = implode("\n", $lines);
        // An Exception's int $code is legitimate, not a VARCHAR key.
        $isExceptionClass = preg_match('/\bException\b/', $relative) === 1
            || preg_match('/\bextends\s+[A-Za-z_\\\\]*Exception\b/', $source) === 1;
        $loopDepth = 0;
        $loopBraceStack = [];
        $braceDepth = 0;

        foreach ($lines as $index => $rawLine) {
            $line = $this->stripCommentsAndStrings($rawLine);
            $lineNo = $index + 1;

            // Track whether a for/foreach/while header opens on this line
            $opensLoop = preg_match('/\b(foreach|for|while)\s*\(/', $line) === 1;

            // Count braces to know when a loop body ends
            $opens = substr_count($line, '{');
            $closes = substr_count($line, '}');

            if ($opensLoop === true) {
                // Loop body starts at the next '{'. Record the brace depth at
                // which this loop will close.
                $loopBraceStack[] = $braceDepth;
                $loopDepth = count($loopBraceStack);
            }

            $insideLoop = $loopDepth > 0;

            if ($insideLoop === true) {
                // N+1: single-element inline array passed to a *batch-looking* method
                if (preg_match('/->\s*(get[A-Za-z]*|load[A-Za-z]*|fetch[A-Za-z]*)\s*\(\s*\[\s*\$[A-Za-z_][A-Za-z0-9_]*\s*\]\s*\)/', $line) === 1
                    && preg_match('/(batch|multiple|byids|forskus|byskus)/i', $line) === 1
                ) {
                    $n1Batch[] = ['file' => $relative, 'line' => $lineNo, 'code' => trim($rawLine)];
                }

                // N+1: per-item repository get with a scalar argument
                if (preg_match('/->\s*(repository|Repository)\s*->\s*(get|getById)\s*\(\s*\$[A-Za-z_][A-Za-z0-9_]*\s*\)/', $line) === 1
                    || preg_match('/\$this->[A-Za-z_][A-Za-z0-9_]*Repository->\s*(get|getById)\s*\(\s*\$[A-Za-z_][A-Za-z0-9_]*\s*\)/', $line) === 1
                ) {
                    $n1RepoGet[] = ['file' => $relative, 'line' => $lineNo, 'code' => trim($rawLine)];
                }
            }

            // cache->save() with no lifetime: ->save($data, $id, $tags) is 3 args;
            // flag when there is no 3rd (lifetime) argument at all.
            if (preg_match('/->\s*save\s*\(/', $line) === 1
                && preg_match('/(cache|Cache|_cache)\b/', $line) === 1
                && $this->isProjectCacheWrapperCall($line, $source) === false
            ) {
                if ($this->saveCallLacksLifetime($line) === true) {
                    $saveNoTtl[] = ['file' => $relative, 'line' => $lineNo, 'code' => trim($rawLine)];
                }
            }

            // int-typed parameter with a string-keyed name (index bypass)
            if ($isExceptionClass === false) {
                foreach (self::STRING_KEYED_PARAMS as $paramName) {
                    // (?<!...) skips union types such as string|int $sku: the string branch keeps the index usable
                    if (preg_match('/(?<![|\w\\\\])\??int\s+\$' . preg_quote($paramName, '/') . '\b/', $rawLine) === 1) {
                        $typeMismatch[] = [
                            'file' => $relative,
                            'line' => $lineNo,
                            'code' => trim($rawLine),
                        ];
                        break;
                    }
                }
            }

            // Update brace depth, then close any loops whose body just ended
            $braceDepth += $opens - $closes;
            if ($braceDepth < 0) {
                $braceDepth = 0;
            }
            while (count($loopBraceStack) > 0 && $braceDepth <= $loopBraceStack[count($loopBraceStack) - 1]) {
                array_pop($loopBraceStack);
            }
            $loopDepth = count($loopBraceStack);
        }
    }

    /**
     * Decide whether a ->save(...) call has a third (lifetime) argument.
     * Counts top-level commas inside the outermost parentheses of the call.
     */
    private function saveCallLacksLifetime(string $line): bool
    {
        $pos = strpos($line, '->save(');
        if ($pos === false) {
            $pos = strpos($line, '->save (');
            if ($pos === false) {
                return false;
            }
        }

        $open = strpos($line, '(', $pos);
        if ($open === false) {
            return false;
        }

        $depth = 0;
        $topLevelCommas = 0;
        $closed = false;
        for ($i = $open, $len = strlen($line); $i < $len; $i++) {
            $ch = $line[$i];
            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
                if ($depth === 0) {
                    $closed = true;
                    break;
                }
            } elseif ($ch === ',' && $depth === 1) {
                $topLevelCommas++;
            }
        }

        // Multi-line call we cannot resolve on a single line: do not flag
        // (avoids false positives when args wrap).
        if ($closed === false) {
            return false;
        }

        // 0 commas => save($data) ; 1 => save($data,$id) ; both lack lifetime.
        // 2+ => save($data,$id,$lifetime,...) => has lifetime.
        return $topLevelCommas < 2;
    }

    /**
     * A ->save() on a property typed as a project class (e.g. a StoreDetailCache wrapper)
     * calls that class's own API, which owns its TTL policy. Calls on Magento cache APIs,
     * and on receivers whose type cannot be resolved, are still checked.
     */
    private function isProjectCacheWrapperCall(string $line, string $source): bool
    {
        if (preg_match('/\$this->([A-Za-z_][A-Za-z0-9_]*)\s*->\s*save\s*\(/', $line, $call) !== 1) {
            return false;
        }

        $declaration = '/(?:private|protected|public)\s+(?:readonly\s+)?\??([\\\\A-Za-z_][\\\\A-Za-z0-9_]*)\s+\$'
            . preg_quote($call[1], '/') . '\b/';
        if (preg_match($declaration, $source, $typeMatch) !== 1) {
            return false;
        }

        $type = ltrim($typeMatch[1], '\\');
        $parts = explode('\\', $type);
        $shortName = end($parts);
        if (str_contains($type, '\\') === false
            && preg_match('/^use\s+([\\\\A-Za-z0-9_]+\\\\' . preg_quote($shortName, '/') . ')\s*;/m', $source, $use) === 1
        ) {
            $type = ltrim($use[1], '\\');
        }

        $isFrameworkCache = str_starts_with($type, 'Magento\\') === true
            || in_array($shortName, ['CacheInterface', 'FrontendInterface', 'Zend_Cache_Core'], true) === true;

        return $isFrameworkCache === false;
    }

    private function stripCommentsAndStrings(string $line): string
    {
        // Drop // and # line comments (best-effort; not string-aware)
        $line = preg_replace('/(\/\/|#).*$/', '', $line) ?? $line;

        return $line;
    }

    /**
     * @return string[]
     */
    private function collectPhpFiles(string $root): array
    {
        $result = [];
        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if (count($result) >= self::MAX_FILES) {
                    break;
                }
                if ($file->isFile() === false || $file->getExtension() !== 'php') {
                    continue;
                }
                $path = $file->getPathname();
                if ($this->isSkippablePath($path) === true) {
                    continue;
                }
                $result[] = $path;
            }
        } catch (\Exception $e) {
            // permission / unreadable tree: return what we have
        }

        return $result;
    }

    private function isSkippablePath(string $path): bool
    {
        $needles = ['/Test/', '/Tests/', '/vendor/', '/generated/', '/dev/tests/', '/_files/'];
        foreach ($needles as $needle) {
            if (strpos($path, $needle) !== false) {
                return true;
            }
        }

        return false;
    }

    private function relative(string $file): string
    {
        if (strpos($file, $this->magentoRoot) === 0) {
            return ltrim(substr($file, strlen($this->magentoRoot)), '/');
        }

        return $file;
    }

    /**
     * @param array{hits: array<int, array<string, mixed>>, redirects: array<int, array<string, mixed>>, scanned: int, truncated: bool} $scan
     */
    private function reportUrlFetches(array $scan): void
    {
        if (count($scan['hits']) > 0) {
            $hasUnguarded = false;
            $lines = [];
            foreach (array_slice($scan['hits'], 0, 8) as $hit) {
                $lines[] = sprintf(
                    '  - %s:%d  %s <- %s%s',
                    $hit['file'],
                    $hit['line'],
                    $hit['sink'],
                    $hit['source'],
                    count($hit['guards']) > 0 ? '  [guard seen: ' . implode(', ', $hit['guards']) . ']' : ''
                );
            }
            foreach ($scan['hits'] as $hit) {
                $hasUnguarded = $hasUnguarded || count($hit['guards']) === 0;
            }
            if (count($scan['hits']) > 8) {
                $lines[] = sprintf('  - ... and %d more', count($scan['hits']) - 8);
            }

            $this->collector->addWithFiles(
                'security',
                'Controller fetches a URL taken from the request',
                $hasUnguarded === true ? Recommendation::PRIORITY_HIGH : Recommendation::PRIORITY_MEDIUM,
                sprintf(
                    "%d controller method(s) pass request input to a fetch call (line = start of the method):\n\n%s\n\nPattern match, not proof: open each file and confirm the value reaches the call unvalidated.",
                    count($scan['hits']),
                    implode("\n", $lines)
                ),
                array_values(array_unique(array_column($scan['hits'], 'file'))),
                'A frontend controller that fetches a URL, or reads a path, supplied by the visitor lets an attacker reach internal services '
                . '(SSRF) and, when the "file:" scheme is accepted, read local files such as app/etc/env.php. '
                . 'Validate against an allowlist of hosts AND restrict schemes to https; filter_var(FILTER_VALIDATE_URL) alone still accepts "file:". '
                . 'If the controller belongs to a third-party package, report it to the vendor and disable the route until it is fixed.',
                ['occurrences' => count($scan['hits']), 'scanned_controllers' => $scan['scanned']],
                'SEC-CTRL-URLFETCH',
                Recommendation::EVIDENCE_HEURISTIC
            );
        }

        if (count($scan['redirects']) > 0) {
            $this->collector->addWithFiles(
                'security',
                'Controller follows redirects without limiting protocols',
                Recommendation::PRIORITY_MEDIUM,
                sprintf(
                    "%d controller method(s) enable CURLOPT_FOLLOWLOCATION, read request input and never set CURLOPT_PROTOCOLS:\n  - %s",
                    count($scan['redirects']),
                    implode("\n  - ", array_map(static fn($hit) => $hit['file'] . ':' . $hit['line'], array_slice($scan['redirects'], 0, 8)))
                ),
                array_values(array_unique(array_column($scan['redirects'], 'file'))),
                'A redirect from the fetched host can send curl to another scheme or an internal address. Set CURLOPT_PROTOCOLS and CURLOPT_REDIR_PROTOCOLS to HTTPS only.',
                ['occurrences' => count($scan['redirects'])],
                'SEC-CTRL-CURL-REDIRECT',
                Recommendation::EVIDENCE_HEURISTIC
            );
        }

        if ($scan['truncated'] === true) {
            $this->collector->add(
                'security',
                'Controller URL-fetch scan incomplete',
                Recommendation::PRIORITY_LOW,
                sprintf('The scan stopped after %d controller files (file or time cap); controllers beyond that were not checked.', $scan['scanned']),
                null,
                'SEC-CTRL-SCAN-INCOMPLETE'
            );
        }
    }

    /**
     * @param array<int, array{file: string, line: int, code: string}> $hits
     */
    private function reportN1Batch(array $hits): void
    {
        if (count($hits) === 0) {
            return;
        }

        $this->collector->addWithFiles(
            'codebase',
            'Potential N+1: batch method called with a single-element array inside a loop',
            Recommendation::PRIORITY_HIGH,
            $this->summariseHits($hits),
            $this->hitFiles($hits),
            'A batch/list method is being invoked with a one-element array (e.g. getBatch([$sku])) '
            . 'from within a loop, producing one database round-trip per iteration instead of one '
            . 'batched query per request. Pre-collect the identifiers and call the batch method once '
            . 'before the loop, then index the result set in memory. This was the single largest '
            . 'DB-cost category in the reference production review.',
            ['occurrences' => count($hits), 'check_id' => 'PERF-N1-BATCH'],
            'PERF-N1-BATCH',
            Recommendation::EVIDENCE_HEURISTIC
        );
    }

    /**
     * @param array<int, array{file: string, line: int, code: string}> $hits
     */
    private function reportN1RepoGet(array $hits): void
    {
        if (count($hits) === 0) {
            return;
        }

        $this->collector->addWithFiles(
            'codebase',
            'Potential N+1: per-item repository get() inside a loop',
            Recommendation::PRIORITY_HIGH,
            $this->summariseHits($hits),
            $this->hitFiles($hits),
            'A repository get()/getById() is called with a scalar id from inside a loop. Each call '
            . 'issues its own query. Replace with a single getList() using a search criteria "in" '
            . 'filter, or a dedicated batch loader, and map the results by id before the loop.',
            ['occurrences' => count($hits), 'check_id' => 'PERF-N1-REPO'],
            'PERF-N1-REPO',
            Recommendation::EVIDENCE_HEURISTIC
        );
    }

    /**
     * @param array<int, array{file: string, line: int, code: string}> $hits
     */
    private function reportSaveNoTtl(array $hits): void
    {
        if (count($hits) === 0) {
            return;
        }

        $this->collector->addWithFiles(
            'cache',
            'cache->save() call with no TTL/lifetime argument',
            Recommendation::PRIORITY_MEDIUM,
            $this->summariseHits($hits),
            $this->hitFiles($hits),
            'A cache save omits the lifetime argument, so the entry never expires on its own and '
            . 'relies on explicit invalidation or eviction. At scale this contributes to Redis '
            . 'filling with no-TTL keys; under memory pressure the eviction policy then drops hot '
            . 'keys at random. Pass an explicit lifetime (seconds) as the third argument.',
            ['occurrences' => count($hits), 'check_id' => 'PERF-CACHE-NOTTL'],
            'PERF-CACHE-NOTTL',
            Recommendation::EVIDENCE_HEURISTIC
        );
    }

    /**
     * @param array<int, array{file: string, line: int, code: string}> $hits
     */
    private function reportTypeMismatch(array $hits): void
    {
        if (count($hits) === 0) {
            return;
        }

        $this->collector->addWithFiles(
            'database',
            'Int-typed parameter on a VARCHAR-keyed domain concept (index bypass risk)',
            Recommendation::PRIORITY_HIGH,
            $this->summariseHits($hits),
            $this->hitFiles($hits),
            'A method parameter is typed int but its name (e.g. $sourceCode, $sku, $storeCode) '
            . 'corresponds to a VARCHAR column. PHP binds the value as a number, MySQL then casts '
            . 'the VARCHAR column per row to compare, and the index on that column is silently '
            . 'bypassed — a full scan on every cache miss. Type the parameter as string and ensure '
            . 'the bound value matches the column type.',
            ['occurrences' => count($hits), 'check_id' => 'PERF-TYPE-IDX'],
            'PERF-TYPE-IDX',
            Recommendation::EVIDENCE_HEURISTIC
        );
    }

    /**
     * @param array<int, array{file: string, line: int, code: string}> $hits
     */
    private function summariseHits(array $hits): string
    {
        $shown = array_slice($hits, 0, 8);
        $parts = [];
        foreach ($shown as $hit) {
            $parts[] = sprintf('%s:%d', $hit['file'], $hit['line']);
        }
        $suffix = count($hits) > count($shown)
            ? sprintf(' (+%d more)', count($hits) - count($shown))
            : '';

        return sprintf('%d occurrence(s): %s%s', count($hits), implode(', ', $parts), $suffix);
    }

    /**
     * @param array<int, array{file: string, line: int, code: string}> $hits
     * @return string[]
     */
    private function hitFiles(array $hits): array
    {
        $files = [];
        foreach ($hits as $hit) {
            $files[] = $hit['file'];
        }

        return array_values(array_unique($files));
    }
}
