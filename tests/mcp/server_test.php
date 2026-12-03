<?php
// In-process tests of App\Mcp\Server (mcp-server-handshake, scenarios 2-6).

declare(strict_types=1);

use App\Mcp\Server;
use App\Mcp\ToolProvider;

/**
 * Sends one line and decodes the response as an associative array (null when silent).
 *
 * @return array<string, mixed>|null
 */
function mcp_test_call(Server $server, string $line): ?array
{
    $raw = $server->handleLine($line);
    if ($raw === null) {
        return null;
    }
    assert_true(!str_contains($raw, "\n") && !str_contains($raw, "\r"), 'Response must be a single line.');
    $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    assert_true(is_array($decoded), 'Response must be a JSON object.');
    assert_same('2.0', $decoded['jsonrpc'] ?? null, 'jsonrpc');
    assert_true(array_key_exists('id', $decoded), 'Response must carry an id.');
    assert_true(
        array_key_exists('result', $decoded) xor array_key_exists('error', $decoded),
        'Exactly one of result/error.'
    );
    return $decoded;
}

/**
 * Asserts an error response with the given code and id; returns the raw response.
 */
function mcp_test_assert_error(Server $server, string $line, int $code, string|int|null $id): string
{
    $raw = $server->handleLine($line);
    assert_true($raw !== null, "Expected an error response for {$line}.");
    $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    $messages = [
        -32700 => 'Parse error',
        -32600 => 'Invalid Request',
        -32601 => 'Method not found',
        -32602 => 'Invalid params',
        -32603 => 'Internal error',
    ];
    assert_same(
        ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $messages[$code]]],
        $decoded,
        "Input {$line}:"
    );
    return $raw;
}

function mcp_test_initialize_line(string|int $id, string $version): string
{
    return json_encode([
        'jsonrpc' => '2.0',
        'id' => $id,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => $version,
            'capabilities' => new stdClass(),
            'clientInfo' => ['name' => 'test', 'version' => '0'],
        ],
    ], JSON_THROW_ON_ERROR);
}

return [
    'initialize echoes a supported version and describes the server' => static function (): void {
        $server = new Server();
        $raw = $server->handleLine(mcp_test_initialize_line(1, '2025-06-18'));
        assert_same(
            '{"jsonrpc":"2.0","id":1,"result":{"protocolVersion":"2025-06-18",'
            . '"capabilities":{"tools":{"listChanged":false}},'
            . '"serverInfo":{"name":"hotel-maintenance","version":"0.1.0"}}}',
            $raw
        );
    },

    'initialize negotiates: supported version echoed, unknown version gets the newest' => static function (): void {
        $server = new Server();
        $old = mcp_test_call($server, mcp_test_initialize_line(1, '2024-11-05'));
        assert_same('2024-11-05', $old['result']['protocolVersion']);
        $unknown = mcp_test_call($server, mcp_test_initialize_line(2, '1999-01-01'));
        assert_same('2025-11-25', $unknown['result']['protocolVersion']);
        assert_same('2025-11-25', Server::PROTOCOL_VERSIONS[0]);
        foreach (Server::PROTOCOL_VERSIONS as $version) {
            $echoed = mcp_test_call($server, mcp_test_initialize_line(3, $version));
            assert_same($version, $echoed['result']['protocolVersion']);
        }
        $capabilities = $unknown['result']['capabilities'];
        assert_same(['tools'], array_keys($capabilities), 'No resources, prompts or logging capability.');
    },

    'ping returns an empty object, even before initialize' => static function (): void {
        $server = new Server();
        assert_same('{"jsonrpc":"2.0","id":"p-1","result":{}}', $server->handleLine('{"jsonrpc":"2.0","id":"p-1","method":"ping"}'));
        assert_same('{"jsonrpc":"2.0","id":2,"result":{}}', $server->handleLine('{"jsonrpc":"2.0","id":2,"method":"ping","params":{"x":1}}'));
    },

    'tools/list without a provider returns an empty list' => static function (): void {
        $server = new Server();
        assert_same('{"jsonrpc":"2.0","id":1,"result":{"tools":[]}}', $server->handleLine('{"jsonrpc":"2.0","id":1,"method":"tools/list"}'));
        assert_same('{"jsonrpc":"2.0","id":2,"result":{"tools":[]}}', $server->handleLine('{"jsonrpc":"2.0","id":2,"method":"tools/list","params":{"cursor":"abc"}}'));
    },

    'error codes and ids follow the rules table' => static function (): void {
        $server = new Server();
        // Rule 1: not JSON.
        mcp_test_assert_error($server, '{bad', -32700, null);
        mcp_test_assert_error($server, "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"p\xffing\"}", -32700, null);
        mcp_test_assert_error($server, str_repeat('[', 600) . str_repeat(']', 600), -32700, null);
        // Rule 2: not an object.
        mcp_test_assert_error($server, '[]', -32600, null);
        mcp_test_assert_error($server, '[{"jsonrpc":"2.0","id":1,"method":"ping"}]', -32600, null);
        mcp_test_assert_error($server, '5', -32600, null);
        mcp_test_assert_error($server, '"ping"', -32600, null);
        mcp_test_assert_error($server, 'null', -32600, null);
        // Rule 4: invalid id type.
        mcp_test_assert_error($server, '{"jsonrpc":"2.0","id":null,"method":"ping"}', -32600, null);
        mcp_test_assert_error($server, '{"jsonrpc":"2.0","id":1.5,"method":"ping"}', -32600, null);
        mcp_test_assert_error($server, '{"jsonrpc":"2.0","id":true,"method":"ping"}', -32600, null);
        mcp_test_assert_error($server, '{"jsonrpc":"2.0","id":{},"method":"ping"}', -32600, null);
        mcp_test_assert_error($server, '{"jsonrpc":"2.0","id":[1],"method":"ping"}', -32600, null);
        // Rule 5: envelope, with the id echoed when valid.
        mcp_test_assert_error($server, '{"jsonrpc":"1.0","id":1,"method":"ping"}', -32600, 1);
        mcp_test_assert_error($server, '{"id":"7","method":"ping"}', -32600, '7');
        mcp_test_assert_error($server, '{"jsonrpc":"2.0","id":1}', -32600, 1);
        mcp_test_assert_error($server, '{"jsonrpc":"2.0","id":1,"method":5}', -32600, 1);
        // Rule 7: unknown methods, including the ones this slice does not support.
        mcp_test_assert_error($server, '{"jsonrpc":"2.0","id":1,"method":"nope"}', -32601, 1);
        // tools/call exists since mcp-read-tools: without a provider every tool is unknown (-32602).
        mcp_test_assert_error($server, '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"x"}}', -32602, 1);
        mcp_test_assert_error($server, '{"jsonrpc":"2.0","id":1,"method":"resources/list"}', -32601, 1);
        mcp_test_assert_error($server, '{"jsonrpc":"2.0","id":1,"method":"prompts/list"}', -32601, 1);
        mcp_test_assert_error($server, '{"jsonrpc":"2.0","id":1,"method":"nope","params":5}', -32601, 1);
        // Rule 8: invalid params.
        mcp_test_assert_error($server, '{"jsonrpc":"2.0","id":1,"method":"initialize"}', -32602, 1);
        mcp_test_assert_error($server, '{"jsonrpc":"2.0","id":1,"method":"initialize","params":[]}', -32602, 1);
        mcp_test_assert_error($server, '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{}}', -32602, 1);
        mcp_test_assert_error($server, '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":5}}', -32602, 1);
        mcp_test_assert_error($server, '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":""}}', -32602, 1);
        mcp_test_assert_error($server, '{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{"cursor":5}}', -32602, 1);
        mcp_test_assert_error($server, '{"jsonrpc":"2.0","id":1,"method":"ping","params":[1]}', -32602, 1);
        mcp_test_assert_error($server, '{"jsonrpc":"2.0","id":1,"method":"ping","params":"x"}', -32602, 1);
    },

    'id type is preserved in results and errors' => static function (): void {
        $server = new Server();
        assert_same('{"jsonrpc":"2.0","id":"7","result":{}}', $server->handleLine('{"jsonrpc":"2.0","id":"7","method":"ping"}'));
        assert_same('{"jsonrpc":"2.0","id":7,"result":{}}', $server->handleLine('{"jsonrpc":"2.0","id":7,"method":"ping"}'));
        $raw = mcp_test_assert_error($server, '{"jsonrpc":"2.0","id":"7","method":"nope"}', -32601, '7');
        assert_contains('"id":"7"', $raw);
        $raw = mcp_test_assert_error($server, '{"jsonrpc":"2.0","id":7,"method":"nope"}', -32601, 7);
        assert_contains('"id":7,', $raw);
    },

    'notifications and client responses are silent' => static function (): void {
        $server = new Server();
        assert_same(null, $server->handleLine('{"jsonrpc":"2.0","method":"notifications/initialized"}'));
        assert_same(null, $server->handleLine('{"jsonrpc":"2.0","method":"notifications/cancelled","params":{"requestId":1}}'));
        assert_same(null, $server->handleLine('{"jsonrpc":"2.0","method":"notifications/whatever"}'));
        assert_same(null, $server->handleLine('{"jsonrpc":"2.0","method":"notifications/initialized","params":5}'));
        assert_same(null, $server->handleLine('{"jsonrpc":"2.0","method":"ping"}'));
        assert_same(null, $server->handleLine('{"jsonrpc":"2.0","id":3,"result":{}}'));
        assert_same(null, $server->handleLine('{"jsonrpc":"2.0","id":3,"error":{"code":-1,"message":"x"}}'));
        assert_same(null, $server->handle(json_decode('{"jsonrpc":"2.0","method":"notifications/initialized"}')));
    },

    'handle() takes a decoded message and returns the response array' => static function (): void {
        $server = new Server();
        $response = $server->handle(json_decode('{"jsonrpc":"2.0","id":9,"method":"ping"}'));
        assert_same('2.0', $response['jsonrpc']);
        assert_same(9, $response['id']);
        assert_true($response['result'] instanceof stdClass);
        assert_same(-32600, $server->handle([])['error']['code']);
    },

    'a ToolProvider supplies the tools/list definitions unchanged' => static function (): void {
        $definition = [
            'name' => 'fake_tool',
            'description' => 'Herramienta de prueba con acentos: ubicación',
            'inputSchema' => ['type' => 'object', 'properties' => new stdClass()],
            'annotations' => ['readOnlyHint' => true],
        ];
        $provider = new class ($definition) implements ToolProvider {
            public function __construct(private array $definition)
            {
            }

            public function listTools(): array
            {
                return [$this->definition];
            }

            public function callTool(string $name, array $arguments): ?array
            {
                return null;
            }
        };
        $server = new Server($provider);
        $raw = $server->handleLine('{"jsonrpc":"2.0","id":1,"method":"tools/list"}');
        assert_same(
            '{"jsonrpc":"2.0","id":1,"result":{"tools":[{"name":"fake_tool",'
            . '"description":"Herramienta de prueba con acentos: ubicación",'
            . '"inputSchema":{"type":"object","properties":{}},"annotations":{"readOnlyHint":true}}]}}',
            $raw
        );
    },

    'a throwing provider yields -32603 without details and one log line' => static function (): void {
        $provider = new class implements ToolProvider {
            public function listTools(): array
            {
                throw new RuntimeException('secret detail');
            }

            public function callTool(string $name, array $arguments): ?array
            {
                return null;
            }
        };
        $lines = [];
        $server = new Server($provider, static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        $raw = mcp_test_assert_error($server, '{"jsonrpc":"2.0","id":4,"method":"tools/list","params":{"cursor":"c"}}', -32603, 4);
        assert_true(!str_contains($raw, 'secret detail'), 'No details in the response.');
        assert_same(1, count($lines), 'Exactly one log line.');
        assert_true(str_starts_with($lines[0], 'MCP tools/list: RuntimeException: secret detail at '), 'Log line: ' . $lines[0]);
        assert_true(!str_contains($lines[0], '"cursor"'), 'Params are never logged.');
    },

    'a provider returning a non-list or unencodable data yields -32603' => static function (): void {
        $make = static fn (array $tools): ToolProvider => new class ($tools) implements ToolProvider {
            public function __construct(private array $tools)
            {
            }

            public function listTools(): array
            {
                return $this->tools;
            }

            public function callTool(string $name, array $arguments): ?array
            {
                return null;
            }
        };
        $lines = [];
        $log = static function (string $line) use (&$lines): void {
            $lines[] = $line;
        };
        $server = new Server($make(['a' => ['name' => 'x']]), $log);
        mcp_test_assert_error($server, '{"jsonrpc":"2.0","id":1,"method":"tools/list"}', -32603, 1);
        $server = new Server($make([['name' => "bad \xff utf8"]]), $log);
        mcp_test_assert_error($server, '{"jsonrpc":"2.0","id":"e","method":"tools/list"}', -32603, 'e');
        assert_same(2, count($lines));
        assert_true(str_starts_with($lines[0], 'MCP tools/list: UnexpectedValueException: '), $lines[0]);
        assert_true(str_starts_with($lines[1], 'MCP tools/list: JsonException: '), $lines[1]);
    },

    'without a logger an internal error is still answered' => static function (): void {
        $provider = new class implements ToolProvider {
            public function listTools(): array
            {
                throw new LogicException('boom');
            }

            public function callTool(string $name, array $arguments): ?array
            {
                return null;
            }
        };
        mcp_test_assert_error(new Server($provider), '{"jsonrpc":"2.0","id":1,"method":"tools/list"}', -32603, 1);
    },

    'src/Mcp and src/Tools perform no I/O (recursive scan)' => static function (): void {
        $forbidden = '/\b(echo|print|printf|print_r|var_dump|fwrite|fputs|fopen|fread|fgets|readfile|file_get_contents'
            . '|STDOUT|STDERR|STDIN|error_log|file_put_contents|exit|die)\b|php:\/\/|header\(/';
        foreach (['src/Mcp' => 2, 'src/Tools' => 6] as $dir => $minimum) {
            $files = [];
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APP_ROOT . '/' . $dir, FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }
            assert_true(count($files) >= $minimum, "Expected at least {$minimum} PHP files under {$dir}/, got " . count($files) . '.');
            foreach ($files as $file) {
                $source = (string) file_get_contents($file);
                if (preg_match($forbidden, $source, $match) === 1) {
                    $relative = str_replace('\\', '/', substr($file, strlen(APP_ROOT) + 1));
                    throw new TestFailure("{$relative} contains forbidden I/O token '{$match[0]}'.");
                }
            }
        }
    },

    'tools/call: bad params and unknown tools are -32602, with and without a provider' => static function (): void {
        $calls = new ArrayObject();
        $provider = new class ($calls) implements ToolProvider {
            public function __construct(private ArrayObject $calls)
            {
            }

            public function listTools(): array
            {
                return [];
            }

            public function callTool(string $name, array $arguments): ?array
            {
                $this->calls[] = [$name, $arguments];
                return $name === 'known' ? ['isError' => false, 'data' => ['ok' => true]] : null;
            }
        };
        foreach ([new Server(), new Server($provider)] as $server) {
            foreach ([
                '{"jsonrpc":"2.0","id":1,"method":"tools/call"}',
                '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":[]}',
                '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{}}',
                '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":5}}',
                '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":""}}',
                '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":null}}',
                '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"known","arguments":[]}}',
                '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"known","arguments":"x"}}',
                '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"known","arguments":null}}',
                '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"nope"}}',
            ] as $line) {
                mcp_test_assert_error($server, $line, -32602, 1);
            }
        }
        assert_same([['nope', []]], $calls->getArrayCopy(), 'Only the well-formed unknown call reached the provider:');
        // Absent arguments = [], arguments converted shallowly, _meta ignored; works before initialize.
        $raw = (new Server($provider))->handleLine('{"jsonrpc":"2.0","id":"c","method":"tools/call","params":{"name":"known","_meta":{"progressToken":1},"arguments":{"a":{"b":1}}}}');
        assert_same('{"jsonrpc":"2.0","id":"c","result":{"content":[{"type":"text","text":"{\"ok\":true}"}],"structuredContent":{"ok":true},"isError":false}}', $raw);
        assert_true($calls[1][1]['a'] instanceof stdClass, 'Nested argument objects stay stdClass (shallow conversion).');
    },

    'tools/call: a tool error and a tool failure are isError results; other throwables stay -32603' => static function (): void {
        $provider = new class implements ToolProvider {
            public function listTools(): array
            {
                return [];
            }

            public function callTool(string $name, array $arguments): ?array
            {
                return match ($name) {
                    'bad_args' => ['isError' => true, 'message' => 'Bad "arg".'],
                    'boom' => throw new RuntimeException("secret detail\nline 2"),
                    'unencodable' => ['isError' => false, 'data' => ['x' => "bad \xff utf8"]],
                    'malformed' => ['isError' => false, 'data' => 'not an array'],
                    'empty' => ['isError' => false, 'data' => []],
                    default => null,
                };
            }
        };
        $lines = [];
        $server = new Server($provider, static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        assert_same(
            '{"jsonrpc":"2.0","id":1,"result":{"content":[{"type":"text","text":"Bad \"arg\"."}],"isError":true}}',
            $server->handleLine('{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"bad_args","arguments":{"level":"3"}}}')
        );
        assert_same([], $lines, 'A tool error is not logged.');

        $raw = $server->handleLine('{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"boom","arguments":{"secret_arg":"v"}}}');
        assert_same('{"jsonrpc":"2.0","id":2,"result":{"content":[{"type":"text","text":"Tool execution failed."}],"isError":true}}', $raw);
        assert_same(1, count($lines), 'Exactly one log line for a tool failure.');
        assert_true(str_starts_with($lines[0], 'MCP tools/call boom: RuntimeException: secret detail line 2 at '), 'Log line: ' . $lines[0]);
        assert_true(!str_contains($lines[0], 'secret_arg'), 'Arguments are never logged.');

        mcp_test_assert_error($server, '{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"unencodable"}}', -32603, 3);
        mcp_test_assert_error($server, '{"jsonrpc":"2.0","id":4,"method":"tools/call","params":{"name":"malformed"}}', -32603, 4);
        assert_same(3, count($lines), 'Throwables outside callTool() keep rule 9 with one log line each.');
        assert_true(str_starts_with($lines[1], 'MCP tools/call: JsonException: '), $lines[1]);
        assert_true(str_starts_with($lines[2], 'MCP tools/call: UnexpectedValueException: '), $lines[2]);

        assert_same(
            '{"jsonrpc":"2.0","id":5,"result":{"content":[{"type":"text","text":"{}"}],"structuredContent":{},"isError":false}}',
            $server->handleLine('{"jsonrpc":"2.0","id":5,"method":"tools/call","params":{"name":"empty"}}'),
            'An empty payload is still an object:'
        );
    },
];
