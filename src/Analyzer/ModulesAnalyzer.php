<?php

namespace M2Performance\Analyzer;

use M2Performance\Contract\AnalyzerInterface;
use M2Performance\Helper\RecommendationCollector;
use M2Performance\Model\Recommendation;

class ModulesAnalyzer implements AnalyzerInterface
{
    /** Names of modules that exist for development, testing or demos and have no place on a live store. */
    private const DEV_MODULE_PATTERN = '/Tests?Util|Fixture|Mock|Harness|Seed|Faker|SampleData|DeveloperTools|DevelopmentTools|TestModule|Debug|Demo/i';

    private string $magentoRoot;
    private RecommendationCollector $collector;
    private bool $isSecurityOnly = false;

    /** @var array<string, string>|null module name => module directory, built on first use */
    private ?array $vendorModuleDirs = null;

    public function __construct(string $magentoRoot, RecommendationCollector $collector)
    {
        $this->magentoRoot = rtrim($magentoRoot, "/\\");
        $this->collector = $collector;
    }

    /** Security profile: report only security rules, not the performance clean-up checks. */
    public function setSecurityOnly(bool $isSecurityOnly): void
    {
        $this->isSecurityOnly = $isSecurityOnly;
    }

    public function analyze(): void
    {
        $this->analyzeModules();
    }

    private function analyzeModules(): void
    {
        $configPath = $this->magentoRoot . '/app/etc/config.php';
        if (!file_exists($configPath)) {
            return;
        }

        $config = include $configPath;
        if (empty($config['modules'])) {
            return;
        }

        $disabledModules = [];
        $unusedModules = [];
        $devModules = [];

        $enabledDevModules = [];

        foreach ($config['modules'] as $moduleName => $enabled) {
            if ($enabled == 1 && $this->isDevModule($moduleName)) {
                $enabledDevModules[] = $moduleName;
            }

            if ($enabled == 0) {
                $disabledModules[] = $moduleName;

                // Check if it's a dev module that shouldn't be in production
                if ($this->isDevModule($moduleName)) {
                    $devModules[] = $moduleName;
                }
            }
        }

        $this->reportEnabledDevModules($enabledDevModules);

        if ($this->isSecurityOnly === true) {
            return;
        }

        // Check composer.json for modules that can be removed
        $composerPath = $this->magentoRoot . '/composer.json';
        if (file_exists($composerPath)) {
            $composer = json_decode(file_get_contents($composerPath), true);

            foreach ($disabledModules as $module) {
                $packageName = $this->getComposerPackageName($module);
                if ($packageName && isset($composer['require'][$packageName])) {
                    $unusedModules[$module] = $packageName;
                }
            }
        }

        // Report findings
        if (!empty($disabledModules)) {
            $this->reportDisabledModules($disabledModules, $unusedModules);
        }

        if (!empty($devModules)) {
            $this->reportDevModules($devModules);
        }

        // Check for known performance-impacting modules
        $this->checkProblematicModules($config['modules']);
    }

    private function reportDisabledModules(array $disabledModules, array $unusedModules): void
    {
        $count = count($disabledModules);

        if ($count > 5) {
            $details = sprintf("You have %d disabled modules. These MUST be removed completely as they slow down deployment and composer operations.\n\n", $count);

            // Show modules that can be removed via composer
            if (!empty($unusedModules)) {
                $details .= "Modules to remove with composer:\n";
                $commands = [];
                foreach (array_slice($unusedModules, 0, 5, true) as $module => $package) {
                    $details .= sprintf("  - %s\n", $module);
                    $commands[] = sprintf("composer remove %s", $package);
                }

                if (count($unusedModules) > 5) {
                    $details .= sprintf("  - ... and %d more\n", count($unusedModules) - 5);
                }

                $details .= "\nRun: " . implode(' ', array_slice($commands, 0, 3));
                if (count($commands) > 3) {
                    $details .= " ...";
                }
            }

            $details = rtrim($details) . "\n\n💡 Full list of " . count($disabledModules) . " disabled modules available with --export";

            $this->collector->addWithFiles(
                'modules',
                'Remove disabled modules completely',
                Recommendation::PRIORITY_HIGH,
                $details,
                $disabledModules,
                'Disabled modules still exist in vendor/ and affect: composer operations, deployment time, static content deployment, and DI compilation. They provide no value while consuming resources.',
                [
                    'total_disabled' => count($disabledModules),
                    'removable_via_composer' => $unusedModules,
                    'composer_commands' => array_map(function($package) {
                        return "composer remove $package";
                    }, $unusedModules)
                ]
            );
        }
    }

    private function reportDevModules(array $devModules): void
    {
        if (!empty($devModules)) {
            $details = "Found development/sample modules that are disabled but still part of the codebase:\n";
            foreach ($devModules as $module) {
                $details .= "  - $module\n";
            }

            $this->collector->add(
                'modules',
                'Remove development modules',
                Recommendation::PRIORITY_LOW,
                $details,
                'A disabled module adds no routes, so this is clean-up, not exposure: removing the package shortens deployment and keeps it from being re-enabled by accident. Modules of this kind that are ENABLED are reported separately.'
            );
        }
    }

    private function checkProblematicModules(array $modules): void
    {
        $problematicModules = [
            'Magento_AdminAnalytics' => 'Sends usage data to Adobe, can be disabled for privacy/performance',
            'Magento_NewRelicReporting' => 'Only needed if using New Relic APM',
            'Magento_GoogleAnalytics' => 'Legacy module, use Google Tag Manager instead',
            'Magento_GoogleAdwords' => 'Legacy module, use Google Tag Manager instead',
            'Magento_Marketplace' => 'Only needed for Marketplace vendors',
            'Magento_AdminNotification' => 'Can be disabled if not using admin notifications',
            'Magento_ProductVideo' => 'Heavy module, only keep if using video features',
            'Magento_Swagger' => 'API documentation, not needed in production',
            'Magento_SwaggerWebapi' => 'API documentation, not needed in production',
            'Magento_SwaggerWebapiAsync' => 'API documentation, not needed in production',
            'Magento_Version' => 'Exposes version information, security risk'
        ];

        $foundProblematic = [];
        foreach ($problematicModules as $module => $reason) {
            if (isset($modules[$module]) && $modules[$module] == 1) {
                $foundProblematic[$module] = $reason;
            }
        }

        if (count($foundProblematic) > 3) {
            $details = "Found modules that may impact performance or security:\n\n";
            foreach (array_slice($foundProblematic, 0, 5, true) as $module => $reason) {
                $details .= sprintf("  - %s\n    %s\n\n", $module, $reason);
            }

            if (count($foundProblematic) > 5) {
                $details .= sprintf("... and %d more modules to review\n", count($foundProblematic) - 5);
            }

            $this->collector->add(
                'modules',
                'Review potentially unnecessary modules',
                Recommendation::PRIORITY_MEDIUM,
                $details,
                'These modules may not be needed in your setup. Each active module adds overhead to deployment, compilation, and runtime performance.'
            );
        }
    }

    private function isDevModule(string $moduleName): bool
    {
        return preg_match(self::DEV_MODULE_PATTERN, $moduleName) === 1;
    }

    /**
     * An enabled test or harness module is the kind that adds unauthenticated routes. High when the
     * module declares a storefront route or an anonymous web API resource, Medium when it declares
     * none (or its files cannot be found), Low for modules that ship with Magento itself.
     *
     * @param string[] $modules
     */
    private function reportEnabledDevModules(array $modules): void
    {
        if (count($modules) === 0) {
            return;
        }

        $priority = Recommendation::PRIORITY_LOW;
        $lines = [];
        foreach ($modules as $module) {
            [$modulePriority, $reason] = $this->assessEnabledDevModule($module);
            $priority = max($priority, $modulePriority);
            $lines[] = sprintf('  - %s: %s', $module, $reason);
        }

        $this->collector->addWithFiles(
            'modules',
            'Development or test modules are enabled',
            $priority,
            sprintf("Found %d enabled module(s) that look like development, test or demo tooling:\n\n%s", count($modules), implode("\n", $lines)),
            $modules,
            'A test or performance harness left enabled in production is exactly the module that adds unauthenticated routes, fixtures or debug output. '
            . 'Disable it (bin/magento module:disable) and remove the package from the production build.',
            ['total_modules' => count($modules)],
            'SEC-MOD-DEV-ENABLED',
            Recommendation::EVIDENCE_DETECTED
        );
    }

    /**
     * @return array{0: int, 1: string} priority and the reason shown to the reader
     */
    private function assessEnabledDevModule(string $module): array
    {
        $isStock = str_starts_with($module, 'Magento_');
        $dir = $this->findModuleDir($module);

        if ($dir === null) {
            return $isStock === true
                ? [Recommendation::PRIORITY_LOW, 'ships with Magento, enabled']
                : [Recommendation::PRIORITY_MEDIUM, 'enabled; module files not found, routes not checked'];
        }

        $routes = [];
        if (is_file($dir . '/etc/frontend/routes.xml') === true) {
            $routes[] = 'storefront route (etc/frontend/routes.xml)';
        }
        $webapi = $dir . '/etc/webapi.xml';
        if (is_file($webapi) === true && preg_match('/<resource\s+ref="anonymous"/', (string)file_get_contents($webapi)) === 1) {
            $routes[] = 'anonymous web API route (etc/webapi.xml)';
        }

        if (count($routes) > 0) {
            return [Recommendation::PRIORITY_HIGH, 'enabled with ' . implode(' and ', $routes)];
        }

        return $isStock === true
            ? [Recommendation::PRIORITY_LOW, 'ships with Magento, enabled, no public route']
            : [Recommendation::PRIORITY_MEDIUM, 'enabled, no storefront or anonymous API route found'];
    }

    private function findModuleDir(string $module): ?string
    {
        if (str_contains($module, '_') === true) {
            [$vendor, $name] = explode('_', $module, 2);
            $appCode = $this->magentoRoot . '/app/code/' . $vendor . '/' . $name;
            if (is_dir($appCode) === true) {
                return $appCode;
            }
        }

        if ($this->vendorModuleDirs === null) {
            $this->vendorModuleDirs = [];
            foreach (['/vendor/*/*/etc/module.xml', '/vendor/*/*/src/etc/module.xml'] as $pattern) {
                foreach (glob($this->magentoRoot . $pattern) ?: [] as $moduleXml) {
                    if (preg_match('/<module\s+name="([^"]+)"/', (string)file_get_contents($moduleXml), $match) === 1) {
                        // Package root, or its src/ directory when the module lives in src/etc
                        $this->vendorModuleDirs[$match[1]] = dirname($moduleXml, 2);
                    }
                }
            }
        }

        return $this->vendorModuleDirs[$module] ?? null;
    }

    private function getComposerPackageName(string $moduleName): ?string
    {
        // Convert module name to likely composer package name
        // Magento_Catalog -> magento/module-catalog
        if (strpos($moduleName, 'Magento_') === 0) {
            $name = substr($moduleName, 8);
            $name = strtolower(preg_replace('/([a-z])([A-Z])/', '$1-$2', $name));
            return 'magento/module-' . $name;
        }

        // For third-party modules, this would need more complex logic
        // or reading from composer.json
        return null;
    }
}
