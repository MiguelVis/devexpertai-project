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

$tests = [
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

            // The six read tools (mcp-read-tools, mcp-work-order-tools and its 2026-12-06 repair); listing them
            // loads no config and opens no connection.
            $list = mcp_stdio_test_decode($lines[2]);
            assert_same(3, $list['id']);
            assert_same(
                ['list_locations', 'list_typologies', 'list_assignable_users', 'list_location_types', 'list_work_orders', 'get_work_order'],
                array_column($list['result']['tools'] ?? [], 'name'),
                'tools/list names:'
            );
            foreach ($list['result']['tools'] as $tool) {
                assert_same(['readOnlyHint' => true], $tool['annotations'], "{$tool['name']} annotations:");
            }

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
        assert_contains('App\Tools\ToolRegistry::fromDefaultConfig()', $source, 'The transport serves the read tools:');
    },
];

$skipReason = test_db_skip_reason();
if ($skipReason !== null) {
    echo "SKIP tests/mcp/stdio_test.php (live tests): {$skipReason}\n";
    return $tests;
}

$tests += [
    'stdio (live, mcp-read-tools Scenario 6, mcp-work-order-tools Scenario 8): tools/call over stdio from another directory returns the fixture payloads (leaves the baseline schema)' => static function (): void {
        $pdo = test_db_connect();
        $secrets = tool_fixture_apply($pdo) + tool_fixture_work_orders($pdo);
        $expected = tool_fixture_expected();
        $cwd = sys_get_temp_dir();
        $child = stdio_child_start([PHP_BINARY, APP_ROOT . '/mcp/server.php'], $cwd);
        $pid = $child['pid'];
        try {
            $requests = [
                '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"stdio-test","version":"0"}}}',
                '{"jsonrpc":"2.0","method":"notifications/initialized"}',
                '{"jsonrpc":"2.0","id":2,"method":"tools/list"}',
                '{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"list_typologies","arguments":{"level":3}}}',
                '{"jsonrpc":"2.0","id":4,"method":"tools/call","params":{"name":"list_assignable_users"}}',
                '{"jsonrpc":"2.0","id":5,"method":"tools/call","params":{"name":"list_typologies","arguments":{"level":"3"}}}',
                '{"jsonrpc":"2.0","id":6,"method":"tools/call","params":{"name":"nope","arguments":{}}}',
                '{"jsonrpc":"2.0","id":7,"method":"tools/call","params":{"name":"list_work_orders","arguments":{"priority":"HIGH","limit":2}}}',
                '{"jsonrpc":"2.0","id":8,"method":"tools/call","params":{"name":"get_work_order","arguments":{"id":999999}}}',
                '{"jsonrpc":"2.0","id":9,"method":"tools/call","params":{"name":"list_work_orders","arguments":{"status":"pending"}}}',
                '{"jsonrpc":"2.0","id":10,"method":"tools/call","params":{"name":"list_location_types"}}',
            ];
            foreach ($requests as $request) {
                stdio_child_send($child, $request . "\n", 5.0);
            }
            $lines = [];
            for ($i = 0; $i < 10; $i++) {
                $lines[] = stdio_child_read_line($child, 10.0);
            }
            $decoded = array_map('mcp_stdio_test_decode', $lines);
            assert_same([1, 2, 3, 4, 5, 6, 7, 8, 9, 10], array_column($decoded, 'id'), 'one response per request, in order:');

            $tools = $decoded[1]['result']['tools'];
            assert_same(['list_locations', 'list_typologies', 'list_assignable_users', 'list_location_types', 'list_work_orders', 'get_work_order'], array_column($tools, 'name'), 'tools/list:');
            foreach ($tools as $tool) {
                assert_same(['readOnlyHint' => true], $tool['annotations'], "{$tool['name']} annotations:");
            }

            foreach ([2 => 'level3_all', 3 => 'users'] as $index => $label) {
                $result = $decoded[$index]['result'];
                assert_same(false, $result['isError'], "{$label} isError:");
                assert_same($expected[$label], $result['structuredContent'], "{$label} structuredContent:");
                assert_same($expected[$label], json_decode($result['content'][0]['text'], true), "{$label} text:");
            }
            assert_same(
                '{"jsonrpc":"2.0","id":5,"result":{"content":[{"type":"text","text":"\"level\" is required and must be the integer 1, 2 or 3."}],"isError":true}}',
                $lines[4],
                'argument error:'
            );
            assert_same('{"jsonrpc":"2.0","id":6,"error":{"code":-32602,"message":"Invalid params"}}', $lines[5], 'unknown tool:');

            $page = $decoded[6]['result'];
            assert_same(false, $page['isError'], 'list_work_orders isError:');
            assert_same([104, 102], array_column($page['structuredContent']['work_orders'], 'id'), 'list_work_orders ids:');
            assert_same([3, 2, 0, true], [$page['structuredContent']['total'], $page['structuredContent']['limit'], $page['structuredContent']['offset'], $page['structuredContent']['has_more']], 'list_work_orders total/limit/offset/has_more:');
            assert_same($page['structuredContent'], json_decode($page['content'][0]['text'], true), 'list_work_orders text:');
            assert_same(
                ['content' => [['type' => 'text', 'text' => App\Tools\WorkOrderTools::WORK_ORDER_NOT_FOUND]], 'isError' => true],
                $decoded[7]['result'],
                'get_work_order unknown id:'
            );
            assert_same(
                ['content' => [['type' => 'text', 'text' => App\Tools\WorkOrderTools::invalidStatusMessage()]], 'isError' => true],
                $decoded[8]['result'],
                'list_work_orders bad status:'
            );
            // R6 (repair 2026-12-06): list_location_types without "arguments".
            $types = $decoded[9]['result'];
            assert_same(false, $types['isError'], 'list_location_types isError:');
            assert_same($expected['location_types'], $types['structuredContent'], 'list_location_types structuredContent:');
            assert_same($expected['location_types'], json_decode($types['content'][0]['text'], true), 'list_location_types text:');

            foreach ($lines as $line) {
                assert_true(!str_contains($line, '$2y$'), 'No password hash in any line.');
                assert_true(!str_contains($line, $secrets['token_hash']), 'No token hash in any line.');
                foreach ($secrets['usernames'] as $username) {
                    assert_true(!str_contains($line, $username), 'No fixture username in any line.');
                }
            }
            assert_same('', $child['buffer'], 'No extra STDOUT bytes.');

            $stop = stdio_child_stop($child, 2.0);
            assert_same(0, $stop['exit'], 'Exit code on STDIN EOF.');
            assert_same(false, $stop['terminated'], 'The server must exit by itself on EOF.');
            assert_same('', $stop['leftover'], 'No further STDOUT bytes after EOF.');
            assert_same('', $stop['stderr'], 'No diagnostics expected on STDERR.');
        } finally {
            stdio_child_stop($child, 2.0);
            test_db_apply_sql_file($pdo, APP_ROOT . '/db/schema.sql');
        }
        assert_same(false, stdio_child_pid_running($pid), "php.exe PID {$pid} must be gone.");
    },
];

return $tests;
