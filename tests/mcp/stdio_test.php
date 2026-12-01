<?php
// CLI test of the stdio transport mcp/server.php (mcp-server-handshake, scenario 1).
// Follows the proc_open rules in CONSTRAINTS.md via tests/lib/stdio_child.php:
// socket descriptors, a deadline on every read and write, stop in finally.

declare(strict_types=1);

/**
 * Decodes one STDOUT line and checks the JSON-RPC response envelope.
 *
 * @return array<string, mixed>
 */
function mcp_stdio_test_decode(string $line): array
{
    assert_true(!str_contains($line, "\r"), 'STDOUT line must not contain \r: ' . test_export($line));
    $decoded = json_decode($line, true);
    assert_true(is_array($decoded), 'STDOUT line is not a JSON object: ' . test_export($line));
    assert_same('2.0', $decoded['jsonrpc'] ?? null, 'jsonrpc');
    assert_true(array_key_exists('id', $decoded), 'Missing id: ' . $line);
    assert_true(
        array_key_exists('result', $decoded) xor array_key_exists('error', $decoded),
        'Exactly one of result/error: ' . $line
    );
    return $decoded;
}

return [
    'stdio: handshake from another working directory, only JSON-RPC on STDOUT, clean exit 0' => static function (): void {
        $cwd = sys_get_temp_dir();
        assert_true(realpath($cwd) !== realpath(APP_ROOT), 'The test must run the server from another directory.');

        $child = stdio_child_start([PHP_BINARY, APP_ROOT . '/mcp/server.php'], $cwd);
        $pid = $child['pid'];
        try {
            $initialize = json_encode([
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'initialize',
                'params' => [
                    'protocolVersion' => '2025-06-18',
                    'capabilities' => new stdClass(),
                    'clientInfo' => ['name' => 'stdio-test', 'version' => '0'],
                ],
            ], JSON_THROW_ON_ERROR);

            stdio_child_send($child, $initialize . "\n", 5.0);
            stdio_child_send($child, '{"jsonrpc":"2.0","method":"notifications/initialized"}' . "\n", 5.0);
            stdio_child_send($child, "\n   \n", 5.0); // blank and whitespace-only lines are skipped
            stdio_child_send($child, '{"jsonrpc":"2.0","id":"p-2","method":"ping"}' . "\r\n", 5.0);
            stdio_child_send($child, '{"jsonrpc":"2.0","id":3,"method":"tools/list"}' . "\n", 5.0);
            stdio_child_send($child, "{bad\n", 5.0);
            stdio_child_send($child, '{"jsonrpc":"2.0","id":5,"method":"no/such-method"}' . "\n", 5.0);

            $lines = [];
            for ($i = 0; $i < 5; $i++) {
                $lines[] = stdio_child_read_line($child, 5.0);
            }

            $init = mcp_stdio_test_decode($lines[0]);
            assert_same(1, $init['id']);
            assert_same('2025-06-18', $init['result']['protocolVersion'] ?? null);
            assert_same('hotel-maintenance', $init['result']['serverInfo']['name'] ?? null);
            assert_contains('"capabilities":{"tools":{"listChanged":false}}', $lines[0]);

            // The notification produced no output: the next line answers the ping.
            mcp_stdio_test_decode($lines[1]);
            assert_same('{"jsonrpc":"2.0","id":"p-2","result":{}}', $lines[1]);

            mcp_stdio_test_decode($lines[2]);
            assert_same('{"jsonrpc":"2.0","id":3,"result":{"tools":[]}}', $lines[2]);

            mcp_stdio_test_decode($lines[3]);
            assert_same('{"jsonrpc":"2.0","id":null,"error":{"code":-32700,"message":"Parse error"}}', $lines[3]);

            mcp_stdio_test_decode($lines[4]);
            assert_same('{"jsonrpc":"2.0","id":5,"error":{"code":-32601,"message":"Method not found"}}', $lines[4]);

            assert_same('', $child['buffer'], 'No extra STDOUT bytes after the five responses.');

            $started = microtime(true);
            $stop = stdio_child_stop($child, 2.0);
            $elapsed = microtime(true) - $started;
            assert_same(0, $stop['exit'], 'Exit code on STDIN EOF.');
            assert_same(false, $stop['terminated'], 'The server must exit by itself on EOF.');
            assert_same('', $stop['leftover'], 'No further STDOUT bytes after EOF.');
            assert_same('', $stop['stderr'], 'No diagnostics expected on STDERR.');
            assert_true($elapsed < 2.0, sprintf('Stop took %.2f s.', $elapsed));
        } finally {
            stdio_child_stop($child, 2.0);
        }
        assert_same(false, stdio_child_pid_running($pid), "php.exe PID {$pid} must be gone.");
    },

    'stdio: the transport prints nothing but JSON-RPC (source scan)' => static function (): void {
        $source = (string) file_get_contents(APP_ROOT . '/mcp/server.php');
        $forbidden = '/\b(echo|print|printf|print_r|var_dump|var_export|error_log)\b|\?>/';
        if (preg_match($forbidden, $source, $match) === 1) {
            throw new TestFailure("mcp/server.php contains forbidden output token '{$match[0]}'.");
        }
        assert_contains("require __DIR__ . '/../src/bootstrap.php'", $source, 'Bootstrap must be script-relative.');
        assert_true(substr_count($source, 'fwrite(STDOUT') === 1, 'Exactly one STDOUT write (the response line).');
    },
];
