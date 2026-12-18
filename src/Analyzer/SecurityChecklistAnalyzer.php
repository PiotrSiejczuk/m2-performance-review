<?php

namespace M2Performance\Analyzer;

use M2Performance\Contract\AnalyzerInterface;
use M2Performance\Helper\RecommendationCollector;
use M2Performance\Model\Recommendation;
use M2Performance\Service\DocrootResolver;
use M2Performance\Service\SafeExec;
use M2Performance\Service\WebServerUser;

class SecurityChecklistAnalyzer implements AnalyzerInterface
{
    private string $magentoRoot;
    private RecommendationCollector $collector;
    private ?string $phpUser = null;
    private ?string $docrootOverride = null;
    private ?DocrootResolver $docroot = null;
    private bool $isDeepScan = false;

    /** Caps of the public-file scan; --deep swaps in the second set. */
    private const SCAN_LIMITS = ['entries' => 50000, 'seconds' => 5.0, 'depth' => 5];
    private const SCAN_LIMITS_DEEP = ['entries' => 2000000, 'seconds' => 120.0, 'depth' => 12];

    private const KEY_EXTENSIONS = ['.pem', '.key', '.p12', '.pfx', '.ppk', '.crt', '.cer'];
    /** Formats that are plain text, so a private-key header can be confirmed. */
    private const KEY_HEADER_EXTENSIONS = ['.pem', '.key', '.crt', '.cer'];
    /** Extensions that are key material even without a readable header. */
    private const KEY_STORE_EXTENSIONS = ['.key', '.p12', '.pfx', '.ppk'];
    private const DUMP_EXTENSIONS = ['.sql.gz', '.sql', '.bak', '.env'];
    /** Archives are only suspicious next to the entry point; below it they are usually product downloads. */
    private const ARCHIVE_EXTENSIONS = ['.tar.gz', '.tar', '.zip'];

    public function __construct(string $magentoRoot, RecommendationCollector $collector)
    {
        $this->magentoRoot = rtrim($magentoRoot, "/\\");
        $this->collector = $collector;
    }

    /** PHP-FPM user from --php-user or "php_user" in .m2perf.json; null = auto-detect. */
    public function setPhpUser(?string $phpUser): void
    {
        $this->phpUser = $phpUser;
    }

    /** Docroot override from --docroot or "docroot" in .m2perf.json; null = detect. */
    public function setDocroot(?string $docroot): void
    {
        $this->docrootOverride = $docroot;
        $this->docroot = null;
    }

    public function setDeepScan(bool $isDeep): void
    {
        $this->isDeepScan = $isDeep;
    }

    private function getDocroot(): DocrootResolver
    {
        return $this->docroot ??= new DocrootResolver($this->magentoRoot, $this->docrootOverride);
    }

    public function analyze(): void
    {
        $this->checkFilePermissions();
        $this->checkAdminSecurity();
        $this->checkSecurityHeaders();
        $this->checkSSLConfiguration();
        $this->checkPublicTree();
        $this->checkPublicFiles();
        $this->checkTrackedSecrets();
        $this->checkPlaintextSecrets();
    }

    private function checkFilePermissions(): void
    {
        $criticalPaths = [
            '/app/etc/env.php' => ['writable' => false, 'sensitive' => true],
            '/var' => ['writable' => true, 'sensitive' => false],
            '/generated' => ['writable' => true, 'sensitive' => false],
            '/pub/static' => ['writable' => true, 'sensitive' => false],
            '/pub/media' => ['writable' => true, 'sensitive' => false]
        ];

        $webUser = WebServerUser::resolve($this->phpUser);
        if ($webUser->isFallback() === true && $webUser->isRoot() === true) {
            // Root can write everything, so writability results would say nothing about PHP-FPM.
            $this->collector->add(
                'security',
                'File-permission checks skipped',
                Recommendation::PRIORITY_LOW,
                sprintf(
                    'The CLI runs as root, which can write everything, and the PHP-FPM user could not be determined. '
                    . 'Detected: %s. Re-run with --php-user=<php-fpm user> or set "php_user" in .m2perf.json.',
                    $webUser->describe()
                )
            );
            return;
        }

        $permissionMetadata = ['php_user' => $webUser->getName(), 'php_group' => (string)$webUser->getGroupName()];

        foreach ($criticalPaths as $path => $requirements) {
            $fullPath = $this->magentoRoot . $path;
            if (!file_exists($fullPath)) {
                continue;
            }

            $fileOwner = fileowner($fullPath);
            $fileGroup = filegroup($fullPath);
            $ownerInfo = $this->getOwnerName($fileOwner);
            $groupInfo = $this->getGroupName($fileGroup);

            $isWritableByPhp = $webUser->canWrite($fullPath, true);
            $mode = substr(sprintf('%o', (int)@fileperms($fullPath)), -4);

            if ($requirements['writable'] && !$isWritableByPhp) {
                $this->collector->addWithMetadata(
                    'security',
                    'Fix file permissions - not writable',
                    Recommendation::PRIORITY_HIGH,
                    sprintf(
                        '%s should be writable by the PHP-FPM user %s. Current owner: %s:%s, mode %s',
                        $path,
                        $webUser->describe(),
                        $ownerInfo,
                        $groupInfo,
                        $mode
                    ),
                    null,
                    $permissionMetadata + ['path' => ltrim($path, '/')]
                );
            } elseif (!$requirements['writable'] && $isWritableByPhp && $requirements['sensitive']) {
                $this->collector->addWithMetadata(
                    'security',
                    'Fix file permissions - too permissive',
                    Recommendation::PRIORITY_HIGH,
                    sprintf(
                        '%s contains sensitive data and should NOT be writable by the PHP-FPM user %s. Current owner: %s:%s, mode %s',
                        $path,
                        $webUser->describe(),
                        $ownerInfo,
                        $groupInfo,
                        $mode
                    ),
                    null,
                    $permissionMetadata + ['path' => ltrim($path, '/')]
                );
            }
        }

        // Optimized writable directory check
        $this->checkWritableDirectoriesOptimized($webUser);
    }

    private function checkWritableDirectoriesOptimized(WebServerUser $webUser): void
    {
        $allowedWritable = ['/var', '/pub/media', '/pub/static', '/generated'];
        $skipDirs = ['/vendor', '/node_modules', '/.git'];
        $threshold = 15; // Increased threshold
        $maxScan = 1000; // Limit total directories scanned

        $rootLen = strlen($this->magentoRoot);
        $unexpected = [];
        $scanned = 0;

        try {
            $dirIter = new \RecursiveDirectoryIterator(
                $this->magentoRoot,
                \RecursiveDirectoryIterator::SKIP_DOTS
            );

            $filter = new \RecursiveCallbackFilterIterator($dirIter, function ($file, $key, $iterator) use (
                $allowedWritable, $skipDirs, $rootLen
            ) {
                if (!$file->isDir()) {
                    return false; // Skip files entirely
                }

                $rel = substr($file->getPathname(), $rootLen);

                // Skip allowed writable zones
                foreach ($allowedWritable as $allowed) {
                    if (strpos($rel, $allowed) === 0) {
                        return false;
                    }
                }

                // Skip big directories entirely
                foreach ($skipDirs as $skip) {
                    if (strpos($rel, $skip) === 0) {
                        return false;
                    }
                }

                return true;
            });

            $iterator = new \RecursiveIteratorIterator(
                $filter,
                \RecursiveIteratorIterator::SELF_FIRST
            );

            foreach ($iterator as $item) {
                if (++$scanned > $maxScan) {
                    break; // Stop after scanning limit
                }

                if ($item->isDir() && $webUser->canWrite($item->getPathname())) {
                    $rel = substr($item->getPathname(), $rootLen);
                    $unexpected[] = $rel;

                    if (count($unexpected) > $threshold) {
                        break; // Stop early if threshold exceeded
                    }
                }
            }
        } catch (\Exception $e) {
            // Skip on permission errors
            return;
        }

        if (count($unexpected) > $threshold) {
            $this->collector->addWithFiles(
                'security',
                'Review writable directories',
                Recommendation::PRIORITY_MEDIUM,
                sprintf(
                    "At least %d directories outside recommended areas (var/, pub/media/, pub/static/, generated/) are writable by the PHP-FPM user %s. Review file permissions.\n\nFirst found:\n  - %s",
                    count($unexpected),
                    $webUser->describe(),
                    implode("\n  - ", array_slice($unexpected, 0, 5))
                ),
                $unexpected
            );
        }
    }

    private function checkAdminSecurity(): void
    {
        // Check for common security issues
        $configPhp = $this->magentoRoot . '/app/etc/config.php';
        if (file_exists($configPhp)) {
            $config = include $configPhp;

            // Check if 2FA is disabled
            if (isset($config['modules']['Magento_TwoFactorAuth']) && $config['modules']['Magento_TwoFactorAuth'] == 0) {
                $this->collector->add(
                    'security',
                    'Enable Two-Factor Authentication',
                    Recommendation::PRIORITY_HIGH,
                    'Two-Factor Authentication module is disabled. This is a critical security feature.'
                );
            }
        }

        // Check admin URL
        $envPath = $this->magentoRoot . '/app/etc/env.php';
        if (file_exists($envPath)) {
            $env = include $envPath;
            $adminUrl = $env['backend']['frontName'] ?? 'admin';

            if (in_array($adminUrl, ['admin', 'backend', 'administrator'])) {
                $this->collector->add(
                    'security',
                    'Change default admin URL',
                    Recommendation::PRIORITY_HIGH,
                    sprintf('Admin URL "%s" is predictable. Use a unique, hard-to-guess URL.', $adminUrl)
                );
            }
        }
    }

    private function checkSecurityHeaders(): void
    {
        // Check nginx config for security headers
        $nginxConfigs = [
            '/etc/nginx/sites-available/magento',
            '/etc/nginx/conf.d/magento.conf'
        ];

        $hasSecurityHeaders = false;
        $inspectedConfig = false;
        foreach ($nginxConfigs as $config) {
            if (file_exists($config) && is_readable($config)) {
                $inspectedConfig = true;
                $content = file_get_contents($config);
                if (preg_match('/add_header\s+X-Frame-Options/i', $content)) {
                    $hasSecurityHeaders = true;
                    break;
                }
            }
        }

        if (!$hasSecurityHeaders) {
            $this->collector->add(
                'security',
                'Add security headers',
                Recommendation::PRIORITY_HIGH,
                "Configure security headers in web server:\n" .
                "X-Frame-Options: SAMEORIGIN\n" .
                "X-Content-Type-Options: nosniff\n" .
                "X-XSS-Protection: 1; mode=block\n" .
                "Strict-Transport-Security: max-age=31536000",
                // Without a readable config nothing was checked (containers, CDN or proxy in front)
                ruleId: $inspectedConfig === true ? 'SEC-HEADERS-MISSING' : 'SEC-HEADERS-UNVERIFIED',
                evidence: $inspectedConfig === true ? Recommendation::EVIDENCE_DETECTED : Recommendation::EVIDENCE_CHECKLIST
            );
        }
    }

    private function checkSSLConfiguration(): void
    {
        // Check if SSL is enforced
        $this->collector->add(
            'security',
            'Verify SSL configuration',
            Recommendation::PRIORITY_MEDIUM,
            'Ensure SSL is enforced for all pages and use strong TLS configuration (TLS 1.2+)',
            ruleId: 'SEC-SSL-VERIFY',
            evidence: Recommendation::EVIDENCE_CHECKLIST
        );
    }

    /**
     * Bounded scan of the served tree for key, certificate and dump files. Only paths and metadata are
     * reported, never file content, and the tool makes no network request: whether a file can actually
     * be downloaded depends on the web server, so the findings ask for an outside check.
     */
    private function checkPublicTree(): void
    {
        $docroot = $this->getDocroot();
        $base = $docroot->resolve()['path'];
        if (is_dir($base) === false) {
            return;
        }

        $limits = $this->isDeepScan === true ? self::SCAN_LIMITS_DEEP : self::SCAN_LIMITS;
        $scan = $this->scanTree($base, $docroot->isMagentoRoot() === true ? 0 : $limits['depth'], $limits);

        // A docroot at the project root would make a full scan walk vendor/: look at pub/ separately
        $pub = $this->magentoRoot . '/pub';
        if ($docroot->isMagentoRoot() === true && is_dir($pub) === true) {
            $pubScan = $this->scanTree($pub, $limits['depth'], $limits);
            $scan['keys'] = array_merge($scan['keys'], $pubScan['keys']);
            $scan['dumps'] = array_merge($scan['dumps'], $pubScan['dumps']);
            $scan['truncated'] = $scan['truncated'] || $pubScan['truncated'];
        }

        $this->reportKeyFiles($scan['keys']);
        $this->reportDumpFiles($scan['dumps']);

        if ($scan['truncated'] === true) {
            $this->collector->add(
                'security',
                'Public file scan incomplete',
                Recommendation::PRIORITY_LOW,
                sprintf(
                    'The scan of %s stopped at %d entries or %d seconds, so key and dump files further down were not checked. Run with --deep to scan everything.',
                    $this->relativeToRoot($base),
                    $limits['entries'],
                    (int)$limits['seconds']
                ),
                null,
                'SEC-PUB-SCAN-INCOMPLETE'
            );
        }
    }

    /**
     * Breadth-first, shallow directories first, bulky catalog/cache trees last, so a cap cuts off the
     * least likely places. Symlinks are not followed.
     *
     * @param array{entries: int, seconds: float, depth: int} $limits
     * @return array{keys: array<int, array<string, mixed>>, dumps: array<int, array<string, mixed>>, truncated: bool}
     */
    private function scanTree(string $base, int $maxDepth, array $limits): array
    {
        $keys = [];
        $dumps = [];
        $truncated = false;
        $entries = 0;
        $deadline = microtime(true) + $limits['seconds'];
        $queue = [[$base, 0]];
        $deferred = [];

        while (count($queue) > 0 || count($deferred) > 0) {
            if (count($queue) === 0) {
                $queue = $deferred;
                $deferred = [];
            }
            [$dir, $depth] = array_shift($queue);

            try {
                $iterator = new \FilesystemIterator($dir, \FilesystemIterator::SKIP_DOTS);
            } catch (\UnexpectedValueException $e) {
                continue;
            }

            foreach ($iterator as $item) {
                if (++$entries > $limits['entries'] || ($entries % 256 === 0 && microtime(true) > $deadline)) {
                    $truncated = true;
                    break 2;
                }
                if ($item->isLink() === true) {
                    continue;
                }

                if ($item->isDir() === true) {
                    $name = $item->getFilename();
                    // Deployed assets hold no secrets and can be huge; --deep includes them
                    $isStatic = $depth === 0 && $name === 'static' && $this->isDeepScan === false;
                    if ($depth < $maxDepth && $isStatic === false) {
                        if (in_array($name, ['catalog', 'cache'], true) === true) {
                            $deferred[] = [$item->getPathname(), $depth + 1];
                        } else {
                            $queue[] = [$item->getPathname(), $depth + 1];
                        }
                    }
                    continue;
                }

                $this->classifyFile($item, $depth, $keys, $dumps);
            }
        }

        return ['keys' => $keys, 'dumps' => $dumps, 'truncated' => $truncated];
    }

    /**
     * @param array<int, array<string, mixed>> $keys
     * @param array<int, array<string, mixed>> $dumps
     */
    private function classifyFile(\SplFileInfo $file, int $depth, array &$keys, array &$dumps): void
    {
        $name = strtolower($file->getFilename());
        $record = [
            'path' => $this->relativeToRoot($file->getPathname()),
            'size' => (int)$file->getSize(),
            'mtime' => (int)$file->getMTime(),
        ];

        $keyExt = $this->matchExtension($name, self::KEY_EXTENSIONS);
        if ($keyExt !== null) {
            if (in_array($keyExt, self::KEY_HEADER_EXTENSIONS, true) === true && $this->hasPrivateKeyHeader($file->getPathname()) === true) {
                $keys[] = $record + ['priority' => Recommendation::PRIORITY_HIGH, 'proven' => true, 'reason' => 'private key header found'];
            } elseif (in_array($keyExt, self::KEY_STORE_EXTENSIONS, true) === true) {
                $keys[] = $record + ['priority' => Recommendation::PRIORITY_HIGH, 'proven' => false, 'reason' => 'key or key-store extension (' . $keyExt . ')'];
            } else {
                $keys[] = $record + ['priority' => Recommendation::PRIORITY_MEDIUM, 'proven' => false, 'reason' => 'certificate or public key, no private key header'];
            }
            return;
        }

        if ($this->matchExtension($name, self::DUMP_EXTENSIONS) !== null
            || ($depth === 0 && $this->matchExtension($name, self::ARCHIVE_EXTENSIONS) !== null)
        ) {
            $dumps[] = $record;
        }
    }

    /**
     * @param string[] $extensions
     */
    private function matchExtension(string $lowerName, array $extensions): ?string
    {
        foreach ($extensions as $extension) {
            if (str_ends_with($lowerName, $extension) === true) {
                return $extension;
            }
        }

        return null;
    }

    private function hasPrivateKeyHeader(string $path): bool
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        $head = (string)fread($handle, 4096);
        fclose($handle);

        return preg_match('/-----BEGIN (?:[A-Z0-9]+ )*PRIVATE KEY-----/', $head) === 1;
    }

    /**
     * @param array<int, array<string, mixed>> $keys
     */
    private function reportKeyFiles(array $keys): void
    {
        if (count($keys) === 0) {
            return;
        }

        $priority = Recommendation::PRIORITY_MEDIUM;
        $isProven = false;
        foreach ($keys as $key) {
            $priority = max($priority, $key['priority']);
            $isProven = $isProven || $key['proven'] === true;
        }

        $this->collector->addWithFiles(
            'security',
            'Private keys or certificates under the public directory',
            $priority,
            sprintf("Found %d key or certificate file(s) in the served tree:\n\n%s\n\nThe tool does not request URLs: confirm from outside that these return 403/404.", count($keys), $this->describeFiles($keys)),
            array_column($keys, 'path'),
            'Payment and integration modules sometimes keep a merchant certificate or key under pub/media for a request handler to read. '
            . 'If the web server serves that folder, anyone can download it. Move key material outside the docroot (var/ or a secrets store) '
            . 'and rotate any key that has been reachable.',
            ['total_files' => count($keys)],
            'SEC-PUB-KEYFILE',
            $isProven === true ? Recommendation::EVIDENCE_DETECTED : Recommendation::EVIDENCE_HEURISTIC
        );
    }

    /**
     * @param array<int, array<string, mixed>> $dumps
     */
    private function reportDumpFiles(array $dumps): void
    {
        if (count($dumps) === 0) {
            return;
        }

        $fileCount = count($dumps);
        $details = sprintf("Found %d backup/database file(s) in the public directory. Remove them or move them outside the docroot.\n\n", $fileCount);
        $details .= $this->describeFiles(array_slice($dumps, 0, 5));
        if ($fileCount > 5) {
            $details .= sprintf("\n  - ... and %d more", $fileCount - 5);
        }
        $details .= "\n\nThe tool does not request URLs: confirm from outside that these return 403/404.";
        $details .= sprintf("\n\n💡 Full list of %d files available with --export", $fileCount);

        $files = array_column($dumps, 'path');
        $this->collector->addWithFiles(
            'security',
            'Remove backup files from public directory',
            Recommendation::PRIORITY_HIGH,
            $details,
            $files,
            'Backup files in the public directory can expose database credentials, customer data and source code. ' .
            'Attackers actively scan for these files. Move backups outside the document root or use secure cloud storage. ' .
            'Set up web server rules to block access to backup file extensions.',
            [
                'total_files' => $fileCount,
                'file_types' => array_values(array_unique(array_map(static fn($file) => pathinfo($file, PATHINFO_EXTENSION), $files))),
            ]
        );
    }

    /**
     * @param array<int, array<string, mixed>> $files
     */
    private function describeFiles(array $files): string
    {
        $lines = [];
        foreach (array_slice($files, 0, 10) as $file) {
            $lines[] = sprintf(
                '  - %s (%s, modified %s%s)',
                $file['path'],
                $this->formatSize((int)$file['size']),
                date('Y-m-d', (int)$file['mtime']),
                isset($file['reason']) ? ', ' . $file['reason'] : ''
            );
        }
        if (count($files) > 10) {
            $lines[] = sprintf('  - ... and %d more', count($files) - 10);
        }

        return implode("\n", $lines);
    }

    private function formatSize(int $bytes): string
    {
        return $bytes >= 1048576 ? sprintf('%.1f MB', $bytes / 1048576) : sprintf('%.1f KB', $bytes / 1024);
    }

    private function relativeToRoot(string $path): string
    {
        return ltrim(str_replace($this->magentoRoot, '', $path), '/');
    }

    private function checkPublicFiles(): void
    {
        $dangerousFiles = [
            '/info.php',
            '/phpinfo.php',
            '/.git',
            '/.gitignore',
            '/.env',
            '/composer.json',
            '/composer.lock',
            '/.user.ini'
        ];

        $docroot = $this->getDocroot();
        $docrootPath = $docroot->resolve()['path'];

        // Only what sits inside the docroot is served. Files above it (the Magento root of a standard
        // install) are not reachable, so they are not "public".
        $foundFiles = [];
        $aboveDocroot = [];
        foreach ($dangerousFiles as $file) {
            if (file_exists($docrootPath . $file)) {
                $foundFiles[] = '/' . $this->relativeToRoot($docrootPath . $file);
            }
            if ($docroot->isMagentoRoot() === false && file_exists($this->magentoRoot . $file)) {
                $aboveDocroot[] = $file;
            }
        }

        if ($docroot->isVerified() === false && count($aboveDocroot) > 0) {
            $this->collector->add(
                'security',
                'Sensitive files above the assumed docroot',
                Recommendation::PRIORITY_LOW,
                sprintf(
                    "The docroot was assumed to be pub/ (no readable vhost config, no --docroot). These files sit above it and are not served if that is right:\n  - %s\n\nConfirm the web server root is pub/; if it is the Magento root, they are downloadable.",
                    implode("\n  - ", $aboveDocroot)
                ),
                null,
                'SEC-FILES-ABOVE-DOCROOT-UNVERIFIED',
                Recommendation::EVIDENCE_CHECKLIST
            );
        }

        if (!empty($foundFiles)) {
            $fileCount = count($foundFiles);
            $details = sprintf("Found %d sensitive files inside the docroot (%s) that may be publicly accessible:\n\n", $fileCount, $this->relativeToRoot($docrootPath) ?: '.');

            foreach ($foundFiles as $file) {
                $details .= "  - " . $file . "\n";
            }

            $details .= "\n🔧 Action required:\n";
            $details .= "1. Remove or protect these files immediately\n";
            $details .= "2. Configure web server to block access\n";
            $details .= "3. Move files outside document root if needed\n";
            $details .= "\n💡 Full list available with --export";

            $this->collector->addWithFiles(
                'security',
                'Remove sensitive files from public access',
                Recommendation::PRIORITY_HIGH,
                $details,
                $foundFiles,
                'These files expose sensitive information: phpinfo reveals server config, .git exposes source history, ' .
                'composer files show dependencies and versions, .env may contain credentials. Attackers use these for reconnaissance. ' .
                'Block access via .htaccess or nginx config, or better: remove from web-accessible locations.',
                [
                    'total_files' => $fileCount,
                    'docroot' => $this->relativeToRoot($docrootPath) ?: '.',
                    'docroot_source' => $docroot->resolve()['source'],
                    'critical_files' => array_filter($foundFiles, function($file) {
                        return in_array(basename($file), ['info.php', 'phpinfo.php', '.env']);
                    })
                ]
            );
        }
    }

    /**
     * Credentials committed to the repository stay in its history and in every clone. Needs a .git
     * directory and a callable git; without either the check is skipped (no finding).
     */
    private function checkTrackedSecrets(): void
    {
        if (is_dir($this->magentoRoot . '/.git') === false) {
            return;
        }

        $result = SafeExec::run(sprintf(
            'git -C %s ls-files -- app/etc/env.php auth.json .env %s %s',
            escapeshellarg($this->magentoRoot),
            escapeshellarg('*.pem'),
            escapeshellarg('*.key')
        ));
        if ($result['exit_code'] !== 0 || $result['timed_out'] === true) {
            return;
        }

        $tracked = array_values(array_filter(array_map('trim', $result['output']), static fn($line) => $line !== ''));
        if (count($tracked) === 0) {
            return;
        }

        $this->collector->addWithFiles(
            'security',
            'Secrets are tracked in version control',
            Recommendation::PRIORITY_HIGH,
            sprintf("git tracks %d file(s) that normally hold credentials:\n  - %s\n\nContent is never read or printed.", count($tracked), implode("\n  - ", array_slice($tracked, 0, 10))),
            $tracked,
            'A credential in git stays in the history after the file is deleted and in every clone, fork and CI cache. '
            . 'Untrack the file (git rm --cached), add it to .gitignore, rotate every secret it held and, if the repository is shared or public, purge the history.',
            ['total_files' => count($tracked)],
            'SEC-VCS-SECRETS',
            Recommendation::EVIDENCE_DETECTED
        );
    }

    /**
     * Secret-looking keys in config.php whose value is neither encrypted nor an environment reference.
     * Adobe Commerce Cloud keeps config.php in git by design, so this is a Medium heuristic.
     */
    private function checkPlaintextSecrets(): void
    {
        $configPath = $this->magentoRoot . '/app/etc/config.php';
        if (is_file($configPath) === false) {
            return;
        }
        $config = include $configPath;
        if (is_array($config) === false || is_array($config['system'] ?? null) === false) {
            return;
        }

        $paths = [];
        $this->collectPlaintextSecrets($config['system'], 'system', $paths);
        if (count($paths) === 0) {
            return;
        }

        $this->collector->addWithFiles(
            'security',
            'Plaintext secrets in config.php',
            Recommendation::PRIORITY_MEDIUM,
            sprintf("%d secret-looking setting(s) in app/etc/config.php hold a value that is not encrypted:\n  - %s\n\nValues are never printed.", count($paths), implode("\n  - ", array_slice($paths, 0, 10))),
            $paths,
            'config.php is normally committed, so these values end up in version control. Store them encrypted (bin/magento config:set --lock-config after setting them in the admin) '
            . 'or move them to environment variables or env.php.',
            ['total_settings' => count($paths)],
            'SEC-CFG-PLAINTEXT',
            Recommendation::EVIDENCE_HEURISTIC
        );
    }

    /**
     * @param array<string, mixed> $node
     * @param string[] $paths
     */
    private function collectPlaintextSecrets(array $node, string $prefix, array &$paths): void
    {
        foreach ($node as $key => $value) {
            $path = $prefix . '/' . $key;
            if (is_array($value) === true) {
                $this->collectPlaintextSecrets($value, $path, $paths);
                continue;
            }
            if (is_string($value) === false || preg_match('/(?:password|passwd|secret|api_?key|token|private_?key|access_?key)$/i', (string)$key) !== 1) {
                continue;
            }
            $isEncrypted = preg_match('/^\d+:\d+:/', $value) === 1;
            $isReference = preg_match('/^\$\{.+\}$|^%env\(|^\{\{.+\}\}$|^\$[A-Z_][A-Z0-9_]*$/', $value) === 1;
            $isSettingNotSecret = $value === '' || preg_match('/^\d+$/', $value) === 1 || in_array(strtolower($value), ['true', 'false', 'yes', 'no'], true) === true;
            if ($isEncrypted === false && $isReference === false && $isSettingNotSecret === false) {
                $paths[] = $path;
            }
        }
    }

    private function getOwnerName(int $uid): string
    {
        static $cache = [];

        if (!isset($cache[$uid])) {
            if (function_exists('posix_getpwuid')) {
                $info = posix_getpwuid($uid);
                $cache[$uid] = $info['name'] ?? (string)$uid;
            } else {
                $cache[$uid] = (string)$uid;
            }
        }

        return $cache[$uid];
    }

    private function getGroupName(int $gid): string
    {
        static $cache = [];

        if (!isset($cache[$gid])) {
            if (function_exists('posix_getgrgid')) {
                $info = posix_getgrgid($gid);
                $cache[$gid] = $info['name'] ?? (string)$gid;
            } else {
                $cache[$gid] = (string)$gid;
            }
        }

        return $cache[$gid];
    }
}
