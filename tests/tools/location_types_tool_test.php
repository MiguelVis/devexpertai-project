<?php
// Tests of the read-only tool list_location_types (feature mcp-work-order-tools, repair round
// 2026-12-06, scenarios R1, R3, R4 and R5; R2 and R6 live in work_order_tools_test.php,
// prefill_agent_test.php and stdio_test.php). The tool is for MCP clients only and reuses
// LocationCatalog::locationTypes() unchanged. Connection-free tests always run (connect closures
// count their calls and throw). Live tests run only against the disposable hm_* database named in
// config/config.php (db.name); the last one re-applies db/schema.sql.

declare(strict_types=1);

use App\Catalog\LocationCatalog;
use App\Mcp\Server;
use App\Tools\CatalogTools;
use App\Tools\Tool;
use App\Tools\ToolRegistry;

$ltSixNames = ['list_locations', 'list_typologies', 'list_assignable_users', 'list_location_types', 'list_work_orders', 'get_work_order'];

/** ToolRegistry::all() whose connect closure only counts calls (it must never run in connection-free tests). */
$ltCountingRegistry = static function (): array {
    $counter = new ArrayObject(['connects' => 0]);
    $registry = ToolRegistry::all(static function () use ($counter): PDO {
        $counter['connects']++;
        throw new RuntimeException('connect must not be called');
    });
    return [$registry, $counter];
};

/**
 * Sends one tools/call line through a Server. $argumentsJson null omits the "arguments" key.
 * Returns [decoded, raw line, log lines].
 */
$ltServerCall = static function (ToolRegistry $registry, ?string $argumentsJson): array {
    $log = new ArrayObject();
    $server = new Server($registry, static function (string $line) use ($log): void {
        $log[] = $line;
    });
    $params = '{"name":"list_location_types"' . ($argumentsJson === null ? '' : ',"arguments":' . $argumentsJson) . '}';
    $raw = $server->handleLine('{"jsonrpc":"2.0","id":7,"method":"tools/call","params":' . $params . '}');
    assert_true(is_string($raw), 'tools/call answered:');
    return [json_decode($raw, true, 512, JSON_THROW_ON_ERROR), $raw, $log->getArrayCopy()];
};

$tests = [
    'R1: all() and fromDefaultConfig() list six tools in order with readOnlyHint; list_location_types schema and description pinned; nothing connects' => function () use ($ltCountingRegistry, $ltSixNames): void {
        [$registry, $counter] = $ltCountingRegistry();
        foreach (['all()' => $registry, 'fromDefaultConfig()' => ToolRegistry::fromDefaultConfig()] as $label => $r) {
            $definitions = $r->listTools();
            assert_same($ltSixNames, array_column($definitions, 'name'), "{$label} names:");
            foreach ($definitions as $definition) {
                assert_same(['readOnlyHint' => true], $definition['annotations'], "{$label} {$definition['name']} annotations:");
            }
            $byName = array_column($definitions, null, 'name');
            $types = $byName['list_location_types'];
            assert_same(
                '{"type":"object","properties":{},"additionalProperties":false}',
                json_encode($types['inputSchema'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                "{$label} list_location_types inputSchema:"
            );
            foreach (['id', 'location_type_id', 'list_work_orders'] as $needle) {
                assert_contains($needle, $types['description'], "{$label} list_location_types description:");
            }
            assert_contains('list_location_types', $byName['list_work_orders']['description'], "{$label} list_work_orders description:");
            assert_contains(
                'list_location_types',
                $byName['list_work_orders']['inputSchema']['properties']['location_type_id']['description'],
                "{$label} location_type_id property description:"
            );
        }
        assert_same(0, $counter['connects'], 'no connection:');
    },

    'R2: list_location_types has forPrefill false; prefillTools(), catalog() and CatalogTools::tools() stay the three catalog tools' => function () use ($ltCountingRegistry): void {
        [$registry, $counter] = $ltCountingRegistry();
        $names = static fn (array $tools): array => array_map(static fn (Tool $t): string => $t->name, $tools);
        $catalogNames = ['list_locations', 'list_typologies', 'list_assignable_users'];
        $byName = array_column(array_map(static fn (Tool $t): array => ['name' => $t->name, 'tool' => $t], $registry->tools()), 'tool', 'name');
        assert_same(false, $byName['list_location_types']->forPrefill, 'list_location_types forPrefill:');
        assert_same($catalogNames, $names($registry->prefillTools()), 'all() prefillTools():');
        assert_same($catalogNames, $names(ToolRegistry::fromDefaultConfig()->prefillTools()), 'fromDefaultConfig() prefillTools():');
        $noConnect = static fn (): PDO => throw new RuntimeException('no');
        assert_same($catalogNames, $names(ToolRegistry::catalog($noConnect)->tools()), 'catalog():');
        $locations = new LocationCatalog($noConnect);
        assert_same($catalogNames, $names(CatalogTools::tools(
            $locations,
            new App\Catalog\TypologyCatalog($noConnect),
            new App\Catalog\UserCatalog($noConnect),
        )), 'CatalogTools::tools():');
        assert_same(['list_location_types'], $names(CatalogTools::mcpOnlyTools($locations)), 'CatalogTools::mcpOnlyTools():');
        assert_same(0, $counter['connects'], 'no connection:');
    },

    'R3: any argument is the no-arguments tool error via call() and tools/call; nothing connects or is logged' => function () use ($ltCountingRegistry, $ltServerCall): void {
        [$registry, $counter] = $ltCountingRegistry();
        assert_same('This tool takes no arguments.', CatalogTools::NO_ARGUMENTS);
        foreach (['{"x":1}', '{"1":true}', '{"location_type_id":1}', '{"limit":5}'] as $json) {
            $result = $registry->call('list_location_types', json_decode($json, true, 512, JSON_THROW_ON_ERROR));
            assert_same([true, [], CatalogTools::NO_ARGUMENTS], [$result->isError, $result->data, $result->message], "call {$json}:");
            [$decoded, , $log] = $ltServerCall($registry, $json);
            assert_same(
                ['jsonrpc' => '2.0', 'id' => 7, 'result' => ['content' => [['type' => 'text', 'text' => CatalogTools::NO_ARGUMENTS]], 'isError' => true]],
                $decoded,
                "tools/call {$json}:"
            );
            assert_same([], $log, "{$json}: nothing logged:");
        }
        assert_same(0, $counter['connects'], 'no connection for any argument error:');
    },

    'R7 (source check): list_location_types calls LocationCatalog::locationTypes() and is registered from mcpOnlyTools() in all()' => function (): void {
        $tools = (string) file_get_contents(APP_ROOT . '/src/Tools/CatalogTools.php');
        assert_contains("'location_types' => \$locations->locationTypes()", $tools, 'handler uses locationTypes():');
        $registry = (string) file_get_contents(APP_ROOT . '/src/Tools/ToolRegistry.php');
        assert_contains('...CatalogTools::mcpOnlyTools($locations)', $registry, 'all() registers mcpOnlyTools():');
    },
];

$skipReason = test_db_skip_reason();
if ($skipReason !== null) {
    echo "SKIP tests/tools/location_types_tool_test.php (live tests): {$skipReason}\n";
    return $tests;
}

$ltLiveRegistry = static fn (): ToolRegistry => ToolRegistry::all(static fn (): PDO => test_db_connect());

/** @return array<string, int> table => row count */
$ltRowCounts = static function (PDO $pdo): array {
    $counts = [];
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $counts[(string) $table] = (int) $pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn();
    }
    ksort($counts);
    return $counts;
};

$tests += [
    'R4: fixture: list_location_types returns the two types ordered by id via call() and tools/call (with and without arguments); equals locationTypes(); no secrets; row counts unchanged; empty table gives []' => function () use ($ltLiveRegistry, $ltServerCall, $ltRowCounts): void {
        $pdo = test_db_connect();
        $secrets = tool_fixture_apply($pdo) + tool_fixture_work_orders($pdo);
        $before = $ltRowCounts($pdo);
        $registry = $ltLiveRegistry();
        $expected = ['location_types' => [['id' => 2, 'name' => 'Tipo A'], ['id' => 5, 'name' => 'Tipo B']]];
        assert_same($expected, tool_fixture_expected()['location_types'], 'fixture expectation:');

        $result = $registry->call('list_location_types', []);
        assert_same([false, ''], [$result->isError, $result->message], 'call ok:');
        assert_same($expected, $result->data, 'call payload:');
        assert_same(['location_types' => (new LocationCatalog(static fn (): PDO => test_db_connect()))->locationTypes()], $result->data, '= locationTypes():');

        $forbidden = array_merge($secrets['usernames'], $secrets['hashes'], [$secrets['token_hash'], '$2y$', 'username', 'password', '"token']);
        foreach (['no arguments key' => null, '{}' => '{}'] as $label => $json) {
            [$decoded, $raw, $log] = $ltServerCall($registry, $json);
            assert_same(['content', 'structuredContent', 'isError'], array_keys($decoded['result']), "{$label} result keys:");
            assert_same(false, $decoded['result']['isError'], "{$label} isError:");
            assert_same($expected, $decoded['result']['structuredContent'], "{$label} structuredContent:");
            assert_same($expected, json_decode($decoded['result']['content'][0]['text'], true), "{$label} text:");
            assert_same([], $log, "{$label} nothing logged:");
            foreach ($forbidden as $secret) {
                assert_true(!str_contains($raw, $secret), "{$label}: no username, hash, token or credential key in the response");
            }
        }
        assert_same($before, $ltRowCounts($pdo), 'row counts unchanged:');

        test_db_apply_sql_file($pdo, APP_ROOT . '/db/schema.sql');
        $empty = $registry->call('list_location_types', []);
        assert_same(['location_types' => []], $empty->data, 'empty table:');
        [, $raw] = $ltServerCall($registry, '{}');
        assert_contains('\"location_types\":[]', $raw, 'empty list stays a JSON array (text):');
        assert_contains('"structuredContent":{"location_types":[]}', $raw, 'empty list stays a JSON array (structuredContent):');
    },

    'R5: seed data (db/schema.sql + db/seed.sql): the three seed location types, no seed username; list_work_orders location_type_id 1 gives total 0 (leaves the baseline schema)' => function () use ($ltLiveRegistry, $ltServerCall): void {
        $pdo = test_db_connect();
        try {
            test_db_apply_sql_file($pdo, APP_ROOT . '/db/schema.sql');
            test_db_apply_sql_file($pdo, APP_ROOT . '/db/seed.sql');
            $registry = $ltLiveRegistry();
            $expected = ['location_types' => [
                ['id' => 1, 'name' => 'Habitación'],
                ['id' => 2, 'name' => 'Zona común'],
                ['id' => 3, 'name' => 'Establecimiento'],
            ]];
            $result = $registry->call('list_location_types', []);
            assert_same(false, $result->isError, 'seed call ok:');
            assert_same($expected, $result->data, 'seed payload:');
            assert_same(['location_types' => (new LocationCatalog(static fn (): PDO => test_db_connect()))->locationTypes()], $result->data, 'seed = locationTypes():');

            [$decoded, $raw] = $ltServerCall($registry, null);
            assert_same($expected, $decoded['result']['structuredContent'], 'seed tools/call structuredContent:');
            $usernames = $pdo->query('SELECT username FROM users')->fetchAll(PDO::FETCH_COLUMN);
            assert_true(count($usernames) > 0, 'the seed has users:');
            foreach ($usernames as $username) {
                assert_true(!str_contains($raw, (string) $username), 'no seed username in the response');
            }
            foreach (['username', 'password', 'token'] as $key) {
                assert_true(!str_contains($raw, $key), "no {$key} key in the response");
            }

            $page = $registry->call('list_work_orders', ['location_type_id' => 1]);
            assert_same(false, $page->isError, 'list_work_orders location_type_id 1 ok:');
            assert_same([[], 0, false], [$page->data['work_orders'], $page->data['total'], $page->data['has_more']], 'seed has no work orders:');
        } finally {
            test_db_apply_sql_file($pdo, APP_ROOT . '/db/schema.sql');
        }
        assert_same(0, (int) $pdo->query('SELECT COUNT(*) FROM location_types')->fetchColumn(), 'schema re-applied:');
    },
];

return $tests;
