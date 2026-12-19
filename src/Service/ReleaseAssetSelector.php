<?php

declare(strict_types=1);

namespace M2Performance\Service;

/**
 * Chooses the PHAR and checksum assets of a GitHub release for the PHAR that is running.
 *
 * Releases since 1.0.6 publish the same build under two names (m2-health-check.phar and the legacy
 * m2-performance.phar). A PHAR is updated in place with the asset that carries its own name, so an
 * installation never ends up with a renamed file. Releases with one PHAR (or an unknown local name)
 * fall back to the first PHAR, which is also what clients before 1.0.6 do.
 */
final class ReleaseAssetSelector
{
    /**
     * @param array<int, array<string, mixed>> $assets the "assets" list of the GitHub release
     * @return array{phar: ?array<string, mixed>, checksum: ?array<string, mixed>}
     */
    public static function select(array $assets, string $runningPharName): array
    {
        $phar = null;
        foreach ($assets as $asset) {
            $name = (string)($asset['name'] ?? '');
            if (str_ends_with($name, '.phar') === false) {
                continue;
            }
            if ($phar === null) {
                $phar = $asset;
            }
            if ($name === $runningPharName) {
                $phar = $asset;
                break;
            }
        }

        if ($phar === null) {
            return ['phar' => null, 'checksum' => null];
        }

        $checksum = null;
        foreach ($assets as $asset) {
            $name = (string)($asset['name'] ?? '');
            if (str_ends_with($name, '.sha256') === false) {
                continue;
            }
            if ($name === $phar['name'] . '.sha256') {
                $checksum = $asset;
                break;
            }
            // Layout of releases before 1.0.6: one checksum file, possibly with another name
            $checksum ??= $asset;
        }

        return ['phar' => $phar, 'checksum' => $checksum];
    }
}
