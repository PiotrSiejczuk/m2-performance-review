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

use M2Performance\Model\Recommendation;
use M2Performance\Service\AnalysisRunner;
use M2Performance\Service\BaselineManager;
use M2Performance\Service\DocrootResolver;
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

// ----------------------------------------------------------------
removeTree($work);
printf("\n%d passed, %d failed, %d skipped\n", $results['pass'], $results['fail'], $results['skip']);
exit($results['fail'] === 0 ? 0 : 1);
