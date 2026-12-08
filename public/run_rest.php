<?php
declare(strict_types=1);

session_start();
$config = require '/srv/harness-ui/bootstrap.php';

function fail(int $code, string $msg): never
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    echo $msg . "\n";
    exit;
}

function failHtml(int $code, string $title, string $msg): never
{
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    echo "<!doctype html><html><head><meta charset='utf-8'><title>"
        . htmlspecialchars($title)
        . "</title></head><body style='font-family:sans-serif;margin:24px'>"
        . "<h3>" . htmlspecialchars($title) . "</h3>"
        . "<p>" . htmlspecialchars($msg) . "</p>"
        . "<p><a href='/rest.php'>Back to REST runner</a></p>"
        . "</body></html>";
    exit;
}

/**
 * Resolve an env selection into a URL.
 * Supports both simple and nested config arrays, and "env::Location" values.
 */
function harnessui_resolve_env_url(array $envs, string $selected): ?string
{
    $selected = trim($selected);
    if ($selected === '') return null;

    if (array_key_exists($selected, $envs) && is_string($envs[$selected]) && $envs[$selected] !== '') {
        return $envs[$selected];
    }

    if (str_contains($selected, '::')) {
        [$envKey, $locLabel] = explode('::', $selected, 2);
        $envKey = trim($envKey);
        $locLabel = trim($locLabel);

        if ($envKey !== '' && $locLabel !== '' && isset($envs[$envKey]) && is_array($envs[$envKey])) {
            $v = $envs[$envKey];
            if (array_key_exists($locLabel, $v) && is_string($v[$locLabel]) && $v[$locLabel] !== '') {
                return $v[$locLabel];
            }
        }
    }

    return null;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    failHtml(405, 'Method not allowed', 'This endpoint expects a POST from the REST runner form.');
}

$submittedCsrf = $_POST['csrf'] ?? null;
$sessionCsrf = $_SESSION['csrf'] ?? null;

if (
    !is_string($submittedCsrf) ||
    !is_string($sessionCsrf) ||
    $submittedCsrf === '' ||
    $sessionCsrf === '' ||
    !hash_equals($sessionCsrf, $submittedCsrf)
) {
    fail(403, 'CSRF failed');
}

// Accept both legacy single-endpoint and multi-endpoint submissions.
$submittedEnvs = $_POST['env'] ?? [];

if (is_string($submittedEnvs)) {
    $submittedEnvs = [$submittedEnvs];
}

if (!is_array($submittedEnvs) || $submittedEnvs === []) {
    fail(400, 'No environments selected');
}

$selectedEnvs = [];

foreach ($submittedEnvs as $selectedEnv) {
    if (!is_string($selectedEnv) || trim($selectedEnv) === '') {
        fail(400, 'Invalid environment selection');
    }

    $parts = explode('::', trim($selectedEnv), 2);
    $selectedEnvs[] = implode('::', array_map('trim', $parts));
}

// Prevent duplicate endpoint executions.
$selectedEnvs = array_values(array_unique($selectedEnvs));

// All selected endpoints must belong to the same environment.
$selectedEnvKeys = [];

foreach ($selectedEnvs as $selectedEnv) {
    $selectedEnvKeys[] = trim(explode('::', $selectedEnv, 2)[0]);
}

$selectedEnvKeys = array_values(array_unique($selectedEnvKeys));

if (count($selectedEnvKeys) !== 1) {
    fail(400, 'Selected endpoints must belong to the same environment');
}


$scenario = $_POST['scenario'] ?? '';

if (
    !is_string($scenario) ||
    !preg_match('/\Arest_scenarios_[a-zA-Z0-9_-]+\.json\z/', $scenario)
) {
    fail(400, 'Invalid scenario filename');
}

$authMode = strtolower(trim((string)($_POST['auth'] ?? 'basic')));
if (!in_array($authMode, ['basic', 'hmac'], true)) {
    fail(400, 'Invalid authentication mode');
}

// Manual authentication fields from rest.php
$basicUser = trim((string)($_POST['basic_user'] ?? ''));
$basicPass = (string)($_POST['basic_pass'] ?? '');

$hmacUser   = trim((string)($_POST['hmac_user'] ?? ''));
$hmacSecret = (string)($_POST['hmac_secret'] ?? '');


// REST envs can now be nested (Pool/Atlanta/Tulsa)
$restEnvs = $config['rest_envs'] ?? [];
if (!is_array($restEnvs)) {
    fail(500, 'Config rest_envs is not an array');
}
// Resolve and validate every selected endpoint before execution.
$resolvedEndpoints = [];

foreach ($selectedEnvs as $selectedEnv) {
    $resolvedUrl = harnessui_resolve_env_url($restEnvs, $selectedEnv);

    if ($resolvedUrl === null) {
        fail(400, 'Invalid environment endpoint: ' . $selectedEnv);
    }

    $resolvedEndpoints[] = [
        'env' => $selectedEnv,
        'url' => $resolvedUrl,
    ];
}

// All endpoints share the same backend environment.
$envKey = $selectedEnvKeys[0];

if ($authMode === 'basic') {
    if ($basicUser === '' || $basicPass === '') {
        fail(400, 'Missing basic username/password');
    }
} else {
    if ($hmacUser === '' || $hmacSecret === '') {
        fail(400, 'Missing HMAC username/secret');
    }
}

// Paths
$restDir = (string)($config['rest_harness_dir'] ?? '');
$phpBin  = (string)($config['php_bin'] ?? '/usr/bin/php');
$runsDir = (string)($config['runs_dir'] ?? '/srv/harness-ui/var/runs');
$maxRun  = (int)($config['max_run_seconds'] ?? 300);

$runner = $restDir . '/bin/run_rest_tests.php';

if (!is_file($runner)) {
    fail(500, "Runner not found: {$runner}");
}

// Resolve and validate the scenario directory.
$scenarioDir = realpath($restDir . '/scenarios');

if ($scenarioDir === false || !is_dir($scenarioDir)) {
    fail(500, 'Scenario directory not found');
}

// Resolve the requested scenario file.
$scenarioPath = realpath($scenarioDir . '/' . $scenario);

if (
    $scenarioPath === false ||
    !is_file($scenarioPath) ||
    !is_readable($scenarioPath) ||
    dirname($scenarioPath) !== $scenarioDir
) {
    fail(400, 'Invalid or inaccessible scenario file');
}

umask(007);

// Initialize multi-endpoint execution results.
$runResults = [];

header('Content-Type: text/html; charset=utf-8');

echo "<!doctype html><html><head><meta charset='utf-8'><title>REST Harness Run</title>
<style>
body{font-family:sans-serif;margin:20px}
pre{background:#111;color:#eee;padding:12px;white-space:pre-wrap}
.run-section{border:1px solid #ccc;padding:16px;margin:20px 0;border-radius:6px}
</style>
</head><body>";

echo "<h2>REST Harness Execution</h2>";
echo "<div>Selected endpoints: " . count($resolvedEndpoints) . "</div>";
echo "<div><a href='/rest.php'>Back to REST runner</a> | <a href='/runs.php'>View past runs</a></div>";

// Execute each selected endpoint sequentially.
foreach ($resolvedEndpoints as $endpoint) {
    $env = $endpoint['env'];
    $baseUrl = $endpoint['url'];

    // Run folder
    $runId = gmdate('Ymd_His') . '_' . bin2hex(random_bytes(3));
    $runPath = rtrim($runsDir, '/') . '/' . $runId;

    if (!mkdir($runPath, 0770, true) && !is_dir($runPath)) {
        fail(500, 'Failed to create run directory');
    }

    $artifactsDir = $runPath . '/artifacts';
    if (!mkdir($artifactsDir, 0770, true) && !is_dir($artifactsDir)) {
        fail(500, 'Failed to create artifacts directory');
    }

    $stdoutFile = $runPath . '/stdout.log';
    $stderrFile = $runPath . '/stderr.log';
    $metaFile   = $runPath . '/meta.json';

    // Put CSV in per-run artifacts folder
    $csvPath = $artifactsDir . '/rest_results.csv';

    $meta = [
        'runId'        => $runId,
        'startedAtUtc' => gmdate('c'),
        'harness'      => 'rest',
        'env'          => $env,
        'url'          => $baseUrl,
        'scenario'     => $scenario,
        'authMode'     => $authMode,
        'cwd'          => $restDir,
        'runner'       => $runner,
        'csvLog'       => $csvPath,
    ];

    // Store *only* non-secret identity info
    if ($authMode === 'basic') {
        $meta['username'] = $basicUser;
    } else {
        $meta['hmacUsername'] = $hmacUser;
    }

    file_put_contents($metaFile, json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    // Build command matching run_rest_tests.php options
    $cmd = [
        $phpBin,
        $runner,
        "--env={$envKey}",
        "--base-url={$baseUrl}",
        "--auth={$authMode}",
        "--scenario=scenarios/{$scenario}",
        "--csv-log={$csvPath}",
        "--state-file=" . dirname($csvPath) . "/state.json",
    ];
    if ($authMode === 'basic') {
        $cmd[] = "--basic-user={$basicUser}";
        $cmd[] = "--basic-password={$basicPass}";
    } else {
        $cmd[] = "--hmac-user={$hmacUser}";
        $cmd[] = "--hmac-secret={$hmacSecret}";
    }

    $exitFile = $runPath . '/exit_code.txt';

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $proc = proc_open($cmd, $descriptors, $pipes, $restDir);

    if (!is_resource($proc)) {
        $error = 'Failed to start REST harness process';

        file_put_contents($stderrFile, $error . PHP_EOL);
        file_put_contents($stdoutFile, '');
        file_put_contents($exitFile, "1\n");

        $meta['finishedAtUtc'] = gmdate('c');
        $meta['exitCode'] = 1;
        $meta['error'] = $error;

        file_put_contents(
            $metaFile,
            json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        );

        $runResults[] = [
            'runId' => $runId,
            'env' => $env,
            'url' => $baseUrl,
            'exitCode' => 1,
        ];

        echo "<section class='run-section'>";
        echo "<h3>" . htmlspecialchars($env) . "</h3>";
        echo "<p style='color:#dc3545'>"
            . htmlspecialchars($error) . "</p>";
        echo "<div><a href='/view.php?id=" . urlencode($runId)
            . "'>View run details</a></div>";
        echo "</section>";

        continue;
    }

    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $outFp = fopen($stdoutFile, 'ab');
    $errFp = fopen($stderrFile, 'ab');

    echo "<section class='run-section'>";
    echo "<h3>Running REST test: " . htmlspecialchars($env) . "</h3>";
    echo "<div>Run: <code>" . htmlspecialchars($runId) . "</code></div>";
    echo "<div>Env: <code>" . htmlspecialchars($env) . "</code> URL: <code>" . htmlspecialchars($baseUrl) . "</code></div>";
    echo "<div>Scenario: <code>" . htmlspecialchars($scenario) . "</code></div>";
    echo "<div>Auth: <code>" . htmlspecialchars($authMode) . "</code></div>";
    echo "<div>CSV: <code>" . htmlspecialchars($csvPath) . "</code></div>";
    echo "<div><a href='/runs.php'>Back to runs</a></div>";
    echo "<h4>Live output</h4><pre>";

    @ob_flush();
    @flush();

    $start = time();
    $timedOut = false;

    while (true) {
        $status = proc_get_status($proc);
        $running = $status['running'];

        $o = stream_get_contents($pipes[1]);
        if ($o !== false && $o !== '') {
            fwrite($outFp, $o);
            echo htmlspecialchars($o, ENT_NOQUOTES);
            @ob_flush();
            @flush();
        }

        $e = stream_get_contents($pipes[2]);
        if ($e !== false && $e !== '') {
            fwrite($errFp, $e);
            echo htmlspecialchars($e, ENT_NOQUOTES);
            @ob_flush();
            @flush();
        }

        if (!$running) break;

        if ((time() - $start) >= $maxRun) {
            $timedOut = true;

            $message = "ERROR: Execution timed out after {$maxRun} seconds.";

            fwrite($errFp, $message . PHP_EOL);
            echo htmlspecialchars($message) . "\n";

            proc_terminate($proc, 9);
            break;
        }

        usleep(100000);
    }

    fclose($pipes[1]);
    fclose($pipes[2]);

    $closeExit = proc_close($proc);

    $exit = $closeExit;

    if (!$status['running'] && $status['exitcode'] >= 0) {
        $exit = $status['exitcode'];
    }

    if ($timedOut) {
        $exit = 124;
        $meta['timedOut'] = true;
        $meta['error'] = "Execution exceeded {$maxRun} seconds";
    }

    file_put_contents($exitFile, $exit . PHP_EOL);

    fclose($outFp);
    fclose($errFp);

    $meta['finishedAtUtc'] = gmdate('c');
    $meta['exitCode']      = $exit;
    file_put_contents($metaFile, json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    echo "\n</pre>";
    echo "<h4>Result</h4>";
    echo "<div>Exit code: <code>" . htmlspecialchars((string)$exit) . "</code></div>";
    echo "<div><a href='/view.php?id=" . urlencode($runId) . "'>View run details</a></div>";
    $runResults[] = [
        'runId' => $runId,
        'env' => $env,
        'url' => $baseUrl,
        'exitCode' => $exit,
    ];

    echo "</section>";
}

// Display consolidated endpoint results.
echo "<h2>Execution Summary</h2>";

echo "<table style='border-collapse:collapse;width:100%;max-width:1200px'>";
echo "<thead><tr style='background:#eee;text-align:left'>";
echo "<th style='padding:10px;border:1px solid #ccc'>Endpoint</th>";
echo "<th style='padding:10px;border:1px solid #ccc'>Exit Code</th>";
echo "<th style='padding:10px;border:1px solid #ccc'>Result</th>";
echo "<th style='padding:10px;border:1px solid #ccc'>Run Details</th>";
echo "</tr></thead><tbody>";

foreach ($runResults as $result) {
    $passed = $result['exitCode'] === 0;
    $color = $passed ? '#198754' : '#dc3545';
    $label = $passed ? 'PASS' : 'FAIL';

    echo "<tr>";
    echo "<td style='padding:10px;border:1px solid #ccc'>"
        . htmlspecialchars($result['env']) . "</td>";
    echo "<td style='padding:10px;border:1px solid #ccc'>"
        . htmlspecialchars((string)$result['exitCode']) . "</td>";
    echo "<td style='padding:10px;border:1px solid #ccc;color:{$color};font-weight:bold'>"
        . $label . "</td>";
    echo "<td style='padding:10px;border:1px solid #ccc'>"
        . "<a href='/view.php?id=" . urlencode($result['runId'])
        . "'>View details</a></td>";
    echo "</tr>";
}

echo "</tbody></table>";
echo "</body></html>";
