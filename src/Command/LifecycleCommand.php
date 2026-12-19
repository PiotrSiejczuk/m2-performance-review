<?php

declare(strict_types=1);

namespace M2Performance\Command;

use M2Performance\Analyzer\LifecycleAnalyzer;
use M2Performance\Helper\RecommendationCollector;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Release lifecycle and open security bulletins of the installed Magento version (magento.watch).
 *
 * Exit codes: 0 supported, 1 end of life or open security bulletins, 2 not assessed (unknown version,
 * network or data problem). A failed lookup is never reported as healthy.
 */
class LifecycleCommand extends Command
{
    protected static $defaultName = 'lifecycle:check';

    protected function configure(): void
    {
        $this
            ->setDescription('Check the installed Magento version against magento.watch (lifecycle, open security bulletins)')
            ->setHelp('Reads the exact installed version from composer.lock, asks the public magento.watch API about it and reports SUPPORTED, OUTDATED_PATCH, EOL, UNKNOWN or UNAVAILABLE. Only the distribution and the version are sent. Results are cached for 24 hours.')
            ->addOption('magento-root', null, InputOption::VALUE_REQUIRED, 'Path to Magento root', getcwd())
            ->addOption('offline', null, InputOption::VALUE_NONE, 'Use cached data only, no request')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format: text or json', 'text');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = (string)$input->getOption('format');
        if (in_array($format, ['text', 'json'], true) === false) {
            $output->writeln('<error>--format must be text or json.</error>');

            return Command::INVALID;
        }

        // Needs composer.lock only: no env.php, database or the other analyzers
        $collector = new RecommendationCollector();
        $analyzer = new LifecycleAnalyzer((string)$input->getOption('magento-root'), $collector, $input->getOption('offline') === true);
        $analyzer->analyze();
        $result = $analyzer->getResult();
        $status = (string)$result['status'];

        if ($format === 'json') {
            $output->writeln((string)json_encode($this->toPublicArray($result), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->renderText($result, $output);
            foreach ($collector->getRecommendations() as $finding) {
                $output->writeln('');
                $output->writeln('<comment>' . $finding->getTitle() . '</comment>');
                $output->writeln($finding->getDetails());
            }
        }

        return match ($status) {
            LifecycleAnalyzer::STATUS_SUPPORTED => Command::SUCCESS,
            LifecycleAnalyzer::STATUS_OUTDATED_PATCH, LifecycleAnalyzer::STATUS_EOL => Command::FAILURE,
            default => 2,
        };
    }

    /**
     * @param array<string, mixed> $result
     */
    private function renderText(array $result, OutputInterface $output): void
    {
        $release = $result['release'] ?? null;
        $output->writeln('Distribution:      ' . ($result['distribution'] ?? 'unknown'));
        $output->writeln('Installed version: ' . ($result['version'] ?? 'unknown') . (isset($result['source']) ? ' (' . $result['source'] . ')' : ''));
        $output->writeln('Lifecycle:         ' . $result['status']);
        if (is_array($release) === true) {
            $output->writeln('End of life:       ' . ($release['eol_date'] ?? 'not listed'));
            $output->writeln('Open bulletins:    ' . count($release['bulletins']));
            $output->writeln('Newest of line:    ' . ($release['recommended_version'] ?? 'unknown'));
            $output->writeln(sprintf('Data source:       magento.watch (CC BY 4.0), retrieved %s UTC', gmdate('Y-m-d H:i', (int)$release['retrieved_at'])));
        } elseif (isset($result['reason']) === true) {
            $output->writeln('Reason:            ' . $result['reason']);
        }
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function toPublicArray(array $result): array
    {
        $release = $result['release'] ?? null;

        return [
            'status' => $result['status'],
            'distribution' => $result['distribution'] ?? null,
            'version' => $result['version'] ?? null,
            'reason' => is_array($release) ? null : ($result['reason'] ?? null),
            'eol_date' => is_array($release) ? $release['eol_date'] : null,
            'open_bulletins' => is_array($release) ? $release['bulletins'] : [],
            'recommended_version' => is_array($release) ? $release['recommended_version'] : null,
            'source' => is_array($release) ? $release['source'] : null,
            'retrieved_at' => is_array($release) ? gmdate('c', (int)$release['retrieved_at']) : null,
        ];
    }
}
