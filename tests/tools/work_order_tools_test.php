<?php
// Tests of the work-order read tools list_work_orders and get_work_order, ToolRegistry::all() and
// WorkOrderCatalog::workOrderPage() (feature mcp-work-order-tools). Connection-free tests always
// run (connect closures count their calls and throw). Live tests run only against the disposable
// hm_* database named in config/config.php (db.name), use the test-owned fixture of
// tests/lib/tool_fixture.php (never the seed), and the last one re-applies db/schema.sql.

declare(strict_types=1);

use App\Catalog\WorkOrderCatalog;
use App\Catalog\WorkOrderListCriteria;
use App\Mcp\Server;
use App\Tools\Tool;
use App\Tools\ToolRegistry;
use App\Tools\WorkOrderTools;

$allNames = ['list_locations', 'list_typologies', 'list_assignable_users', 'list_location_types', 'list_work_orders', 'get_work_order'];
$catalogNames = ['list_locations', 'list_typologies', 'list_assignable_users'];

/** ToolRegistry::all() whose connect closure only counts calls (it must never run in connection-free tests). */
$wotCountingRegistry = static function (): array {
    $counter = new ArrayObject(['connects' => 0]);
    $registry = ToolRegistry::all(static function () use ($counter): PDO {
        $counter['connects']++;
        throw new RuntimeException('connect must not be called');
    });
    return [$registry, $counter];
};

/** Sends tools/call with the raw JSON arguments text through a Server; returns [decoded, raw line, log lines]. */
$wotServerCall = static function (ToolRegistry $registry, string $name, string $argumentsJson): array {
    $log = new ArrayObject();
    $server = new Server($registry, static function (string $line) use ($log): void {
        $log[] = $line;
    });
    $raw = $server->handleLine('{"jsonrpc":"2.0","id":9,"method":"tools/call","params":{"name":"' . $name . '","arguments":' . $argumentsJson . '}}');
    assert_true(is_string($raw), 'tools/call answered:');
    return [json_decode($raw, true, 512, JSON_THROW_ON_ERROR), $raw, $log->getArrayCopy()];
};

/** The input schema with every property description removed (each must be a non-empty string). */
$wotStripDescriptions = static function (array $schema, string $label): array {
    foreach ($schema['properties'] as $key => $property) {
        assert_true(is_string($property['description'] ?? null) && $property['description'] !== '', "{$label} {$key} has a description:");
        unset($schema['properties'][$key]['description']);
    }
    return $schema;
};

/** The codes of the INSERT INTO $table rows of db/schema.sql, ordered by sort_order. @return list<string> */
$codes = static function (string $table): array {
    $sql = (string) file_get_contents(APP_ROOT . '/db/schema.sql');
    if (preg_match('/INSERT INTO ' . $table . ' \([^)]*\) VALUES(.*?);/s', $sql, $block) !== 1) {
        throw new TestFailure("No INSERT INTO {$table} in db/schema.sql");
    }
    // Rows "(id, 'CODE', 'Name', ..., sort_order)": the code is the first quoted value, sort_order the last number.
    preg_match_all("/\\(\\s*\\d+\\s*,\\s*'([^']*)'[^)]*?(\\d+)\\s*\\)/", $block[1], $rows, PREG_SET_ORDER);
    $bySortOrder = [];
    foreach ($rows as $row) {
        $bySortOrder[(int) $row[2]] = $row[1];
    }
    ksort($bySortOrder);
    return array_values($bySortOrder);
};

$idKeys = WorkOrderTools::ID_ARGUMENTS;
$badIds = ['"3"', '3.0', 'true', 'false', 'null', '0', '-1', '[3]', '{"v":3}'];
$badDates = ['"2026-02-30"', '"2026-13-01"', '"2026-00-10"', '"0999-01-01"', '"2026-01-01T24:00:00Z"', '"2026-01-01T23:60:00Z"',
    '"2026-01-01T23:59:60Z"', '"2026-01-01T10:00:00"', '"2026-01-01 10:00:00"', '"2026-1-01"', '"2026-01-01T10:00:00+01:00"',
    '"2026-01-01\n"', '" 2026-01-01"', '""', '20260101', 'null', 'true', '["2026-01-01"]', '"2026-02-29"'];

/** [tool, arguments JSON, expected message] for every argument error. */
$listErrors = [
    // 1. unknown keys (first rule wins).
    ['list_work_orders', '{"x":1}', WorkOrderTools::UNKNOWN_LIST_ARGUMENT],
    ['list_work_orders', '{"1":true}', WorkOrderTools::UNKNOWN_LIST_ARGUMENT],
    ['list_work_orders', '{"Status":"PENDING"}', WorkOrderTools::UNKNOWN_LIST_ARGUMENT],
    ['list_work_orders', '{"location_type":2}', WorkOrderTools::UNKNOWN_LIST_ARGUMENT],
    ['list_work_orders', '{"status":"pending","limit":0,"x":1}', WorkOrderTools::UNKNOWN_LIST_ARGUMENT],
    ['list_work_orders', '{"search":"wifi"}', WorkOrderTools::UNKNOWN_LIST_ARGUMENT],
    // 2. status.
    ['list_work_orders', '{"status":"pending"}', WorkOrderTools::invalidStatusMessage()],
    ['list_work_orders', '{"status":"PENDING "}', WorkOrderTools::invalidStatusMessage()],
    ['list_work_orders', '{"status":"Pendiente"}', WorkOrderTools::invalidStatusMessage()],
    ['list_work_orders', '{"status":1}', WorkOrderTools::invalidStatusMessage()],
    ['list_work_orders', '{"status":null}', WorkOrderTools::invalidStatusMessage()],
    ['list_work_orders', '{"status":""}', WorkOrderTools::invalidStatusMessage()],
    ['list_work_orders', '{"status":["PENDING"]}', WorkOrderTools::invalidStatusMessage()],
    ['list_work_orders', '{"priority":"x","status":"y"}', WorkOrderTools::invalidStatusMessage()],
    // 3. priority.
    ['list_work_orders', '{"priority":"high"}', WorkOrderTools::invalidPriorityMessage()],
    ['list_work_orders', '{"priority":"HIGH "}', WorkOrderTools::invalidPriorityMessage()],
    ['list_work_orders', '{"priority":3}', WorkOrderTools::invalidPriorityMessage()],
    ['list_work_orders', '{"priority":null}', WorkOrderTools::invalidPriorityMessage()],
    ['list_work_orders', '{"priority":"Alta","open_only":"x"}', WorkOrderTools::invalidPriorityMessage()],
    // 4. open_only.
    ['list_work_orders', '{"open_only":"true"}', WorkOrderTools::INVALID_OPEN_ONLY],
    ['list_work_orders', '{"open_only":1}', WorkOrderTools::INVALID_OPEN_ONLY],
    ['list_work_orders', '{"open_only":0}', WorkOrderTools::INVALID_OPEN_ONLY],
    ['list_work_orders', '{"open_only":null}', WorkOrderTools::INVALID_OPEN_ONLY],
    ['list_work_orders', '{"open_only":1,"location_id":0}', WorkOrderTools::INVALID_OPEN_ONLY],
    // 5. ids, in table order.
    ['list_work_orders', '{"creator_user_id":0,"location_id":0}', sprintf(WorkOrderTools::INVALID_ID_TEMPLATE, 'location_id')],
    ['list_work_orders', '{"level3_typology_id":"x","level1_typology_id":-1}', sprintf(WorkOrderTools::INVALID_ID_TEMPLATE, 'level1_typology_id')],
    ['list_work_orders', '{"assignee_user_id":0,"created_from":"x"}', sprintf(WorkOrderTools::INVALID_ID_TEMPLATE, 'assignee_user_id')],
    // 6. dates (created_from first).
    ['list_work_orders', '{"created_to":"x","created_from":"y"}', sprintf(WorkOrderTools::INVALID_DATE_TEMPLATE, 'created_from')],
    ['list_work_orders', '{"created_to":"2026-02-30","limit":0}', sprintf(WorkOrderTools::INVALID_DATE_TEMPLATE, 'created_to')],
    // 7. reversed range.
    ['list_work_orders', '{"created_from":"2026-02-02","created_to":"2026-02-01"}', WorkOrderTools::DATES_REVERSED],
    ['list_work_orders', '{"created_from":"2026-02-01T12:00:01Z","created_to":"2026-02-01T12:00:00Z"}', WorkOrderTools::DATES_REVERSED],
    ['list_work_orders', '{"created_from":"2026-02-02T00:00:00Z","created_to":"2026-02-01","limit":0}', WorkOrderTools::DATES_REVERSED],
    // 8. limit.
    ['list_work_orders', '{"limit":0}', WorkOrderTools::INVALID_LIMIT],
    ['list_work_orders', '{"limit":101}', WorkOrderTools::INVALID_LIMIT],
    ['list_work_orders', '{"limit":-1}', WorkOrderTools::INVALID_LIMIT],
    ['list_work_orders', '{"limit":"20"}', WorkOrderTools::INVALID_LIMIT],
    ['list_work_orders', '{"limit":20.0}', WorkOrderTools::INVALID_LIMIT],
    ['list_work_orders', '{"limit":null}', WorkOrderTools::INVALID_LIMIT],
    ['list_work_orders', '{"limit":true}', WorkOrderTools::INVALID_LIMIT],
    ['list_work_orders', '{"limit":0,"offset":-1}', WorkOrderTools::INVALID_LIMIT],
    // 9. offset.
    ['list_work_orders', '{"offset":-1}', WorkOrderTools::INVALID_OFFSET],
    ['list_work_orders', '{"offset":"0"}', WorkOrderTools::INVALID_OFFSET],
    ['list_work_orders', '{"offset":0.0}', WorkOrderTools::INVALID_OFFSET],
    ['list_work_orders', '{"offset":null}', WorkOrderTools::INVALID_OFFSET],
    ['list_work_orders', '{"offset":false}', WorkOrderTools::INVALID_OFFSET],
    // get_work_order.
    ['get_work_order', '{"x":1}', WorkOrderTools::UNKNOWN_DETAIL_ARGUMENT],
    ['get_work_order', '{"id":103,"x":1}', WorkOrderTools::UNKNOWN_DETAIL_ARGUMENT],
    ['get_work_order', '{"1":103}', WorkOrderTools::UNKNOWN_DETAIL_ARGUMENT],
    ['get_work_order', '{"Id":103}', WorkOrderTools::UNKNOWN_DETAIL_ARGUMENT],
    ['get_work_order', '{}', WorkOrderTools::INVALID_WORK_ORDER_ID],
    ['get_work_order', '{"id":"103"}', WorkOrderTools::INVALID_WORK_ORDER_ID],
    ['get_work_order', '{"id":0}', WorkOrderTools::INVALID_WORK_ORDER_ID],
    ['get_work_order', '{"id":-1}', WorkOrderTools::INVALID_WORK_ORDER_ID],
    ['get_work_order', '{"id":103.0}', WorkOrderTools::INVALID_WORK_ORDER_ID],
    ['get_work_order', '{"id":null}', WorkOrderTools::INVALID_WORK_ORDER_ID],
    ['get_work_order', '{"id":true}', WorkOrderTools::INVALID_WORK_ORDER_ID],
    ['get_work_order', '{"id":[103]}', WorkOrderTools::INVALID_WORK_ORDER_ID],
];
foreach ($idKeys as $key) {
    foreach ($badIds as $bad) {
        $listErrors[] = ['list_work_orders', '{"' . $key . '":' . $bad . '}', sprintf(WorkOrderTools::INVALID_ID_TEMPLATE, $key)];
    }
}
foreach (['created_from', 'created_to'] as $key) {
    foreach ($badDates as $bad) {
        $listErrors[] = ['list_work_orders', '{"' . $key . '":' . $bad . '}', sprintf(WorkOrderTools::INVALID_DATE_TEMPLATE, $key)];
    }
}

$tests = [
    'Scenario 5 / R1: all() and fromDefaultConfig() list the six tools in order, readOnlyHint true, pinned schemas, code enums; nothing connects' => function () use ($wotCountingRegistry, $wotStripDescriptions, $allNames): void {
        [$registry, $counter] = $wotCountingRegistry();
        foreach (['all()' => $registry, 'fromDefaultConfig()' => ToolRegistry::fromDefaultConfig()] as $label => $r) {
            $definitions = $r->listTools();
            assert_same($allNames, array_column($definitions, 'name'), "{$label} names:");
            foreach ($definitions as $definition) {
                assert_same(['name', 'description', 'inputSchema', 'annotations'], array_keys($definition), "{$label} {$definition['name']} keys:");
                assert_same(['readOnlyHint' => true], $definition['annotations'], "{$label} {$definition['name']} annotations:");
                assert_contains('id', $definition['description'], "{$label} {$definition['name']} description mentions id:");
            }
        }
        $byName = array_column($registry->listTools(), null, 'name');
        $flags = JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
        $idSchema = '{"type":"integer","minimum":1}';
        $dateSchema = '{"type":"string","pattern":"^\\\\d{4}-\\\\d{2}-\\\\d{2}(T\\\\d{2}:\\\\d{2}:\\\\d{2}Z)?$"}';
        assert_same(
            '{"type":"object","properties":{"status":{"type":"string","enum":["PENDING","ASSIGNED","SOLVING","SOLVED","CANCELLED"]},'
            . '"priority":{"type":"string","enum":["LOW","MEDIUM","HIGH"]},"open_only":{"type":"boolean"},'
            . '"location_id":' . $idSchema . ',"location_type_id":' . $idSchema . ',"level1_typology_id":' . $idSchema . ','
            . '"level2_typology_id":' . $idSchema . ',"level3_typology_id":' . $idSchema . ',"assignee_user_id":' . $idSchema . ','
            . '"creator_user_id":' . $idSchema . ',"created_from":' . $dateSchema . ',"created_to":' . $dateSchema . ','
            . '"limit":{"type":"integer","minimum":1,"maximum":100,"default":20},"offset":{"type":"integer","minimum":0,"default":0}},'
            . '"additionalProperties":false}',
            json_encode($wotStripDescriptions($byName['list_work_orders']['inputSchema'], 'list_work_orders'), $flags),
            'list_work_orders inputSchema:'
        );
        assert_same(
            '{"type":"object","properties":{"id":{"type":"integer","minimum":1}},"required":["id"],"additionalProperties":false}',
            json_encode($wotStripDescriptions($byName['get_work_order']['inputSchema'], 'get_work_order'), $flags),
            'get_work_order inputSchema:'
        );
        $properties = $byName['list_work_orders']['inputSchema']['properties'];
        assert_same(WorkOrderTools::STATUS_CODES, $properties['status']['enum'], 'status enum = STATUS_CODES:');
        assert_same(WorkOrderTools::PRIORITY_CODES, $properties['priority']['enum'], 'priority enum = PRIORITY_CODES:');
        assert_same(WorkOrderTools::LIST_ARGUMENTS, array_keys($properties), 'argument order:');
        $description = $byName['list_work_orders']['description'];
        foreach (array_merge(WorkOrderTools::STATUS_CODES, WorkOrderTools::PRIORITY_CODES, ['newest first', 'open_only', 'UTC', 'limit', 'offset', 'total', 'has_more', 'list_locations', 'list_typologies', 'list_assignable_users', 'list_location_types', 'as written']) as $needle) {
            assert_contains($needle, $description, 'list_work_orders description:');
        }
        assert_contains('list_location_types', $properties['location_type_id']['description'], 'location_type_id property description:');
        foreach (['status_history', 'oldest first', 'list_work_orders'] as $needle) {
            assert_contains($needle, $byName['get_work_order']['description'], 'get_work_order description:');
        }
        assert_same(0, $counter['connects'], 'no connection:');
    },

    'Scenario 5 / R2: prefillTools() is only the three catalog tools; list_location_types and the work-order tools have forPrefill false; catalog() unchanged' => function () use ($wotCountingRegistry, $allNames, $catalogNames): void {
        [$registry, $counter] = $wotCountingRegistry();
        $names = static fn (array $tools): array => array_map(static fn (Tool $t): string => $t->name, $tools);
        assert_same($allNames, $names($registry->tools()), 'tools():');
        assert_same($catalogNames, $names($registry->prefillTools()), 'prefillTools():');
        assert_same($catalogNames, $names(ToolRegistry::fromDefaultConfig()->prefillTools()), 'fromDefaultConfig() prefillTools():');
        foreach ($registry->tools() as $tool) {
            assert_same(in_array($tool->name, $catalogNames, true), $tool->forPrefill, "{$tool->name} forPrefill:");
        }
        $catalogOnly = ToolRegistry::catalog(static fn (): PDO => throw new RuntimeException('no'));
        assert_same($catalogNames, $names($catalogOnly->tools()), 'catalog() still three tools:');
        assert_true((new ReflectionClass(WorkOrderTools::class))->isFinal(), 'WorkOrderTools is final:');
        assert_true((new ReflectionClass(WorkOrderListCriteria::class))->isReadOnly() && (new ReflectionClass(WorkOrderListCriteria::class))->isFinal(), 'criteria final readonly:');
        assert_same(0, $counter['connects'], 'no connection:');
    },

    'Scenario 3: every argument error is an isError result with the exact message via call() and tools/call; nothing connects' => function () use ($wotCountingRegistry, $wotServerCall, $listErrors): void {
        [$registry, $counter] = $wotCountingRegistry();
        assert_true(count($listErrors) > 150, 'cases: ' . count($listErrors));
        foreach ($listErrors as [$tool, $json, $message]) {
            $arguments = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            $result = $registry->call($tool, $arguments);
            assert_same([true, [], $message], [$result->isError, $result->data, $result->message], "call {$tool} {$json}:");
            [$decoded, , $log] = $wotServerCall($registry, $tool, $json);
            assert_same(
                ['jsonrpc' => '2.0', 'id' => 9, 'result' => ['content' => [['type' => 'text', 'text' => $message]], 'isError' => true]],
                $decoded,
                "tools/call {$tool} {$json}:"
            );
            assert_same([], $log, "{$tool} {$json}: nothing logged:");
        }
        foreach (WorkOrderTools::STATUS_CODES as $code) {
            assert_contains($code, WorkOrderTools::invalidStatusMessage(), 'status message names every code:');
        }
        foreach (WorkOrderTools::PRIORITY_CODES as $code) {
            assert_contains($code, WorkOrderTools::invalidPriorityMessage(), 'priority message names every code:');
        }
        assert_same('"status" must be one of: PENDING, ASSIGNED, SOLVING, SOLVED, CANCELLED. Omit it to list every status.', WorkOrderTools::invalidStatusMessage());
        assert_same('"priority" must be one of: LOW, MEDIUM, HIGH. Omit it to list every priority.', WorkOrderTools::invalidPriorityMessage());
        assert_same('"location_type_id" must be an integer >= 1. Omit it to skip this filter.', sprintf(WorkOrderTools::INVALID_ID_TEMPLATE, 'location_type_id'));
        assert_same('"created_to" must be a UTC date YYYY-MM-DD or date-time YYYY-MM-DDTHH:MM:SSZ.', sprintf(WorkOrderTools::INVALID_DATE_TEMPLATE, 'created_to'));
        assert_same(
            'Unknown argument. Allowed arguments: status, priority, open_only, location_id, location_type_id, level1_typology_id, level2_typology_id, level3_typology_id, assignee_user_id, creator_user_id, created_from, created_to, limit, offset.',
            WorkOrderTools::UNKNOWN_LIST_ARGUMENT
        );
        assert_same(0, $counter['connects'], 'no connection for any argument error:');
    },

    'Scenario 6 (connection-free): the codes in db/schema.sql equal STATUS_CODES / PRIORITY_CODES in order' => function () use ($codes): void {
        assert_same(WorkOrderTools::STATUS_CODES, $codes('statuses'), 'statuses:');
        assert_same(WorkOrderTools::PRIORITY_CODES, $codes('priorities'), 'priorities:');
    },

    'WorkOrderListCriteria and workOrderPage() reject bad values before connecting' => function (): void {
        foreach (['locationId', 'locationTypeId', 'level1TypologyId', 'level2TypologyId', 'level3TypologyId', 'assigneeUserId', 'creatorUserId'] as $name) {
            assert_throws(static fn () => new WorkOrderListCriteria(...[$name => 0]), InvalidArgumentException::class, "{$name} 0:");
        }
        foreach (['2026-01-01', '2026-01-01T00:00:00Z', '2026-01-01 00:00:00 ', ''] as $bad) {
            assert_throws(static fn () => new WorkOrderListCriteria(createdFrom: $bad), InvalidArgumentException::class, 'createdFrom:');
            assert_throws(static fn () => new WorkOrderListCriteria(createdTo: $bad), InvalidArgumentException::class, 'createdTo:');
        }
        $criteria = new WorkOrderListCriteria();
        assert_same([null, null, false], [$criteria->statusCode, $criteria->locationTypeId, $criteria->openOnly], 'defaults:');
        $connects = new ArrayObject(['n' => 0]);
        $catalog = new WorkOrderCatalog(static function () use ($connects): PDO {
            $connects['n']++;
            throw new RuntimeException('no');
        });
        assert_throws(static fn () => $catalog->workOrderPage($criteria, 0, 0), InvalidArgumentException::class, 'limit 0:');
        assert_throws(static fn () => $catalog->workOrderPage($criteria, 1, -1), InvalidArgumentException::class, 'offset -1:');
        assert_same(0, $connects['n'], 'no connection:');
    },

    'source check: workOrderPage() binds every value, reuses FROM_JOINS / SELECT_FROM / ORDER_BY; workOrders() SQL unchanged' => function (): void {
        $code = (string) file_get_contents(APP_ROOT . '/src/Catalog/WorkOrderCatalog.php');
        assert_contains("'SELECT COUNT(w.id) AS total' . self::FROM_JOINS", $code, 'count over the same joins:');
        assert_contains("self::SELECT_FROM . \$where . self::ORDER_BY . ' LIMIT ? OFFSET ?'", $code, 'page query:');
        assert_contains('$pdo->query(self::SELECT_FROM . self::ORDER_BY)', $code, 'workOrders() unchanged:');
        assert_contains("\$pdo->prepare(self::SELECT_FROM . ' WHERE w.id = ?')", $code, 'workOrder() unchanged:');
        assert_true(preg_match('/\{\$|"\s*\.\s*\$criteria|\$criteria->\w+\s*\./', $code) !== 1, 'no criteria value concatenated into SQL:');
        $tools = (string) file_get_contents(APP_ROOT . '/src/Tools/WorkOrderTools.php');
        assert_contains('->workOrderPage(', $tools, 'list_work_orders uses workOrderPage():');
        assert_contains('->workOrder($id)', $tools, 'get_work_order uses workOrder():');
        assert_true(!str_contains($tools, '->workOrders('), 'the tool does not filter workOrders() in PHP:');
    },
];

$skipReason = test_db_skip_reason();
if ($skipReason !== null) {
    echo "SKIP tests/tools/work_order_tools_test.php (live tests): {$skipReason}\n";
    return $tests;
}

$liveRegistry = static fn (): ToolRegistry => ToolRegistry::all(static fn (): PDO => test_db_connect());
$liveCatalog = static fn (): WorkOrderCatalog => new WorkOrderCatalog(static fn (): PDO => test_db_connect());

/** @return array<string, int> table => row count */
$wotRowCounts = static function (PDO $pdo): array {
    $counts = [];
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $counts[(string) $table] = (int) $pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn();
    }
    ksort($counts);
    return $counts;
};

/** [arguments JSON, expected ids, expected total]. */
$filterCases = [
    ['{}', [106, 105, 104, 103, 102, 101], 6],
    ['{"status":"PENDING"}', [106, 101], 2],
    ['{"priority":"HIGH"}', [104, 102, 101], 3],
    ['{"open_only":true}', [106, 103, 102, 101], 4],
    ['{"open_only":false}', [106, 105, 104, 103, 102, 101], 6],
    ['{"location_id":3}', [105, 103, 101], 3],
    ['{"location_type_id":2}', [106, 104, 102], 3],
    ['{"level1_typology_id":7}', [104, 102], 2],
    ['{"level2_typology_id":4}', [106, 105, 103, 101], 4],
    ['{"level3_typology_id":30}', [105, 101], 2],
    ['{"assignee_user_id":8}', [104, 103], 2],
    ['{"creator_user_id":3}', [106, 103, 101], 3],
    ['{"created_from":"2026-02-01"}', [106, 105, 104, 103], 4],
    ['{"created_to":"2026-02-28"}', [105, 104, 103, 102, 101], 5],
    ['{"created_to":"2026-02-28T23:59:58Z"}', [104, 103, 102, 101], 4],
    ['{"created_from":"2026-02-01T12:00:00Z","created_to":"2026-02-01T12:00:00Z"}', [104, 103], 2],
    ['{"created_from":"2026-02-01","created_to":"2026-02-01"}', [104, 103], 2],
    ['{"priority":"HIGH","location_type_id":5,"open_only":true}', [101], 1],
    ['{"status":"SOLVED","open_only":true}', [], 0],
    ['{"location_id":999999}', [], 0],
    ['{"assignee_user_id":' . PHP_INT_MAX . '}', [], 0],
    ['{"limit":2}', [106, 105], 6],
    ['{"limit":2,"offset":4}', [102, 101], 6],
    ['{"offset":6}', [], 6],
    ['{"offset":1000}', [], 6],
    ['{"status":"PENDING","limit":1,"offset":1}', [101], 2],
];

$tests += [
    'Scenarios 1-3: filters, order, pagination and empty results via call() and tools/call; items equal workOrders(); row counts unchanged; no secrets' => function () use ($liveRegistry, $liveCatalog, $wotServerCall, $wotRowCounts, $filterCases): void {
        $pdo = test_db_connect();
        $secrets = tool_fixture_apply($pdo) + tool_fixture_work_orders($pdo);
        $before = $wotRowCounts($pdo);
        $registry = $liveRegistry();
        $byId = array_column($liveCatalog()->workOrders(), null, 'id');
        assert_same([106, 105, 104, 103, 102, 101], array_keys($byId), 'workOrders() over the fixture:');
        $forbidden = array_merge($secrets['usernames'], $secrets['hashes'], [$secrets['token_hash'], '$2y$', 'password', 'username', '"token']);

        foreach ($filterCases as [$json, $ids, $total]) {
            $arguments = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            $result = $registry->call('list_work_orders', $arguments);
            assert_same([false, ''], [$result->isError, $result->message], "{$json} ok:");
            $data = $result->data;
            assert_same(['work_orders', 'total', 'limit', 'offset', 'has_more'], array_keys($data), "{$json} keys:");
            assert_same($ids, array_column($data['work_orders'], 'id'), "{$json} ids:");
            assert_same($total, $data['total'], "{$json} total:");
            $limit = $arguments['limit'] ?? 20;
            $offset = $arguments['offset'] ?? 0;
            assert_same([$limit, $offset], [$data['limit'], $data['offset']], "{$json} effective limit/offset:");
            assert_same($offset + count($ids) < $total, $data['has_more'], "{$json} has_more:");
            foreach ($data['work_orders'] as $item) {
                assert_same($byId[$item['id']], $item, "{$json} item {$item['id']} equals the workOrders() item:");
            }

            [$decoded, $raw, $log] = $wotServerCall($registry, 'list_work_orders', $json);
            assert_same(['content', 'structuredContent', 'isError'], array_keys($decoded['result']), "{$json} result keys:");
            assert_same(false, $decoded['result']['isError'], "{$json} isError:");
            assert_same($data, $decoded['result']['structuredContent'], "{$json} structuredContent:");
            assert_same($data, json_decode($decoded['result']['content'][0]['text'], true), "{$json} text:");
            assert_same([], $log, "{$json} nothing logged:");
            if ($ids === []) {
                assert_contains('\"work_orders\":[]', $raw, "{$json} empty list stays a JSON array:");
            }
            foreach ($forbidden as $secret) {
                assert_true(!str_contains($raw, $secret), "{$json}: no username, hash, token or credential key in the response");
            }
        }
        // Descriptions verbatim (spaces and non-ASCII kept).
        $first = $registry->call('list_work_orders', ['location_id' => 3, 'priority' => 'HIGH'])->data['work_orders'][0];
        assert_same('  Fuga bajo el lavabo, baño Ñ  ', $first['description'], 'description verbatim:');
        assert_same($before, $wotRowCounts($pdo), 'row counts unchanged:');
    },

    'Scenario 2: 31 work orders: default limit 20 with has_more, limit 100 gives all; workOrderPage() with no criteria equals workOrders()' => function () use ($liveRegistry, $liveCatalog): void {
        $pdo = test_db_connect();
        tool_fixture_apply($pdo);
        tool_fixture_work_orders($pdo);
        tool_fixture_extra_work_orders($pdo, 25);
        $registry = $liveRegistry();
        $page = $registry->call('list_work_orders', [])->data;
        assert_same([20, 31, 20, 0, true], [count($page['work_orders']), $page['total'], $page['limit'], $page['offset'], $page['has_more']], 'default page:');
        $all = $registry->call('list_work_orders', ['limit' => 100])->data;
        assert_same([31, 31, 100, false], [count($all['work_orders']), $all['total'], $all['limit'], $all['has_more']], 'limit 100:');
        $last = $registry->call('list_work_orders', ['offset' => 20])->data;
        assert_same([11, false], [count($last['work_orders']), $last['has_more']], 'second page:');
        assert_same(array_column($all['work_orders'], 'id'), array_merge(array_column($page['work_orders'], 'id'), array_column($last['work_orders'], 'id')), 'pages join up:');
        $catalog = $liveCatalog();
        $workOrders = $catalog->workOrders();
        assert_same($workOrders, $catalog->workOrderPage(new WorkOrderListCriteria(), 100, 0)['work_orders'], 'workOrderPage() = workOrders():');
        assert_same(31, $catalog->workOrderPage(new WorkOrderListCriteria(), 100, 0)['total'], 'total:');
        assert_same($workOrders, $all['work_orders'], 'tool items = workOrders():');
    },

    'Scenario 4: get_work_order returns workOrder() unchanged (pinned 103 with ordered history, 101 empty history); unknown ids are tool errors' => function () use ($liveRegistry, $liveCatalog, $wotServerCall, $wotRowCounts): void {
        $pdo = test_db_connect();
        $secrets = tool_fixture_apply($pdo) + tool_fixture_work_orders($pdo);
        $before = $wotRowCounts($pdo);
        $registry = $liveRegistry();
        $catalog = $liveCatalog();
        $result = $registry->call('get_work_order', ['id' => 103]);
        assert_same(false, $result->isError, '103 ok:');
        assert_same(tool_fixture_work_order_103(), $result->data, '103 pinned:');
        assert_same(['work_order' => $catalog->workOrder(103)], $result->data, '103 = workOrder(103):');
        [$decoded, $raw] = $wotServerCall($registry, 'get_work_order', '{"id":103}');
        assert_same($result->data, $decoded['result']['structuredContent'], '103 structuredContent:');
        assert_same($result->data, json_decode($decoded['result']['content'][0]['text'], true), '103 text:');
        foreach (array_merge($secrets['usernames'], $secrets['hashes'], [$secrets['token_hash'], '$2y$', 'password', 'username', '"token']) as $secret) {
            assert_true(!str_contains($raw, $secret), '103: no username, hash, token or credential key');
        }

        $detail101 = $registry->call('get_work_order', ['id' => 101])->data['work_order'];
        assert_same([], $detail101['status_history'], '101 history []:');
        assert_same('  Fuga bajo el lavabo, baño Ñ  ', $detail101['description'], '101 description verbatim:');
        assert_contains('"status_history":[]', $wotServerCall($registry, 'get_work_order', '{"id":101}')[1], 'empty history stays a JSON array:');

        foreach ([999999, PHP_INT_MAX] as $id) {
            $missing = $registry->call('get_work_order', ['id' => $id]);
            assert_same([true, [], WorkOrderTools::WORK_ORDER_NOT_FOUND], [$missing->isError, $missing->data, $missing->message], "{$id} not found:");
            [$decoded] = $wotServerCall($registry, 'get_work_order', '{"id":' . $id . '}');
            assert_same(['content' => [['type' => 'text', 'text' => WorkOrderTools::WORK_ORDER_NOT_FOUND]], 'isError' => true], $decoded['result'], "{$id} tools/call:");
        }
        assert_same($before, $wotRowCounts($pdo), 'row counts unchanged:');
    },

    'Scenario 6 (live): the lookup tables\' codes by sort_order equal STATUS_CODES / PRIORITY_CODES (leaves the baseline schema)' => function (): void {
        $pdo = test_db_connect();
        try {
            test_db_apply_sql_file($pdo, APP_ROOT . '/db/schema.sql');
            assert_same(WorkOrderTools::STATUS_CODES, $pdo->query('SELECT code FROM statuses ORDER BY sort_order')->fetchAll(PDO::FETCH_COLUMN), 'statuses:');
            assert_same(WorkOrderTools::PRIORITY_CODES, $pdo->query('SELECT code FROM priorities ORDER BY sort_order')->fetchAll(PDO::FETCH_COLUMN), 'priorities:');
        } finally {
            test_db_apply_sql_file($pdo, APP_ROOT . '/db/schema.sql');
        }
        assert_same(0, (int) $pdo->query('SELECT COUNT(*) FROM work_orders')->fetchColumn(), 'schema re-applied:');
    },
];

return $tests;
