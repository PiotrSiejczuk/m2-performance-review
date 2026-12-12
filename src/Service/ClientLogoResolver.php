<?php

declare(strict_types=1);

namespace M2Performance\Service;

/**
 * Client logo for the HTML report header, embedded as a data URI so the
 * report stays a single offline file.
 *
 * Without --client-logo the logo the storefront shows on the default store
 * view is used, resolved the way Magento renders it:
 *   1. a custom theme's header/logo.phtml that hard-codes a theme image
 *      (it wins over the admin setting, because the storefront shows it);
 *   2. Content > Design > Configuration logo (design/header/logo_src,
 *      store -> website -> default scope, file in pub/media/logo/);
 *   3. the "logo_file" layout argument of a custom theme.
 * Logos of stock themes (Magento/*, Hyva/*) are never used: they are not
 * the client's brand.
 */
final class ClientLogoResolver
{
    private const MAX_BYTES = 1048576;

    private const MIME_TYPES = [
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
    ];

    private const STOCK_THEME_PREFIXES = ['Magento/', 'Hyva/'];

    private const LOGO_TEMPLATE = 'Magento_Theme/templates/html/header/logo.phtml';

    private const LAYOUT_FILE = 'Magento_Theme/layout/default.xml';

    private string $magentoRoot;

    /** @var array<string, mixed>|null */
    private ?array $env = null;

    public function __construct(string $magentoRoot)
    {
        $this->magentoRoot = rtrim($magentoRoot, '/\\');
    }

    /**
     * @param string|null $option --client-logo value: a file path, "none", or null for auto-detection
     * @return array{dataUri: string, source: string}|null
     * @throws \InvalidArgumentException when an explicitly given file cannot be used
     */
    public function resolve(?string $option): ?array
    {
        if ($option !== null && trim($option) !== '') {
            if (strtolower(trim($option)) === 'none') {
                return null;
            }

            return ['dataUri' => $this->toDataUri(trim($option)), 'source' => trim($option)];
        }

        try {
            return $this->detect();
        } catch (\Throwable $e) {
            // Best effort: a report without a client logo is still a complete report
            return null;
        }
    }

    /**
     * @return array{dataUri: string, source: string}|null
     */
    private function detect(): ?array
    {
        $pdo = $this->connect();
        [$websiteId, $storeId] = $pdo !== null ? $this->defaultScope($pdo) : [null, null];
        $config = new EnhancedConfigLoader($this->magentoRoot, $storeId, $websiteId);

        $themeId = $config->getConfigValue('design/theme/theme_id');
        $themes = $pdo !== null && is_numeric($themeId) === true ? $this->themeChain($pdo, (int)$themeId) : [];

        $candidates = [];
        $templateLogo = $this->templateLogo($themes);
        if ($templateLogo !== null) {
            $candidates[] = $templateLogo;
        }

        $logoSrc = $config->getConfigValue('design/header/logo_src');
        if (is_string($logoSrc) === true && $logoSrc !== '') {
            $candidates[] = [
                $this->magentoRoot . '/pub/media/logo/' . ltrim($logoSrc, '/'),
                'design/header/logo_src (pub/media/logo/' . ltrim($logoSrc, '/') . ')',
            ];
        }

        $layoutLogo = $this->layoutLogo($themes);
        if ($layoutLogo !== null) {
            $candidates[] = $layoutLogo;
        }

        foreach ($candidates as [$file, $source]) {
            try {
                return ['dataUri' => $this->toDataUri($file), 'source' => $source];
            } catch (\InvalidArgumentException $e) {
                continue;
            }
        }

        return null;
    }

    /**
     * The closest theme overriding header/logo.phtml decides; only a custom
     * theme with a literal getViewFileUrl('...image...') counts.
     *
     * @param array<string, string|null> $themes theme path => directory, child first
     * @return array{0: string, 1: string}|null
     */
    private function templateLogo(array $themes): ?array
    {
        foreach ($themes as $themePath => $dir) {
            $template = $dir !== null ? $dir . '/' . self::LOGO_TEMPLATE : null;
            if ($template === null || is_file($template) === false) {
                if ($this->isStockTheme($themePath) === true) {
                    return null;
                }
                continue;
            }

            $content = (string)file_get_contents($template);
            if (preg_match('/getViewFileUrl\(\s*[\'"]([^\'"]+\.(?:svg|png|jpe?g|gif|webp))[\'"]/i', $content, $match) !== 1) {
                return null;
            }
            $file = $this->findThemeFile($themes, $match[1]);

            return $file !== null ? [$file, sprintf('theme %s (header/logo.phtml: %s)', $themePath, $match[1])] : null;
        }

        return null;
    }

    /**
     * @param array<string, string|null> $themes theme path => directory, child first
     * @return array{0: string, 1: string}|null
     */
    private function layoutLogo(array $themes): ?array
    {
        foreach ($themes as $themePath => $dir) {
            $layout = $dir !== null ? $dir . '/' . self::LAYOUT_FILE : null;
            if ($layout === null || is_file($layout) === false) {
                continue;
            }
            $content = (string)file_get_contents($layout);
            if (preg_match('/<argument\s+name="logo_file"[^>]*>\s*([^<\s]+)\s*</', $content, $match) === 1) {
                $file = $this->findThemeFile($themes, $match[1]);

                return $file !== null ? [$file, sprintf('theme %s (layout logo_file: %s)', $themePath, $match[1])] : null;
            }
        }

        return null;
    }

    /**
     * Theme view-file fallback limited to custom themes ("Module::path" maps
     * to <theme>/<Module>/web/<path>).
     *
     * @param array<string, string|null> $themes
     */
    private function findThemeFile(array $themes, string $viewFile): ?string
    {
        $relative = str_contains($viewFile, '::') === true
            ? str_replace('::', '/web/', $viewFile)
            : 'web/' . ltrim($viewFile, '/');

        foreach ($themes as $themePath => $dir) {
            if ($dir === null || $this->isStockTheme($themePath) === true) {
                continue;
            }
            if (is_file($dir . '/' . $relative) === true) {
                return $dir . '/' . $relative;
            }
        }

        return null;
    }

    /**
     * @return array{0: int|null, 1: int|null} website id, default store view id
     */
    private function defaultScope(\PDO $pdo): array
    {
        $prefix = $this->tablePrefix();
        $row = $pdo->query(
            "SELECT w.website_id, g.default_store_id FROM {$prefix}store_website w "
            . "JOIN {$prefix}store_group g ON g.group_id = w.default_group_id WHERE w.is_default = 1 LIMIT 1"
        )->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) === true ? [(int)$row['website_id'], (int)$row['default_store_id']] : [null, null];
    }

    /**
     * @return array<string, string|null> theme path => directory (null when not found), child first
     */
    private function themeChain(\PDO $pdo, int $themeId): array
    {
        $prefix = $this->tablePrefix();
        $stmt = $pdo->prepare("SELECT parent_id, theme_path FROM {$prefix}theme WHERE theme_id = ?");
        $chain = [];

        for ($depth = 0; $depth < 10; $depth++) {
            $stmt->execute([$themeId]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (is_array($row) === false || isset($chain[(string)$row['theme_path']]) === true) {
                break;
            }
            $chain[(string)$row['theme_path']] = $this->themeDir((string)$row['theme_path']);
            if ($row['parent_id'] === null) {
                break;
            }
            $themeId = (int)$row['parent_id'];
        }

        return $chain;
    }

    private function themeDir(string $themePath): ?string
    {
        $appDesign = $this->magentoRoot . '/app/design/frontend/' . $themePath;
        if (is_dir($appDesign) === true) {
            return $appDesign;
        }
        if ($this->isStockTheme($themePath) === true) {
            return null;
        }

        // Composer-installed theme: find its registration.php
        $needle = "'frontend/" . $themePath . "'";
        foreach (glob($this->magentoRoot . '/vendor/*/*/registration.php') ?: [] as $registration) {
            $content = (string)file_get_contents($registration);
            if (str_contains($content, $needle) === true || str_contains($content, str_replace("'", '"', $needle)) === true) {
                return dirname($registration);
            }
        }

        return null;
    }

    private function isStockTheme(string $themePath): bool
    {
        foreach (self::STOCK_THEME_PREFIXES as $prefix) {
            if (str_starts_with($themePath, $prefix) === true) {
                return true;
            }
        }

        return false;
    }

    private function toDataUri(string $file): string
    {
        $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        if (isset(self::MIME_TYPES[$extension]) === false) {
            throw new \InvalidArgumentException(sprintf(
                'unsupported file type "%s" (use %s)',
                $extension,
                implode(', ', array_keys(self::MIME_TYPES))
            ));
        }
        if (is_file($file) === false || is_readable($file) === false) {
            throw new \InvalidArgumentException(sprintf('file not found or not readable: %s', $file));
        }
        $size = (int)filesize($file);
        if ($size === 0 || $size > self::MAX_BYTES) {
            throw new \InvalidArgumentException(sprintf('file must be 1 byte to 1 MB, got %d bytes: %s', $size, $file));
        }

        $content = (string)file_get_contents($file);
        $isImage = $extension === 'svg'
            ? stripos($content, '<svg') !== false
            : @getimagesizefromstring($content) !== false;
        if ($isImage === false) {
            throw new \InvalidArgumentException(sprintf('file is not a valid %s image: %s', $extension, $file));
        }

        return 'data:' . self::MIME_TYPES[$extension] . ';base64,' . base64_encode($content);
    }

    private function connect(): ?\PDO
    {
        $db = $this->env()['db']['connection']['default'] ?? null;
        if (is_array($db) === false || extension_loaded('pdo_mysql') === false) {
            return null;
        }

        try {
            // Magento allows "host:port" in env.php; PDO needs them split
            [$host, $port] = array_pad(explode(':', (string)($db['host'] ?? '127.0.0.1'), 2), 2, '3306');

            return new \PDO(
                sprintf('mysql:host=%s;port=%s;dbname=%s', $host, $port, $db['dbname'] ?? ''),
                (string)($db['username'] ?? ''),
                (string)($db['password'] ?? ''),
                [\PDO::ATTR_TIMEOUT => 3, \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
            );
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function tablePrefix(): string
    {
        return (string)($this->env()['db']['table_prefix'] ?? '');
    }

    /**
     * @return array<string, mixed>
     */
    private function env(): array
    {
        if ($this->env === null) {
            $path = $this->magentoRoot . '/app/etc/env.php';
            $env = is_file($path) === true ? include $path : [];
            $this->env = is_array($env) === true ? $env : [];
        }

        return $this->env;
    }
}
