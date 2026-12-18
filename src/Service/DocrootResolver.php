<?php

declare(strict_types=1);

namespace M2Performance\Service;

/**
 * Resolves the directory the web server actually serves, so exposure checks only call a file
 * "publicly accessible" when it sits inside it.
 *
 * Order: explicit override (--docroot / "docroot" in .m2perf.json), then a readable nginx or
 * Apache vhost that points at this Magento root, then <root>/pub. Only the first two are
 * "verified"; the default is an assumption and findings that depend on it say so.
 */
class DocrootResolver
{
    public const SOURCE_OPTION = 'option';
    public const SOURCE_VHOST = 'vhost';
    public const SOURCE_DEFAULT = 'default';

    private const VHOST_GLOBS = [
        '/etc/nginx/sites-enabled/*',
        '/etc/nginx/conf.d/*.conf',
        '/usr/local/etc/nginx/servers/*',
        '/etc/apache2/sites-enabled/*',
        '/etc/httpd/conf.d/*.conf',
    ];

    private string $magentoRoot;

    private ?string $override;

    /** @var string[] */
    private array $vhostGlobs;

    /** @var array{path: string, source: string}|null */
    private ?array $resolved = null;

    /**
     * @param string[]|null $vhostGlobs Overridable so tests do not depend on the host's web server config.
     */
    public function __construct(string $magentoRoot, ?string $override = null, ?array $vhostGlobs = null)
    {
        $this->magentoRoot = rtrim($magentoRoot, '/\\');
        $this->override = $override !== null && trim($override) !== '' ? trim($override) : null;
        $this->vhostGlobs = $vhostGlobs ?? self::VHOST_GLOBS;
    }

    /**
     * @return array{path: string, source: string} Absolute docroot without trailing slash.
     */
    public function resolve(): array
    {
        if ($this->resolved !== null) {
            return $this->resolved;
        }

        if ($this->override !== null) {
            $path = str_starts_with($this->override, '/') === true
                ? $this->override
                : $this->magentoRoot . '/' . $this->override;

            return $this->resolved = ['path' => $this->normalise($path), 'source' => self::SOURCE_OPTION];
        }

        $fromVhost = $this->fromVhost();
        if ($fromVhost !== null) {
            return $this->resolved = ['path' => $fromVhost, 'source' => self::SOURCE_VHOST];
        }

        // Magento 2 only. Without pub/ (docroot pointed at the project root) the root itself is the best guess;
        // this is not Magento 1 support, which has no app/etc/config.php or env.php for the analyzers to read.
        $default = is_dir($this->magentoRoot . '/pub') === true ? $this->magentoRoot . '/pub' : $this->magentoRoot;

        return $this->resolved = ['path' => $default, 'source' => self::SOURCE_DEFAULT];
    }

    public function isVerified(): bool
    {
        return $this->resolve()['source'] !== self::SOURCE_DEFAULT;
    }

    public function isMagentoRoot(): bool
    {
        return $this->resolve()['path'] === $this->magentoRoot;
    }

    private function fromVhost(): ?string
    {
        $needle = $this->normalise((string)(realpath($this->magentoRoot) ?: $this->magentoRoot));

        foreach ($this->vhostGlobs as $pattern) {
            foreach (glob($pattern) ?: [] as $file) {
                if (is_file($file) === false || is_readable($file) === false) {
                    continue;
                }
                $content = (string)file_get_contents($file);
                if (str_contains($content, $needle) === false) {
                    continue;
                }

                $candidate = $this->extractRoot($content, $needle);
                if ($candidate !== null) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /**
     * Reads "root <path>;" (nginx, with the common "set $MAGE_ROOT" variable) or
     * "DocumentRoot <path>" (Apache) and keeps the first path inside this Magento root.
     */
    private function extractRoot(string $content, string $magentoRoot): ?string
    {
        $variables = [];
        if (preg_match_all('/^\s*set\s+\$(\w+)\s+["\']?([^\s"\';]+)["\']?\s*;/mi', $content, $sets, PREG_SET_ORDER) > 0) {
            foreach ($sets as $set) {
                $variables[$set[1]] = $set[2];
            }
        }

        $found = [];
        if (preg_match_all('/^\s*root\s+["\']?([^\s"\';]+)["\']?\s*;/mi', $content, $roots) > 0) {
            $found = array_merge($found, $roots[1]);
        }
        if (preg_match_all('/^\s*DocumentRoot\s+["\']?([^\s"\']+)["\']?/mi', $content, $docRoots) > 0) {
            $found = array_merge($found, $docRoots[1]);
        }

        foreach ($found as $path) {
            $path = (string)preg_replace_callback(
                '/\$(\w+)/',
                static fn(array $m): string => $variables[$m[1]] ?? $m[0],
                $path
            );
            $path = $this->normalise($path);
            if (str_contains($path, '$') === false
                && ($path === $magentoRoot || str_starts_with($path, $magentoRoot . '/') === true)
            ) {
                return $path;
            }
        }

        return null;
    }

    private function normalise(string $path): string
    {
        $path = rtrim($path, '/\\');
        $real = realpath($path);

        return $real !== false ? $real : $path;
    }
}
