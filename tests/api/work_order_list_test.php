<?php
// Tests for POST api/get-work-orders and the shared read-only App\Catalog\WorkOrderCatalog
// (feature api-get-work-orders, docs/specs/api-get-work-orders.md).
// Connection-free tests always run. The live and HTTP tests run only against a disposable hm_*
// database named in config/config.php (db.name); otherwise this file prints one SKIP line for them.
// The in-process route tests use the real route table, whose handlers load config/config.php and
// so reach the same disposable database as test_db_connect().
// Each live test re-applies db/schema.sql first; the last one re-applies it again so the database
// is left at the baseline. Technicians come from App\Db\Seeder::run() with random per-run
// passwords (the real ones in config/config.php are never read); fixture users get random
// usernames and hashes of random passwords. Secrets are only checked with !str_contains, never printed.
// Expected items are literals built from docs/seed-data.md and the fixtures, not read back.

declare(strict_types=1);

use App\Api\Request;
use App\Api\Router;
use App\Auth\Token;
use App\Catalog\WorkOrderCatalog;
use App\Db\Seeder;

$schemaPath = APP_ROOT . '/db/schema.sql';
$seedSqlPath = APP_ROOT . '/db/seed.sql';
$usernames = ['jgarcia', 'jmartin', 'pvazquez', 'srodriguez'];

$unauthenticated = ['error' => ['code' => 'UNAUTHENTICATED', 'message' => 'Tu sesión no es válida o ha caducado. Vuelve a iniciar sesión.']];
$internal = ['error' => ['code' => 'INTERNAL_ERROR', 'message' => 'Error interno del servidor.']];

$itemKeys = ['id', 'created_at', 'status', 'priority', 'location', 'level1_typology', 'level2_typology', 'level3_typology', 'creator', 'assignee', 'description'];

/** Seeded technicians (docs/seed-data.md), as {id, first_name, last_names}. */
$seedUsers = [
    1 => ['id' => 1, 'first_name' => 'Juan', 'last_names' => 'García Solo'],
    2 => ['id' => 2, 'first_name' => 'Juan', 'last_names' => 'Martín Ruiz'],
    3 => ['id' => 3, 'first_name' => 'Pablo', 'last_names' => 'Vázquez González'],
    4 => ['id' => 4, 'first_name' => 'Sebastián', 'last_names' => 'Rodríguez'],
];

/** Status and priority {code, name} from db/schema.sql (literals). */
$statuses = [
    'PENDING' => ['code' => 'PENDING', 'name' => 'Pendiente'],
    'ASSIGNED' => ['code' => 'ASSIGNED', 'name' => 'Asignado'],
    'SOLVING' => ['code' => 'SOLVING', 'name' => 'En resolución'],
    'SOLVED' => ['code' => 'SOLVED', 'name' => 'Resuelto'],
    'CANCELLED' => ['code' => 'CANCELLED', 'name' => 'Cancelado'],
];
$priorities = [
    'LOW' => ['code' => 'LOW', 'name' => 'Baja'],
    'MEDIUM' => ['code' => 'MEDIUM', 'name' => 'Media'],
    'HIGH' => ['code' => 'HIGH', 'name' => 'Alta'],
];

/** Seed locations used here: id => item in the get-locations shape. */
$seedLocations = [
    34 => ['id' => 34, 'name' => '214', 'location_type' => ['id' => 1, 'name' => 'Habitación']],
    61 => ['id' => 61, 'name' => 'Piscina', 'location_type' => ['id' => 2, 'name' => 'Zona común']],
    67 => ['id' => 67, 'name' => 'Demo Hotel', 'location_type' => ['id' => 3, 'name' => 'Establecimiento']],
];

/** Seed L3 typologies used here: id => [L1, L2, L3] items. */
$seedTypologies = [
    1 => [['id' => 1, 'name' => 'Avería'], ['id' => 1, 'name' => 'Climatización'], ['id' => 1, 'name' => 'AC no enfría']],
    11 => [['id' => 1, 'name' => 'Avería'], ['id' => 5, 'name' => 'Tecnología'], ['id' => 11, 'name' => 'Wifi no funciona']],
    15 => [['id' => 2, 'name' => 'Preventivo'], ['id' => 7, 'name' => 'Piscina'], ['id' => 15, 'name' => 'Vaciado']],
    22 => [['id' => 3, 'name' => 'Petición'], ['id' => 10, 'name' => 'Aseo'], ['id' => 22, 'name' => 'Gel de ducha']],
];

/**
 * One expected list item, keys in contract order.
 *
 * @param array{id: int, first_name: string, last_names: string} $creator
 * @param array{id: int, first_name: string, last_names: string}|null $assignee
 * @return array<string, mixed>
 */
$expectedItem = static function (int $id, string $createdAt, string $status, string $priority, int $locationId, int $level3Id, array $creator, ?array $assignee, string $description) use ($statuses, $priorities, $seedLocations, $seedTypologies): array {
    [$l1, $l2, $l3] = $seedTypologies[$level3Id];
    return [
        'id' => $id,
        'created_at' => $createdAt,
        'status' => $statuses[$status],
        'priority' => $priorities[$priority],
        'location' => $seedLocations[$locationId],
        'level1_typology' => $l1,
        'level2_typology' => $l2,
        'level3_typology' => $l3,
        'creator' => $creator,
        'assignee' => $assignee,
        'description' => $description,
    ];
};

/**
 * The route adds status.is_closed (ui-edit-work-order) to each catalog item; the catalog does not.
 *
 * @param list<array<string, mixed>> $items
 * @return list<array<string, mixed>>
 */
$hintList = static function (array $items): array {
    foreach ($items as $i => $item) {
        $items[$i]['status']['is_closed'] = in_array($item['status']['code'], ['SOLVED', 'CANCELLED'], true);
    }
    return $items;
};

/**
 * The real route table in a Router with a capturing logger.
 *
 * @return array{router: Router, log: ArrayObject}
 */
$realRouter = static function (): array {
    $log = new ArrayObject();
    $router = new Router(require APP_ROOT . '/src/Api/routes.php', static function (string $line) use ($log): void {
        $log[] = $line;
    });
    return ['router' => $router, 'log' => $log];
};

/**
 * Dispatches $method api/$endpoint with an optional Authorization header.
 *
 * @return array{status: int, body: array<string, mixed>, raw: string, headers: array<string, string>}
 */
$call = static function (Router $router, string $endpoint, ?string $authorization, string $rawBody = '{}', string $method = 'POST'): array {
    $server = ['REQUEST_URI' => "/api/{$endpoint}", 'SCRIPT_NAME' => '/api/index.php'];
    if ($authorization !== null) {
        $server['HTTP_AUTHORIZATION'] = $authorization;
    }
    $response = $router->dispatch($method, $server, $rawBody);
    $decoded = json_decode($response->body, true);
    return ['status' => $response->status, 'body' => is_array($decoded) ? $decoded : [], 'raw' => $response->body, 'headers' => $response->headers];
};

/** Runs PHP code in a fresh process; returns its STDOUT. */
$runPhp = static function (string $code): string {
    $outPath = tempnam(sys_get_temp_dir(), 'wol');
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

$assertStandardHeaders = static function (array $headers, string $label): void {
    assert_same('application/json; charset=utf-8', $headers['Content-Type'] ?? null, "{$label} Content-Type:");
    assert_same('no-store', $headers['Cache-Control'] ?? null, "{$label} Cache-Control:");
    assert_same('nosniff', $headers['X-Content-Type-Options'] ?? null, "{$label} nosniff:");
};

$json = static fn (array $body): string => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

$tests = [
    'Scenario 7: routes are exactly the fourteen, all but login protected; requiring routes.php loads no config, DB, guard or WorkOrderCatalog' => function () use ($runPhp): void {
        $code = 'require ' . var_export(APP_ROOT . '/src/bootstrap.php', true) . ';'
            . '$r = require APP_ROOT . "/src/Api/routes.php";'
            . '$p = []; foreach ($r as $k => $h) { $p[$k] = $h instanceof App\\Auth\\ProtectedEndpoint; }'
            . '$inc = array_map(static fn ($f) => strtolower(str_replace("\\\\", "/", $f)), get_included_files());'
            . '$cfg = strtolower(str_replace("\\\\", "/", APP_ROOT . "/config/config.php"));'
            . 'echo json_encode(["protected" => $p, "config_file" => in_array($cfg, $inc, true),'
            . ' "config_class" => class_exists("App\\\\Config", false), "connection_class" => class_exists("App\\\\Db\\\\Connection", false),'
            . ' "guard_class" => class_exists("App\\\\Auth\\\\TokenGuard", false), "catalog_class" => class_exists("App\\\\Catalog\\\\WorkOrderCatalog", false)]);';
        $result = json_decode($runPhp($code), true);
        assert_true(is_array($result), 'subprocess returned a result:');
        assert_same(
            [
                'protected' => [
                    'login' => false, 'get-location-types' => true, 'get-locations' => true,
                    'get-level-1-typologies' => true, 'get-level-2-typologies' => true, 'get-level-3-typologies' => true,
                    'get-users' => true, 'create-work-order' => true, 'get-work-orders' => true, 'get-work-order-inference' => true,
                    'get-work-order' => true, 'get-work-orders-summary' => true, 'update-work-order' => true, 'get-priorities' => true, 'logout' => true,
                ],
                'config_file' => false,
                'config_class' => false,
                'connection_class' => false,
                'guard_class' => false,
                'catalog_class' => false,
            ],
            $result,
            'routes and loaded classes:'
        );
    },

    'source check: WorkOrderCatalog.php joins the lookups, LEFT JOINs the assignee, orders by created_at then id, converts no time and maps no names' => function (): void {
        $code = (string) file_get_contents(APP_ROOT . '/src/Catalog/WorkOrderCatalog.php');
        foreach (['LEFT JOIN users a ON a.id = w.assignee_user_id', "' ORDER BY w.created_at DESC, w.id DESC'", 'JOIN statuses s ON s.id = w.status_id',
            'JOIN priorities p ON p.id = w.priority_id', 'JOIN level2_typologies t2 ON t2.id = t3.level2_typology_id',
            'JOIN level1_typologies t1 ON t1.id = t2.level1_typology_id', 's.code AS status_code, s.name AS status_name',
            'p.code AS priority_code, p.name AS priority_name'] as $needle) {
            assert_contains($needle, $code, "contains {$needle}:");
        }
        assert_same(3, preg_match_all('/->query\s*\(/', $code), 'exactly three query calls (list, summary status and priority counts):');
        assert_same(4, preg_match_all('/\bORDER BY\b/', $code), 'four ORDER BY (list, status history, summary status and priority counts):');
        assert_same(2, preg_match_all('/\bJOIN users\b/', $code) - preg_match_all('/\bLEFT JOIN users\b/', $code), 'two inner JOIN users (creator, history user):');
        assert_true(preg_match('/\bexec\s*\(/', $code) !== 1, 'no exec:');
        assert_same(4, preg_match_all('/\bprepare\s*\(/', $code), 'exactly four prepare calls (detail, status history, page count, page select):');
        $patterns = ['/\bNOW\s*\(/i', '/CONVERT_TZ/i', '/DateTime/', '/\bdate\s*\(/', '/\bstrtotime\s*\(/', '/date_default_timezone/', '/\bgmdate\s*\(/', '/time_zone/i'];
        foreach ($patterns as $pattern) {
            assert_true(preg_match($pattern, $code) !== 1, "no match for {$pattern}:");
        }
        foreach (['Pendiente', 'Asignado', 'En resolución', 'Resuelto', 'Cancelado', 'Baja', 'Media', 'Alta', "'PENDING'", "'ASSIGNED'", "'LOW'", "'HIGH'"] as $name) {
            assert_true(!str_contains($code, $name), "no hard-coded {$name}:");
        }
    },

    'created_at that is not YYYY-MM-DD HH:MM:SS is a RuntimeException; a valid one gets T and Z only' => function (): void {
        $method = new ReflectionMethod(WorkOrderCatalog::class, 'utcIso');
        assert_same('2026-03-29T02:30:00Z', $method->invoke(null, '2026-03-29 02:30:00'), 'valid value:');
        foreach (['', '2026-03-29', '2026-03-29T02:30:00', '2026-03-29 02:30:00.000', '2026-03-29 02:30:00 ', "2026-03-29 02:30:00\n", '29/03/2026 02:30:00'] as $i => $bad) {
            assert_throws(static fn () => $method->invoke(null, $bad), RuntimeException::class, "bad #{$i}:");
        }
    },

    'Scenario 6: missing or malformed Authorization gets the identical 401, nothing logged' => function () use ($realRouter, $call, $unauthenticated, $assertStandardHeaders): void {
        $f = $realRouter();
        $hex = bin2hex(random_bytes(32));
        $raws = [];
        foreach (['no header' => null, 'empty' => '', 'Basic' => "Basic {$hex}", 'token alone' => $hex, '63 hex' => 'Bearer ' . substr($hex, 0, 63), 'uppercase' => 'Bearer ' . strtoupper(str_repeat('ab', 32))] as $label => $authorization) {
            $result = $call($f['router'], 'get-work-orders', $authorization);
            assert_same(401, $result['status'], "{$label} status:");
            assert_same($unauthenticated, $result['body'], "{$label} body:");
            $assertStandardHeaders($result['headers'], $label);
            $raws[$result['raw']] = true;
        }
        assert_same(1, count($raws), 'identical raw bodies:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Router errors are unchanged for get-work-orders: GET 405 + Allow, bad JSON 400, near-miss names 404' => function () use ($realRouter, $call): void {
        $f = $realRouter();
        $hex = bin2hex(random_bytes(32));
        $get = $call($f['router'], 'get-work-orders', "Bearer {$hex}", '', 'GET');
        assert_same(405, $get['status'], 'GET status:');
        assert_same('POST', $get['headers']['Allow'] ?? null, 'GET Allow:');
        $bad = $call($f['router'], 'get-work-orders', null, '[1]');
        assert_same(400, $bad['status'], 'bad body status:');
        assert_same('INVALID_JSON', $bad['body']['error']['code'] ?? null, 'bad body code:');
        foreach (['get-workorders', 'get-work-orders-list', 'get-work-order-list', 'work-orders'] as $name) {
            assert_same(404, $call($f['router'], $name, "Bearer {$hex}")['status'], "near-miss {$name} 404:");
        }
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'a failing connection in WorkOrderCatalog gives the Router 500 with one log line and no detail' => function () use ($internal): void {
        $log = new ArrayObject();
        $catalog = new WorkOrderCatalog(static fn (): PDO => throw new RuntimeException('database unavailable SECRET-DETAIL'));
        $router = new Router(
            ['work-orders-probe' => static fn (Request $request): array => ['work_orders' => $catalog->workOrders()]],
            static function (string $line) use ($log): void {
                $log[] = $line;
            }
        );
        $response = $router->dispatch('POST', ['REQUEST_URI' => '/api/work-orders-probe', 'SCRIPT_NAME' => '/api/index.php'], '{}');
        assert_same(500, $response->status, 'status:');
        assert_same($internal, json_decode($response->body, true), 'body:');
        assert_true(!str_contains($response->body, 'SECRET-DETAIL'), 'no detail in body:');
        assert_same(1, count($log), 'log lines:');
        assert_contains('API work-orders-probe: RuntimeException', $log[0], 'log line:');
    },

    'WorkOrderCatalog::fromConfig does not connect until a method is called' => function (): void {
        $catalog = WorkOrderCatalog::fromConfig(['db' => ['name' => '']]);
        assert_true($catalog instanceof WorkOrderCatalog, 'built without connecting:');
        assert_throws(static fn () => $catalog->workOrders(), RuntimeException::class, 'connect happens on call:');
    },
];

$skipReason = test_db_skip_reason();
if ($skipReason !== null) {
    echo "SKIP tests/api/work_order_list_test.php (live tests): {$skipReason}\n";
    return $tests;
}

/**
 * Fresh schema seeded by Seeder::run with random per-run passwords.
 *
 * @return array{0: PDO, 1: array<string, string>}
 */
$freshSeeded = static function () use ($schemaPath, $seedSqlPath, $usernames): array {
    $passwords = [];
    foreach ($usernames as $username) {
        $passwords[$username] = bin2hex(random_bytes(12));
    }
    $pdo = test_db_connect();
    test_db_apply_sql_file($pdo, $schemaPath);
    Seeder::run($pdo, $seedSqlPath, $passwords);
    return [$pdo, $passwords];
};

/** Inserts a token for $userId expiring $seconds after UTC_TIMESTAMP(); returns the raw token. */
$insertToken = static function (PDO $pdo, int $userId, int $seconds): string {
    $token = Token::generate();
    $insert = $pdo->prepare(
        'INSERT INTO auth_tokens (user_id, token_hash, created_at, expires_at)'
        . ' VALUES (?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL ? SECOND)'
    );
    $insert->bindValue(1, $userId, PDO::PARAM_INT);
    $insert->bindValue(2, Token::hash($token), PDO::PARAM_STR);
    $insert->bindValue(3, $seconds, PDO::PARAM_INT);
    $insert->execute();
    return $token;
};

/** Inserts a user with explicit id, a random username and a hash of a random password. */
$insertFixtureUser = static function (PDO $pdo, int $id, string $firstName, string $lastNames): void {
    $insert = $pdo->prepare('INSERT INTO users (id, username, password_hash, first_name, last_names) VALUES (?, ?, ?, ?, ?)');
    $insert->execute([$id, 'zz_probe_' . bin2hex(random_bytes(6)), password_hash(bin2hex(random_bytes(12)), PASSWORD_DEFAULT), $firstName, $lastNames]);
};

/** id of a lookup row by code, read from the database (never assumed). */
$lookupId = static function (PDO $pdo, string $table, string $code): int {
    $select = $pdo->prepare("SELECT id FROM {$table} WHERE code = ?");
    $select->execute([$code]);
    $id = $select->fetchColumn();
    if ($id === false) {
        throw new RuntimeException("No {$table} row for {$code}");
    }
    return (int) $id;
};

/** Inserts a fixture work order with an explicit id and created_at; status/priority resolved by code. */
$insertOrder = static function (PDO $pdo, int $id, string $createdAt, int $creatorId, ?int $assigneeId, string $status, string $priority, int $locationId, int $level3Id, string $description) use ($lookupId): void {
    $insert = $pdo->prepare(
        'INSERT INTO work_orders (id, created_at, creator_user_id, assignee_user_id, status_id, location_id, level3_typology_id, priority_id, description)'
        . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $insert->execute([$id, $createdAt, $creatorId, $assigneeId, $lookupId($pdo, 'statuses', $status), $locationId, $level3Id, $lookupId($pdo, 'priorities', $priority), $description]);
};

$liveCatalog = static fn (): WorkOrderCatalog => new WorkOrderCatalog(static fn (): PDO => test_db_connect());

/** @return array<string, int> table => row count */
$rowCounts = static function (PDO $pdo): array {
    $counts = [];
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $counts[(string) $table] = (int) $pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn();
    }
    ksort($counts);
    return $counts;
};

$tests += [
    'Scenario 1: three orders created through create-work-order come back newest first with resolved names' => function () use ($hintList, $freshSeeded, $insertToken, $realRouter, $call, $json, $expectedItem, $seedUsers, $itemKeys, $assertStandardHeaders, $liveCatalog): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 1, 3600);
        $f = $realRouter();
        $bodies = [
            ['location_id' => 34, 'level3_typology_id' => 1, 'assignee_user_id' => 2, 'description' => 'El aire de la 214 no enfría'],
            ['location_id' => 61, 'level3_typology_id' => 15, 'description' => 'Vaciar la piscina'],
            ['location_id' => 67, 'level3_typology_id' => 11, 'priority' => 'MEDIUM', 'description' => 'Wifi caído en todo el hotel'],
        ];
        $created = [];
        foreach ($bodies as $i => $body) {
            $result = $call($f['router'], 'create-work-order', "Bearer {$token}", $json($body));
            assert_same(200, $result['status'], "create #{$i} status:");
            $created[] = $result['body']['work_order'];
        }
        assert_same([1, 2, 3], array_column($created, 'id'), 'created ids:');

        $expected = [
            $expectedItem(3, $created[2]['created_at'], 'PENDING', 'MEDIUM', 67, 11, $seedUsers[1], null, 'Wifi caído en todo el hotel'),
            $expectedItem(2, $created[1]['created_at'], 'PENDING', 'LOW', 61, 15, $seedUsers[1], null, 'Vaciar la piscina'),
            $expectedItem(1, $created[0]['created_at'], 'ASSIGNED', 'HIGH', 34, 1, $seedUsers[1], $seedUsers[2], 'El aire de la 214 no enfría'),
        ];
        $result = $call($f['router'], 'get-work-orders', "Bearer {$token}");
        assert_same(200, $result['status'], 'list status:');
        $assertStandardHeaders($result['headers'], 'list');
        assert_same(['work_orders'], array_keys($result['body']), 'top-level keys:');
        assert_same(['work_orders' => $hintList($expected)], $result['body'], 'list body:');
        foreach ($result['body']['work_orders'] as $i => $item) {
            assert_same(['code', 'name', 'is_closed'], array_keys($item['status']), "item {$i} status keys:");
            assert_same($item['status']['code'] === 'PENDING' || $item['status']['code'] === 'ASSIGNED', $item['status']['is_closed'] === false, "item {$i} is_closed boolean:");
        }
        assert_contains('"is_closed":false', $result['raw'], 'raw is_closed JSON boolean:');
        foreach ($result['body']['work_orders'] as $i => $item) {
            assert_same($itemKeys, array_keys($item), "item {$i} keys:");
            assert_true(preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $item['created_at']) === 1, "item {$i} created_at format:");
        }
        assert_contains('"location_type":{"id":1,"name":"Habitación"}', $result['raw'], 'raw unescaped:');
        assert_contains('"assignee":null', $result['raw'], 'raw null assignee:');
        assert_true(preg_match('/"id":"/', $result['raw']) !== 1, 'ids are not strings:');
        assert_same($expected, $liveCatalog()->workOrders(), 'class equals the route:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 2: order is created_at DESC then id DESC, in the class and the route' => function () use ($freshSeeded, $insertToken, $insertOrder, $liveCatalog, $realRouter, $call): void {
        [$pdo] = $freshSeeded();
        $rows = [
            [1, '2026-01-01 10:00:00'],
            [2, '2026-03-01 10:00:00'],
            [3, '2026-02-01 10:00:00'],
            [4, '2026-03-01 10:00:00'],
            [5, '2025-12-31 23:59:59'],
            [6, '2026-02-01 10:00:00'],
            [7, '2026-02-01 10:00:00'],
            [8, '2026-04-01 08:00:00'],
        ];
        foreach ($rows as [$id, $createdAt]) {
            $insertOrder($pdo, $id, $createdAt, 1, null, 'PENDING', 'LOW', 34, 1, "orden {$id}");
        }
        $expectedIds = [8, 4, 2, 7, 6, 3, 1, 5];
        assert_same($expectedIds, array_column($liveCatalog()->workOrders(), 'id'), 'class order:');
        $token = $insertToken($pdo, 1, 3600);
        $f = $realRouter();
        $result = $call($f['router'], 'get-work-orders', "Bearer {$token}");
        assert_same(200, $result['status'], 'route status:');
        assert_same($expectedIds, array_column($result['body']['work_orders'], 'id'), 'route order:');
        assert_same(
            ['2026-04-01T08:00:00Z', '2026-03-01T10:00:00Z', '2026-03-01T10:00:00Z', '2026-02-01T10:00:00Z', '2026-02-01T10:00:00Z', '2026-02-01T10:00:00Z', '2026-01-01T10:00:00Z', '2025-12-31T23:59:59Z'],
            array_column($result['body']['work_orders'], 'created_at'),
            'route created_at:'
        );
    },

    'Scenario 3: UTC created_at comes back unconverted whatever the PHP and DB session time zones' => function () use ($freshSeeded, $insertOrder): void {
        [$pdo] = $freshSeeded();
        $insertOrder($pdo, 1, '2026-03-29 02:30:00', 1, null, 'PENDING', 'LOW', 34, 1, 'hora inexistente en Madrid');
        $insertOrder($pdo, 2, '2026-12-31 23:59:59', 1, null, 'PENDING', 'LOW', 34, 1, 'fin de año');
        $previous = date_default_timezone_get();
        date_default_timezone_set('Europe/Madrid');
        try {
            $catalog = new WorkOrderCatalog(static function (): PDO {
                $pdo = test_db_connect();
                $pdo->exec("SET time_zone = '+01:00'");
                return $pdo;
            });
            assert_same(['2026-12-31T23:59:59Z', '2026-03-29T02:30:00Z'], array_column($catalog->workOrders(), 'created_at'), 'created_at:');
        } finally {
            date_default_timezone_set($previous);
        }
    },

    'Scenario 4: every status and priority, unassigned null, verbatim padded non-ASCII text, empty last names' => function () use ($freshSeeded, $insertOrder, $insertFixtureUser, $liveCatalog, $expectedItem, $seedUsers): void {
        [$pdo] = $freshSeeded();
        $insertFixtureUser($pdo, 5, 'Zoe', '');
        $padded = "  Ñandú en la piscina \n";
        $insertOrder($pdo, 1, '2026-01-01 00:00:01', 1, 2, 'ASSIGNED', 'LOW', 34, 1, 'uno');
        $insertOrder($pdo, 2, '2026-01-01 00:00:02', 5, null, 'PENDING', 'MEDIUM', 61, 15, $padded);
        $insertOrder($pdo, 3, '2026-01-01 00:00:03', 3, 4, 'SOLVING', 'HIGH', 67, 11, 'tres');
        $insertOrder($pdo, 4, '2026-01-01 00:00:04', 4, 5, 'SOLVED', 'LOW', 34, 22, 'cuatro');
        $insertOrder($pdo, 5, '2026-01-01 00:00:05', 2, 3, 'CANCELLED', 'MEDIUM', 61, 1, 'cinco');
        $zoe = ['id' => 5, 'first_name' => 'Zoe', 'last_names' => ''];
        $expected = [
            $expectedItem(5, '2026-01-01T00:00:05Z', 'CANCELLED', 'MEDIUM', 61, 1, $seedUsers[2], $seedUsers[3], 'cinco'),
            $expectedItem(4, '2026-01-01T00:00:04Z', 'SOLVED', 'LOW', 34, 22, $seedUsers[4], $zoe, 'cuatro'),
            $expectedItem(3, '2026-01-01T00:00:03Z', 'SOLVING', 'HIGH', 67, 11, $seedUsers[3], $seedUsers[4], 'tres'),
            $expectedItem(2, '2026-01-01T00:00:02Z', 'PENDING', 'MEDIUM', 61, 15, $zoe, null, $padded),
            $expectedItem(1, '2026-01-01T00:00:01Z', 'ASSIGNED', 'LOW', 34, 1, $seedUsers[1], $seedUsers[2], 'uno'),
        ];
        $items = $liveCatalog()->workOrders();
        assert_same($expected, $items, 'items:');
        assert_true($items[3]['description'] === $padded, 'padded description byte-identical:');
        assert_same(null, $items[3]['assignee'], 'unassigned is null:');
        assert_same('', $items[3]['creator']['last_names'], 'empty last names kept:');
    },

    'Scenario 5: no username, password hash or token reaches the class result or the response; body keys are ignored' => function () use ($hintList, $freshSeeded, $insertToken, $insertFixtureUser, $insertOrder, $liveCatalog, $realRouter, $call): void {
        [$pdo] = $freshSeeded();
        $insertFixtureUser($pdo, 5, 'Probe', 'Uno');
        $insertFixtureUser($pdo, 6, 'Probe', 'Dos');
        $insertOrder($pdo, 1, '2026-05-01 09:00:00', 5, 6, 'ASSIGNED', 'HIGH', 34, 1, 'sonda uno');
        $insertOrder($pdo, 2, '2026-05-02 09:00:00', 6, null, 'PENDING', 'LOW', 61, 15, 'sonda dos');
        $insertOrder($pdo, 3, '2026-05-03 09:00:00', 1, 5, 'SOLVED', 'MEDIUM', 67, 11, 'sonda tres');
        $tokens = [$insertToken($pdo, 1, 3600), $insertToken($pdo, 5, 3600), $insertToken($pdo, 6, 3600)];
        $secrets = [];
        foreach ($pdo->query('SELECT username, password_hash FROM users')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $secrets[] = (string) $row['username'];
            $secrets[] = (string) $row['password_hash'];
        }
        foreach ($pdo->query('SELECT token_hash FROM auth_tokens')->fetchAll(PDO::FETCH_COLUMN) as $hash) {
            $secrets[] = (string) $hash;
        }
        $secrets = array_merge($secrets, $tokens);
        assert_same(6 * 2 + 3 + 3, count($secrets), 'secrets collected:');

        $classResult = $liveCatalog()->workOrders();
        assert_same([3, 2, 1], array_column($classResult, 'id'), 'class ids:');
        $classJson = json_encode($classResult, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $f = $realRouter();
        $raws = ['class' => $classJson];
        $bodies = ['{}', '', '{"status":"SOLVED","limit":1,"offset":5,"assignee_user_id":2,"username":"x"}'];
        foreach ($tokens as $i => $token) {
            foreach ($bodies as $j => $body) {
                $result = $call($f['router'], 'get-work-orders', "Bearer {$token}", $body);
                assert_same(200, $result['status'], "route #{$i}/{$j} status:");
                assert_same(['work_orders' => $hintList($classResult)], $result['body'], "route #{$i}/{$j} body equals class plus is_closed:");
                $raws["route #{$i}/{$j}"] = $result['raw'];
            }
        }
        foreach ($raws as $label => $raw) {
            foreach ($secrets as $k => $secret) {
                assert_true(!str_contains($raw, $secret), "{$label} contains no secret #{$k}:");
            }
            assert_true(!str_contains($raw, '$2y$'), "{$label} no bcrypt prefix:");
            foreach (['"username"', '"password_hash"', '"token"', '"token_hash"'] as $key) {
                assert_true(!str_contains($raw, $key), "{$label} no {$key} key:");
            }
        }
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 6 (live): unknown and expired tokens get the identical 401' => function () use ($freshSeeded, $insertToken, $realRouter, $call, $unauthenticated): void {
        [$pdo] = $freshSeeded();
        $valid = $insertToken($pdo, 1, 3600);
        $cases = [
            'never issued' => bin2hex(random_bytes(32)),
            'stored hash as token' => Token::hash($valid),
            'expired 1 second ago' => $insertToken($pdo, 1, -1),
            'expired 1 day ago' => $insertToken($pdo, 2, -86400),
        ];
        $f = $realRouter();
        foreach ($cases as $label => $token) {
            $result = $call($f['router'], 'get-work-orders', "Bearer {$token}");
            assert_same(401, $result['status'], "{$label} status:");
            assert_same($unauthenticated, $result['body'], "{$label} body:");
        }
        assert_same(200, $call($f['router'], 'get-work-orders', "Bearer {$valid}")['status'], 'the valid token still works:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 7 (live): an empty table gives [] and reading changes no row count' => function () use ($freshSeeded, $insertToken, $insertOrder, $liveCatalog, $realRouter, $call, $rowCounts): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 4, 3600);
        $f = $realRouter();
        assert_same([], $liveCatalog()->workOrders(), 'class empty:');
        $empty = $call($f['router'], 'get-work-orders', "Bearer {$token}");
        assert_same(200, $empty['status'], 'empty route status:');
        assert_same('{"work_orders":[]}', $empty['raw'], 'empty route raw:');

        $insertOrder($pdo, 1, '2026-06-01 12:00:00', 1, 2, 'ASSIGNED', 'HIGH', 34, 1, 'lectura');
        $before = $rowCounts($pdo);
        assert_same(12, count($before), 'tables counted:');
        $liveCatalog()->workOrders();
        assert_same(200, $call($f['router'], 'get-work-orders', "Bearer {$token}")['status'], 'status:');
        assert_same($before, $rowCounts($pdo), 'row counts unchanged:');
    },

    'Scenario 8: over php -S, login + get-work-orders 200 / no token 401 / GET 405 with standard headers (leaves the baseline schema)' => function () use ($hintList, $freshSeeded, $schemaPath, $usernames, $unauthenticated, $insertOrder, $expectedItem, $seedUsers): void {
        [$pdo, $passwords] = $freshSeeded();
        $insertOrder($pdo, 1, '2026-07-01 08:00:00', 4, null, 'PENDING', 'LOW', 61, 15, 'Vaciar la piscina');
        $insertOrder($pdo, 2, '2026-07-02 08:00:00', 1, 4, 'ASSIGNED', 'HIGH', 34, 1, 'El aire de la 214 no enfría');
        $expected = ['work_orders' => $hintList([
            $expectedItem(2, '2026-07-02T08:00:00Z', 'ASSIGNED', 'HIGH', 34, 1, $seedUsers[1], $seedUsers[4], 'El aire de la 214 no enfría'),
            $expectedItem(1, '2026-07-01T08:00:00Z', 'PENDING', 'LOW', 61, 15, $seedUsers[4], null, 'Vaciar la piscina'),
        ])];
        $assertHeaders = static function (array $response, string $label): void {
            assert_same('application/json; charset=utf-8', http_header($response['headers'], 'Content-Type'), "{$label} Content-Type:");
            assert_same('no-store', http_header($response['headers'], 'Cache-Control'), "{$label} Cache-Control:");
            assert_same('nosniff', http_header($response['headers'], 'X-Content-Type-Options'), "{$label} nosniff:");
        };
        try {
            $server = start_dev_server(APP_ROOT . '/public');
            try {
                $base = $server['base_url'];
                $login = http_request('POST', "{$base}/api/login", json_encode(['username' => 'srodriguez', 'password' => $passwords['srodriguez']], JSON_THROW_ON_ERROR));
                assert_same(200, $login['status'], 'login status:');
                $token = json_decode($login['body'], true)['token'] ?? null;
                assert_true(is_string($token) && preg_match('/^[0-9a-f]{64}$/D', $token) === 1, 'login token is 64 hex:');
                $auth = ['Authorization' => "Bearer {$token}"];

                $list = http_request('POST', "{$base}/api/get-work-orders", '{}', $auth);
                $assertHeaders($list, 'list');
                assert_same(200, $list['status'], 'list status:');
                assert_same($expected, json_decode($list['body'], true), 'list body:');
                assert_contains('"name":"Habitación"', $list['body'], 'raw body unescaped:');
                foreach ($usernames as $i => $username) {
                    assert_true(!str_contains($list['body'], $username), "raw body has no seeded username #{$i}:");
                }
                assert_true(!str_contains($list['body'], $token), 'raw body has no token:');
                assert_true(!str_contains($list['body'], '$2y$'), 'raw body has no bcrypt prefix:');

                $ignored = http_request('POST', "{$base}/api/get-work-orders", '{"status":"SOLVED","limit":1,"offset":5,"assignee_user_id":2,"username":"x"}', $auth);
                assert_same(200, $ignored['status'], 'ignored keys status:');
                assert_same($list['body'], $ignored['body'], 'body keys change nothing:');

                $none = http_request('POST', "{$base}/api/get-work-orders", '{}');
                $assertHeaders($none, 'no token');
                assert_same(401, $none['status'], 'no token status:');
                assert_same($unauthenticated, json_decode($none['body'], true), 'no token body:');

                $get = http_request('GET', "{$base}/api/get-work-orders", null, $auth);
                $assertHeaders($get, 'GET');
                assert_same(405, $get['status'], 'GET status:');
                assert_same('POST', http_header($get['headers'], 'Allow'), 'GET Allow:');
            } finally {
                stop_dev_server($server);
            }
        } finally {
            test_db_apply_sql_file(test_db_connect(), $schemaPath);
        }
    },
];

return $tests;
