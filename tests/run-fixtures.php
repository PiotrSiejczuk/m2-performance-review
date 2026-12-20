#!/usr/bin/env php
<?php
/**
 * Fixture suite: every check must fire on a fixture that contains the defect and stay quiet on the
 * fixed one ("a check that passes both ways verifies nothing"). No dependencies beyond the tool itself.
 *
 *   php tests/run-fixtures.php [tool]      tool = path to m2-performance.phar (default: bin/m2-performance.php)
 *
 * Fixture Magento roots are generated under the system temp directory and removed afterwards.
 * CLI cases run the given tool; in-process cases (baselines, SARIF, scoring, docroot) use the sources.
 */

declare(strict_types=1);

use M2Performance\Analyzer\LifecycleAnalyzer;
use M2Performance\Helper\RecommendationCollector;
use M2Performance\Model\Recommendation;
use M2Performance\Service\AnalysisRunner;
use M2Performance\Service\BaselineManager;
use M2Performance\Service\DocrootResolver;
use M2Performance\Service\InstalledMagentoVersion;
use M2Performance\Service\LifecycleDataUnavailable;
use M2Performance\Service\MagentoWatchClient;
use M2Performance\Service\ReleaseAssetSelector;
use M2Performance\Service\SarifExporter;

require __DIR__ . '/../vendor/autoload.php';

// Absolute, because each CLI case runs in its own working directory
$tool = realpath($argv[1] ?? __DIR__ . '/../bin/m2-performance.php');
if ($tool === false) {
    fwrite(STDERR, "Tool not found: " . ($argv[1] ?? 'bin/m2-performance.php') . "\n");
    exit(2);
}
$work = sys_get_temp_dir() . '/m2p-fixtures-' . getmypid();
$results = ['pass' => 0, 'fail' => 0, 'skip' => 0];

function removeTree(string $path): void
{
    if (file_exists($path) === false && is_link($path) === false) {
        return;
    }
    if (is_link($path) || is_file($path)) {
        @unlink($path);
        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            removeTree($path . '/' . $entry);
        }
    }
    @rmdir($path);
}

function writeFile(string $path, string $content): void
{
    if (is_dir(dirname($path)) === false) {
        mkdir(dirname($path), 0777, true);
    }
    file_put_contents($path, $content);
}

/**
 * @param array<string, string|null> $files extra files relative to the root (null removes a default)
 * @param array<string, int> $modules
 * @param array<string, mixed> $system
 */
function buildFixture(string $dir, array $files = [], array $modules = [], array $system = [], string $mode = 'production'): string
{
    $defaults = [
        'app/etc/env.php' => '<?php return ' . var_export([
            'MAGE_MODE' => $mode,
            'db' => ['connection' => ['default' => ['host' => '127.0.0.1', 'dbname' => 'none', 'username' => 'none', 'password' => 'none']]],
        ], true) . ';',
        'app/etc/config.php' => '<?php return ' . var_export(['modules' => $modules + ['Magento_Store' => 1], 'system' => $system], true) . ';',
        'pub/index.php' => '<?php',
    ];
    foreach ($files + $defaults as $path => $content) {
        if ($content !== null) {
            writeFile($dir . '/' . $path, $content);
        }
    }

    return $dir;
}

/**
 * @param array<string, mixed> $case
 */
function runCli(string $tool, string $root, array $case): array
{
    $out = $root . '-out';
    removeTree($out);
    mkdir($out, 0777, true);
    $args = array_merge(
        ['review', '--magento-root=' . $root, '--areas=' . $case['areas'], '--continue-on-error', '--no-interaction'],
        ($case['terminal'] ?? false) === true ? [] : ['--export=json'],
        $case['args'] ?? []
    );
    $command = array_merge([PHP_BINARY, $tool], $args);
    $process = proc_open(
        $command,
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $out,
        ['PATH' => (string)getenv('PATH'), 'HOME' => $out]
    );
    $stdout = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    $exit = proc_close($process);
    $report = glob($out . '/m2_performance_report_*.json') ?: [];
    $findings = $report !== [] ? json_decode((string)file_get_contents($report[0]), true) : null;

    return ['stdout' => $stdout, 'exit' => $exit, 'hasReport' => is_array($findings), 'findings' => is_array($findings) ? $findings : []];
}

function report(string $name, array $problems, array &$results): void
{
    if ($problems === []) {
        $results['pass']++;
        echo "PASS  $name\n";
        return;
    }
    $results['fail']++;
    echo "FAIL  $name\n";
    foreach ($problems as $problem) {
        echo "        - $problem\n";
    }
}

/**
 * @param array<string, mixed> $case expect: rule => [priority, evidence?]; absent: rule[]; forbidden: string[]
 */
function cliCase(string $name, string $tool, string $work, array $files, array $case, array &$results, array $modules = [], array $system = [], string $mode = 'production'): void
{
    static $n = 0;
    $root = buildFixture($work . '/f' . (++$n), $files, $modules, $system, $mode);
    if (isset($case['setup']) === true) {
        if ($case['setup']($root) === false) {
            $results['skip']++;
            echo "SKIP  $name (setup not possible here)\n";
            return;
        }
    }
    $run = runCli($tool, $root, $case);
    $byRule = [];
    foreach ($run['findings'] as $finding) {
        $byRule[$finding['rule_id'] ?? '?'] = $finding;
    }

    $problems = [];
    // Without this an "absent" case would pass when the tool crashed
    $needsReport = ($case['terminal'] ?? false) !== true;
    if (($needsReport === true && $run['hasReport'] === false) || $run['exit'] !== 0) {
        $problems[] = sprintf('tool run failed (exit %d, report %s); output: %s', $run['exit'], $run['hasReport'] ? 'written' : 'missing', trim(substr($run['stdout'], -300)));
    }
    foreach ($case['expect'] ?? [] as $rule => $expected) {
        $got = $byRule[$rule] ?? null;
        if ($got === null) {
            $problems[] = "expected $rule, got " . ($byRule === [] ? 'no findings' : implode(', ', array_keys($byRule)));
            continue;
        }
        if ($got['priority_label'] !== $expected[0]) {
            $problems[] = "$rule priority {$got['priority_label']}, expected {$expected[0]}";
        }
        if (isset($expected[1]) && $got['evidence'] !== $expected[1]) {
            $problems[] = "$rule evidence {$got['evidence']}, expected {$expected[1]}";
        }
    }
    foreach ($case['absent'] ?? [] as $rule) {
        if (isset($byRule[$rule]) === true) {
            $problems[] = "unexpected $rule";
        }
    }
    foreach ($case['forbidden'] ?? [] as $secret) {
        if (str_contains(json_encode($run['findings']) . $run['stdout'], $secret) === true) {
            $problems[] = "secret value leaked into the output: $secret";
        }
    }
    foreach ($case['stdoutContains'] ?? [] as $needle) {
        if (str_contains($run['stdout'], $needle) === false) {
            $problems[] = "output lacks: $needle";
        }
    }
    foreach ($case['stdoutLacks'] ?? [] as $needle) {
        if (str_contains($run['stdout'], $needle) === true) {
            $problems[] = "output unexpectedly contains: $needle";
        }
    }
    foreach ($needsReport === true ? $run['findings'] : [] as $finding) {
        if (empty($finding['rule_id']) || empty($finding['evidence'])) {
            $problems[] = 'finding without rule_id/evidence: ' . ($finding['title'] ?? '?');
            break;
        }
    }
    report($name, $problems, $results);
}

function gitAvailable(): bool
{
    exec('git --version 2>&1', $output, $code);

    return $code === 0;
}

function gitInit(string $root, array $track): bool
{
    if (gitAvailable() === false) {
        return false;
    }
    exec(sprintf('git -C %s init -q 2>&1', escapeshellarg($root)));
    foreach ($track as $file) {
        exec(sprintf('git -C %s add -f -- %s 2>&1', escapeshellarg($root), escapeshellarg($file)));
    }

    return true;
}

$controller = static fn(string $body): string => "<?php\nnamespace Acme\\Fetcher\\Controller\\Index;\n\nclass Fetch\n{\n    public function execute()\n    {\n$body\n    }\n}\n";
$fetchPath = 'app/code/Acme/Fetcher/Controller/Index/Fetch.php';
$routes = '<?xml version="1.0"?><config><router id="standard"><route id="acmetest" frontName="acmetest"/></router></config>';
$moduleXml = static fn(string $name): string => '<?xml version="1.0"?><config><module name="' . $name . '"/></config>';

mkdir($work, 0777, true);
echo "Tool: $tool\n\n";

// ---------------------------------------------------------------- M1 / M2: evidence, checklist
cliCase('M2 checklist reminders are hidden by default', $tool, $work, [], [
    'areas' => 'security,api-security',
    'absent' => ['SEC-API-USER-RESTRICTIONS', 'SEC-API-OAUTH-REVIEW', 'SEC-SSL-VERIFY', 'SEC-HEADERS-UNVERIFIED'],
    'stdoutLacks' => ['Checklist ('],
], $results);

cliCase('M2 --checklist lists them in the terminal', $tool, $work, [], [
    'areas' => 'security,api-security', 'terminal' => true,
    'args' => ['--checklist'],
    'stdoutContains' => ['Checklist (generic reminders', 'Verify SSL configuration', 'Implement API user restrictions'],
], $results);
cliCase('M2 --checklist does not put them in an export', $tool, $work, [], [
    'areas' => 'security,api-security',
    'args' => ['--checklist'],
    'absent' => ['SEC-API-USER-RESTRICTIONS', 'SEC-SSL-VERIFY', 'SEC-HEADERS-UNVERIFIED'],
], $results);
cliCase('M2 without --checklist the terminal run shows no checklist section', $tool, $work, [], [
    'areas' => 'security,api-security', 'terminal' => true,
    'stdoutLacks' => ['Checklist (generic reminders', 'Verify SSL configuration'],
], $results);

// ---------------------------------------------------------------- M3: docroot
$rootFiles = ['composer.json' => '{}', 'composer.lock' => '{}', '.git/HEAD' => 'ref: refs/heads/main'];
$exposure = 'm2perf.security.remove-sensitive-files-from-public-access';
cliCase('M3 files above the assumed docroot are not "public"', $tool, $work, $rootFiles, [
    'areas' => 'security', 'absent' => [$exposure, 'SEC-FILES-ABOVE-DOCROOT-UNVERIFIED'],
], $results);
cliCase('M3 docroot at the Magento root makes root files public', $tool, $work, $rootFiles, [
    'areas' => 'security', 'args' => ['--docroot=.'], 'expect' => [$exposure => ['High', 'detected']],
], $results);
cliCase('M3 verified docroot pub/ stays quiet about root files', $tool, $work, $rootFiles, [
    'areas' => 'security', 'args' => ['--docroot=pub'], 'absent' => [$exposure, 'SEC-FILES-ABOVE-DOCROOT-UNVERIFIED'],
], $results);
cliCase('M3 a file inside pub/ is public in every case', $tool, $work, ['pub/info.php' => '<?php phpinfo();'], [
    'areas' => 'security', 'expect' => [$exposure => ['High', 'detected']],
], $results);

// ---------------------------------------------------------------- S1: enabled dev modules
$devRule = 'SEC-MOD-DEV-ENABLED';
cliCase('S1 enabled test module with a storefront route is High', $tool, $work, [
    'app/code/Acme/TestsUtil/etc/frontend/routes.xml' => $routes,
], ['areas' => 'modules', 'expect' => [$devRule => ['High', 'detected']]], $results, ['Acme_TestsUtil' => 1]);
cliCase('S1 enabled test module with an anonymous API route is High', $tool, $work, [
    'app/code/Acme/TestsUtil/etc/webapi.xml' => '<routes><route url="/V1/x" method="GET"><resources><resource ref="anonymous"/></resources></route></routes>',
], ['areas' => 'modules', 'expect' => [$devRule => ['High']]], $results, ['Acme_TestsUtil' => 1]);
cliCase('S1 enabled test module without routes is Medium', $tool, $work, [
    'app/code/Acme/TestsUtil/registration.php' => '<?php',
], ['areas' => 'modules', 'expect' => [$devRule => ['Medium']]], $results, ['Acme_TestsUtil' => 1]);
cliCase('S1 same module disabled is only a Low clean-up note', $tool, $work, [
    'app/code/Acme/TestsUtil/etc/frontend/routes.xml' => $routes,
], ['areas' => 'modules', 'absent' => [$devRule], 'expect' => ['m2perf.modules.remove-development-modules' => ['Low']]], $results, ['Acme_TestsUtil' => 0]);
cliCase('S1 stock Magento dev module enabled is Low', $tool, $work, [], [
    'areas' => 'modules', 'expect' => [$devRule => ['Low']],
], $results, ['Magento_SampleData' => 1]);
cliCase('S1 unrelated enabled custom module is not reported', $tool, $work, [
    'app/code/Acme/Checkout/etc/frontend/routes.xml' => $routes,
], ['areas' => 'modules', 'absent' => [$devRule]], $results, ['Acme_Checkout' => 1]);
cliCase('S1 module installed through composer is found', $tool, $work, [
    'vendor/acme/module-harness/etc/module.xml' => $moduleXml('Acme_Harness'),
    'vendor/acme/module-harness/etc/frontend/routes.xml' => $routes,
], ['areas' => 'modules', 'expect' => [$devRule => ['High']]], $results, ['Acme_Harness' => 1]);

// ---------------------------------------------------------------- S2: controller URL fetch
$urlRule = 'SEC-CTRL-URLFETCH';
$curlFetch = "        \$url = \$this->getRequest()->getParam('url');\n        \$ch = curl_init();\n        curl_setopt(\$ch, CURLOPT_URL, \$url);\n        return curl_exec(\$ch);";
cliCase('S2 controller fetching a request URL is High', $tool, $work, [$fetchPath => $controller($curlFetch)], [
    'areas' => 'static-code', 'expect' => [$urlRule => ['High', 'heuristic']],
], $results);
cliCase('S2 URL from config, request only in the body, is not reported', $tool, $work, [$fetchPath => $controller(
    "        \$url = \$this->config->getValue('acme/api/endpoint');\n        \$ch = curl_init();\n        curl_setopt(\$ch, CURLOPT_URL, \$url);\n        curl_setopt(\$ch, CURLOPT_POSTFIELDS, \$this->getRequest()->getParam('payload'));\n        return curl_exec(\$ch);"
)], ['areas' => 'static-code', 'absent' => [$urlRule]], $results);
cliCase('S2 fixed host with a request value in the path is not reported', $tool, $work, [$fetchPath => $controller(
    "        \$id = \$this->getRequest()->getParam('id');\n        \$url = 'https://api.example.com/items/' . \$id;\n        return file_get_contents(\$url);"
)], ['areas' => 'static-code', 'absent' => [$urlRule]], $results);
cliCase('S2 host allowlist downgrades to Medium', $tool, $work, [$fetchPath => $controller(
    "        \$url = \$this->getRequest()->getParam('url');\n        if (!in_array(parse_url(\$url, PHP_URL_HOST), ['api.example.com'], true)) {\n            return null;\n        }\n        return file_get_contents(\$url);"
)], ['areas' => 'static-code', 'expect' => [$urlRule => ['Medium']]], $results);
cliCase('S2 URL read from a JSON request body is followed one hop', $tool, $work, [$fetchPath => $controller(
    "        \$data = json_decode(\$this->getRequest()->getContent(), true);\n        \$target = \$data['url'];\n        return file_get_contents(\$target);"
)], ['areas' => 'static-code', 'expect' => [$urlRule => ['High']]], $results);
cliCase('S2 reading the request body (php://input) is not a fetch', $tool, $work, [$fetchPath => $controller(
    "        \$data = json_decode(file_get_contents('php://input'), true);\n        return \$data['name'];"
)], ['areas' => 'static-code', 'absent' => [$urlRule]], $results);
cliCase('S2 a redirect to a request-derived URL is not a fetch', $tool, $work, [$fetchPath => $controller(
    "        \$url = \$this->getRequest()->getParam('return');\n        \$resultRedirect = \$this->resultRedirectFactory->create();\n        return \$resultRedirect->setUrl(\$url);"
)], ['areas' => 'static-code', 'absent' => [$urlRule]], $results);
cliCase('S2 admin controller is not reported', $tool, $work, [
    'app/code/Acme/Fetcher/Controller/Adminhtml/Index/Fetch.php' => $controller($curlFetch),
], ['areas' => 'static-code', 'absent' => [$urlRule]], $results);
cliCase('S2 third-party package under vendor/ is scanned', $tool, $work, [
    'vendor/acme/module-fetcher/Controller/Index/Fetch.php' => $controller($curlFetch),
], ['areas' => 'static-code', 'expect' => [$urlRule => ['High']]], $results);
cliCase('S2 vendor/magento is out of scope', $tool, $work, [
    'vendor/magento/module-fetcher/Controller/Index/Fetch.php' => $controller($curlFetch),
], ['areas' => 'static-code', 'absent' => [$urlRule]], $results);
cliCase('S2 redirects followed without a protocol limit are Medium', $tool, $work, [$fetchPath => $controller(
    $curlFetch . "\n        curl_setopt(\$ch, CURLOPT_FOLLOWLOCATION, true);"
)], ['areas' => 'static-code', 'expect' => ['SEC-CTRL-CURL-REDIRECT' => ['Medium', 'heuristic']]], $results);
cliCase('S2 a protocol limit clears the redirect finding', $tool, $work, [$fetchPath => $controller(
    $curlFetch . "\n        curl_setopt(\$ch, CURLOPT_FOLLOWLOCATION, true);\n        curl_setopt(\$ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);"
)], ['areas' => 'static-code', 'absent' => ['SEC-CTRL-CURL-REDIRECT']], $results);
cliCase('S2 security profile reports the rule and no performance patterns', $tool, $work, [$fetchPath => $controller($curlFetch)], [
    'areas' => 'static-code', 'args' => ['--profile=security'], 'expect' => [$urlRule => ['High']],
], $results);

// ---------------------------------------------------------------- S3: key / dump files under pub/
$keyRule = 'SEC-PUB-KEYFILE';
$dumpRule = 'm2perf.security.remove-backup-files-from-public-directory';
$secret = 'SECRETKEYMATERIAL123';
cliCase('S3 private key header under pub/media is High and the content is never printed', $tool, $work, [
    'pub/media/wysiwyg/merchant.pem' => "-----BEGIN PRIVATE KEY-----\n$secret\n-----END PRIVATE KEY-----\n",
], ['areas' => 'security', 'expect' => [$keyRule => ['High', 'detected']], 'forbidden' => [$secret]], $results);
cliCase('S3 .pem without a private key header is Medium', $tool, $work, [
    'pub/media/wysiwyg/ca.pem' => "-----BEGIN CERTIFICATE-----\nMIIB\n-----END CERTIFICATE-----\n",
], ['areas' => 'security', 'expect' => [$keyRule => ['Medium', 'heuristic']]], $results);
cliCase('S3 key store nested several levels down is found', $tool, $work, [
    'pub/media/a/b/c/store.p12' => 'binary',
], ['areas' => 'security', 'expect' => [$keyRule => ['High', 'heuristic']]], $results);
cliCase('S3 key outside the docroot is not reported', $tool, $work, [
    'var/keys/merchant.pem' => "-----BEGIN PRIVATE KEY-----\n$secret\n-----END PRIVATE KEY-----\n",
], ['areas' => 'security', 'absent' => [$keyRule], 'forbidden' => [$secret]], $results);
cliCase('S3 dump files are found top-level and nested, archives only top-level', $tool, $work, [
    'pub/backup.sql' => 'x', 'pub/media/dump.sql.gz' => 'x', 'pub/media/downloadable/sample.zip' => 'x',
], ['areas' => 'security', 'expect' => [$dumpRule => ['High']]], $results);
cliCase('S3 a zip nested under media alone is not reported', $tool, $work, [
    'pub/media/downloadable/sample.zip' => 'x',
], ['areas' => 'security', 'absent' => [$dumpRule]], $results);

$bulk = [];
for ($i = 0; $i < 50100; $i++) {
    $bulk['pub/media/bulk/f' . $i . '.jpg'] = '';
}
cliCase('S3 a capped scan says so', $tool, $work, $bulk, ['areas' => 'security', 'expect' => ['SEC-PUB-SCAN-INCOMPLETE' => ['Low']]], $results);
cliCase('S3 --deep lifts the cap', $tool, $work, $bulk, ['areas' => 'security', 'args' => ['--deep'], 'absent' => ['SEC-PUB-SCAN-INCOMPLETE']], $results);
unset($bulk);

// ---------------------------------------------------------------- S4: secrets
cliCase('S4 tracked auth.json is High', $tool, $work, ['auth.json' => '{"http-basic":{}}'], [
    'areas' => 'security', 'expect' => ['SEC-VCS-SECRETS' => ['High', 'detected']],
    'setup' => static fn(string $root): bool => gitInit($root, ['auth.json']),
], $results);
cliCase('S4 untracked auth.json is not reported', $tool, $work, ['auth.json' => '{"http-basic":{}}'], [
    'areas' => 'security', 'absent' => ['SEC-VCS-SECRETS'],
    'setup' => static fn(string $root): bool => gitInit($root, []),
], $results);
cliCase('S4 plaintext secret in config.php is Medium and never printed', $tool, $work, [], [
    'areas' => 'security', 'expect' => ['SEC-CFG-PLAINTEXT' => ['Medium', 'heuristic']], 'forbidden' => ['abc123plaintext'],
], $results, [], ['default' => ['payment' => ['acme' => ['api_key' => 'abc123plaintext']]]]);
cliCase('S4 encrypted values and env references are not reported', $tool, $work, [], [
    'areas' => 'security', 'absent' => ['SEC-CFG-PLAINTEXT'],
], $results, [], ['default' => ['payment' => ['acme' => ['api_key' => '0:3:abcDEF==', 'secret' => '${PAY_SECRET}', 'token_lifetime' => '3600']]]]);

// ---------------------------------------------------------------- S5: sandbox / debug on a live store
$sandbox = 'CFG-SANDBOX-LIVE';
cliCase('S5 payment debug on in production is Medium', $tool, $work, [], [
    'areas' => 'config', 'expect' => [$sandbox => ['Medium', 'detected']],
], $results, [], ['default' => ['payment' => ['acme' => ['debug' => '1']]]]);
cliCase('S5 sandbox environment value is found', $tool, $work, [], [
    'areas' => 'config', 'expect' => [$sandbox => ['Medium']],
], $results, [], ['default' => ['payment' => ['acme' => ['environment' => 'sandbox']]]]);
cliCase('S5 a staging base URL lowers it to Low', $tool, $work, [], [
    'areas' => 'config', 'expect' => [$sandbox => ['Low']],
], $results, [], ['default' => ['payment' => ['acme' => ['debug' => '1']], 'web' => ['secure' => ['base_url' => 'https://staging.shop.example/']]]]);
cliCase('S5 developer mode is not evaluated', $tool, $work, [], [
    'areas' => 'config', 'absent' => [$sandbox],
], $results, [], ['default' => ['payment' => ['acme' => ['debug' => '1']]]], 'developer');
cliCase('S5 debug off is not reported', $tool, $work, [], [
    'areas' => 'config', 'absent' => [$sandbox],
], $results, [], ['default' => ['payment' => ['acme' => ['debug' => '0']]]]);

// ---------------------------------------------------------------- in-process checks
function inProcess(string $name, callable $check, array &$results): void
{
    try {
        report($name, $check(), $results);
    } catch (\Throwable $e) {
        report($name, ['threw ' . get_class($e) . ': ' . $e->getMessage()], $results);
    }
}

inProcess('M1 unknown evidence class is rejected', static function (): array {
    try {
        new Recommendation('a', 't', 1, 'd', null, [], [], null, 'maybe');
    } catch (\InvalidArgumentException $e) {
        return [];
    }

    return ['no exception'];
}, $results);

inProcess('M1 rule id: explicit, then check_id, then area + title slug', static function (): array {
    $explicit = new Recommendation('security', 'T', 1, 'd', null, [], [], 'SEC-X');
    $checkId = new Recommendation('codebase', 'T', 1, 'd', null, [], ['check_id' => 'PERF-Y']);
    $derived = new Recommendation('cache', 'Enable all cache types!', 1, 'd');
    $problems = [];
    foreach ([[$explicit, 'SEC-X'], [$checkId, 'PERF-Y'], [$derived, 'm2perf.cache.enable-all-cache-types']] as [$rec, $want]) {
        if ($rec->getRuleId() !== $want) {
            $problems[] = $rec->getRuleId() . ' != ' . $want;
        }
    }

    return $problems;
}, $results);

inProcess('M1 heuristic findings cost half in the score', static function () use ($work): array {
    $root = buildFixture($work . '/score');
    $runner = new AnalysisRunner($root);
    $detected = $runner->computeScore([new Recommendation('a', 't', Recommendation::PRIORITY_HIGH, 'd')]);
    $heuristic = $runner->computeScore([new Recommendation('a', 't', Recommendation::PRIORITY_HIGH, 'd', null, [], [], null, Recommendation::EVIDENCE_HEURISTIC)]);

    return $detected['penalty'] === 10.0 && $heuristic['penalty'] === 5.0 ? [] : ["penalties {$detected['penalty']} / {$heuristic['penalty']}"];
}, $results);

inProcess('M1 SARIF carries rule id and evidence, and skips checklist items', static function () use ($work): array {
    $rows = [
        ['area' => 'security', 'priority_label' => 'High', 'title' => 'A', 'details' => 'd', 'rule_id' => 'SEC-A', 'evidence' => 'heuristic'],
        ['area' => 'security', 'priority_label' => 'Low', 'title' => 'B', 'details' => 'd', 'rule_id' => 'SEC-B', 'evidence' => 'checklist'],
    ];
    $sarif = json_decode((new SarifExporter($work))->export($rows, '0'), true);
    $results = $sarif['runs'][0]['results'];
    $problems = [];
    if (count($results) !== 1 || $results[0]['ruleId'] !== 'SEC-A' || $results[0]['properties']['evidence'] !== 'heuristic') {
        $problems[] = 'unexpected results ' . json_encode($results);
    }
    if (($sarif['runs'][0]['tool']['driver']['rules'][0]['properties']['tags'][0] ?? '') !== 'security') {
        $problems[] = 'security rule is not tagged security';
    }

    return $problems;
}, $results);

inProcess('M1 baseline from before rule ids still compares on area + title', static function () use ($work): array {
    $manager = new BaselineManager(buildFixture($work . '/bl1'));
    $manager->save('old', [['area' => 'cache', 'title' => 'T', 'priority_label' => 'High']], ['score' => 90.0, 'grade' => 'A', 'penalty' => 10.0, 'counts' => []]);
    $current = [['area' => 'cache', 'title' => 'T', 'priority_label' => 'High', 'rule_id' => 'm2perf.cache.t', 'evidence' => 'detected']];
    $result = $manager->compare('old', $current, ['score' => 90.0, 'grade' => 'A']);

    return count($result['introduced_issues']) === 0 && count($result['resolved_issues']) === 0 ? [] : ['spurious diff ' . json_encode($result['introduced_issues'])];
}, $results);

inProcess('M1 baseline: a new affected file for an existing rule is introduced, fewer files is not', static function () use ($work): array {
    $manager = new BaselineManager(buildFixture($work . '/bl2'));
    $row = static fn(array $files): array => [
        'area' => 'modules', 'title' => 'T', 'priority_label' => 'High', 'rule_id' => 'R', 'evidence' => 'detected', 'affected_files' => $files,
    ];
    $manager->save('b', [$row(['a', 'b'])], ['score' => 90.0, 'grade' => 'A', 'penalty' => 10.0, 'counts' => []]);
    $more = $manager->compare('b', [$row(['a', 'b', 'c'])], ['score' => 90.0, 'grade' => 'A']);
    $fewer = $manager->compare('b', [$row(['a'])], ['score' => 90.0, 'grade' => 'A']);
    $problems = [];
    if (count($more['introduced_issues']) !== 1 || str_contains($more['introduced_issues'][0]['title'], '(new: c)') === false) {
        $problems[] = 'new file not reported: ' . json_encode($more['introduced_issues']);
    }
    if (count($fewer['introduced_issues']) !== 0) {
        $problems[] = 'a smaller file list counted as introduced';
    }

    return $problems;
}, $results);

inProcess('M3 vhost root is read, with and without the MAGE_ROOT variable', static function () use ($work): array {
    $root = buildFixture($work . '/vh');
    $realRoot = (string)realpath($root);
    writeFile($work . '/vhosts/pub.conf', "set \$MAGE_ROOT $realRoot;\nroot \$MAGE_ROOT/pub;\n");
    writeFile($work . '/vhosts/root.conf', "DocumentRoot \"$realRoot\"\n");
    writeFile($work . '/vhosts/other.conf', "root /srv/other-shop/pub;\n");
    $pub = (new DocrootResolver($root, null, [$work . '/vhosts/pub.conf']))->resolve();
    $top = (new DocrootResolver($root, null, [$work . '/vhosts/root.conf']))->resolve();
    $none = (new DocrootResolver($root, null, [$work . '/vhosts/other.conf']))->resolve();
    $problems = [];
    if ($pub !== ['path' => $realRoot . '/pub', 'source' => 'vhost']) {
        $problems[] = 'nginx: ' . json_encode($pub);
    }
    if ($top !== ['path' => $realRoot, 'source' => 'vhost']) {
        $problems[] = 'apache: ' . json_encode($top);
    }
    if ($none['source'] !== 'default') {
        $problems[] = 'a vhost for another shop was used: ' . json_encode($none);
    }

    return $problems;
}, $results);

// ---------------------------------------------------------------- compatibility: legacy and new names
// The same build is reachable under two names. Everything a script can observe must match.
$entries = [];
if (str_ends_with($tool, '.phar') === true) {
    foreach (['m2-performance.phar', 'm2-health-check.phar'] as $name) {
        mkdir($work . '/entries', 0777, true);
        copy($tool, $work . '/entries/' . $name);
        chmod($work . '/entries/' . $name, 0755);
        $entries[$name] = $work . '/entries/' . $name;
    }
} else {
    foreach (['m2-performance.php', 'm2-health-check.php'] as $name) {
        $entries[$name] = dirname($tool) . '/' . $name;
    }
}
[$legacyEntry, $newEntry] = array_values($entries);

/**
 * @param string[] $args
 * @return array{out: string, exit: int}
 */
function runEntry(string $entry, array $args, string $cwd): array
{
    if (is_dir($cwd) === false) {
        mkdir($cwd, 0777, true);
    }
    $process = proc_open(
        array_merge([PHP_BINARY, $entry], $args),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $cwd,
        ['PATH' => (string)getenv('PATH'), 'HOME' => $cwd]
    );
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);

    return ['out' => $out, 'exit' => proc_close($process)];
}

inProcess('C1 --version is identical under both names and carries the new product name', static function () use ($legacyEntry, $newEntry, $work): array {
    $old = runEntry($legacyEntry, ['--version'], $work . '/c1');
    $new = runEntry($newEntry, ['--version'], $work . '/c1');
    $problems = [];
    if ($old !== $new) {
        $problems[] = 'differs: ' . json_encode([$old, $new]);
    }
    if ($new['exit'] !== 0 || str_contains($new['out'], 'M2 Health Check') === false) {
        $problems[] = 'unexpected version output: ' . trim($new['out']);
    }

    return $problems;
}, $results);

inProcess('C1 review gives the same findings, filenames and exit code under both names', static function () use ($legacyEntry, $newEntry, $work): array {
    $root = buildFixture($work . '/c-parity', ['pub/backup.sql' => 'x', 'app/code/Acme/TestsUtil/registration.php' => '<?php'], ['Acme_TestsUtil' => 1]);
    $case = ['areas' => 'security,modules'];
    $old = runCli($legacyEntry, $root, $case);
    $new = runCli($newEntry, $root, $case);
    $problems = [];
    foreach ([['legacy', $old], ['new', $new]] as [$label, $run]) {
        // runCli only reports a report when the default m2_performance_report_*.json file name was written
        if ($run['hasReport'] === false || $run['exit'] !== 0) {
            $problems[] = "$label name: exit {$run['exit']}, report " . ($run['hasReport'] ? 'written' : 'missing under the default file name');
        }
    }
    $normalise = static fn(array $findings): string => json_encode(array_map(
        static fn(array $f): array => array_diff_key($f, ['timestamp' => 1, 'generated_at' => 1]),
        $findings
    ));
    if ($normalise($old['findings']) !== $normalise($new['findings'])) {
        $problems[] = 'findings differ between the two names';
    }
    if (count($old['findings']) === 0) {
        $problems[] = 'fixture produced no findings, so the comparison proves nothing';
    }

    return $problems;
}, $results);

inProcess('C1 exit codes for bad option and missing Magento path match under both names', static function () use ($legacyEntry, $newEntry, $work): array {
    $problems = [];
    foreach ([['--no-such-option'], ['--magento-root=/nonexistent-' . getmypid()]] as $args) {
        $old = runEntry($legacyEntry, array_merge(['review', '--no-interaction'], $args), $work . '/c-exit');
        $new = runEntry($newEntry, array_merge(['review', '--no-interaction'], $args), $work . '/c-exit');
        if ($old['exit'] !== $new['exit'] || $new['exit'] === 0) {
            $problems[] = implode(' ', $args) . ": exit {$old['exit']} vs {$new['exit']}";
        }
    }

    return $problems;
}, $results);

inProcess('C1 a baseline saved under one name compares clean under the other', static function () use ($legacyEntry, $newEntry, $work): array {
    $root = buildFixture($work . '/c-baseline', ['pub/backup.sql' => 'x']);
    $save = runEntry($legacyEntry, ['baseline', '--magento-root=' . $root, '--save=compat', '--profile=security', '-n'], $work . '/c-bl-cwd');
    $compare = runEntry($newEntry, ['baseline', '--magento-root=' . $root, '--compare=compat', '--profile=security', '--fail-on-regression', '-n'], $work . '/c-bl-cwd');
    $problems = [];
    if ($save['exit'] !== 0 || is_file($root . '/var/m2-performance/baselines/compat.json') === false) {
        $problems[] = 'save failed or wrote elsewhere than var/m2-performance/baselines: ' . trim(substr($save['out'], -200));
    }
    if ($compare['exit'] !== 0) {
        $problems[] = 'compare under the new name failed: ' . trim(substr($compare['out'], -300));
    }

    return $problems;
}, $results);

inProcess('C1 machine-readable names stay put (SARIF driver, MCP-facing rule ids, report file prefix)', static function () use ($work): array {
    $sarif = json_decode((new SarifExporter($work))->export([['area' => 'cache', 'priority_label' => 'Low', 'title' => 'T', 'details' => 'd', 'rule_id' => 'R', 'evidence' => 'detected']], '0'), true);

    return ($sarif['runs'][0]['tool']['driver']['name'] ?? '') === 'M2PerformanceReview' ? [] : ['SARIF driver name changed: ' . ($sarif['runs'][0]['tool']['driver']['name'] ?? 'none')];
}, $results);

// ---------------------------------------------------------------- self-update: which release asset belongs to which PHAR
$asset = static fn(string $name): array => ['name' => $name, 'browser_download_url' => 'https://example.invalid/' . $name, 'size' => 1];
$dualOrder = [$asset('m2-performance.phar'), $asset('m2-performance.phar.sha256'), $asset('m2-health-check.phar'), $asset('m2-health-check.phar.sha256')];

inProcess('U1 a legacy-named PHAR updates in place with the legacy asset and its own checksum', static function () use ($dualOrder): array {
    $pick = ReleaseAssetSelector::select($dualOrder, 'm2-performance.phar');

    return [$pick['phar']['name'] ?? null, $pick['checksum']['name'] ?? null] === ['m2-performance.phar', 'm2-performance.phar.sha256'] ? [] : [json_encode($pick)];
}, $results);

inProcess('U1 a new-named PHAR takes the new asset even when it is listed last', static function () use ($dualOrder): array {
    $pick = ReleaseAssetSelector::select($dualOrder, 'm2-health-check.phar');

    return [$pick['phar']['name'] ?? null, $pick['checksum']['name'] ?? null] === ['m2-health-check.phar', 'm2-health-check.phar.sha256'] ? [] : [json_encode($pick)];
}, $results);

inProcess('U1 an unknown local name falls back to the first PHAR and its checksum', static function () use ($dualOrder): array {
    $pick = ReleaseAssetSelector::select($dualOrder, 'm2hc.phar');

    return [$pick['phar']['name'] ?? null, $pick['checksum']['name'] ?? null] === ['m2-performance.phar', 'm2-performance.phar.sha256'] ? [] : [json_encode($pick)];
}, $results);

inProcess('U1 a release with a single legacy PHAR still serves a new-named PHAR', static function () use ($asset): array {
    $pick = ReleaseAssetSelector::select([$asset('m2-performance.phar'), $asset('m2-performance.phar.sha256')], 'm2-health-check.phar');

    return [$pick['phar']['name'] ?? null, $pick['checksum']['name'] ?? null] === ['m2-performance.phar', 'm2-performance.phar.sha256'] ? [] : [json_encode($pick)];
}, $results);

inProcess('U1 a release without a PHAR asset selects nothing (raw-tag fallback stays in the command)', static function () use ($asset): array {
    $pick = ReleaseAssetSelector::select([$asset('notes.txt')], 'm2-performance.phar');

    return $pick === ['phar' => null, 'checksum' => null] ? [] : [json_encode($pick)];
}, $results);

// Clients up to 1.0.5 take the first .phar and the first .sha256 of a release and need a manifest line naming that
// PHAR. Both manifests therefore list both names (same bytes, same hash), so every pairing verifies.
$builtDir = dirname(__DIR__) . '/bin';
if (is_file($builtDir . '/m2-performance.phar') === true && is_file($builtDir . '/m2-health-check.phar') === true) {
    foreach (['m2-performance.phar', 'm2-health-check.phar'] as $manifestOwner) {
        inProcess("U1 $manifestOwner.sha256 verifies both PHAR names, whichever pairing an old client makes", static function () use ($builtDir, $manifestOwner): array {
            $lines = array_filter(array_map('trim', explode("\n", (string)file_get_contents($builtDir . '/' . $manifestOwner . '.sha256'))));
            $problems = [];
            foreach (['m2-performance.phar', 'm2-health-check.phar'] as $name) {
                $want = hash_file('sha256', $builtDir . '/' . $name) . '  ' . $name;
                if (in_array($want, $lines, true) === false) {
                    $problems[] = "no line '$want'";
                }
            }

            return $problems;
        }, $results);
    }
} else {
    $results['skip']++;
    echo "SKIP  U1 checksum manifests (PHARs are not built here)\n";
}

// ---------------------------------------------------------------- lifecycle (magento.watch), opt-in
$lock = static fn(array $packages): string => json_encode(['packages' => array_map(static fn(string $n, string $v): array => ['name' => $n, 'version' => $v], array_keys($packages), $packages)]);
$release = static fn(string $version, bool $eol, string $status, array $bulletins = [], ?string $recommended = null, ?string $label = null): string => json_encode(['data' => [
    'version' => $version, 'releaseDate' => '2024-10-08', 'eolDate' => '2027-05-31', 'isEOLVersion' => $eol, 'isLatestVersion' => false,
    'security' => ['status' => $status, 'recommendedVersion' => $recommended, 'fixedBy' => [], 'vulnerableTo' => $bulletins],
]]);
$bulletin = static fn(string $id, string $severity): array => ['id' => $id, 'severity' => $severity, 'publishedDate' => '2026-10-13', 'cves' => ['CVE-1', 'CVE-2'], 'fixedIn' => null, 'isolatedPatches' => []];

/** Fake transport that records the URLs it was asked for. */
$transport = static function (int $status, string $body, array &$calls): callable {
    return static function (string $url) use ($status, $body, &$calls): array {
        $calls[] = $url;

        return ['status' => $status, 'body' => $body];
    };
};

/**
 * @return array{result: array<string, mixed>, findings: Recommendation[], calls: string[]}
 */
$lifecycleRun = static function (string $root, callable $makeTransport, bool $offline = false): array {
    $calls = [];
    $collector = new RecommendationCollector();
    $analyzer = new LifecycleAnalyzer($root, $collector, $offline, new MagentoWatchClient($root, $makeTransport($calls), 'test'));
    $analyzer->analyze();

    return ['result' => $analyzer->getResult(), 'findings' => $collector->getRecommendations(), 'calls' => $calls];
};

inProcess('L1 distribution and exact version come from composer.lock, not from a constraint', static function () use ($work, $lock): array {
    $cases = [
        'ee' => [['magento/product-enterprise-edition' => '2.4.8-p2', 'magento/magento2-base' => '2.4.8-p2'], ['magento-commerce', '2.4.8-p2']],
        'ce' => [['magento/product-community-edition' => 'v2.4.7-p3'], ['magento-community', '2.4.7-p3']],
        'os' => [['mage-os/product-community-edition' => '2.4.8-p1'], ['mage-os', '2.4.8-p1']],
        'base-ee' => [['magento/magento2-base' => '2.4.6-p5', 'magento/magento2-ee-base' => '2.4.6-p5'], ['magento-commerce', '2.4.6-p5']],
        'base-ce' => [['magento/magento2-base' => '2.4.6-p5'], ['magento-community', '2.4.6-p5']],
    ];
    $problems = [];
    foreach ($cases as $name => [$packages, $want]) {
        $root = $work . '/lc-' . $name;
        writeFile($root . '/composer.lock', $lock($packages));
        $got = (new InstalledMagentoVersion())->detect($root);
        if ([$got['distribution'] ?? null, $got['version'] ?? null] !== $want) {
            $problems[] = "$name: " . json_encode($got);
        }
    }
    writeFile($work . '/lc-constraint/composer.json', '{"require":{"magento/product-community-edition":"^2.4"}}');
    if ((new InstalledMagentoVersion())->detect($work . '/lc-constraint') !== null) {
        $problems[] = 'a composer.json constraint was taken for an installed version';
    }
    writeFile($work . '/lc-installed/vendor/composer/installed.json', json_encode(['packages' => [['name' => 'magento/product-community-edition', 'version' => '2.4.7']]]));
    if (((new InstalledMagentoVersion())->detect($work . '/lc-installed')['version'] ?? null) !== '2.4.7') {
        $problems[] = 'installed.json fallback not used';
    }

    return $problems;
}, $results);

$lifecycleRoot = static function (string $name, string $version = '2.4.7-p3') use ($work, $lock): string {
    $root = buildFixture($work . '/' . $name);
    writeFile($root . '/composer.lock', $lock(['magento/product-community-edition' => $version]));

    return $root;
};

inProcess('L1 a secure supported release gives no finding', static function () use ($lifecycleRun, $lifecycleRoot, $transport, $release): array {
    $run = $lifecycleRun($lifecycleRoot('lc-secure'), static fn(array &$calls) => $transport(200, $release('2.4.7-p3', false, 'secure'), $calls));

    return $run['result']['status'] === 'SUPPORTED' && $run['findings'] === [] ? [] : [json_encode($run['result']['status']) . ' findings=' . count($run['findings'])];
}, $results);

inProcess('L1 open critical bulletins on a supported line: High, evidence detected, newest patch named', static function () use ($lifecycleRun, $lifecycleRoot, $transport, $release, $bulletin): array {
    $run = $lifecycleRun($lifecycleRoot('lc-vuln'), static fn(array &$calls) => $transport(200, $release('2.4.7-p3', false, 'vulnerable', [$bulletin('APSB-1', 'critical')], '2.4.7-p10'), $calls));
    $f = $run['findings'][0] ?? null;
    $problems = [];
    if ($run['result']['status'] !== 'OUTDATED_PATCH' || $f === null) {
        return ['status ' . $run['result']['status']];
    }
    if ($f->getRuleId() !== 'LIFECYCLE-OPEN-BULLETINS' || $f->getPriority() !== Recommendation::PRIORITY_HIGH || $f->getEvidence() !== 'detected') {
        $problems[] = 'finding shape ' . $f->getRuleId();
    }
    if (str_contains($f->getDetails(), '2.4.7-p10') === false || str_contains($f->getDetails(), 'magento.watch') === false) {
        $problems[] = 'recommended version or provenance missing from details';
    }

    return $problems;
}, $results);

inProcess('L1 non-critical bulletins are Medium', static function () use ($lifecycleRun, $lifecycleRoot, $transport, $release, $bulletin): array {
    $run = $lifecycleRun($lifecycleRoot('lc-vuln-m'), static fn(array &$calls) => $transport(200, $release('2.4.7-p3', false, 'vulnerable', [$bulletin('APSB-2', 'moderate')]), $calls));

    return ($run['findings'][0] ?? null)?->getPriority() === Recommendation::PRIORITY_MEDIUM ? [] : ['not Medium'];
}, $results);

inProcess('L1 an end-of-life release is High', static function () use ($lifecycleRun, $lifecycleRoot, $transport, $release): array {
    $run = $lifecycleRun($lifecycleRoot('lc-eol', '2.4.3'), static fn(array &$calls) => $transport(200, $release('2.4.3', true, 'eol'), $calls));
    $f = $run['findings'][0] ?? null;

    return $run['result']['status'] === 'EOL' && $f !== null && $f->getRuleId() === 'LIFECYCLE-EOL' && $f->getPriority() === Recommendation::PRIORITY_HIGH ? [] : ['status ' . $run['result']['status']];
}, $results);

foreach ([
    'an unknown version (404) is UNKNOWN' => [404, '{"error":"not found"}', 'UNKNOWN', 'LIFECYCLE-UNKNOWN'],
    'a server error is UNAVAILABLE' => [500, 'oops', 'UNAVAILABLE', 'LIFECYCLE-UNAVAILABLE'],
    'a rate limit is UNAVAILABLE' => [429, 'slow down', 'UNAVAILABLE', 'LIFECYCLE-UNAVAILABLE'],
    'malformed JSON is UNAVAILABLE' => [200, '<html>nope</html>', 'UNAVAILABLE', 'LIFECYCLE-UNAVAILABLE'],
    'a payload for another version is UNAVAILABLE' => [200, null, 'UNAVAILABLE', 'LIFECYCLE-UNAVAILABLE'],
    'a payload without security data is UNAVAILABLE' => [200, '{"data":{"version":"2.4.7-p3","isEOLVersion":false}}', 'UNAVAILABLE', 'LIFECYCLE-UNAVAILABLE'],
    'a security status of "unknown" is UNKNOWN, not an open-bulletins finding' => [200, $release('2.4.7-p3', false, 'unknown'), 'UNKNOWN', 'LIFECYCLE-UNKNOWN'],
    'a vulnerable verdict without any bulletin is UNAVAILABLE' => [200, $release('2.4.7-p3', false, 'vulnerable'), 'UNAVAILABLE', 'LIFECYCLE-UNAVAILABLE'],
    'a secure verdict that lists bulletins is UNAVAILABLE' => [200, $release('2.4.7-p3', false, 'secure', [$bulletin('APSB26-1', 'critical')]), 'UNAVAILABLE', 'LIFECYCLE-UNAVAILABLE'],
    'a bulletin id carrying an escape sequence is UNAVAILABLE' => [200, $release('2.4.7-p3', false, 'vulnerable', [$bulletin("APSB26-1\e]0;PWNED\x07", 'critical')]), 'UNAVAILABLE', 'LIFECYCLE-UNAVAILABLE'],
    'a severity carrying console markup is UNAVAILABLE' => [200, $release('2.4.7-p3', false, 'vulnerable', [$bulletin('APSB26-2', '<href=https://example.invalid>x</>')]), 'UNAVAILABLE', 'LIFECYCLE-UNAVAILABLE'],
    'a bulletin that is not an object is UNAVAILABLE' => [200, $release('2.4.7-p3', false, 'vulnerable', ['APSB26-3']), 'UNAVAILABLE', 'LIFECYCLE-UNAVAILABLE'],
] as $name => [$status, $body, $want, $rule]) {
    inProcess("L1 $name, and is a checklist reminder, never a healthy verdict", static function () use ($lifecycleRun, $lifecycleRoot, $transport, $release, $status, $body, $want, $rule, $name): array {
        $body ??= $release('9.9.9', false, 'secure');
        $run = $lifecycleRun($lifecycleRoot('lc-bad-' . md5($name)), static fn(array &$calls) => $transport($status, $body, $calls));
        $f = $run['findings'][0] ?? null;

        return $run['result']['status'] === $want && $f !== null && $f->getRuleId() === $rule && $f->isChecklist() === true
            ? [] : ['status ' . $run['result']['status'] . ', rule ' . ($f?->getRuleId() ?? 'none')];
    }, $results);
}

inProcess('L1 a transport failure is UNAVAILABLE', static function () use ($lifecycleRun, $lifecycleRoot): array {
    $run = $lifecycleRun($lifecycleRoot('lc-down'), static fn(array &$calls) => static function (string $url) use (&$calls): array {
        $calls[] = $url;
        throw new LifecycleDataUnavailable('request failed: timeout', LifecycleDataUnavailable::UNAVAILABLE);
    });

    return $run['result']['status'] === 'UNAVAILABLE' ? [] : ['status ' . $run['result']['status']];
}, $results);

inProcess('L1 a version string that could alter the URL is never sent', static function () use ($lifecycleRun, $work, $lock, $transport, $release): array {
    $root = buildFixture($work . '/lc-inject');
    writeFile($root . '/composer.lock', $lock(['magento/product-community-edition' => '2.4.7/../../x?y=1']));
    $run = $lifecycleRun($root, static fn(array &$calls) => $transport(200, $release('2.4.7', false, 'secure'), $calls));

    return $run['calls'] === [] && $run['result']['status'] === 'UNKNOWN' ? [] : ['calls ' . json_encode($run['calls']) . ' status ' . $run['result']['status']];
}, $results);

inProcess('L1 only distribution and version leave the machine, to the fixed host', static function () use ($lifecycleRun, $lifecycleRoot, $transport, $release): array {
    $run = $lifecycleRun($lifecycleRoot('lc-url'), static fn(array &$calls) => $transport(200, $release('2.4.7-p3', false, 'secure'), $calls));

    return $run['calls'] === ['https://magento.watch/api/v1/magento-community/versions/2.4.7-p3'] ? [] : [json_encode($run['calls'])];
}, $results);

inProcess('L1 the answer is cached for a day and --offline serves only the cache', static function () use ($lifecycleRun, $lifecycleRoot, $transport, $release): array {
    $root = $lifecycleRoot('lc-cache');
    $problems = [];
    $first = $lifecycleRun($root, static fn(array &$calls) => $transport(200, $release('2.4.7-p3', false, 'secure'), $calls));
    $second = $lifecycleRun($root, static fn(array &$calls) => $transport(500, 'down', $calls));
    $offline = $lifecycleRun($root, static fn(array &$calls) => $transport(500, 'down', $calls), true);
    if (count($first['calls']) !== 1 || $second['calls'] !== [] || $second['result']['status'] !== 'SUPPORTED') {
        $problems[] = 'second run did not come from the cache';
    }
    if ($offline['calls'] !== [] || $offline['result']['status'] !== 'SUPPORTED') {
        $problems[] = 'offline run did not use the cache';
    }
    $cold = $lifecycleRun($lifecycleRoot('lc-cold'), static fn(array &$calls) => $transport(200, $release('2.4.7-p3', false, 'secure'), $calls), true);
    if ($cold['calls'] !== [] || $cold['result']['status'] !== 'UNAVAILABLE') {
        $problems[] = 'offline without a cache must be UNAVAILABLE and make no request, got ' . $cold['result']['status'];
    }

    return $problems;
}, $results);

inProcess('L1 any unexpected error while checking is UNAVAILABLE and never escapes or reads as healthy', static function () use ($lifecycleRun, $lifecycleRoot): array {
    $problems = [];
    $broken = [
        'a transport that throws a RuntimeException' => static fn(string $url): array => throw new \RuntimeException('boom'),
        'a transport that returns garbage' => static fn(string $url): array => ['unexpected' => true],
    ];
    foreach ($broken as $name => $transport) {
        try {
            $run = $lifecycleRun($lifecycleRoot('lc-throw-' . md5($name)), static fn(array &$calls) => $transport);
            if ($run['result']['status'] !== 'UNAVAILABLE' || ($run['findings'][0] ?? null)?->isChecklist() !== true) {
                $problems[] = "$name: status " . $run['result']['status'];
            }
        } catch (\Throwable $e) {
            $problems[] = "$name escaped: " . $e::class;
        }
    }

    return $problems;
}, $results);

inProcess('L1 a planted, stale-format, future-dated or hostile cache file never decides the verdict', static function () use ($lifecycleRun, $lifecycleRoot, $transport, $release, $bulletin): array {
    $problems = [];
    $secure = $release('2.4.7-p3', false, 'secure');
    $vulnerable = static fn(array &$calls) => $transport(200, $release('2.4.7-p3', false, 'vulnerable', [$bulletin('APSB26-9', 'critical')]), $calls);
    $cases = [
        'future-dated' => json_encode(['retrieved_at' => time() + 86400 * 365, 'body' => $secure]),
        'old format without a body' => json_encode(['retrieved_at' => time(), 'source' => 'https://evil.example', 'security_status' => 'secure', 'bulletins' => [], 'is_eol' => false]),
        'body with an escape sequence' => json_encode(['retrieved_at' => time(), 'body' => $release('2.4.7-p3', false, 'vulnerable', [$bulletin("APSB26-1\e[2J", 'critical')])]),
        'not JSON' => 'garbage',
    ];
    foreach ($cases as $name => $content) {
        $root = $lifecycleRoot('lc-plant-' . md5($name));
        writeFile($root . '/var/m2-performance/lifecycle/magento-community_2.4.7-p3.json', $content);
        $run = $lifecycleRun($root, $vulnerable);
        if (count($run['calls']) !== 1 || $run['result']['status'] !== 'OUTDATED_PATCH') {
            $problems[] = "$name cache: " . count($run['calls']) . ' request(s), status ' . $run['result']['status'];
        }
    }

    return $problems;
}, $results);

inProcess('L1 the cache is never written through a symlink', static function () use ($lifecycleRun, $lifecycleRoot, $work, $transport, $release): array {
    $root = $lifecycleRoot('lc-symlink');
    $victim = $work . '/lc-symlink-victim.txt';
    writeFile($victim, 'KEEP');
    $dir = $root . '/var/m2-performance/lifecycle';
    mkdir($dir, 0700, true);
    symlink($victim, $dir . '/magento-community_2.4.7-p3.json');
    $run = $lifecycleRun($root, static fn(array &$calls) => $transport(200, $release('2.4.7-p3', false, 'secure'), $calls));
    $problems = [];
    if ((string)file_get_contents($victim) !== 'KEEP') {
        $problems[] = 'the symlink target was overwritten';
    }
    if (count($run['calls']) !== 1 || $run['result']['status'] !== 'SUPPORTED') {
        $problems[] = 'the symlinked cache was served or the request skipped';
    }

    return $problems;
}, $results);

inProcess('L1 a composer.lock version cannot carry escape sequences or console markup to the terminal', static function () use ($lifecycleRun, $work, $lock, $transport, $release): array {
    $problems = [];
    foreach (["2.4.7\e]0;PWNED\x07", '2.4.7<href=https://example.invalid>x</>'] as $i => $version) {
        $root = buildFixture($work . '/lc-hostile-' . $i);
        writeFile($root . '/composer.lock', $lock(['magento/product-community-edition' => $version]));
        $run = $lifecycleRun($root, static fn(array &$calls) => $transport(200, $release('2.4.7', false, 'secure'), $calls));
        $shown = (string)($run['result']['version'] ?? '') . ($run['result']['reason'] ?? '') . ($run['findings'][0]?->getDetails() ?? '');
        if (preg_match('/[\x00-\x1f<>]/', $shown) === 1 || $run['calls'] !== []) {
            $problems[] = "case $i leaked or made a request: " . json_encode($shown);
        }
    }

    return $problems;
}, $results);

inProcess('L2 --with-lifecycle does not hide a mistyped --areas', static function () use ($newEntry, $work): array {
    $root = buildFixture($work . '/lc-areas');
    $run = runEntry($newEntry, ['review', '--magento-root=' . $root, '--areas=securty', '--with-lifecycle', '--offline', '--no-interaction'], $work . '/lc-areas-cwd');

    return $run['exit'] === 2 ? [] : ['exit ' . $run['exit'] . ' ' . trim(substr($run['out'], -160))];
}, $results);

cliCase('L2 review without --with-lifecycle never reports or contacts lifecycle', $tool, $work, ['composer.lock' => $lock(['magento/product-community-edition' => '2.4.7-p3'])], [
    'areas' => 'security', 'terminal' => true, 'stdoutLacks' => ['Lifecycle (magento.watch)'],
], $results);
cliCase('L2 --with-lifecycle --offline without a cache says UNAVAILABLE on the terminal', $tool, $work, ['composer.lock' => $lock(['magento/product-community-edition' => '2.4.7-p3'])], [
    'areas' => 'security', 'terminal' => true, 'args' => ['--with-lifecycle', '--offline'], 'stdoutContains' => ['Lifecycle (magento.watch): UNAVAILABLE'],
], $results);
cliCase('L2 an unassessed lifecycle adds no finding to the export', $tool, $work, ['composer.lock' => $lock(['magento/product-community-edition' => '2.4.7-p3'])], [
    'areas' => 'security', 'args' => ['--with-lifecycle', '--offline'], 'absent' => ['LIFECYCLE-UNAVAILABLE', 'LIFECYCLE-UNKNOWN'],
], $results);

inProcess('L2 lifecycle:check --offline needs no env.php, exits 2 and says why, in text and JSON', static function () use ($newEntry, $work, $lock): array {
    $root = $work . '/lc-cmd';
    writeFile($root . '/composer.lock', $lock(['magento/product-community-edition' => '2.4.7-p3']));
    $text = runEntry($newEntry, ['lifecycle:check', '--magento-root=' . $root, '--offline'], $work . '/lc-cmd-cwd');
    $json = runEntry($newEntry, ['lifecycle:check', '--magento-root=' . $root, '--offline', '--format=json'], $work . '/lc-cmd-cwd');
    $problems = [];
    if ($text['exit'] !== 2 || str_contains($text['out'], 'UNAVAILABLE') === false) {
        $problems[] = 'text: exit ' . $text['exit'] . ' ' . trim(substr($text['out'], -200));
    }
    $decoded = json_decode(substr($json['out'], (int)strpos($json['out'], '{')), true);
    if ($json['exit'] !== 2 || ($decoded['status'] ?? null) !== 'UNAVAILABLE' || ($decoded['version'] ?? null) !== '2.4.7-p3') {
        $problems[] = 'json: exit ' . $json['exit'] . ' ' . trim(substr($json['out'], -200));
    }

    return $problems;
}, $results);

// ---------------------------------------------------------------- report branding (1.0.6.1)
$repoUrl = 'https://github.com/PiotrSiejczuk/m2-health-check';
inProcess('B1 the HTML report header logo and footer say M2 Health Check and link to the repository', static function () use ($newEntry, $work, $repoUrl): array {
    $root = buildFixture($work . '/b1-store');
    $cwd = $work . '/b1-cwd';
    $run = runEntry($newEntry, ['review', '--magento-root=' . $root, '--areas=security', '--export=html', '--no-interaction'], $cwd);
    $file = (glob($cwd . '/m2_performance_report_*.html') ?: [''])[0];
    if ($file === '') {
        return ['no HTML report written (exit ' . $run['exit'] . ')'];
    }
    $html = (string)file_get_contents($file);
    $problems = [];
    preg_match('~<svg class="m2p-logo-full".*?</svg>~s', $html, $logo);
    $logo = $logo[0] ?? '';
    if (str_contains($logo, '<title id="m2p-logo-title">M2 Health Check</title>') === false) {
        $problems[] = 'full logo title is not "M2 Health Check"';
    }
    foreach (['>HEALTH<', '>CHECK<', '>M2<'] as $word) {
        if (str_contains($logo, $word) === false) {
            $problems[] = "full logo lacks $word";
        }
    }
    foreach (['PERFORMANCE', 'REVIEW', 'Performance Review'] as $old) {
        if (str_contains($html, $old) === true) {
            $problems[] = "old brand text still in the report: $old";
        }
    }
    if (str_contains($html, '<a href="' . $repoUrl . '" target="_blank" rel="noopener noreferrer">M2 Health Check</a>') === false) {
        $problems[] = 'footer link to the repository is missing or lacks rel="noopener noreferrer"';
    }

    return $problems;
}, $results);

inProcess('B1 the generate report HTML footer links to the repository', static function () use ($newEntry, $work, $repoUrl): array {
    $root = buildFixture($work . '/b1g-store');
    $out = $work . '/b1g-cwd/report.html';
    $run = runEntry($newEntry, ['generate', 'report', '--format=html', '--output=' . $out, '--magento-root=' . $root, '--no-interaction'], $work . '/b1g-cwd');
    if (is_file($out) === false) {
        return ['no HTML written (exit ' . $run['exit'] . '): ' . trim(substr($run['out'], -200))];
    }

    return str_contains((string)file_get_contents($out), '<a href="' . $repoUrl . '" target="_blank" rel="noopener noreferrer">M2 Health Check</a>') ? [] : ['footer link missing'];
}, $results);

inProcess('L1 a single CVE reads "1 CVE", several read "N CVEs"', static function () use ($lifecycleRun, $lifecycleRoot, $transport, $release): array {
    $one = ['id' => 'APSB26-1', 'severity' => 'critical', 'publishedDate' => '2026-10-13', 'cves' => ['CVE-1'], 'fixedIn' => null, 'isolatedPatches' => []];
    $two = ['id' => 'APSB26-2', 'severity' => 'critical', 'publishedDate' => '2026-10-12', 'cves' => ['CVE-1', 'CVE-2'], 'fixedIn' => null, 'isolatedPatches' => []];
    $run = $lifecycleRun($lifecycleRoot('lc-plural'), static fn(array &$calls) => $transport(200, $release('2.4.7-p3', false, 'vulnerable', [$one, $two]), $calls));
    $details = ($run['findings'][0] ?? null)?->getDetails() ?? '';
    $problems = [];
    if (str_contains($details, 'APSB26-1 (critical, 2026-10-13, 1 CVE)') === false) {
        $problems[] = 'singular form missing';
    }
    if (str_contains($details, 'APSB26-2 (critical, 2026-10-12, 2 CVEs)') === false) {
        $problems[] = 'plural form missing';
    }

    return $problems;
}, $results);

// ----------------------------------------------------------------
removeTree($work);
printf("\n%d passed, %d failed, %d skipped\n", $results['pass'], $results['fail'], $results['skip']);
exit($results['fail'] === 0 ? 0 : 1);
