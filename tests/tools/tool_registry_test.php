<?php
// Tests of App\Tools\ToolRegistry, the catalog read tools and MCP tools/call (feature mcp-read-tools).
// Connection-free tests always run (connect closures count their calls or throw). Live tests run
// only against the disposable hm_* database named in config/config.php (db.name), use the
// test-owned fixture of tests/lib/tool_fixture.php (never the seed), and the last one re-applies
// db/schema.sql so the database is left with only the fixed statuses/priorities rows.

declare(strict_types=1);

use App\Catalog\LocationCatalog;
use App\Catalog\TypologyCatalog;
use App\Catalog\UserCatalog;
use App\Mcp\Server;
use App\Tools\CatalogTools;
use App\Tools\Tool;
use App\Tools\ToolRegistry;
use App\Tools\ToolResult;
use App\Tools\UnknownToolException;

$toolNames = ['list_locations', 'list_typologies', 'list_assignable_users'];

/** Registry whose connect closure only counts calls (it must never run in connection-free tests). */
$countingRegistry = static function (): array {
    $counter = new ArrayObject(['connects' => 0]);
    $registry = ToolRegistry::catalog(static function () use ($counter): PDO {
        $counter['connects']++;
        throw new RuntimeException('connect must not be called');
    });
    return [$registry, $counter];
};

/** Sends tools/call through a Server around $registry; returns [decoded response, raw line, log lines]. */
$serverCall = static function (ToolRegistry $registry, string $name, ?array $arguments, string|int $id = 1): array {
    $log = new ArrayObject();
    $server = new Server($registry, static function (string $line) use ($log): void {
        $log[] = $line;
    });
    $params = ['name' => $name];
    if ($arguments !== null) {
        $params['arguments'] = (object) $arguments;
    }
    $line = json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call', 'params' => $params], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    $raw = $server->handleLine($line);
    assert_true(is_string($raw), 'tools/call answered:');
    $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    return [$decoded, $raw, $log->getArrayCopy()];
};

/** Runs PHP code in a fresh process (array-form proc_open, stderr discarded); returns its STDOUT. */
$runPhp = static function (string $code): string {
    $outPath = tempnam(sys_get_temp_dir(), 'trg');
    if ($outPath === false) {
        throw new RuntimeException('Could not create a temporary file');
    }
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $process = proc_open([PHP_BINARY, '-r', $code], [0 => ['file', $null, 'r'], 1 => ['file', $outPath, 'w'], 2 => ['file', $null, 'w']], $pipes);
    if (!is_resource($process)) {
        @unlink($outPath);
        throw new RuntimeException('Could not start php');
    }
    try {
        $deadline = microtime(true) + 10.0;
        while (microtime(true) < $deadline && proc_get_status($process)['running']) {
            usleep(20_000);
        }
        if (proc_get_status($process)['running']) {
            proc_terminate($process);
        }
    } finally {
        proc_close($process);
        $output = (string) file_get_contents($outPath);
        @unlink($outPath);
    }
    return $output;
};

/** Every argument-error case of the contract: [tool, arguments as JSON object text, expected message]. */
$argumentErrors = [
    ['list_locations', '{"x":1}', CatalogTools::NO_ARGUMENTS],
    ['list_locations', '{"level":1}', CatalogTools::NO_ARGUMENTS],
    ['list_locations', '{"a":null}', CatalogTools::NO_ARGUMENTS],
    ['list_assignable_users', '{"x":1}', CatalogTools::NO_ARGUMENTS],
    ['list_assignable_users', '{"1":true}', CatalogTools::NO_ARGUMENTS],
    ['list_typologies', '{"level":1,"x":1}', CatalogTools::UNKNOWN_TYPOLOGY_ARGUMENT],
    ['list_typologies', '{"level":"x","parent":2}', CatalogTools::UNKNOWN_TYPOLOGY_ARGUMENT],
    ['list_typologies', '{"1":1,"level":1}', CatalogTools::UNKNOWN_TYPOLOGY_ARGUMENT],
    ['list_typologies', '{"Level":1}', CatalogTools::UNKNOWN_TYPOLOGY_ARGUMENT],
    ['list_typologies', '{}', CatalogTools::INVALID_LEVEL],
    ['list_typologies', '{"level":"3"}', CatalogTools::INVALID_LEVEL],
    ['list_typologies', '{"level":3.0}', CatalogTools::INVALID_LEVEL],
    ['list_typologies', '{"level":true}', CatalogTools::INVALID_LEVEL],
    ['list_typologies', '{"level":null}', CatalogTools::INVALID_LEVEL],
    ['list_typologies', '{"level":0}', CatalogTools::INVALID_LEVEL],
    ['list_typologies', '{"level":4}', CatalogTools::INVALID_LEVEL],
    ['list_typologies', '{"level":-1}', CatalogTools::INVALID_LEVEL],
    ['list_typologies', '{"level":[3]}', CatalogTools::INVALID_LEVEL],
    ['list_typologies', '{"level":{"v":3}}', CatalogTools::INVALID_LEVEL],
    ['list_typologies', '{"parent_id":4}', CatalogTools::INVALID_LEVEL],
    ['list_typologies', '{"level":"x","parent_id":"y"}', CatalogTools::INVALID_LEVEL],
    ['list_typologies', '{"level":2,"parent_id":null}', CatalogTools::INVALID_PARENT_ID],
    ['list_typologies', '{"level":2,"parent_id":"4"}', CatalogTools::INVALID_PARENT_ID],
    ['list_typologies', '{"level":3,"parent_id":0}', CatalogTools::INVALID_PARENT_ID],
    ['list_typologies', '{"level":3,"parent_id":-4}', CatalogTools::INVALID_PARENT_ID],
    ['list_typologies', '{"level":3,"parent_id":4.0}', CatalogTools::INVALID_PARENT_ID],
    ['list_typologies', '{"level":3,"parent_id":true}', CatalogTools::INVALID_PARENT_ID],
    ['list_typologies', '{"level":3,"parent_id":[4]}', CatalogTools::INVALID_PARENT_ID],
    ['list_typologies', '{"level":1,"parent_id":"x"}', CatalogTools::INVALID_PARENT_ID],
    ['list_typologies', '{"level":1,"parent_id":2}', CatalogTools::LEVEL1_WITH_PARENT],
];

/** Files under $dir (relative to APP_ROOT), recursively, PHP only. @return list<string> */
$phpFiles = static function (string $dir): array {
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APP_ROOT . '/' . $dir, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $files[] = $file->getPathname();
        }
    }
    sort($files);
    return $files;
};

$tests = [
    'Scenario 1: listTools() is exactly the three read tools in order, readOnlyHint true, pinned schemas; nothing connects' => function () use ($countingRegistry, $toolNames): void {
        [$registry, $counter] = $countingRegistry();
        $definitions = $registry->listTools();
        assert_true(array_is_list($definitions), 'a list:');
        assert_same($toolNames, array_column($definitions, 'name'), 'names and order:');
        $noArguments = '{"type":"object","properties":{},"additionalProperties":false}';
        foreach ($definitions as $definition) {
            $name = $definition['name'];
            assert_same(['name', 'description', 'inputSchema', 'annotations'], array_keys($definition), "{$name} keys:");
            assert_same(['readOnlyHint' => true], $definition['annotations'], "{$name} annotations:");
            assert_true(is_string($definition['description']) && strlen($definition['description']) > 40, "{$name} description:");
            assert_contains('id', $definition['description'], "{$name} description mentions ids:");
            assert_same(false, $definition['inputSchema']['additionalProperties'] ?? null, "{$name} additionalProperties:");
            $json = json_encode($definition['inputSchema'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if ($name === 'list_typologies') {
                assert_same(
                    '{"type":"object","properties":{"level":{"type":"integer","enum":[1,2,3]},"parent_id":{"type":"integer","minimum":1}},"required":["level"],"additionalProperties":false}',
                    $json,
                    'list_typologies inputSchema:'
                );
            } else {
                assert_same($noArguments, $json, "{$name} inputSchema:");
            }
        }
        $raw = json_encode($definitions, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        assert_same(2, substr_count($raw, '"properties":{}'), 'two no-argument tools encode "properties":{}:');
        assert_same(0, $counter['connects'], 'no connection:');
    },

    'Scenario 1: tools() and prefillTools() are the same three Tool objects, all for prefill; the constructor is private' => function () use ($countingRegistry, $toolNames): void {
        [$registry, $counter] = $countingRegistry();
        $tools = $registry->tools();
        assert_same($toolNames, array_map(static fn (Tool $t): string => $t->name, $tools), 'tools():');
        foreach ($tools as $tool) {
            assert_same(true, $tool->forPrefill, "{$tool->name} forPrefill:");
        }
        assert_same($toolNames, array_map(static fn (Tool $t): string => $t->name, $registry->prefillTools()), 'prefillTools():');
        assert_true(array_is_list($registry->prefillTools()), 'prefillTools() is a list:');
        $constructor = (new ReflectionClass(ToolRegistry::class))->getConstructor();
        assert_true($constructor !== null && $constructor->isPrivate(), 'private constructor:');
        assert_true((new ReflectionClass(ToolRegistry::class))->isFinal(), 'final class:');
        assert_true((new ReflectionClass(Tool::class))->isReadOnly(), 'Tool is readonly:');
        assert_true((new ReflectionClass(ToolResult::class))->isReadOnly(), 'ToolResult is readonly:');
        assert_same(0, $counter['connects'], 'no connection:');
    },

    'Scenario 1 (fresh process): fromDefaultConfig() + listTools() + tools/list load neither config nor Connection' => function () use ($runPhp): void {
        // fromDefaultConfig() is ToolRegistry::all() since mcp-work-order-tools: the six tools (the three
        // catalog tools, list_location_types and the two work-order tools; repair 2026-12-06).
        $toolNames = ['list_locations', 'list_typologies', 'list_assignable_users', 'list_location_types', 'list_work_orders', 'get_work_order'];
        $code = 'require ' . var_export(APP_ROOT . '/src/bootstrap.php', true) . ';'
            . '$r = App\\Tools\\ToolRegistry::fromDefaultConfig();'
            . '$names = array_column($r->listTools(), "name");'
            . '$s = new App\\Mcp\\Server($r);'
            . '$list = json_decode($s->handleLine(\'{"jsonrpc":"2.0","id":1,"method":"tools/list"}\'), true);'
            . '$inc = array_map(static fn ($f) => strtolower(str_replace("\\\\", "/", $f)), get_included_files());'
            . '$cfg = strtolower(str_replace("\\\\", "/", APP_ROOT . "/config/config.php"));'
            . 'echo json_encode(["names" => $names, "listed" => array_column($list["result"]["tools"], "name"),'
            . ' "config_file" => in_array($cfg, $inc, true), "config_class" => class_exists("App\\\\Config", false),'
            . ' "connection_class" => class_exists("App\\\\Db\\\\Connection", false)]);';
        $result = json_decode($runPhp($code), true);
        assert_same(
            ['names' => $toolNames, 'listed' => $toolNames, 'config_file' => false, 'config_class' => false, 'connection_class' => false],
            $result,
            'fresh process state:'
        );
    },

    'Scenario 4: every argument error is a ToolResult error (call) and an isError result (tools/call) with the exact message; nothing connects' => function () use ($countingRegistry, $serverCall, $argumentErrors): void {
        [$registry, $counter] = $countingRegistry();
        foreach ($argumentErrors as [$tool, $json, $message]) {
            $arguments = get_object_vars(json_decode($json, false, 512, JSON_THROW_ON_ERROR));
            $result = $registry->call($tool, $arguments);
            assert_same([true, [], $message], [$result->isError, $result->data, $result->message], "call {$tool} {$json}:");
            assert_same(['isError' => true, 'message' => $message], $registry->callTool($tool, $arguments), "callTool {$tool} {$json}:");

            $server = new Server($registry);
            $raw = $server->handleLine('{"jsonrpc":"2.0","id":7,"method":"tools/call","params":{"name":"' . $tool . '","arguments":' . $json . '}}');
            assert_same(
                ['jsonrpc' => '2.0', 'id' => 7, 'result' => ['content' => [['type' => 'text', 'text' => $message]], 'isError' => true]],
                json_decode((string) $raw, true),
                "tools/call {$tool} {$json}:"
            );
        }
        // Absent arguments on list_typologies is the missing-level error, not a protocol error.
        [$decoded] = $serverCall($registry, 'list_typologies', null);
        assert_same(['content' => [['type' => 'text', 'text' => CatalogTools::INVALID_LEVEL]], 'isError' => true], $decoded['result'], 'absent arguments:');
        assert_same(0, $counter['connects'], 'no connection for any argument error:');
    },

    'Scenario 5: unknown tools throw UnknownToolException (call), null (callTool) and -32602 (tools/call)' => function () use ($countingRegistry): void {
        [$registry, $counter] = $countingRegistry();
        foreach (['nope', '', 'LIST_LOCATIONS', 'list_locations ', 'delete_work_order'] as $name) {
            assert_throws(static fn () => $registry->call($name, []), UnknownToolException::class, "call {$name}:");
            assert_same(null, $registry->callTool($name, []), "callTool {$name}:");
        }
        $server = new Server($registry);
        assert_same(
            '{"jsonrpc":"2.0","id":1,"error":{"code":-32602,"message":"Invalid params"}}',
            $server->handleLine('{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"nope","arguments":{}}}')
        );
        foreach (['{}', '{"name":5}', '{"name":"list_locations","arguments":[]}'] as $params) {
            assert_same(
                '{"jsonrpc":"2.0","id":2,"error":{"code":-32602,"message":"Invalid params"}}',
                $server->handleLine('{"jsonrpc":"2.0","id":2,"method":"tools/call","params":' . $params . '}'),
                "params {$params}:"
            );
        }
        assert_same(
            '{"jsonrpc":"2.0","id":3,"error":{"code":-32602,"message":"Invalid params"}}',
            $server->handleLine('{"jsonrpc":"2.0","id":3,"method":"tools/call"}'),
            'no params:'
        );
        assert_same(0, $counter['connects'], 'no connection:');
    },

    'Scenario 5: a failing connection propagates from call() and is "Tool execution failed." with one log line in tools/call' => function () use ($serverCall): void {
        $failure = new RuntimeException('db down: secret detail');
        $registry = ToolRegistry::catalog(static function () use ($failure): PDO {
            throw $failure;
        });
        foreach (['list_locations' => [], 'list_typologies' => ['level' => 3], 'list_assignable_users' => []] as $name => $arguments) {
            $thrown = assert_throws(static fn () => $registry->call($name, $arguments), RuntimeException::class, "call {$name}:");
            assert_true($thrown === $failure, "{$name}: the same throwable, unchanged:");

            [$decoded, $raw, $log] = $serverCall($registry, $name, $arguments, 'f');
            assert_same(
                ['jsonrpc' => '2.0', 'id' => 'f', 'result' => ['content' => [['type' => 'text', 'text' => 'Tool execution failed.']], 'isError' => true]],
                $decoded,
                "{$name} response:"
            );
            assert_true(!str_contains($raw, 'secret') && !str_contains($raw, 'RuntimeException'), "{$name}: no details in the response:");
            assert_same(1, count($log), "{$name}: exactly one log line:");
            assert_true(str_starts_with($log[0], "MCP tools/call {$name}: RuntimeException: db down: secret detail at "), "{$name} log: {$log[0]}");
        }
    },

    'Scenario 5: fromDefaultConfig() with a broken config is a tool failure, not a protocol error' => function () use ($serverCall): void {
        // The real config may be valid; prove the lazy path by pointing the closure at a missing file.
        $registry = ToolRegistry::catalog(static function (): PDO {
            return App\Db\Connection::fromConfig(App\Config::load(APP_ROOT . '/config/does-not-exist.php')['db'] ?? []);
        });
        [$decoded, $raw, $log] = $serverCall($registry, 'list_locations', []);
        assert_same(true, $decoded['result']['isError'] ?? null, 'isError:');
        assert_true(!str_contains($raw, 'does-not-exist'), 'no path in the response:');
        assert_same(1, count($log), 'one log line:');
    },

    'TypologyCatalog::fromConfig: the new parent-less methods connect only when called' => function (): void {
        $catalog = TypologyCatalog::fromConfig(['db' => ['name' => '']]);
        assert_throws(static fn () => $catalog->allLevel2Typologies(), RuntimeException::class, 'allLevel2 connects on call:');
        assert_throws(static fn () => $catalog->allLevel3Typologies(), RuntimeException::class, 'allLevel3 connects on call:');
    },

    'TypologyCatalog parent-less queries: explicit columns, JOINs, ordered by id' => function (): void {
        $code = (string) file_get_contents(APP_ROOT . '/src/Catalog/TypologyCatalog.php');
        assert_contains('FROM level2_typologies t2 JOIN level1_typologies t1 ON t1.id = t2.level1_typology_id', $code, 'L2 join:');
        assert_contains('ORDER BY t2.id', $code, 'L2 order:');
        assert_contains('JOIN level2_typologies t2 ON t2.id = t3.level2_typology_id', $code, 'L3 -> L2 join:');
        assert_contains('JOIN level1_typologies t1 ON t1.id = t2.level1_typology_id', $code, 'L2 -> L1 join:');
        assert_contains('JOIN priorities p ON p.id = t3.default_priority_id', $code, 'L3 priority join:');
        assert_contains('ORDER BY t3.id', $code, 'L3 order:');
        assert_true(preg_match('/ORDER BY\s+(t\d?\.)?name/i', $code) !== 1, 'never ordered by name:');
    },

    'Scenario 7: no write or DDL keyword under src/Tools, src/Mcp, mcp; no SQL at all under src/Tools' => function () use ($phpFiles): void {
        $files = array_merge($phpFiles('src/Tools'), $phpFiles('src/Mcp'), $phpFiles('mcp'));
        assert_true(count($files) >= 9, 'files scanned: ' . count($files));
        foreach ($files as $file) {
            $relative = str_replace('\\', '/', substr($file, strlen(APP_ROOT) + 1));
            $code = (string) file_get_contents($file);
            if (preg_match('/\b(INSERT|UPDATE|DELETE|REPLACE|DROP|ALTER|TRUNCATE|CREATE)\b/i', $code, $match) === 1) {
                throw new TestFailure("{$relative} contains the write/DDL keyword '{$match[0]}'.");
            }
        }
        foreach ($phpFiles('src/Tools') as $file) {
            $code = (string) file_get_contents($file);
            foreach (['/\bSELECT\b/i', '/->query\s*\(/', '/->prepare\s*\(/', '/->exec\s*\(/', '/\bstatic\s+\$/', '/\bstatic\s+(private|public|protected)\s+\$/'] as $pattern) {
                assert_true(preg_match($pattern, $code) !== 1, basename($file) . " matches {$pattern}:");
            }
        }
    },
];

$skipReason = test_db_skip_reason();
if ($skipReason !== null) {
    echo "SKIP tests/tools/tool_registry_test.php (live tests): {$skipReason}\n";
    return $tests;
}

$liveRegistry = static fn (): ToolRegistry => ToolRegistry::catalog(static fn (): PDO => test_db_connect());

/** @return array<string, int> table => row count */
$rowCounts = static function (PDO $pdo): array {
    $counts = [];
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $counts[(string) $table] = (int) $pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn();
    }
    ksort($counts);
    return $counts;
};

/** [tool, arguments, expected label] for every successful call on the fixture. */
$successCases = [
    ['list_locations', [], 'locations'],
    ['list_typologies', ['level' => 1], 'level1'],
    ['list_typologies', ['level' => 2], 'level2_all'],
    ['list_typologies', ['level' => 3], 'level3_all'],
    ['list_typologies', ['level' => 2, 'parent_id' => 2], 'level2_of_2'],
    ['list_typologies', ['parent_id' => 7, 'level' => 2], 'level2_of_7'],
    ['list_typologies', ['level' => 2, 'parent_id' => 99], 'empty'],
    ['list_typologies', ['level' => 3, 'parent_id' => 4], 'level3_of_4'],
    ['list_typologies', ['level' => 3, 'parent_id' => 11], 'level3_of_11'],
    ['list_typologies', ['level' => 3, 'parent_id' => 6], 'empty'],
    ['list_typologies', ['level' => 3, 'parent_id' => 999999], 'empty'],
    ['list_assignable_users', [], 'users'],
];

$tests += [
    'Scenarios 2-3: every tool payload equals the fixture and the catalog classes, via call() and tools/call; row counts unchanged; no secrets' => function () use ($liveRegistry, $serverCall, $rowCounts, $successCases): void {
        $pdo = test_db_connect();
        $secrets = tool_fixture_apply($pdo);
        $expected = tool_fixture_expected();
        $before = $rowCounts($pdo);
        $registry = $liveRegistry();

        foreach ($successCases as [$name, $arguments, $label]) {
            $tag = $name . ' ' . json_encode($arguments);
            $result = $registry->call($name, $arguments);
            assert_same([false, ''], [$result->isError, $result->message], "{$tag} ok:");
            assert_same($expected[$label], $result->data, "{$tag} call():");

            [$decoded, $raw, $log] = $serverCall($registry, $name, $arguments);
            $text = $decoded['result']['content'][0]['text'] ?? null;
            assert_same(['content', 'structuredContent', 'isError'], array_keys($decoded['result']), "{$tag} result keys:");
            assert_same(false, $decoded['result']['isError'], "{$tag} isError:");
            assert_same([['type' => 'text', 'text' => $text]], $decoded['result']['content'], "{$tag} content:");
            assert_same($expected[$label], json_decode((string) $text, true), "{$tag} text payload:");
            assert_same($expected[$label], $decoded['result']['structuredContent'], "{$tag} structuredContent:");
            assert_same([], $log, "{$tag} nothing logged:");
            assert_true(!str_contains($raw, '\\u00'), "{$tag} unicode unescaped:");
            foreach (array_merge($secrets['usernames'], $secrets['hashes'], ['$2y$', 'password', 'username']) as $secret) {
                assert_true(!str_contains($raw, $secret), "{$tag}: no username, hash or credential key in the response");
            }
        }
        assert_contains('"typologies":[]', $serverCall($registry, 'list_typologies', ['level' => 3, 'parent_id' => 6])[1], 'empty list stays a JSON array:');

        // The payloads are the catalog classes' own results.
        $connect = static fn (): PDO => test_db_connect();
        $locations = new LocationCatalog($connect);
        $typologies = new TypologyCatalog($connect);
        $users = new UserCatalog($connect);
        assert_same(['locations' => $locations->locations()], $registry->call('list_locations', [])->data, 'LocationCatalog::locations:');
        assert_same(['typologies' => $typologies->level1Typologies()], $registry->call('list_typologies', ['level' => 1])->data, 'level1Typologies:');
        assert_same(['typologies' => $typologies->allLevel2Typologies()], $registry->call('list_typologies', ['level' => 2])->data, 'allLevel2Typologies:');
        assert_same(['typologies' => $typologies->allLevel3Typologies()], $registry->call('list_typologies', ['level' => 3])->data, 'allLevel3Typologies:');
        assert_same(['typologies' => $typologies->level2Typologies(2)], $registry->call('list_typologies', ['level' => 2, 'parent_id' => 2])->data, 'level2Typologies:');
        assert_same(['typologies' => $typologies->level3Typologies(4)], $registry->call('list_typologies', ['level' => 3, 'parent_id' => 4])->data, 'level3Typologies:');
        assert_same(['users' => $users->assignableUsers()], $registry->call('list_assignable_users', [])->data, 'UserCatalog::assignableUsers:');

        assert_same($before, $rowCounts($pdo), 'row counts unchanged:');
    },

    'Scenario 3: level 3 without parent_id returns all 4 fixture rows (ids 12, 20, 25, 30) with L2/L1 names and the priority JOIN' => function () use ($liveRegistry): void {
        tool_fixture_apply(test_db_connect());
        $registry = $liveRegistry();
        $level3 = $registry->call('list_typologies', ['level' => 3])->data['typologies'];
        assert_same([12, 20, 25, 30], array_column($level3, 'id'), 'L3 ids in id order (not name order):');
        assert_same(
            ['id', 'name', 'level2_typology_id', 'level2_typology_name', 'level1_typology_id', 'level1_typology_name', 'default_priority'],
            array_keys($level3[0]),
            'L3 key order:'
        );
        assert_same([4, 6, 11], array_column($registry->call('list_typologies', ['level' => 2])->data['typologies'], 'id'), 'all 3 L2, id order:');
        assert_same([2, 7], array_column($registry->call('list_typologies', ['level' => 1])->data['typologies'], 'id'), 'both L1:');
        // The JOIN, not a literal: renaming a priority shows up in the result.
        test_db_connect()->exec("UPDATE level3_typologies SET default_priority_id = 1 WHERE id = 30");
        $fuga = $registry->call('list_typologies', ['level' => 3])->data['typologies'][3];
        assert_same(['code' => 'LOW', 'name' => 'Baja'], $fuga['default_priority'], 'priority follows the row:');
    },

    'fromDefaultConfig() reads the configured disposable database lazily (leaves the baseline schema)' => function (): void {
        $pdo = test_db_connect();
        tool_fixture_apply($pdo);
        try {
            $registry = ToolRegistry::fromDefaultConfig();
            assert_same(tool_fixture_expected()['users'], $registry->call('list_assignable_users', [])->data, 'users via config:');
            assert_same(tool_fixture_expected()['level3_all'], $registry->call('list_typologies', ['level' => 3])->data, 'L3 via config:');
        } finally {
            test_db_apply_sql_file($pdo, APP_ROOT . '/db/schema.sql');
        }
        assert_same(0, (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(), 'schema re-applied:');
    },
];

return $tests;
