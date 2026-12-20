<?php

declare(strict_types=1);

namespace M2Performance\Analyzer;

use M2Performance\Contract\AnalyzerInterface;
use M2Performance\Helper\RecommendationCollector;
use M2Performance\Model\Recommendation;
use M2Performance\Service\InstalledMagentoVersion;
use M2Performance\Service\LifecycleDataUnavailable;
use M2Performance\Service\MagentoWatchClient;
use M2Performance\ToolVersion;

/**
 * Release lifecycle and open security bulletins of the installed Magento version (magento.watch).
 *
 * Opt-in: it is the only analyzer that talks to the internet, so it is never part of a profile.
 * A supported line is not proof that the installed patch level is secure, so the two are reported
 * separately. When no trustworthy answer exists the result is UNKNOWN or UNAVAILABLE, a checklist
 * item, never a healthy verdict.
 */
class LifecycleAnalyzer implements AnalyzerInterface
{
    public const STATUS_SUPPORTED = 'SUPPORTED';
    public const STATUS_OUTDATED_PATCH = 'OUTDATED_PATCH';
    public const STATUS_EOL = 'EOL';

    private const DISTRIBUTION_LABELS = [
        InstalledMagentoVersion::DISTRIBUTION_COMMUNITY => 'Magento Open Source',
        InstalledMagentoVersion::DISTRIBUTION_COMMERCE => 'Adobe Commerce',
        InstalledMagentoVersion::DISTRIBUTION_MAGE_OS => 'Mage-OS',
    ];

    /** @var array<string, mixed> */
    private array $result = ['status' => LifecycleDataUnavailable::UNKNOWN, 'reason' => 'not run'];

    public function __construct(
        private string $magentoRoot,
        private RecommendationCollector $collector,
        private bool $offline = false,
        private ?MagentoWatchClient $client = null,
        private ?InstalledMagentoVersion $detector = null
    ) {
    }

    /**
     * @return array<string, mixed> status (SUPPORTED, OUTDATED_PATCH, EOL, UNKNOWN, UNAVAILABLE) plus the evidence behind it
     */
    public function getResult(): array
    {
        return $this->result;
    }

    public function analyze(): void
    {
        $installed = ($this->detector ?? new InstalledMagentoVersion())->detect($this->magentoRoot);
        if ($installed === null) {
            $this->unresolved(
                LifecycleDataUnavailable::UNKNOWN,
                'LIFECYCLE-VERSION-UNDETECTED',
                'Installed Magento version could not be determined',
                'Neither composer.lock nor vendor/composer/installed.json lists a Magento product or base package.'
            );

            return;
        }

        $client = $this->client ?? new MagentoWatchClient($this->magentoRoot, null, ToolVersion::VERSION);
        try {
            $release = $client->fetch($installed['distribution'], $installed['version'], $this->offline);
        } catch (LifecycleDataUnavailable $e) {
            $this->unresolved(
                $e->getStatus(),
                $e->getStatus() === LifecycleDataUnavailable::UNKNOWN ? 'LIFECYCLE-UNKNOWN' : 'LIFECYCLE-UNAVAILABLE',
                $e->getStatus() === LifecycleDataUnavailable::UNKNOWN
                    ? 'Release lifecycle is unknown for the installed version'
                    : 'Release lifecycle could not be checked',
                sprintf(
                    '%s %s (from %s): %s. This is not a healthy result, the version was not assessed.',
                    self::DISTRIBUTION_LABELS[$installed['distribution']],
                    $installed['version'],
                    $installed['source'],
                    $e->getMessage()
                ),
                $installed
            );

            return;
        } catch (\Throwable $e) {
            $this->unexpected($installed, $e);

            return;
        }

        try {
            $status = $this->classify($release);
            $this->result = ['status' => $status, 'release' => $release] + $installed;
            $label = self::DISTRIBUTION_LABELS[$installed['distribution']] . ' ' . $installed['version'];
            $provenance = sprintf(
                "Source: %s (CC BY 4.0), retrieved %s\n%s",
                MagentoWatchClient::SOURCE_NAME,
                gmdate('Y-m-d H:i', (int)$release['retrieved_at']) . ' UTC',
                $release['source']
            );

            if ($status === self::STATUS_EOL) {
                $this->collector->addWithMetadata(
                    'lifecycle',
                    'Installed Magento version is end of life',
                    Recommendation::PRIORITY_HIGH,
                    sprintf(
                        "%s is listed as end of life%s.\n\n%s",
                        $label,
                        $release['eol_date'] !== null ? ' (' . $release['eol_date'] . ')' : '',
                        $provenance
                    ),
                    'A release past its end of life no longer receives security fixes, so every later bulletin stays open on it. '
                    . 'Plan an upgrade to a supported line. This tool does not apply upgrades or patches.',
                    ['distribution' => $installed['distribution'], 'version' => $installed['version'], 'eol_date' => $release['eol_date']],
                    'LIFECYCLE-EOL',
                    Recommendation::EVIDENCE_DETECTED
                );
            } elseif ($status === self::STATUS_OUTDATED_PATCH) {
                $this->reportOpenBulletins($label, $installed, $release, $provenance);
            }
        } catch (\Throwable $e) {
            $this->unexpected($installed, $e);
        }
    }

    /**
     * @param array<string, mixed> $release
     */
    private function classify(array $release): string
    {
        if ($release['is_eol'] === true || $release['security_status'] === 'eol') {
            return self::STATUS_EOL;
        }

        return $release['security_status'] === 'secure' ? self::STATUS_SUPPORTED : self::STATUS_OUTDATED_PATCH;
    }

    /**
     * @param array<string, string> $installed
     * @param array<string, mixed> $release
     */
    private function reportOpenBulletins(string $label, array $installed, array $release, string $provenance): void
    {
        $bulletins = $release['bulletins'];
        $hasCritical = count(array_filter($bulletins, static fn(array $b): bool => $b['severity'] === 'critical')) > 0;
        $lines = [];
        foreach (array_slice($bulletins, 0, 10) as $bulletin) {
            $lines[] = sprintf(
                '  - %s (%s%s%s)',
                $bulletin['id'],
                $bulletin['severity'],
                $bulletin['published'] !== '' ? ', ' . $bulletin['published'] : '',
                $bulletin['cve_count'] > 0 ? ', ' . $bulletin['cve_count'] . ($bulletin['cve_count'] === 1 ? ' CVE' : ' CVEs') : ''
            );
        }
        $more = count($bulletins) > 10 ? sprintf("\n  ... and %d more", count($bulletins) - 10) : '';
        $next = $release['recommended_version'] !== null && $release['recommended_version'] !== $installed['version']
            ? sprintf("\nNewest release of this line: %s (not a verified safe target, it can have open bulletins of its own).", $release['recommended_version'])
            : '';

        $this->collector->addWithMetadata(
            'lifecycle',
            'Installed release has open security bulletins',
            $hasCritical ? Recommendation::PRIORITY_HIGH : Recommendation::PRIORITY_MEDIUM,
            sprintf("%s has %d open security bulletin(s):\n%s%s%s\n\n%s", $label, count($bulletins), implode("\n", $lines), $more, $next, $provenance),
            'The release line is supported, but this patch level is listed as vulnerable. Apply the newest patch of the line or the '
            . 'isolated patches the bulletins link to, and verify on a test checkout. This tool does not apply patches, and a bulletin '
            . 'listed here is not proof that the store is exploitable.',
            [
                'distribution' => $installed['distribution'],
                'version' => $installed['version'],
                'open_bulletins' => count($bulletins),
                'recommended_version' => $release['recommended_version'],
            ],
            'LIFECYCLE-OPEN-BULLETINS',
            Recommendation::EVIDENCE_DETECTED
        );
    }

    /**
     * Whatever goes wrong with outside data must never read as "supported" or abort the whole review.
     *
     * @param array<string, string> $installed
     */
    private function unexpected(array $installed, \Throwable $e): void
    {
        $this->unresolved(
            LifecycleDataUnavailable::UNAVAILABLE,
            'LIFECYCLE-UNAVAILABLE',
            'Release lifecycle could not be checked',
            sprintf('%s: unexpected %s while checking the lifecycle. This is not a healthy result, the version was not assessed.', $installed['version'], $e::class),
            $installed
        );
    }

    /**
     * @param array<string, string> $context
     */
    private function unresolved(string $status, string $ruleId, string $title, string $details, array $context = []): void
    {
        $this->result = ['status' => $status, 'reason' => $details] + $context;
        $this->collector->addWithMetadata(
            'lifecycle',
            $title,
            Recommendation::PRIORITY_LOW,
            $details,
            'Nothing was assessed, so this is a reminder and not a finding: it does not affect the score, exports or baselines.',
            [],
            $ruleId,
            Recommendation::EVIDENCE_CHECKLIST
        );
    }
}
