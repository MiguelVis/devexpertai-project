<?php
// Spike (spike-stdio-subprocess-windows): CLI demo.
// Usage: php spikes/stdio-subprocess/run.php [--transport=pipe|socket]
// Starts child.php, exchanges 3 NDJSON request/response pairs, stops the child and
// checks with tasklist that its PID is gone. Exits 0 only if everything matched.
// Throwaway spike code: never served, never used by app code.

declare(strict_types=1);

require_once __DIR__ . '/client.php';

$transport = 'pipe';
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--transport=')) {
        $transport = substr($arg, strlen('--transport='));
    } else {
        fwrite(STDERR, "Unknown argument: {$arg}\nUsage: php run.php [--transport=pipe|socket]\n");
        exit(2);
    }
}
if ($transport !== 'pipe' && $transport !== 'socket') {
    fwrite(STDERR, "Unknown transport '{$transport}' (use pipe or socket)\n");
    exit(2);
}

echo 'PHP ' . PHP_VERSION . ' (' . PHP_OS_FAMILY . "), transport: {$transport}\n";

$requests = [
    ['id' => 1, 'method' => 'echo', 'params' => ['text' => 'hola']],
    ['id' => 2, 'method' => 'echo', 'params' => ['text' => 'ñandú en la 214']],
    ['id' => 3, 'method' => 'echo', 'params' => ['text' => 'fuga de agua en el baño', 'n' => 3]],
];

$ok = true;
$pid = 0;
$exitCode = null;
$started = microtime(true);
$child = spike_stdio_start($transport);
try {
    $pid = $child['pid'];
    echo "child pid: {$pid}\n";
    foreach ($requests as $request) {
        $t0 = microtime(true);
        $response = spike_stdio_request($child, $request, 5.0);
        $ms = (int) round((microtime(true) - $t0) * 1000);
        $encodedRequest = json_encode($request, JSON_UNESCAPED_UNICODE);
        $encodedResponse = json_encode($response, JSON_UNESCAPED_UNICODE);
        echo "> {$encodedRequest}\n";
        echo "< {$encodedResponse} ({$ms} ms)\n";
        $matches = ($response['id'] ?? null) === $request['id']
            && ($response['result'] ?? null) === $request['params'];
        if (!$matches) {
            echo "  MISMATCH for id {$request['id']}\n";
            $ok = false;
        }
    }
} catch (Throwable $e) {
    echo 'ERROR: ' . $e->getMessage() . "\n";
    $ok = false;
} finally {
    $exitCode = spike_stdio_stop($child);
}

$gone = !spike_stdio_pid_running($pid);
$totalMs = (int) round((microtime(true) - $started) * 1000);
echo "child exit code: {$exitCode}\n";
echo "child {$pid} gone: " . ($gone ? 'yes' : 'no') . "\n";
echo "total: {$totalMs} ms\n";

exit($ok && $gone && $exitCode === 0 ? 0 : 1);
