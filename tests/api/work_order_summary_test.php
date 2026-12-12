<?php
// Tests for POST api/get-work-orders-summary and App\Catalog\WorkOrderCatalog::summary()
// (feature api-get-work-orders-summary, docs/specs/api-get-work-orders-summary.md).
// Connection-free tests always run. The live and HTTP tests run only against a disposable hm_*
// database named in config/config.php (db.name); otherwise this file prints one SKIP line for them.
// The in-process route tests use the real route table, whose handlers load config/config.php and
// so reach the same disposable database as test_db_connect().
// Each live test re-applies db/schema.sql first; the last one re-applies it again so the database
// is left at the baseline. Technicians come from App\Db\Seeder::run() with random per-run
// passwords (the real ones in config/config.php are never read). Secrets are only checked with
// !str_contains, never printed. Expected counts are literals built from the fixtures, not read back.
// "Open" is statuses.is_closed = 0 (PENDING, ASSIGNED, SOLVING); SOLVED and CANCELLED are closed.

declare(strict_types=1);

use App\Api\Request;
use App\Api\Router;
use App\Auth\Token;
use App\Catalog\WorkOrderCatalog;
use App\Catalog\WorkOrderListCriteria;
use App\Db\Seeder;

$schemaPath = APP_ROOT . '/db/schema.sql';
$seedSqlPath = APP_ROOT . '/db/seed.sql';
$usernames = ['jgarcia', 'jmartin', 'pvazquez', 'srodriguez'];

$unauthenticated = ['error' => ['code' => 'UNAUTHENTICATED', 'message' => 'Tu sesión no es válida o ha caducado. Vuelve a iniciar sesión.']];
$internal = ['error' => ['code' => 'INTERNAL_ERROR', 'message' => 'Error interno del servidor.']];
$invalidJson = ['error' => ['code' => 'INVALID_JSON', 'message' => 'El cuerpo de la petición debe ser un objeto JSON.']];

$statusOrder = ['PENDING', 'ASSIGNED', 'SOLVING', 'SOLVED', 'CANCELLED'];
$priorityOrder = ['HIGH', 'MEDIUM', 'LOW'];
$statusNames = ['PENDING' => 'Pendiente', 'ASSIGNED' => 'Asignado', 'SOLVING' => 'En resolución', 'SOLVED' => 'Resuelto', 'CANCELLED' => 'Cancelado'];
$priorityNames = ['HIGH' => 'Alta', 'MEDIUM' => 'Media', 'LOW' => 'Baja'];

/**
 * The expected summary body from per-code counts (missing codes count 0), literals only.
 *
 * @param array<string, int> $byStatus
 * @param array<string, int> $openByPriority
 * @return array<string, mixed>
 */
$expectedSummary = static function (array $byStatus, array $openByPriority) use ($statusOrder, $priorityOrder, $statusNames, $priorityNames): array {
    $status = [];
    foreach ($statusOrder as $code) {
        $status[] = ['code' => $code, 'name' => $statusNames[$code], 'count' => $byStatus[$code] ?? 0];
    }
    $priority = [];
    foreach ($priorityOrder as $code) {
        $priority[] = ['code' => $code, 'name' => $priorityNames[$code], 'count' => $openByPriority[$code] ?? 0];
    }
    return ['by_status' => $status, 'open_by_priority' => $priority];
};

/** The exact raw body for an empty work_orders table (spec Contract example). */
$emptyRaw = '{"by_status":[{"code":"PENDING","name":"Pendiente","count":0},{"code":"ASSIGNED","name":"Asignado","count":0},'
    . '{"code":"SOLVING","name":"En resolución","count":0},{"code":"SOLVED","name":"Resuelto","count":0},'
    . '{"code":"CANCELLED","name":"Cancelado","count":0}],"open_by_priority":[{"code":"HIGH","name":"Alta","count":0},'
    . '{"code":"MEDIUM","name":"Media","count":0},{"code":"LOW","name":"Baja","count":0}]}';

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
    $outPath = tempnam(sys_get_temp_dir(), 'wos');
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

/** Asserts the summary shape: two keys in order, lists of {code, name, count:int >= 0}. */
$assertShape = static function (array $summary, string $label): void {
    assert_same(['by_status', 'open_by_priority'], array_keys($summary), "{$label} top-level keys:");
    foreach (['by_status' => 5, 'open_by_priority' => 3] as $key => $size) {
        assert_true(array_is_list($summary[$key]), "{$label} {$key} is a list:");
        assert_same($size, count($summary[$key]), "{$label} {$key} size:");
        foreach ($summary[$key] as $i => $entry) {
            assert_same(['code', 'name', 'count'], array_keys($entry), "{$label} {$key}[{$i}] keys:");
            assert_true(is_string($entry['code']) && is_string($entry['name']), "{$label} {$key}[{$i}] code/name strings:");
            assert_true(is_int($entry['count']) && $entry['count'] >= 0, "{$label} {$key}[{$i}] count is int >= 0:");
        }
    }
};

$json = static fn (array $body): string => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

$tests = [
    'Scenario 8: routes are exactly the fourteen, get-work-orders-summary protected; requiring routes.php loads no config, DB, guard or WorkOrderCatalog' => function () use ($runPhp): void {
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

    'source check: summary() LEFT JOINs from the lookups, tests openness only with is_closed, orders by sort_order and names no codes or ids' => function (): void {
        $code = (string) file_get_contents(APP_ROOT . '/src/Catalog/WorkOrderCatalog.php');
        foreach (['s.is_closed = 0', 'ORDER BY s.sort_order ASC', 'ORDER BY p.sort_order DESC', 'LEFT JOIN work_orders w ON w.status_id = s.id',
            'FROM statuses s LEFT JOIN', 'FROM priorities p LEFT JOIN', 'public function summary(): array'] as $needle) {
            assert_contains($needle, $code, "contains {$needle}:");
        }
        foreach (["'SOLVED'", "'CANCELLED'", "'PENDING'", "'ASSIGNED'", "'SOLVING'", "'LOW'", "'MEDIUM'", "'HIGH'", 'COUNT(*)'] as $needle) {
            assert_true(!str_contains($code, $needle), "no {$needle}:");
        }
        foreach (['/status_id\s+(NOT\s+)?IN\b/i', '/status_id\s*(=|<>|!=)\s*\d/', '/priority_id\s*(=|<>|!=)\s*\d/', '/is_closed\s*(=|<>|!=)\s*1/', '/is_closed\s*=\s*\?/'] as $pattern) {
            assert_true(preg_match($pattern, $code) !== 1, "no match for {$pattern}:");
        }
        assert_contains("WHERE s.is_closed = 0) o ON o.priority_id = p.id", $code, 'open subquery filters only on is_closed:');
    },

    'Scenario 6: missing or malformed Authorization gets the identical 401, nothing logged' => function () use ($realRouter, $call, $unauthenticated, $assertStandardHeaders): void {
        $f = $realRouter();
        $hex = bin2hex(random_bytes(32));
        $raws = [];
        foreach (['no header' => null, 'empty' => '', 'Basic' => "Basic {$hex}", 'token alone' => $hex, '63 hex' => 'Bearer ' . substr($hex, 0, 63), 'uppercase' => 'Bearer ' . strtoupper(str_repeat('ab', 32))] as $label => $authorization) {
            $result = $call($f['router'], 'get-work-orders-summary', $authorization);
            assert_same(401, $result['status'], "{$label} status:");
            assert_same($unauthenticated, $result['body'], "{$label} body:");
            $assertStandardHeaders($result['headers'], $label);
            $raws[$result['raw']] = true;
        }
        assert_same(1, count($raws), 'identical raw bodies:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 5/6: Router errors for get-work-orders-summary: GET 405 + Allow, unreadable body 400 before the token check, near-miss names 404' => function () use ($realRouter, $call, $invalidJson): void {
        $f = $realRouter();
        $hex = bin2hex(random_bytes(32));
        $get = $call($f['router'], 'get-work-orders-summary', "Bearer {$hex}", '', 'GET');
        assert_same(405, $get['status'], 'GET status:');
        assert_same('POST', $get['headers']['Allow'] ?? null, 'GET Allow:');
        foreach (['[1]', 'null', '"x"', '{bad'] as $body) {
            foreach (['no token' => null, 'bearer' => "Bearer {$hex}"] as $label => $authorization) {
                $bad = $call($f['router'], 'get-work-orders-summary', $authorization, $body);
                assert_same(400, $bad['status'], "{$body} {$label} status:");
                assert_same($invalidJson, $bad['body'], "{$body} {$label} body:");
            }
        }
        foreach (['get-work-order-summary', 'get-work-orders-summary/', 'get-summary', 'get-work-orders-summaries', 'work-orders-summary'] as $name) {
            assert_same(404, $call($f['router'], $name, "Bearer {$hex}")['status'], "near-miss {$name} 404:");
        }
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 8: a failing connection in summary() gives the Router 500 with one log line and no detail' => function () use ($internal): void {
        $log = new ArrayObject();
        $catalog = new WorkOrderCatalog(static fn (): PDO => throw new RuntimeException('database unavailable SECRET-DETAIL'));
        $router = new Router(
            ['summary-probe' => static fn (Request $request): array => $catalog->summary()],
            static function (string $line) use ($log): void {
                $log[] = $line;
            }
        );
        $response = $router->dispatch('POST', ['REQUEST_URI' => '/api/summary-probe', 'SCRIPT_NAME' => '/api/index.php'], '{}');
        assert_same(500, $response->status, 'status:');
        assert_same($internal, json_decode($response->body, true), 'body:');
        assert_true(!str_contains($response->body, 'SECRET-DETAIL'), 'no detail in body:');
        assert_same(1, count($log), 'log lines:');
        assert_contains('API summary-probe: RuntimeException', $log[0], 'log line:');
    },

    'Scenario 8: WorkOrderCatalog::fromConfig does not connect until summary() is called' => function (): void {
        $connects = 0;
        $catalog = new WorkOrderCatalog(static function () use (&$connects): PDO {
            $connects++;
            throw new RuntimeException('no database');
        });
        assert_same(0, $connects, 'no connect on construction:');
        assert_throws(static fn () => $catalog->summary(), RuntimeException::class, 'summary connects:');
        assert_same(1, $connects, 'exactly one connect per call:');
        $fromConfig = WorkOrderCatalog::fromConfig(['db' => ['name' => '']]);
        assert_true($fromConfig instanceof WorkOrderCatalog, 'built without connecting:');
        assert_throws(static fn () => $fromConfig->summary(), RuntimeException::class, 'connect happens on call:');
    },
];

$skipReason = test_db_skip_reason();
if ($skipReason !== null) {
    echo "SKIP tests/api/work_order_summary_test.php (live tests): {$skipReason}\n";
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

/** Inserts a fixture work order with an explicit id; status/priority resolved by code. */
$insertOrder = static function (PDO $pdo, int $id, string $status, string $priority, ?int $assigneeId = null) use ($lookupId): void {
    $insert = $pdo->prepare(
        'INSERT INTO work_orders (id, created_at, creator_user_id, assignee_user_id, status_id, location_id, level3_typology_id, priority_id, description)'
        . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $insert->execute([$id, sprintf('2026-08-01 10:00:%02d', $id % 60), 1, $assigneeId, $lookupId($pdo, 'statuses', $status), 34, 1, $lookupId($pdo, 'priorities', $priority), "fixture {$id}"]);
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

/** Sum of by_status counts over statuses whose is_closed = 0, read from the database. */
$openStatusTotal = static function (PDO $pdo, array $summary): int {
    $open = $pdo->query('SELECT code FROM statuses WHERE is_closed = 0')->fetchAll(PDO::FETCH_COLUMN);
    $total = 0;
    foreach ($summary['by_status'] as $entry) {
        if (in_array($entry['code'], $open, true)) {
            $total += $entry['count'];
        }
    }
    return $total;
};

$tests += [
    'Scenario 1: counts match two orders created through create-work-order plus fixtures; empty statuses and priorities are 0' => function () use ($freshSeeded, $insertToken, $insertOrder, $realRouter, $call, $json, $expectedSummary, $assertShape, $assertStandardHeaders, $liveCatalog, $openStatusTotal): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 1, 3600);
        $f = $realRouter();
        // L3 1 defaults to HIGH, L3 15 to LOW (docs/seed-data.md).
        $assigned = $call($f['router'], 'create-work-order', "Bearer {$token}", $json(['location_id' => 34, 'level3_typology_id' => 1, 'assignee_user_id' => 2, 'description' => 'El aire de la 214 no enfría']));
        $pending = $call($f['router'], 'create-work-order', "Bearer {$token}", $json(['location_id' => 61, 'level3_typology_id' => 15, 'description' => 'Vaciar la piscina']));
        assert_same(200, $assigned['status'], 'create assigned status:');
        assert_same(200, $pending['status'], 'create pending status:');
        assert_same(['ASSIGNED', 'HIGH'], [$assigned['body']['work_order']['status']['code'], $assigned['body']['work_order']['priority']['code']], 'created assigned:');
        assert_same(['PENDING', 'LOW'], [$pending['body']['work_order']['status']['code'], $pending['body']['work_order']['priority']['code']], 'created pending:');
        $insertOrder($pdo, 3, 'SOLVING', 'HIGH', 3);
        $insertOrder($pdo, 4, 'SOLVED', 'HIGH', 3);
        $insertOrder($pdo, 5, 'SOLVED', 'MEDIUM', 4);
        $insertOrder($pdo, 6, 'CANCELLED', 'MEDIUM');

        $expected = $expectedSummary(
            ['PENDING' => 1, 'ASSIGNED' => 1, 'SOLVING' => 1, 'SOLVED' => 2, 'CANCELLED' => 1],
            ['HIGH' => 2, 'MEDIUM' => 0, 'LOW' => 1]
        );
        $classResult = $liveCatalog()->summary();
        $assertShape($classResult, 'class');
        assert_same($expected, $classResult, 'class summary:');

        $result = $call($f['router'], 'get-work-orders-summary', "Bearer {$token}");
        assert_same(200, $result['status'], 'route status:');
        $assertStandardHeaders($result['headers'], 'route');
        assert_same($expected, $result['body'], 'route body:');
        assert_same($json($classResult), $result['raw'], 'route raw equals the class result:');
        assert_contains('"name":"En resolución"', $result['raw'], 'raw unescaped:');
        assert_true(preg_match('/"count":"/', $result['raw']) !== 1, 'counts are not strings:');
        assert_same(array_sum(array_column($classResult['open_by_priority'], 'count')), $openStatusTotal($pdo, $classResult), 'open priority total equals open status total:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 2: closed orders are excluded from the priority counts; one SOLVING HIGH order makes HIGH 1' => function () use ($freshSeeded, $insertToken, $insertOrder, $realRouter, $call, $expectedSummary, $liveCatalog, $openStatusTotal): void {
        [$pdo] = $freshSeeded();
        $insertOrder($pdo, 1, 'SOLVED', 'HIGH', 2);
        $insertOrder($pdo, 2, 'SOLVED', 'HIGH', 3);
        $insertOrder($pdo, 3, 'CANCELLED', 'HIGH');
        $insertOrder($pdo, 4, 'PENDING', 'LOW');
        $insertOrder($pdo, 5, 'ASSIGNED', 'MEDIUM', 4);
        $before = $expectedSummary(
            ['PENDING' => 1, 'ASSIGNED' => 1, 'SOLVED' => 2, 'CANCELLED' => 1],
            ['HIGH' => 0, 'MEDIUM' => 1, 'LOW' => 1]
        );
        $summary = $liveCatalog()->summary();
        assert_same($before, $summary, 'closed HIGH orders not counted:');
        assert_same(2, $openStatusTotal($pdo, $summary), 'open status total:');

        $insertOrder($pdo, 6, 'SOLVING', 'HIGH', 1);
        $after = $expectedSummary(
            ['PENDING' => 1, 'ASSIGNED' => 1, 'SOLVING' => 1, 'SOLVED' => 2, 'CANCELLED' => 1],
            ['HIGH' => 1, 'MEDIUM' => 1, 'LOW' => 1]
        );
        assert_same($after, $liveCatalog()->summary(), 'SOLVING HIGH counted:');
        $token = $insertToken($pdo, 2, 3600);
        $f = $realRouter();
        $result = $call($f['router'], 'get-work-orders-summary', "Bearer {$token}");
        assert_same(200, $result['status'], 'route status:');
        assert_same($after, $result['body'], 'route body:');
    },

    'Scenario 3: an empty table gives the exact all-zero body (5 + 3 entries)' => function () use ($freshSeeded, $insertToken, $realRouter, $call, $expectedSummary, $emptyRaw, $liveCatalog, $assertShape): void {
        [$pdo] = $freshSeeded();
        assert_same($expectedSummary([], []), $liveCatalog()->summary(), 'class all zeros:');
        $token = $insertToken($pdo, 3, 3600);
        $f = $realRouter();
        $result = $call($f['router'], 'get-work-orders-summary', "Bearer {$token}");
        assert_same(200, $result['status'], 'route status:');
        assert_same($emptyRaw, $result['raw'], 'route raw:');
        $assertShape($result['body'], 'route');
    },

    'Scenario 4: codes, names and order come from the lookup tables' => function () use ($freshSeeded, $insertOrder, $liveCatalog, $statusOrder, $priorityOrder, $statusNames, $priorityNames): void {
        [$pdo] = $freshSeeded();
        $insertOrder($pdo, 1, 'PENDING', 'MEDIUM');
        $summary = $liveCatalog()->summary();
        $dbStatuses = $pdo->query('SELECT code, name FROM statuses ORDER BY sort_order')->fetchAll(PDO::FETCH_ASSOC);
        $dbPriorities = $pdo->query('SELECT code, name FROM priorities ORDER BY sort_order DESC')->fetchAll(PDO::FETCH_ASSOC);
        assert_same(array_column($dbStatuses, 'code'), array_column($summary['by_status'], 'code'), 'status codes equal the table order:');
        assert_same(array_column($dbStatuses, 'name'), array_column($summary['by_status'], 'name'), 'status names equal the table:');
        assert_same(array_column($dbPriorities, 'code'), array_column($summary['open_by_priority'], 'code'), 'priority codes equal the table order DESC:');
        assert_same(array_column($dbPriorities, 'name'), array_column($summary['open_by_priority'], 'name'), 'priority names equal the table:');
        assert_same($statusOrder, array_column($summary['by_status'], 'code'), 'status code literals:');
        assert_same(array_values($statusNames), array_column($summary['by_status'], 'name'), 'status name literals:');
        assert_same($priorityOrder, array_column($summary['open_by_priority'], 'code'), 'priority code literals:');
        assert_same(array_values($priorityNames), array_column($summary['open_by_priority'], 'name'), 'priority name literals:');
        foreach (array_merge($summary['by_status'], $summary['open_by_priority']) as $i => $entry) {
            assert_same(['code', 'name', 'count'], array_keys($entry), "entry {$i} keys:");
            assert_true(is_int($entry['count']), "entry {$i} count is int:");
        }
    },

    'Scenario 5: body ignored: empty, {} and unrelated keys give the identical 200; unreadable bodies 400' => function () use ($freshSeeded, $insertToken, $insertOrder, $realRouter, $call, $invalidJson): void {
        [$pdo] = $freshSeeded();
        $insertOrder($pdo, 1, 'SOLVED', 'LOW');
        $insertOrder($pdo, 2, 'PENDING', 'HIGH');
        $token = $insertToken($pdo, 4, 3600);
        $f = $realRouter();
        $raws = [];
        foreach (['', '{}', '{"status":"SOLVED","open_only":true,"priority":"LOW"}'] as $body) {
            $result = $call($f['router'], 'get-work-orders-summary', "Bearer {$token}", $body);
            assert_same(200, $result['status'], "'{$body}' status:");
            $raws[$result['raw']] = true;
        }
        assert_same(1, count($raws), 'identical bodies:');
        foreach (['[1]', 'null', '{bad'] as $body) {
            foreach (['valid token' => "Bearer {$token}", 'no token' => null] as $label => $authorization) {
                $bad = $call($f['router'], 'get-work-orders-summary', $authorization, $body);
                assert_same(400, $bad['status'], "{$body} {$label} status:");
                assert_same($invalidJson, $bad['body'], "{$body} {$label} body:");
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
            $result = $call($f['router'], 'get-work-orders-summary', "Bearer {$token}");
            assert_same(401, $result['status'], "{$label} status:");
            assert_same($unauthenticated, $result['body'], "{$label} body:");
        }
        assert_same(200, $call($f['router'], 'get-work-orders-summary', "Bearer {$valid}")['status'], 'the valid token still works:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 7: reading changes no row count; workOrders(), workOrder() and workOrderPage() still agree with the data' => function () use ($freshSeeded, $insertToken, $insertOrder, $realRouter, $call, $liveCatalog, $rowCounts): void {
        [$pdo] = $freshSeeded();
        $insertOrder($pdo, 1, 'PENDING', 'LOW');
        $insertOrder($pdo, 2, 'ASSIGNED', 'HIGH', 2);
        $insertOrder($pdo, 3, 'SOLVED', 'MEDIUM', 3);
        $token = $insertToken($pdo, 1, 3600);
        $f = $realRouter();
        $before = $rowCounts($pdo);
        assert_same(12, count($before), 'tables counted:');
        $summary = $liveCatalog()->summary();
        assert_same(200, $call($f['router'], 'get-work-orders-summary', "Bearer {$token}")['status'], 'route status:');
        assert_same($before, $rowCounts($pdo), 'row counts unchanged:');

        $catalog = $liveCatalog();
        assert_same([3, 2, 1], array_column($catalog->workOrders(), 'id'), 'workOrders ids newest first:');
        $detail = $catalog->workOrder(2);
        assert_true(is_array($detail), 'workOrder(2) found:');
        assert_same(['ASSIGNED', 'HIGH', []], [$detail['status']['code'], $detail['priority']['code'], $detail['status_history']], 'workOrder(2) fields:');
        assert_same(null, $catalog->workOrder(99), 'workOrder(99) null:');
        $open = $catalog->workOrderPage(new WorkOrderListCriteria(openOnly: true), 50, 0);
        assert_same(2, $open['total'], 'open page total:');
        assert_same($open['total'], array_sum(array_column($summary['open_by_priority'], 'count')), 'open page total equals the open priority total:');
        assert_same(3, array_sum(array_column($summary['by_status'], 'count')), 'by_status total equals the rows:');
    },

    'Scenario 8 (HTTP): over php -S, login + summary 200 (zeros, then after two creates) / no token 401 / [1] 400 / GET 405 (leaves the baseline schema)' => function () use ($freshSeeded, $schemaPath, $usernames, $unauthenticated, $invalidJson, $expectedSummary, $emptyRaw): void {
        [, $passwords] = $freshSeeded();
        $assertHeaders = static function (array $response, string $label): void {
            assert_same('application/json; charset=utf-8', http_header($response['headers'], 'Content-Type'), "{$label} Content-Type:");
            assert_same('no-store', http_header($response['headers'], 'Cache-Control'), "{$label} Cache-Control:");
            assert_same('nosniff', http_header($response['headers'], 'X-Content-Type-Options'), "{$label} nosniff:");
        };
        try {
            $server = start_dev_server(APP_ROOT . '/public');
            try {
                $base = $server['base_url'];
                $login = http_request('POST', "{$base}/api/login", json_encode(['username' => 'pvazquez', 'password' => $passwords['pvazquez']], JSON_THROW_ON_ERROR));
                assert_same(200, $login['status'], 'login status:');
                $token = json_decode($login['body'], true)['token'] ?? null;
                assert_true(is_string($token) && preg_match('/^[0-9a-f]{64}$/D', $token) === 1, 'login token is 64 hex:');
                $auth = ['Authorization' => "Bearer {$token}"];

                $empty = http_request('POST', "{$base}/api/get-work-orders-summary", '{}', $auth);
                $assertHeaders($empty, 'empty');
                assert_same(200, $empty['status'], 'empty status:');
                assert_same($emptyRaw, $empty['body'], 'empty raw body:');

                foreach ([['location_id' => 34, 'level3_typology_id' => 1, 'assignee_user_id' => 4, 'description' => 'El aire de la 214 no enfría'], ['location_id' => 61, 'level3_typology_id' => 15, 'description' => 'Vaciar la piscina']] as $i => $body) {
                    $created = http_request('POST', "{$base}/api/create-work-order", json_encode($body, JSON_THROW_ON_ERROR), $auth);
                    assert_same(200, $created['status'], "create #{$i} status:");
                }
                $after = http_request('POST', "{$base}/api/get-work-orders-summary", '', $auth);
                assert_same(200, $after['status'], 'after status:');
                assert_same($expectedSummary(['PENDING' => 1, 'ASSIGNED' => 1], ['HIGH' => 1, 'LOW' => 1]), json_decode($after['body'], true), 'after body:');
                foreach ($usernames as $i => $username) {
                    assert_true(!str_contains($after['body'], $username), "raw body has no seeded username #{$i}:");
                }
                assert_true(!str_contains($after['body'], $token), 'raw body has no token:');

                $none = http_request('POST', "{$base}/api/get-work-orders-summary", '{}');
                $assertHeaders($none, 'no token');
                assert_same(401, $none['status'], 'no token status:');
                assert_same($unauthenticated, json_decode($none['body'], true), 'no token body:');

                $bad = http_request('POST', "{$base}/api/get-work-orders-summary", '[1]');
                assert_same(400, $bad['status'], '[1] status:');
                assert_same($invalidJson, json_decode($bad['body'], true), '[1] body:');

                $get = http_request('GET', "{$base}/api/get-work-orders-summary", null, $auth);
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
