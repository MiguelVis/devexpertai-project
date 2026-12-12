<?php
// Keeps the spike-stdio-subprocess-windows findings reproducible from ./init.sh:
// scenarios 1-5 for both transports (pipe, socket) plus the run.php demo itself.
// Every child is stopped in finally and its PID must be gone (tasklist).

declare(strict_types=1);

require_once APP_ROOT . '/spikes/stdio-subprocess/client.php';

/**
 * Runs run.php as a subprocess with a deadline; stdout goes to a temp file, never a pipe
 * read with a blocking call.
 *
 * @return array{exit: int, output: string}
 */
function spike_test_run_demo(string $transport, float $timeoutSeconds = 15.0): array
{
    $outPath = tempnam(sys_get_temp_dir(), 'spk');
    if ($outPath === false) {
        throw new RuntimeException('Could not create a temporary file');
    }
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $process = proc_open(
        [PHP_BINARY, APP_ROOT . '/spikes/stdio-subprocess/run.php', "--transport={$transport}"],
        [0 => ['file', $null, 'r'], 1 => ['file', $outPath, 'w'], 2 => ['file', $outPath, 'a']],
        $pipes
    );
    if (!is_resource($process)) {
        @unlink($outPath);
        throw new RuntimeException('Could not start run.php');
    }
    $exit = null;
    try {
        $deadline = microtime(true) + $timeoutSeconds;
        while (microtime(true) < $deadline) {
            $status = proc_get_status($process);
            if ($status['running'] === false) {
                $exit = (int) $status['exitcode'];
                break;
            }
            usleep(20_000);
        }
        if ($exit === null) {
            proc_terminate($process);
        }
    } finally {
        $closed = proc_close($process);
        $output = (string) file_get_contents($outPath);
        @unlink($outPath);
    }
    if ($exit === null) {
        throw new TestFailure("run.php --transport={$transport} did not finish within {$timeoutSeconds} s (close code {$closed}). Output: {$output}");
    }
    return ['exit' => $exit, 'output' => $output];
}

$tests = [];

foreach (['pipe', 'socket'] as $transport) {
    $tests["{$transport}: three NDJSON round-trips, then a clean exit 0 and no leftover process"] =
        function () use ($transport): void {
            $child = spike_stdio_start($transport);
            $pid = $child['pid'];
            try {
                assert_true($pid > 0, 'PID:');
                assert_true(spike_stdio_pid_running($pid), "child {$pid} should be listed by tasklist while running.");
                $texts = ['hola', 'ñandú en la 214', 'fuga de agua en el baño'];
                foreach ($texts as $i => $text) {
                    $id = $i + 1;
                    $response = spike_stdio_request($child, ['id' => $id, 'method' => 'echo', 'params' => ['text' => $text]], 5.0);
                    assert_same($id, $response['id'] ?? null, "id {$id}:");
                    assert_same(['text' => $text], $response['result'] ?? null, "id {$id} result:");
                }
                assert_same('', $child['buffer'], 'No bytes left over after three responses.');
            } finally {
                $code = spike_stdio_stop($child);
            }
            assert_same(0, $code, 'Exit code after closing stdin:');
            assert_same(false, spike_stdio_pid_running($pid), "child {$pid} still running.");
        };

    $tests["{$transport}: responses are byte-identical UTF-8 without carriage returns"] =
        function () use ($transport): void {
            $child = spike_stdio_start($transport);
            $pid = $child['pid'];
            try {
                $line = json_encode(['id' => 7, 'method' => 'echo', 'params' => ['text' => 'ñandú en la 214']], JSON_UNESCAPED_UNICODE) . "\n";
                $deadline = microtime(true) + 5.0;
                spike_stdio_write($child, $line, $deadline, 5.0);
                $raw = spike_stdio_read_line($child, $deadline, 5.0);
                assert_same('{"id":7,"result":{"text":"ñandú en la 214"}}', $raw, 'Raw response line:');
                assert_same(false, str_contains($raw . $child['buffer'], "\r"), 'Response contains \\r.');
            } finally {
                spike_stdio_stop($child);
            }
            assert_same(false, spike_stdio_pid_running($pid), "child {$pid} still running.");
        };

    $tests["{$transport}: a hung child times out after about 1 s and is terminated"] =
        function () use ($transport): void {
            $child = spike_stdio_start($transport);
            $pid = $child['pid'];
            try {
                $t0 = microtime(true);
                $e = assert_throws(
                    fn () => spike_stdio_request($child, ['id' => 1, 'method' => 'sleep', 'params' => ['seconds' => 30]], 1.0),
                    RuntimeException::class
                );
                $elapsed = microtime(true) - $t0;
                assert_contains('timeout after 1', $e->getMessage());
                assert_true($elapsed >= 0.95 && $elapsed < 2.0, sprintf('Timeout took %.3f s.', $elapsed));
            } finally {
                $stopStart = microtime(true);
                $code = spike_stdio_stop($child, 0.3);
                $stopSeconds = microtime(true) - $stopStart;
            }
            // proc_close() waits for the child: without proc_terminate the stop would take ~30 s.
            assert_true($stopSeconds < 2.0, sprintf('Stopping the hung child took %.3f s.', $stopSeconds));
            assert_true($code !== 0, "Forced stop should not report exit code 0, got {$code}.");
            assert_same(false, spike_stdio_pid_running($pid), "hung child {$pid} still running.");
        };

    $tests["{$transport}: a child that dies is reported as EOF with its exit code"] =
        function () use ($transport): void {
            $child = spike_stdio_start($transport);
            $pid = $child['pid'];
            try {
                $t0 = microtime(true);
                $e = assert_throws(
                    fn () => spike_stdio_request($child, ['id' => 1, 'method' => 'exit', 'params' => ['code' => 3]], 5.0),
                    RuntimeException::class
                );
                $elapsed = microtime(true) - $t0;
                assert_contains('child exited', $e->getMessage());
                assert_true($elapsed < 2.0, sprintf('EOF detection took %.3f s.', $elapsed));
            } finally {
                $code = spike_stdio_stop($child);
            }
            assert_same(3, $code, 'Exit code of the dead child:');
            assert_same(false, spike_stdio_pid_running($pid), "dead child {$pid} still listed.");
        };

    $tests["{$transport}: 256 KiB request and response lines do not deadlock"] =
        function () use ($transport): void {
            $child = spike_stdio_start($transport);
            $pid = $child['pid'];
            try {
                $payload = str_repeat('0123456789abcdeñ', 16 * 1024); // 17 bytes x 16384 = 278,528 bytes
                assert_true(strlen($payload) >= 256 * 1024, 'Payload size:');
                $response = spike_stdio_request($child, ['id' => 1, 'method' => 'echo', 'params' => ['text' => $payload]], 5.0);
                assert_same(1, $response['id'] ?? null);
                $echoed = $response['result']['text'] ?? '';
                assert_same(strlen($payload), strlen($echoed), 'Echoed length:');
                assert_same(md5($payload), md5($echoed), 'Echoed content hash:');

                $bytes = 512 * 1024;
                $big = spike_stdio_request($child, ['id' => 2, 'method' => 'big', 'params' => ['bytes' => $bytes]], 5.0);
                assert_same(2, $big['id'] ?? null);
                assert_same(str_repeat('b', $bytes), $big['result'] ?? null, 'big result:');

                $after = spike_stdio_request($child, ['id' => 3, 'method' => 'echo', 'params' => ['ok' => true]], 5.0);
                assert_same(['id' => 3, 'result' => ['ok' => true]], $after, 'Request after the large ones:');
            } finally {
                $code = spike_stdio_stop($child);
            }
            assert_same(0, $code, 'Exit code:');
            assert_same(false, spike_stdio_pid_running($pid), "child {$pid} still running.");
        };

    $tests["{$transport}: the parent passes an environment variable to the child"] =
        function () use ($transport): void {
            $child = spike_stdio_start($transport, ['SPIKE_TOKEN' => 'spike-dummy']);
            $pid = $child['pid'];
            try {
                $response = spike_stdio_request($child, ['id' => 1, 'method' => 'env', 'params' => ['name' => 'SPIKE_TOKEN']], 5.0);
                assert_same(['name' => 'SPIKE_TOKEN', 'present' => true, 'value' => 'spike-dummy'], $response['result'] ?? null);
                $root = spike_stdio_request($child, ['id' => 2, 'method' => 'env', 'params' => ['name' => 'PATH']], 5.0);
                assert_same(true, $root['result']['present'] ?? null, 'Parent environment (PATH) kept:');
            } finally {
                spike_stdio_stop($child);
            }
            assert_same(false, spike_stdio_pid_running($pid), "child {$pid} still running.");
        };

    $tests["{$transport}: run.php demo exits 0 and reports the child gone"] =
        function () use ($transport): void {
            $result = spike_test_run_demo($transport);
            assert_same(0, $result['exit'], 'run.php exit code. Output: ' . $result['output']);
            assert_true(preg_match('/^child (\d+) gone: yes$/m', $result['output'], $m) === 1, 'Missing "gone: yes" line. Output: ' . $result['output']);
            assert_same(3, preg_match_all('/^< \{"id":\d,"result":/m', $result['output']), 'Three response lines:');
            assert_contains('ñandú en la 214', $result['output']);
            assert_same(false, spike_stdio_pid_running((int) $m[1]), "demo child {$m[1]} still running.");
        };
}

return $tests;
