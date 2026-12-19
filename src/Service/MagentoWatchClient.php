<?php

declare(strict_types=1);

namespace M2Performance\Service;

/**
 * Reads release lifecycle and security status of one Magento version from the public magento.watch API.
 *
 * Hardening, because the response drives a verdict about a production store:
 *  - the host is a constant (no configurable URL, so no SSRF or redirect to another host)
 *  - HTTPS only, certificate verification on, redirects off, short timeout, capped response size
 *  - distribution and version are validated before they reach the URL
 *  - the payload is validated field by field; anything unexpected is "unavailable", never "healthy"
 *  - values that are later printed (ids, severities, dates, versions) must match strict patterns, so a hostile
 *    response or cache file cannot smuggle terminal escape sequences or console markup into the output
 *  - the cache keeps the raw body and re-validates it on every read; files that are symlinks, owned by another
 *    user or dated in the future are ignored
 *  - only distribution and version leave the machine (the host still sees the caller's IP address)
 * Data: magento.watch, CC BY 4.0 (patch and CVE texts keep their own licences).
 */
final class MagentoWatchClient
{
    public const BASE_URL = 'https://magento.watch/api/v1';
    public const SOURCE_NAME = 'magento.watch';
    public const CACHE_TTL = 86400;

    private const DISTRIBUTIONS = ['magento-community', 'magento-commerce', 'mage-os'];
    private const VERSION_PATTERN = '/^\d+\.\d+\.\d+(?:-p\d+)?$/D';
    private const BULLETIN_ID_PATTERN = '/^[A-Za-z0-9._-]{1,40}$/D';
    private const SEVERITY_PATTERN = '/^[A-Za-z]{1,20}$/D';
    private const DATE_PATTERN = '/^\d{4}-\d{2}-\d{2}(?:[T ][0-9:.+Zz-]{1,30})?$/D';
    private const SECURITY_STATUSES = ['vulnerable', 'secure', 'eol', 'unknown'];
    private const MAX_RESPONSE_BYTES = 1048576;
    private const TIMEOUT_SECONDS = 5;

    /** @var callable(string): array{status: int, body: string} */
    private $transport;
    private string $cacheDir;

    /**
     * @param callable(string): array{status: int, body: string}|null $transport replaceable in tests
     */
    public function __construct(string $magentoRoot, ?callable $transport = null, private string $toolVersion = '')
    {
        $this->transport = $transport ?? $this->curlTransport(...);
        $this->cacheDir = $this->resolveCacheDir($magentoRoot);
    }

    /**
     * @return array<string, mixed> normalised release data plus provenance
     * @throws LifecycleDataUnavailable when no trustworthy answer can be given
     */
    public function fetch(string $distribution, string $version, bool $offline = false): array
    {
        if (in_array($distribution, self::DISTRIBUTIONS, true) === false || preg_match(self::VERSION_PATTERN, $version) !== 1) {
            throw new LifecycleDataUnavailable('unsupported distribution or version format', LifecycleDataUnavailable::UNKNOWN);
        }

        $url = sprintf('%s/%s/versions/%s', self::BASE_URL, $distribution, rawurlencode($version));
        $cacheFile = $this->cacheDir !== '' ? sprintf('%s/%s_%s.json', $this->cacheDir, $distribution, $version) : '';
        $cached = $this->readCache($cacheFile, $version, $url);
        if ($cached !== null && ($offline === true || time() - $cached['retrieved_at'] < self::CACHE_TTL)) {
            return $cached;
        }
        if ($offline === true) {
            throw new LifecycleDataUnavailable('offline mode and no cached data for this version', LifecycleDataUnavailable::UNAVAILABLE);
        }

        $response = ($this->transport)($url);
        $data = $this->interpret($response, $version);
        $retrievedAt = time();
        $this->writeCache($cacheFile, $retrievedAt, $response['body']);

        return $data + ['source' => $url, 'retrieved_at' => $retrievedAt];
    }

    /**
     * @param array{status: int, body: string} $response
     * @return array<string, mixed>
     */
    private function interpret(array $response, string $version): array
    {
        $status = $response['status'];
        if ($status === 404) {
            throw new LifecycleDataUnavailable('version is not tracked by ' . self::SOURCE_NAME, LifecycleDataUnavailable::UNKNOWN);
        }
        if ($status !== 200) {
            throw new LifecycleDataUnavailable(sprintf('%s answered HTTP %d', self::SOURCE_NAME, $status), LifecycleDataUnavailable::UNAVAILABLE);
        }

        $payload = json_decode($response['body'], true);
        $release = is_array($payload) && is_array($payload['data'] ?? null) ? $payload['data'] : null;
        $security = is_array($release['security'] ?? null) ? $release['security'] : null;
        if ($release === null || $security === null
            || ($release['version'] ?? null) !== $version
            || is_bool($release['isEOLVersion'] ?? null) === false
            || in_array($security['status'] ?? null, self::SECURITY_STATUSES, true) === false
            || is_array($security['vulnerableTo'] ?? null) === false
        ) {
            throw new LifecycleDataUnavailable('unexpected response format', LifecycleDataUnavailable::UNAVAILABLE);
        }

        if ($security['status'] === 'unknown') {
            throw new LifecycleDataUnavailable(self::SOURCE_NAME . ' has no security assessment for this version', LifecycleDataUnavailable::UNKNOWN);
        }

        $bulletins = [];
        foreach ($security['vulnerableTo'] as $bulletin) {
            if (is_array($bulletin) === false
                || $this->matches(self::BULLETIN_ID_PATTERN, $bulletin['id'] ?? null) === false
                || $this->matches(self::SEVERITY_PATTERN, $bulletin['severity'] ?? null) === false
                || $this->matchesOrAbsent(self::DATE_PATTERN, $bulletin['publishedDate'] ?? null) === false
            ) {
                throw new LifecycleDataUnavailable('unexpected response format', LifecycleDataUnavailable::UNAVAILABLE);
            }
            $bulletins[] = [
                'id' => $bulletin['id'],
                'severity' => strtolower($bulletin['severity']),
                'published' => $bulletin['publishedDate'] ?? '',
                'cve_count' => is_array($bulletin['cves'] ?? null) ? count($bulletin['cves']) : 0,
            ];
        }

        // A verdict that contradicts its own evidence is not trustworthy either way
        if (($security['status'] === 'vulnerable') !== ($bulletins !== []) && $security['status'] !== 'eol') {
            throw new LifecycleDataUnavailable('inconsistent response: status and bulletins disagree', LifecycleDataUnavailable::UNAVAILABLE);
        }
        $recommended = $security['recommendedVersion'] ?? null;
        if ($this->matchesOrAbsent(self::VERSION_PATTERN, $recommended) === false
            || $this->matchesOrAbsent(self::DATE_PATTERN, $release['releaseDate'] ?? null) === false
            || $this->matchesOrAbsent(self::DATE_PATTERN, $release['eolDate'] ?? null) === false
        ) {
            throw new LifecycleDataUnavailable('unexpected response format', LifecycleDataUnavailable::UNAVAILABLE);
        }

        return [
            'version' => $version,
            'release_date' => $release['releaseDate'] ?? null,
            'eol_date' => $release['eolDate'] ?? null,
            'is_eol' => $release['isEOLVersion'],
            'is_latest' => ($release['isLatestVersion'] ?? false) === true,
            'security_status' => $security['status'],
            'recommended_version' => $recommended,
            'bulletins' => $bulletins,
        ];
    }

    private function matches(string $pattern, mixed $value): bool
    {
        return is_string($value) === true && preg_match($pattern, $value) === 1;
    }

    private function matchesOrAbsent(string $pattern, mixed $value): bool
    {
        return $value === null || $this->matches($pattern, $value);
    }

    /**
     * @return array{status: int, body: string}
     */
    private function curlTransport(string $url): array
    {
        if (function_exists('curl_init') === false) {
            throw new LifecycleDataUnavailable('the PHP curl extension is not available', LifecycleDataUnavailable::UNAVAILABLE);
        }

        $body = '';
        $handle = curl_init($url);
        if ($handle === false) {
            throw new LifecycleDataUnavailable('could not start the HTTP request', LifecycleDataUnavailable::UNAVAILABLE);
        }
        curl_setopt_array($handle, [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => self::TIMEOUT_SECONDS,
            CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_USERAGENT => 'M2-Health-Check/' . $this->toolVersion,
            // Returning a short count aborts the transfer once the cap is passed
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body): int {
                $body .= $chunk;

                return strlen($body) > self::MAX_RESPONSE_BYTES ? 0 : strlen($chunk);
            },
        ]);
        $ok = curl_exec($handle);
        $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);

        if ($ok === false) {
            throw new LifecycleDataUnavailable('request failed: ' . ($error !== '' ? $error : 'unknown error'), LifecycleDataUnavailable::UNAVAILABLE);
        }

        return ['status' => $status, 'body' => $body];
    }

    /**
     * The file holds only the raw body and its timestamp; the body goes through the same validation as a live response.
     *
     * @return array<string, mixed>|null
     */
    private function readCache(string $file, string $version, string $url): ?array
    {
        if ($file === '' || $this->isTrusted($file) === false || @filesize($file) > self::MAX_RESPONSE_BYTES + 1024) {
            return null;
        }
        $stored = json_decode((string)@file_get_contents($file), true);
        if (is_array($stored) === false || is_int($stored['retrieved_at'] ?? null) === false
            || is_string($stored['body'] ?? null) === false || $stored['retrieved_at'] > time()
        ) {
            return null;
        }

        try {
            return $this->interpret(['status' => 200, 'body' => $stored['body']], $version)
                + ['source' => $url, 'retrieved_at' => $stored['retrieved_at']];
        } catch (LifecycleDataUnavailable) {
            return null;
        }
    }

    private function writeCache(string $file, int $retrievedAt, string $body): void
    {
        if ($file === '') {
            return;
        }
        // Temp file + rename: rename() replaces a planted symlink instead of writing through it
        $temp = @tempnam($this->cacheDir, '.tmp');
        if ($temp === false) {
            return;
        }
        $written = @file_put_contents($temp, json_encode(['retrieved_at' => $retrievedAt, 'body' => $body], JSON_UNESCAPED_SLASHES));
        if ($written === false || @rename($temp, $file) === false) {
            @unlink($temp);
        }
    }

    private function resolveCacheDir(string $magentoRoot): string
    {
        $home = getenv('HOME');
        $candidates = [rtrim($magentoRoot, '/') . '/var/m2-performance/lifecycle'];
        if (is_string($home) === true && $home !== '') {
            $candidates[] = $home . '/.m2-performance/lifecycle';
        }
        foreach ($candidates as $dir) {
            if (is_dir($dir) === false && is_link($dir) === false) {
                @mkdir($dir, 0700, true);
            }
            if (is_dir($dir) === true && $this->isTrusted($dir) === true && is_writable($dir) === true) {
                return $dir;
            }
        }

        return '';
    }

    /**
     * The store's var/ is writable by the web user, so a cache file or directory owned by someone else
     * (or a symlink) must not influence a verdict, and must not be written through when the tool runs as root.
     */
    private function isTrusted(string $path): bool
    {
        if (is_link($path) === true || file_exists($path) === false) {
            return false;
        }

        return function_exists('posix_geteuid') === false || @fileowner($path) === posix_geteuid();
    }
}
