<?php

declare(strict_types=1);

namespace M2Performance\Service;

/**
 * Finds controller methods that fetch a URL (or path) taken from the request: SSRF, and with the
 * "file:" scheme a local file read.
 *
 * Scope: app/code and third-party packages under vendor/ (vendor/magento and Adminhtml controllers
 * excluded). Per method, one hop: the fetched value must be assigned from request input, or from a
 * variable that was. A URL whose host is a string literal ("https://api.example.com/" . $id) is not
 * attacker-controlled, so it is not reported. A guard in the same method (allowlist, host compare,
 * URL validation) downgrades the hit but does not clear it.
 *
 * This is a heuristic over tokens, not data-flow analysis: every hit needs a human to confirm it.
 */
class ControllerUrlFetchScanner
{
    private const MAX_FILES = 20000;
    private const MAX_FILE_BYTES = 500000;
    private const MAX_SECONDS = 20.0;

    /** Cheap pre-filter: only tokenise files that contain a fetch primitive at all. */
    private const SINK_PREFILTER = '/curl_init|CURLOPT_URL|file_get_contents|fopen\s*\(|SoapClient|->\s*(?:request|setUri|get|post)\s*\(/';

    private const SOURCE_PATTERN = '/getParams?\s*\(|getPostValue\s*\(|getPost\s*\(|getQuery\s*\(|getContent\s*\(|\$_(?:GET|POST|REQUEST)\b|php:\/\/input/';

    private const HTTP_CLIENT_PATTERN = '/Client\\\\Curl|Laminas\\\\Http\\\\Client|GuzzleHttp|ZendClient/';

    private string $magentoRoot;

    public function __construct(string $magentoRoot)
    {
        $this->magentoRoot = rtrim($magentoRoot, '/');
    }

    /**
     * @return array{
     *   hits: array<int, array{file: string, line: int, sink: string, source: string, guards: string[]}>,
     *   redirects: array<int, array{file: string, line: int}>,
     *   scanned: int,
     *   truncated: bool
     * }
     */
    public function scan(): array
    {
        $result = ['hits' => [], 'redirects' => [], 'scanned' => 0, 'truncated' => false];
        if (function_exists('token_get_all') === false) {
            return $result;
        }

        $deadline = microtime(true) + self::MAX_SECONDS;
        foreach ($this->controllerFiles() as $file) {
            if ($result['scanned'] >= self::MAX_FILES || microtime(true) > $deadline) {
                $result['truncated'] = true;
                break;
            }
            $result['scanned']++;

            $size = @filesize($file);
            if ($size === false || $size > self::MAX_FILE_BYTES) {
                continue;
            }
            $source = (string)@file_get_contents($file);
            if (preg_match(self::SINK_PREFILTER, $source) !== 1) {
                continue;
            }

            $relative = ltrim(substr($file, strlen($this->magentoRoot)), '/');
            $hasHttpClient = preg_match(self::HTTP_CLIENT_PATTERN, $source) === 1;
            foreach ($this->methods($source) as $method) {
                foreach ($this->analyseMethod($method['body'], $hasHttpClient) as $hit) {
                    $result['hits'][] = ['file' => $relative, 'line' => $method['line']] + $hit;
                }
                if ($this->followsRedirectsToAnyScheme($method['body']) === true) {
                    $result['redirects'][] = ['file' => $relative, 'line' => $method['line']];
                }
            }
        }

        return $result;
    }

    /**
     * @return \Generator<string>
     */
    private function controllerFiles(): \Generator
    {
        $roots = [];
        if (is_dir($this->magentoRoot . '/app/code') === true) {
            $roots[] = $this->magentoRoot . '/app/code';
        }
        foreach (['/vendor/*/*/Controller', '/vendor/*/*/src/Controller'] as $pattern) {
            foreach (glob($this->magentoRoot . $pattern, GLOB_ONLYDIR) ?: [] as $dir) {
                if (str_starts_with($dir, $this->magentoRoot . '/vendor/magento/') === false) {
                    $roots[] = $dir;
                }
            }
        }

        foreach ($roots as $root) {
            try {
                $iterator = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
                );
                foreach ($iterator as $file) {
                    $path = $file->getPathname();
                    if ($file->getExtension() !== 'php' || str_contains($path, '/Controller/') === false) {
                        continue;
                    }
                    if (preg_match('#/(?:Adminhtml|Test|Tests|_files)/#', $path) === 1) {
                        continue;
                    }
                    yield $path;
                }
            } catch (\Exception $e) {
                // unreadable tree: keep what was found
            }
        }
    }

    /**
     * Method bodies without comments, with the line where each method starts.
     *
     * @return array<int, array{line: int, body: string}>
     */
    private function methods(string $source): array
    {
        $tokens = @token_get_all($source);
        $methods = [];
        $current = null;
        $depth = 0;
        $parens = 0;
        $isOpen = false;
        $body = '';
        $line = 1;

        foreach ($tokens as $token) {
            $isArray = is_array($token);
            $text = $isArray ? $token[1] : $token;
            if ($isArray === true) {
                $line = $token[2];
            }

            if ($current === null) {
                if ($isArray === true && $token[0] === T_FUNCTION) {
                    $current = $token[2];
                    $depth = 0;
                    $parens = 0;
                    $isOpen = false;
                    $body = '';
                }
                continue;
            }

            if ($isArray === true && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) === true) {
                continue;
            }

            if ($isOpen === false) {
                if ($text === '(') {
                    $parens++;
                } elseif ($text === ')') {
                    $parens--;
                } elseif ($text === ';' && $parens === 0) {
                    $current = null; // abstract or interface method
                } elseif ($text === '{' && $parens === 0) {
                    $isOpen = true;
                    $depth = 1;
                }
                continue;
            }

            $body .= $text;
            if ($isArray === true && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true) === true) {
                $depth++;
            } elseif ($text === '{') {
                $depth++;
            } elseif ($text === '}') {
                $depth--;
                if ($depth === 0) {
                    $methods[] = ['line' => $current, 'body' => $body];
                    $current = null;
                }
            }
        }

        return $methods;
    }

    /**
     * @return array<int, array{sink: string, source: string, guards: string[]}>
     */
    private function analyseMethod(string $body, bool $hasHttpClient): array
    {
        $sinks = $this->findSinks($body, $hasHttpClient);
        if (count($sinks) === 0) {
            return [];
        }

        $tainted = $this->taintedVariables($body);
        $hits = [];
        foreach ($sinks as $sink) {
            if ($this->hasFixedHost($sink['expression']) === true) {
                continue;
            }
            $origin = $this->originOf($sink['expression'], $tainted);
            if ($origin !== null) {
                $hits[] = ['sink' => $sink['name'], 'source' => $origin, 'guards' => $this->guards($body)];
            }
        }

        return $hits;
    }

    /**
     * @return array<int, array{name: string, expression: string}>
     */
    private function findSinks(string $body, bool $hasHttpClient): array
    {
        $sinks = [];
        $calls = '/\b(curl_setopt|curl_init|file_get_contents|fopen)\s*\(|new\s+\\\\?SoapClient\s*\(|->\s*(request|setUri|get|post)\s*\(/';
        if (preg_match_all($calls, $body, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                $open = $match[0][1] + strlen($match[0][0]);
                $name = $match[1][0] ?? '';
                if ($name === '' && isset($match[2]) === true && $match[2][0] !== '') {
                    $method = $match[2][0];
                    // get/post/setUri are far too common on other objects: only count them next to an HTTP client class
                    // (setUrl is left out on purpose: on a redirect result it sets the redirect target, it fetches nothing)
                    if (in_array($method, ['get', 'post', 'setUri'], true) === true && $hasHttpClient === false) {
                        continue;
                    }
                    $argument = $method === 'request' ? 1 : 0;
                    $sinks[] = ['name' => '->' . $method . '()', 'expression' => $this->argument($body, $open, $argument)];
                } elseif ($name === '') {
                    $sinks[] = ['name' => 'SoapClient', 'expression' => $this->argument($body, $open, 0)];
                } elseif ($name === 'curl_setopt') {
                    if (trim($this->argument($body, $open, 1)) === 'CURLOPT_URL') {
                        $sinks[] = ['name' => 'CURLOPT_URL', 'expression' => $this->argument($body, $open, 2)];
                    }
                } else {
                    $expression = $this->argument($body, $open, 0);
                    // php://input is the request body being read, not a location to fetch
                    if (preg_match('#^[\'"]php://(?:input|stdin)[\'"]$#', $expression) === 1) {
                        continue;
                    }
                    $sinks[] = ['name' => $name . '()', 'expression' => $expression];
                }
            }
        }

        if (preg_match_all('/CURLOPT_URL\s*=>\s*/', $body, $arrayOpts, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($arrayOpts[0] as $opt) {
                $sinks[] = ['name' => 'CURLOPT_URL', 'expression' => $this->argument($body, $opt[1] + strlen($opt[0]), 0)];
            }
        }

        return $sinks;
    }

    /**
     * The n-th top-level argument starting after an opening bracket (or a "=>"), up to the next
     * top-level comma or closing bracket. Quotes are skipped so a bracket in a string does not count.
     */
    private function argument(string $body, int $start, int $index): string
    {
        $depth = 0;
        $current = 0;
        $argument = '';
        $quote = null;

        for ($i = $start, $length = strlen($body); $i < $length; $i++) {
            $char = $body[$i];
            if ($quote !== null) {
                $argument .= $char;
                if ($char === '\\') {
                    $argument .= $body[$i + 1] ?? '';
                    $i++;
                } elseif ($char === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '(' || $char === '[' || $char === '{') {
                $depth++;
            } elseif ($char === ')' || $char === ']' || $char === '}') {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            } elseif ($char === ',' && $depth === 0) {
                if ($current === $index) {
                    break;
                }
                $current++;
                $argument = '';
                continue;
            }
            if ($current === $index) {
                $argument .= $char;
            }
        }

        return trim($argument);
    }

    /**
     * Variables assigned from request input, directly or through another such variable.
     *
     * @return string[]
     */
    private function taintedVariables(string $body): array
    {
        $assignments = [];
        if (preg_match_all('/(\$\w+)\s*(?:\[[^\]]*\]\s*)?=(?![=>])\s*([^;]+);/', $body, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                $assignments[] = [$match[1], $match[2]];
            }
        }
        if (preg_match_all('/foreach\s*\(\s*([^)]+?)\s+as\s+(?:\$\w+\s*=>\s*)?(\$\w+)\s*\)/', $body, $loops, PREG_SET_ORDER) > 0) {
            foreach ($loops as $loop) {
                $assignments[] = [$loop[2], $loop[1]];
            }
        }

        $tainted = [];
        for ($pass = 0; $pass < 3; $pass++) {
            foreach ($assignments as [$variable, $expression]) {
                if (in_array($variable, $tainted, true) === false
                    && $this->hasFixedHost($expression) === false
                    && $this->originOf($expression, $tainted) !== null
                ) {
                    $tainted[] = $variable;
                }
            }
        }

        return $tainted;
    }

    /**
     * @param string[] $tainted
     * @return string|null "request input" or "request-derived $variable"; null when the expression is clean
     */
    private function originOf(string $expression, array $tainted): ?string
    {
        if (preg_match(self::SOURCE_PATTERN, $expression) === 1) {
            return 'request input';
        }
        if (preg_match_all('/\$\w+/', $expression, $variables) > 0) {
            foreach ($variables[0] as $variable) {
                if (in_array($variable, $tainted, true) === true) {
                    return 'request-derived ' . $variable;
                }
            }
        }

        return null;
    }

    /** A literal scheme and host in front: the request can only change the path or query. */
    private function hasFixedHost(string $expression): bool
    {
        return preg_match('#^\s*(?:sprintf\s*\(\s*)?[\'"]https?://[A-Za-z0-9.-]+(?::\d+)?[/\'"?%:]#', $expression) === 1;
    }

    /**
     * @return string[] Guards seen in the method; they lower the priority, they do not clear the hit.
     */
    private function guards(string $body): array
    {
        $guards = [];
        $checks = [
            'allowlist (in_array)' => '/\bin_array\s*\(/',
            'pattern check (preg_match)' => '/\bpreg_match\s*\(/',
            'host comparison (parse_url)' => '/parse_url\s*\([^;]*(?:PHP_URL_HOST|\[\s*[\'"]host[\'"]\s*\])|\[\s*[\'"]host[\'"]\s*\]/',
            'URL validation (filter_var, does not block file:)' => '/filter_var\s*\([^;]*FILTER_VALIDATE_URL/',
        ];
        foreach ($checks as $label => $pattern) {
            if (preg_match($pattern, $body) === 1) {
                $guards[] = $label;
            }
        }

        return $guards;
    }

    /** Following redirects without restricting protocols lets a fetched host bounce the request to another scheme. */
    private function followsRedirectsToAnyScheme(string $body): bool
    {
        return preg_match('/CURLOPT_FOLLOWLOCATION\s*(?:,|=>)\s*(?:true|1)\b/i', $body) === 1
            && str_contains($body, 'CURLOPT_PROTOCOLS') === false
            && preg_match(self::SOURCE_PATTERN, $body) === 1;
    }
}
