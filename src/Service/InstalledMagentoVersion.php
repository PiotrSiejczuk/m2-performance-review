<?php

declare(strict_types=1);

namespace M2Performance\Service;

/**
 * Finds the distribution and the exact installed version of Magento from Composer metadata.
 *
 * The installed version comes from composer.lock (or vendor/composer/installed.json), never from a
 * Composer constraint: "^2.4" in composer.json says nothing about what runs in production.
 */
final class InstalledMagentoVersion
{
    public const DISTRIBUTION_COMMUNITY = 'magento-community';
    public const DISTRIBUTION_COMMERCE = 'magento-commerce';
    public const DISTRIBUTION_MAGE_OS = 'mage-os';

    /** Product metapackages first: they carry the version customers know (2.4.7-p3). */
    private const PRODUCT_PACKAGES = [
        'magento/product-enterprise-edition' => self::DISTRIBUTION_COMMERCE,
        'magento/product-community-edition' => self::DISTRIBUTION_COMMUNITY,
        'mage-os/product-community-edition' => self::DISTRIBUTION_MAGE_OS,
    ];

    /**
     * @return array{distribution: string, version: string, source: string}|null
     */
    public function detect(string $magentoRoot): ?array
    {
        $root = rtrim($magentoRoot, '/');
        foreach (['composer.lock', 'vendor/composer/installed.json'] as $file) {
            $packages = $this->readPackages($root . '/' . $file);
            if ($packages === []) {
                continue;
            }
            $found = $this->fromPackages($packages);
            if ($found !== null) {
                return $found + ['source' => $file];
            }
        }

        return null;
    }

    /**
     * @return array<string, string> package name => version
     */
    private function readPackages(string $path): array
    {
        if (is_readable($path) === false) {
            return [];
        }
        $data = json_decode((string)file_get_contents($path), true);
        if (is_array($data) === false) {
            return [];
        }
        // installed.json: {"packages": [...]} (Composer 2) or a plain list (Composer 1)
        $list = isset($data['packages']) && is_array($data['packages']) ? $data['packages'] : (array_is_list($data) ? $data : []);

        $result = [];
        foreach ($list as $package) {
            if (is_array($package) === true && isset($package['name'], $package['version'])
                && is_string($package['name']) === true && is_string($package['version']) === true) {
                $result[strtolower($package['name'])] = $package['version'];
            }
        }

        return $result;
    }

    /**
     * @param array<string, string> $packages
     * @return array{distribution: string, version: string}|null
     */
    private function fromPackages(array $packages): ?array
    {
        foreach (self::PRODUCT_PACKAGES as $name => $distribution) {
            if (isset($packages[$name]) === true) {
                return ['distribution' => $distribution, 'version' => $this->printable($packages[$name])];
            }
        }

        // No metapackage (custom project): the base package still has the exact version
        if (isset($packages['magento/magento2-base']) === true) {
            $distribution = isset($packages['magento/magento2-ee-base']) === true
                ? self::DISTRIBUTION_COMMERCE
                : self::DISTRIBUTION_COMMUNITY;

            return ['distribution' => $distribution, 'version' => $this->printable($packages['magento/magento2-base'])];
        }

        return null;
    }

    /**
     * composer.lock belongs to the scanned store and the value is printed to the console, so keep only
     * characters a real Composer version uses (no escape sequences, no console markup).
     */
    private function printable(string $version): string
    {
        return substr((string)preg_replace('/[^A-Za-z0-9.+_-]/', '', ltrim($version, 'v')), 0, 40);
    }
}
