<?php
// Spike (spike-llm-tool-calling): CLI for one live tool-calling round-trip.
// Usage: php spikes/llm-tool-calling/run.php --provider=devexpert|anthropic [--config=<path>] [--save]
// Sends request 1 (user message + list_locations tool), answers each tool_use with a
// tool_result, and prints the outcome. At most 3 requests per run, never retried.
// Exit codes: 0 PASS, 1 FAIL, 2 usage/config error, 3 NOT RUN (provider not configured,
// no request sent). --save writes the output plus the redacted request/response bodies
// (never headers) to spikes/llm-tool-calling/evidence/<provider>-<UTC YYYYMMDD-HHMMSS>.txt.
// Consumes provider quota (DevExpert: weekly). Throwaway spike code: never used by app code.

declare(strict_types=1);

require_once __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/client.php';

$usage = 'Usage: php spikes/llm-tool-calling/run.php --provider=devexpert|anthropic [--config=<path>] [--save]';

$providerName = null;
$configPath = APP_ROOT . '/config/config.php';
$save = false;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--provider=')) {
        $providerName = substr($arg, strlen('--provider='));
    } elseif (str_starts_with($arg, '--config=')) {
        $configPath = substr($arg, strlen('--config='));
    } elseif ($arg === '--save') {
        $save = true;
    } else {
        fwrite(STDERR, "Unknown argument: {$arg}\n{$usage}\n");
        exit(2);
    }
}
if ($providerName !== 'devexpert' && $providerName !== 'anthropic') {
    fwrite(STDERR, "Missing or unknown --provider (use devexpert or anthropic)\n{$usage}\n");
    exit(2);
}

try {
    $config = App\Config::load($configPath);
} catch (Throwable $e) {
    // Class only: a parse error message could quote config contents.
    fwrite(STDERR, "Could not load config file {$configPath} (" . get_class($e) . ")\n{$usage}\n");
    exit(2);
}

$provider = spike_llm_provider($config, $providerName);
$reason = spike_llm_not_run_reason($provider, $providerName);
if ($reason !== null) {
    echo $reason . "\n";
    exit(3);
}
$secrets = [$provider['api_key']];

$lines = [
    'spike-llm-tool-calling run at ' . gmdate('Y-m-d\TH:i:s\Z'),
    'PHP ' . PHP_VERSION . ', cURL ' . (curl_version()['version'] ?? '?') . ', SSL ' . (curl_version()['ssl_version'] ?? '?'),
];
$report = null;
try {
    $report = spike_llm_round_trip($provider, $providerName, 'spike_llm_curl_transport');
    array_push($lines, ...spike_llm_report_lines($report));
} catch (Throwable $e) {
    $lines[] = 'error: ' . get_class($e) . ': ' . $e->getMessage();
    $lines[] = 'RESULT: FAIL';
}
$lines = array_map(static fn (string $l): string => spike_llm_redact($l, $secrets), $lines);
echo implode("\n", $lines) . "\n";

$passed = $report !== null && spike_llm_passed($report);

if ($save) {
    $evidence = $lines;
    $evidence[] = '';
    $evidence[] = 'Request and response bodies (redacted; headers are never stored):';
    foreach ($report['requests'] ?? [] as $r) {
        $evidence[] = '';
        $evidence[] = "== request {$r['n']} body ==";
        $evidence[] = $r['request_body'];
        if (isset($r['response_body'])) {
            $evidence[] = "== response {$r['n']} body (HTTP {$r['status']}) ==";
            $evidence[] = $r['response_body'];
        }
    }
    $dir = __DIR__ . '/evidence';
    if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
        fwrite(STDERR, "Could not create {$dir}\n");
        exit(1);
    }
    $file = $dir . '/' . $providerName . '-' . gmdate('Ymd-His') . '.txt';
    $text = spike_llm_redact(implode("\n", $evidence) . "\n", $secrets);
    if (file_put_contents($file, $text) === false) {
        fwrite(STDERR, "Could not write {$file}\n");
        exit(1);
    }
    echo 'evidence saved: spikes/llm-tool-calling/evidence/' . basename($file) . "\n";
}

exit($passed ? 0 : 1);
