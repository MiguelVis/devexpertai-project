<?php
// Tests for POST api/update-work-order, App\WorkOrder\UpdateWorkOrderHandler and
// App\WorkOrder\WorkOrderLifecycle (feature api-update-work-order, docs/specs/api-update-work-order.md).
// Connection-free tests always run. The live and HTTP tests run only against a disposable hm_*
// database named in config/config.php (db.name); otherwise this file prints one SKIP line for them.
// Each live test re-applies db/schema.sql first; the last one re-applies it again so the database
// is left at the baseline. Technicians come from App\Db\Seeder::run() with random per-run
// passwords (the real ones in config/config.php are never read). Tokens are never printed.

declare(strict_types=1);

use App\Api\ApiError;
use App\Api\Request;
use App\Api\Router;
use App\Auth\AuthenticatedUser;
use App\Auth\Token;
use App\Catalog\WorkOrderCatalog;
use App\Db\Seeder;
use App\WorkOrder\UpdateWorkOrderHandler;
use App\WorkOrder\WorkOrderLifecycle;

$schemaPath = APP_ROOT . '/db/schema.sql';
$seedSqlPath = APP_ROOT . '/db/seed.sql';
$usernames = ['jgarcia', 'jmartin', 'pvazquez', 'srodriguez'];

$unauthenticated = ['error' => ['code' => 'UNAUTHENTICATED', 'message' => 'Tu sesión no es válida o ha caducado. Vuelve a iniciar sesión.']];
$closedBody = ['error' => ['code' => 'WORK_ORDER_CLOSED', 'message' => 'El parte de trabajo está cerrado y ya no se puede modificar.']];
$notFoundBody = ['error' => ['code' => 'WORK_ORDER_NOT_FOUND', 'message' => 'Parte de trabajo no encontrado.']];
$transitionMessages = [
    'transition' => 'Ese cambio de estado no está permitido para este parte.',
    'needs' => 'El estado indicado requiere un técnico asignado.',
    'noassign' => 'El estado indicado no admite técnico asignado.',
];
/** @return array<string, mixed> */
$conflictBody = static fn (string $message): array => ['error' => ['code' => 'INVALID_STATUS_TRANSITION', 'message' => $message]];
/** @return array<string, mixed> the exact 422 body for $fields */
$validationBody = static fn (array $fields): array => [
    'error' => ['code' => 'VALIDATION_ERROR', 'message' => 'Revisa los campos marcados.', 'fields' => $fields],
];

$shapeMessages = [
    'id' => 'Indica un parte de trabajo válido.',
    'location_id' => 'Indica una localización válida.',
    'level3_typology_id' => 'Indica una tipología 3 válida.',
    'assignee_user_id' => 'Indica un técnico válido.',
    'priority' => 'Indica una prioridad válida.',
    'status' => 'Indica un estado válido.',
];

/** @return array{router: Router, log: ArrayObject} */
$realRouter = static function (): array {
    $log = new ArrayObject();
    $router = new Router(require APP_ROOT . '/src/Api/routes.php', static function (string $line) use ($log): void {
        $log[] = $line;
    });
    return ['router' => $router, 'log' => $log];
};

/** @return array{router: Router, log: ArrayObject} a Router with one probe route calling $handler as technician $userId */
$probeRouter = static function (UpdateWorkOrderHandler $handler, int $userId = 1): array {
    $log = new ArrayObject();
    $user = new AuthenticatedUser($userId, 'Probe', 'User');
    $router = new Router(
        ['update-probe' => static fn (Request $request): array => $handler($request->withUser($user))],
        static function (string $line) use ($log): void {
            $log[] = $line;
        }
    );
    return ['router' => $router, 'log' => $log];
};

/** @return array{status: int, body: array<string, mixed>, raw: string, headers: array<string, string>} */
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
    $outPath = tempnam(sys_get_temp_dir(), 'uwo');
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

$json = static fn (array $body): string => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);

$tests = [
    'Lifecycle table: every open status x requested status (or none) x assignee after (none or set) gives the documented target or 409 message' => function () use ($transitionMessages): void {
        // [current, requested, assigneeAfter => expected]: a status code, or t / n / a for the three 409 messages.
        $p = WorkOrderLifecycle::PENDING;
        $a = WorkOrderLifecycle::ASSIGNED;
        $s = WorkOrderLifecycle::SOLVING;
        $d = WorkOrderLifecycle::SOLVED;
        $c = WorkOrderLifecycle::CANCELLED;
        $table = [
            [$p, null, $p, $a], [$p, $p, $p, 'noassign'], [$p, $a, 'needs', $a], [$p, $s, 'transition', 'transition'],
            [$p, $d, 'transition', 'transition'], [$p, $c, $c, $c],
            [$a, null, $p, $a], [$a, $p, $p, 'noassign'], [$a, $a, 'needs', $a], [$a, $s, 'needs', $s],
            [$a, $d, 'transition', 'transition'], [$a, $c, $c, $c],
            [$s, null, 'needs', $s], [$s, $p, 'transition', 'transition'], [$s, $a, 'transition', 'transition'],
            [$s, $s, 'needs', $s], [$s, $d, 'needs', $d], [$s, $c, $c, $c],
        ];
        $count = 0;
        foreach ($table as [$current, $requested, $withoutAssignee, $withAssignee]) {
            foreach ([[null, $withoutAssignee], [7, $withAssignee]] as [$assigneeAfter, $expected]) {
                $label = "{$current} + " . ($requested ?? 'no status') . ' + assignee ' . ($assigneeAfter === null ? 'none' : 'set');
                $count++;
                if (isset($transitionMessages[$expected])) {
                    $error = assert_throws(static fn () => WorkOrderLifecycle::resolve($current, $requested, $assigneeAfter), ApiError::class, $label . ':');
                    assert_same(409, $error->status, "{$label} status:");
                    assert_same('INVALID_STATUS_TRANSITION', $error->errorCode, "{$label} code:");
                    assert_same($transitionMessages[$expected], $error->getMessage(), "{$label} message:");
                    assert_same([], $error->fields, "{$label} no fields:");
                } else {
                    assert_same($expected, WorkOrderLifecycle::resolve($current, $requested, $assigneeAfter), "{$label}:");
                }
            }
        }
        assert_same(36, $count, 'all 3 x 6 x 2 combinations:');
    },

    'Scenario 8: malformed bodies get the 422 with every failing key and the handler never connects' => function () use ($probeRouter, $call, $validationBody, $shapeMessages, $json): void {
        $calls = 0;
        $handler = new UpdateWorkOrderHandler(static function () use (&$calls): PDO {
            $calls++;
            throw new RuntimeException('must not connect');
        });
        $f = $probeRouter($handler);
        $badIds = ['null' => null, 'numeric string' => '34', 'integral float' => 34.0, 'fraction' => 1.5, 'zero' => 0,
            'negative' => -1, 'true' => true, 'false' => false, 'array' => [34], 'empty array' => [], 'object' => ['id' => 34], 'empty string' => ''];
        $cases = [];
        $cases['empty body'] = ['{}', ['id']];
        $cases['empty raw body'] = ['', ['id']];
        foreach ($badIds as $label => $value) {
            $cases["id {$label}"] = [$json(['id' => $value]), ['id']];
        }
        foreach (['location_id', 'level3_typology_id'] as $field) {
            foreach ($badIds as $label => $value) {
                $cases["{$field} {$label}"] = [$json(['id' => 1, $field => $value]), [$field]];
            }
        }
        foreach ($badIds as $label => $value) {
            if ($value === null) {
                continue; // null unassigns
            }
            $cases["assignee_user_id {$label}"] = [$json(['id' => 1, 'assignee_user_id' => $value]), ['assignee_user_id']];
        }
        foreach (['priority', 'status'] as $field) {
            foreach (['int' => 1, 'null' => null, 'true' => true, 'false' => false, 'array' => ['LOW'], 'empty array' => [], 'object' => ['code' => 'LOW'], 'float' => 1.0] as $label => $value) {
                $cases["{$field} {$label}"] = [$json(['id' => 1, $field => $value]), [$field]];
            }
        }
        $cases['everything wrong'] = [
            '{"id":"1","location_id":0,"level3_typology_id":"3","assignee_user_id":1.0,"priority":null,"status":5}',
            ['id', 'location_id', 'level3_typology_id', 'assignee_user_id', 'priority', 'status'],
        ];
        foreach ($cases as $label => [$raw, $failing]) {
            $expected = [];
            foreach ($failing as $field) {
                $expected[$field] = $shapeMessages[$field];
            }
            $result = $call($f['router'], 'update-probe', null, $raw);
            assert_same(422, $result['status'], "{$label} status:");
            assert_same($validationBody($expected), $result['body'], "{$label} body:");
        }
        assert_same(0, $calls, 'connect never called:');
        assert_same(0, count($f['log']), 'nothing logged:');

        foreach (['id only' => ['id' => 1], 'ignored keys only' => ['id' => 1, 'description' => 5, 'creator_user_id' => 'x'],
            'unassign' => ['id' => 1, 'assignee_user_id' => null], 'all keys' => ['id' => 1, 'location_id' => 34, 'level3_typology_id' => 1,
                'assignee_user_id' => 2, 'priority' => 'LOW', 'status' => 'ASSIGNED']] as $label => $body) {
            $before = $calls;
            $result = $call($f['router'], 'update-probe', null, $json($body));
            assert_same(500, $result['status'], "{$label} reaches connect (500 from the throwing connect):");
            assert_same($before + 1, $calls, "{$label} connected once:");
        }
    },

    'the handler takes the actor from requireUser(): unwrapped it fails before validating or connecting' => function (): void {
        $calls = 0;
        $handler = new UpdateWorkOrderHandler(static function () use (&$calls): PDO {
            $calls++;
            throw new RuntimeException('must not connect');
        });
        assert_throws(static fn () => $handler(new Request('POST', 'update-work-order', ['id' => 1], [])), LogicException::class, 'no user:');
        assert_same(0, $calls, 'no connect:');
    },

    'Scenario 14: update-work-order is registered, protected and lazy; requiring routes.php loads no config, DB, guard or handler' => function () use ($runPhp): void {
        $code = 'require ' . var_export(APP_ROOT . '/src/bootstrap.php', true) . ';'
            . '$r = require APP_ROOT . "/src/Api/routes.php";'
            . '$inc = array_map(static fn ($f) => strtolower(str_replace("\\\\", "/", $f)), get_included_files());'
            . '$cfg = strtolower(str_replace("\\\\", "/", APP_ROOT . "/config/config.php"));'
            . 'echo json_encode(["registered" => array_key_exists("update-work-order", $r),'
            . ' "protected" => ($r["update-work-order"] ?? null) instanceof App\\Auth\\ProtectedEndpoint,'
            . ' "config_file" => in_array($cfg, $inc, true),'
            . ' "config_class" => class_exists("App\\\\Config", false), "connection_class" => class_exists("App\\\\Db\\\\Connection", false),'
            . ' "guard_class" => class_exists("App\\\\Auth\\\\TokenGuard", false),'
            . ' "handler_class" => class_exists("App\\\\WorkOrder\\\\UpdateWorkOrderHandler", false)]);';
        $result = json_decode($runPhp($code), true);
        assert_true(is_array($result), 'subprocess returned a result:');
        assert_same(
            ['registered' => true, 'protected' => true, 'config_file' => false, 'config_class' => false, 'connection_class' => false, 'guard_class' => false, 'handler_class' => false],
            $result,
            'route and loaded classes:'
        );
    },

    'Scenario 14: missing or malformed Authorization gets the identical 401 before any validation, nothing logged' => function () use ($realRouter, $call, $unauthenticated): void {
        $f = $realRouter();
        $hex = bin2hex(random_bytes(32));
        $raws = [];
        $headers = ['no header' => null, 'empty' => '', 'Basic' => "Basic {$hex}", 'token alone' => $hex,
            '63 hex' => 'Bearer ' . substr($hex, 0, 63), 'uppercase' => 'Bearer ' . strtoupper(str_repeat('ab', 32))];
        foreach ($headers as $label => $authorization) {
            foreach (['{}', '{"id":"x"}', '{"id":1,"status":"SOLVED"}'] as $i => $body) {
                $result = $call($f['router'], 'update-work-order', $authorization, $body);
                assert_same(401, $result['status'], "{$label} #{$i} status:");
                assert_same($unauthenticated, $result['body'], "{$label} #{$i} body:");
                $raws[$result['raw']] = true;
            }
        }
        assert_same(1, count($raws), 'identical raw bodies:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 14: Router errors for update-work-order: GET 405 + Allow, bad JSON 400, near-miss names 404' => function () use ($realRouter, $call): void {
        $f = $realRouter();
        $hex = bin2hex(random_bytes(32));
        $get = $call($f['router'], 'update-work-order', "Bearer {$hex}", '', 'GET');
        assert_same(405, $get['status'], 'GET status:');
        assert_same('POST', $get['headers']['Allow'] ?? null, 'GET Allow:');
        foreach (['[1]', '[]', '"x"', 'null', '{bad'] as $raw) {
            $bad = $call($f['router'], 'update-work-order', "Bearer {$hex}", $raw);
            assert_same(400, $bad['status'], "{$raw} status:");
            assert_same('INVALID_JSON', $bad['body']['error']['code'] ?? null, "{$raw} code:");
        }
        foreach (['update-work-orders', 'update-workorder', 'update-work-order-', 'Update-work-order', 'update-order'] as $name) {
            assert_same(404, $call($f['router'], $name, "Bearer {$hex}")['status'], "near-miss {$name} 404:");
        }
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'source scan: src/WorkOrder update code locks the row, uses one UTC_TIMESTAMP, code lookups, no names, ids or I/O' => function (): void {
        $handler = (string) file_get_contents(APP_ROOT . '/src/WorkOrder/UpdateWorkOrderHandler.php');
        $lifecycle = (string) file_get_contents(APP_ROOT . '/src/WorkOrder/WorkOrderLifecycle.php');
        foreach (['FROM work_orders WHERE id = ? FOR UPDATE', "'SELECT UTC_TIMESTAMP()'", "WHERE code = ?'", 'SELECT id, code, is_closed FROM statuses WHERE id = ?',
            'beginTransaction()', 'commit()', 'rollBack()', 'inTransaction()', '$request->requireUser()', '=== $code', 'WorkOrderLifecycle::resolve('] as $needle) {
            assert_contains($needle, $handler, "handler uses {$needle}:");
        }
        assert_same(1, substr_count($handler, 'UTC_TIMESTAMP()'), 'UTC_TIMESTAMP() appears once:');
        assert_true(strpos($handler, 'WHERE id = ? FOR UPDATE') < strpos($handler, 'WorkOrderLifecycle::resolve('), 'the row is locked before the lifecycle is checked:');
        foreach (['handler' => $handler, 'lifecycle' => $lifecycle] as $which => $code) {
            foreach (['Pendiente', 'Asignado', 'En resolución', 'Resuelto', 'Cancelado', 'Baja', 'Media', 'Alta'] as $name) {
                assert_true(preg_match('/\b' . preg_quote($name, '/') . '\b/u', $code) !== 1, "{$which}: no {$name} name:");
            }
            $patterns = ['/CURRENT_TIMESTAMP/i', '/\bNOW\s*\(/i', '/SELECT\s+\*/i', '/\bstrcasecmp\b/', '/\bstrtoupper\b/', '/\bstrtolower\b/',
                '/\berror_log\s*\(/', '/\becho\b/', '/\bprint\b/', '/\bheader\s*\(/', '/\bexit\b/', '/\bdie\b/', '/\bstatic\s+\$/',
                '/\bfile_put_contents\s*\(/', '/\bfwrite\s*\(/', '/\bSTD(IN|OUT|ERR)\b/', '/php:\/\//',
                "/body\\[\\s*'(creator|creator_user_id|user_id|status_id|priority_id|created_at|changed_by_user_id)'/"];
            foreach ($patterns as $pattern) {
                assert_true(preg_match($pattern, $code) !== 1, "{$which}: no match for {$pattern}:");
            }
        }
        assert_true(!str_contains($lifecycle, 'PDO') && !str_contains($lifecycle, '->prepare(') && !str_contains($lifecycle, '->query('), 'lifecycle is pure:');
        assert_same(1, preg_match_all('/INSERT INTO work_order_status_history/', $handler), 'one history INSERT:');
    },
];

$skipReason = test_db_skip_reason();
if ($skipReason !== null) {
    echo "SKIP tests/api/update_work_order_test.php (live tests): {$skipReason}\n";
    return $tests;
}

/** @return array{0: PDO, 1: array<string, string>} fresh schema seeded with random per-run passwords */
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

/** @return array<string, int> table => row count */
$rowCounts = static function (PDO $pdo): array {
    $counts = [];
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $counts[(string) $table] = (int) $pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn();
    }
    ksort($counts);
    return $counts;
};

$lookupId = static function (PDO $pdo, string $table, string $code): int {
    $select = $pdo->prepare("SELECT id FROM {$table} WHERE code = ?");
    $select->execute([$code]);
    $id = $select->fetchColumn();
    if ($id === false) {
        throw new RuntimeException("No {$table} row for {$code}");
    }
    return (int) $id;
};

/** Inserts a work order fixture (creator 1, one history entry for its status) and returns its id. */
$makeOrder = static function (PDO $pdo, string $status, ?int $assignee, int $l3 = 1, int $location = 34, string $priority = 'HIGH', string $description = 'El aire de la 214 no enfría') use ($lookupId): int {
    $insert = $pdo->prepare(
        'INSERT INTO work_orders (created_at, creator_user_id, assignee_user_id, status_id, location_id, level3_typology_id, priority_id, description)'
        . " VALUES ('2026-01-02 03:04:05', 1, ?, ?, ?, ?, ?, ?)"
    );
    $insert->bindValue(1, $assignee, $assignee === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
    $insert->bindValue(2, $lookupId($pdo, 'statuses', $status), PDO::PARAM_INT);
    $insert->bindValue(3, $location, PDO::PARAM_INT);
    $insert->bindValue(4, $l3, PDO::PARAM_INT);
    $insert->bindValue(5, $lookupId($pdo, 'priorities', $priority), PDO::PARAM_INT);
    $insert->bindValue(6, $description, PDO::PARAM_STR);
    $insert->execute();
    $id = (int) $pdo->lastInsertId();
    $history = $pdo->prepare("INSERT INTO work_order_status_history (work_order_id, status_id, changed_at, changed_by_user_id) VALUES (?, ?, '2026-01-02 03:04:05', 1)");
    $history->execute([$id, $lookupId($pdo, 'statuses', $status)]);
    return $id;
};

/** @return array<string, mixed>|null the work_orders row with status and priority as codes */
$orderRow = static function (PDO $pdo, int $id): ?array {
    $select = $pdo->prepare(
        'SELECT w.id, w.created_at, w.creator_user_id, w.assignee_user_id, s.code AS status, w.location_id, w.level3_typology_id,'
        . ' p.code AS priority, w.description'
        . ' FROM work_orders w JOIN statuses s ON s.id = w.status_id JOIN priorities p ON p.id = w.priority_id WHERE w.id = ?'
    );
    $select->execute([$id]);
    $row = $select->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        return null;
    }
    $row['assignee_user_id'] = $row['assignee_user_id'] === null ? null : (int) $row['assignee_user_id'];
    $row['id'] = (int) $row['id'];
    $row['location_id'] = (int) $row['location_id'];
    $row['level3_typology_id'] = (int) $row['level3_typology_id'];
    $row['creator_user_id'] = (int) $row['creator_user_id'];
    return $row;
};

/** @return list<array{string, int, string, int}> history as [status code, user id, changed_at, age in seconds], oldest first */
$history = static function (PDO $pdo, int $id): array {
    $select = $pdo->prepare(
        'SELECT s.code, h.changed_by_user_id, h.changed_at, TIMESTAMPDIFF(SECOND, h.changed_at, UTC_TIMESTAMP()) AS age'
        . ' FROM work_order_status_history h JOIN statuses s ON s.id = h.status_id WHERE h.work_order_id = ? ORDER BY h.id'
    );
    $select->execute([$id]);
    return array_map(static fn (array $r): array => [(string) $r['code'], (int) $r['changed_by_user_id'], (string) $r['changed_at'], (int) $r['age']], $select->fetchAll(PDO::FETCH_ASSOC));
};

/** @return list<string> */
$historyCodes = static fn (PDO $pdo, int $id): array => array_map(static fn (array $h): string => $h[0], $history($pdo, $id));

$tests += [
    'Scenario 1: assign (implicit and explicit) gives ASSIGNED with one history entry by the token user at a current UTC time' => function () use ($freshSeeded, $insertToken, $realRouter, $call, $json, $makeOrder, $orderRow, $history): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 3, 3600);
        $f = $realRouter();
        foreach (['implicit' => ['assignee_user_id' => 2], 'explicit' => ['status' => 'ASSIGNED', 'assignee_user_id' => 2]] as $label => $extra) {
            $id = $makeOrder($pdo, 'PENDING', null);
            $result = $call($f['router'], 'update-work-order', "Bearer {$token}", $json(['id' => $id] + $extra));
            assert_same(200, $result['status'], "{$label} status:");
            assert_same(['work_order'], array_keys($result['body']), "{$label} top-level keys:");
            $order = $result['body']['work_order'];
            assert_same(['code' => 'ASSIGNED', 'name' => 'Asignado'], $order['status'], "{$label} status body:");
            assert_same(2, $order['assignee']['id'] ?? null, "{$label} assignee body:");
            $row = $orderRow($pdo, $id);
            assert_same('ASSIGNED', $row['status'], "{$label} stored status:");
            assert_same(2, $row['assignee_user_id'], "{$label} stored assignee:");
            $h = $history($pdo, $id);
            assert_same(['PENDING', 'ASSIGNED'], array_map(static fn (array $e): string => $e[0], $h), "{$label} history codes:");
            assert_same(3, $h[1][1], "{$label} history user is the token user:");
            assert_true($h[1][3] >= 0 && $h[1][3] <= 60, "{$label} changed_at is current UTC (age {$h[1][3]}):");
            assert_same(2, count($order['status_history']), "{$label} response history:");
            assert_same(3, $order['status_history'][1]['user']['id'], "{$label} response history user:");
        }
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 2: unassign gives PENDING with one entry; status PENDING alone while assigned is a 409' => function () use ($freshSeeded, $insertToken, $realRouter, $call, $json, $makeOrder, $orderRow, $historyCodes, $conflictBody, $transitionMessages): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 1, 3600);
        $f = $realRouter();
        $id = $makeOrder($pdo, 'ASSIGNED', 2);
        $result = $call($f['router'], 'update-work-order', "Bearer {$token}", $json(['id' => $id, 'assignee_user_id' => null]));
        assert_same(200, $result['status'], 'unassign status:');
        assert_same(['code' => 'PENDING', 'name' => 'Pendiente'], $result['body']['work_order']['status'], 'unassign status body:');
        assert_same(null, $result['body']['work_order']['assignee'], 'unassign assignee body:');
        assert_same(null, $orderRow($pdo, $id)['assignee_user_id'], 'stored NULL assignee:');
        assert_same(['ASSIGNED', 'PENDING'], $historyCodes($pdo, $id), 'history:');

        $id2 = $makeOrder($pdo, 'ASSIGNED', 2);
        $result = $call($f['router'], 'update-work-order', "Bearer {$token}", $json(['id' => $id2, 'status' => 'PENDING']));
        assert_same(409, $result['status'], 'PENDING with assignee status:');
        assert_same($conflictBody($transitionMessages['noassign']), $result['body'], 'PENDING with assignee body:');
        assert_same('ASSIGNED', $orderRow($pdo, $id2)['status'], 'unchanged:');
        assert_same(['ASSIGNED'], $historyCodes($pdo, $id2), 'no new history:');
    },

    'Scenario 3: SOLVING needs an assignee and an ASSIGNED order' => function () use ($freshSeeded, $insertToken, $realRouter, $call, $json, $makeOrder, $orderRow, $historyCodes, $conflictBody, $transitionMessages): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 1, 3600);
        $f = $realRouter();
        $pending = $makeOrder($pdo, 'PENDING', null);
        $result = $call($f['router'], 'update-work-order', "Bearer {$token}", $json(['id' => $pending, 'status' => 'SOLVING']));
        assert_same(409, $result['status'], 'PENDING -> SOLVING status:');
        assert_same($conflictBody($transitionMessages['transition']), $result['body'], 'PENDING -> SOLVING body:');
        $result = $call($f['router'], 'update-work-order', "Bearer {$token}", $json(['id' => $pending, 'status' => 'SOLVING', 'assignee_user_id' => 2]));
        assert_same(409, $result['status'], 'PENDING -> SOLVING with assignee in one call status:');
        assert_same($conflictBody($transitionMessages['transition']), $result['body'], 'PENDING -> SOLVING with assignee body:');
        assert_same(['status' => 'PENDING', 'assignee_user_id' => null], ['status' => $orderRow($pdo, $pending)['status'], 'assignee_user_id' => $orderRow($pdo, $pending)['assignee_user_id']], 'pending unchanged:');

        $assigned = $makeOrder($pdo, 'ASSIGNED', 2);
        $result = $call($f['router'], 'update-work-order', "Bearer {$token}", $json(['id' => $assigned, 'status' => 'SOLVING']));
        assert_same(200, $result['status'], 'ASSIGNED -> SOLVING status:');
        assert_same(['code' => 'SOLVING', 'name' => 'En resolución'], $result['body']['work_order']['status'], 'SOLVING body:');
        assert_same(['ASSIGNED', 'SOLVING'], $historyCodes($pdo, $assigned), 'SOLVING history:');

        $result = $call($f['router'], 'update-work-order', "Bearer {$token}", $json(['id' => $assigned, 'assignee_user_id' => null]));
        assert_same(409, $result['status'], 'unassign SOLVING status:');
        assert_same($conflictBody($transitionMessages['needs']), $result['body'], 'unassign SOLVING body:');
        $row = $orderRow($pdo, $assigned);
        assert_same(['SOLVING', 2], [$row['status'], $row['assignee_user_id']], 'SOLVING order unchanged:');
        assert_same(['ASSIGNED', 'SOLVING'], $historyCodes($pdo, $assigned), 'no new history:');

        // The back-moves the diagram does not draw are rejected.
        foreach (['ASSIGNED', 'PENDING'] as $status) {
            $result = $call($f['router'], 'update-work-order', "Bearer {$token}", $json(['id' => $assigned, 'status' => $status]));
            assert_same(409, $result['status'], "SOLVING -> {$status} status:");
            assert_same($conflictBody($transitionMessages['transition']), $result['body'], "SOLVING -> {$status} body:");
        }
    },

    'Scenario 4: SOLVED only from SOLVING and then the order is closed' => function () use ($freshSeeded, $insertToken, $realRouter, $call, $json, $makeOrder, $orderRow, $historyCodes, $conflictBody, $transitionMessages): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 1, 3600);
        $f = $realRouter();
        foreach (['ASSIGNED' => 2, 'PENDING' => null] as $from => $assignee) {
            $id = $makeOrder($pdo, $from, $assignee);
            $result = $call($f['router'], 'update-work-order', "Bearer {$token}", $json(['id' => $id, 'status' => 'SOLVED']));
            assert_same(409, $result['status'], "{$from} -> SOLVED status:");
            assert_same($conflictBody($transitionMessages['transition']), $result['body'], "{$from} -> SOLVED body:");
            assert_same($from, $orderRow($pdo, $id)['status'], "{$from} unchanged:");
        }
        $id = $makeOrder($pdo, 'SOLVING', 2);
        $result = $call($f['router'], 'update-work-order', "Bearer {$token}", $json(['id' => $id, 'status' => 'SOLVED']));
        assert_same(200, $result['status'], 'SOLVING -> SOLVED status:');
        assert_same(['code' => 'SOLVED', 'name' => 'Resuelto'], $result['body']['work_order']['status'], 'SOLVED body:');
        assert_same(['SOLVING', 'SOLVED'], $historyCodes($pdo, $id), 'history:');
        $again = $call($f['router'], 'update-work-order', "Bearer {$token}", $json(['id' => $id, 'status' => 'CANCELLED']));
        assert_same(409, $again['status'], 'closed afterwards:');
        assert_same('WORK_ORDER_CLOSED', $again['body']['error']['code'] ?? null, 'closed code:');
    },

    'Scenario 5: CANCELLED from every open status, assignee kept or cleared, one entry each' => function () use ($freshSeeded, $insertToken, $realRouter, $call, $json, $makeOrder, $orderRow, $historyCodes): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 4, 3600);
        $f = $realRouter();
        $cases = [
            'PENDING' => [['PENDING', null], []],
            'PENDING + assignee' => [['PENDING', null], ['assignee_user_id' => 3]],
            'ASSIGNED kept' => [['ASSIGNED', 2], []],
            'ASSIGNED cleared' => [['ASSIGNED', 2], ['assignee_user_id' => null]],
            'SOLVING kept' => [['SOLVING', 2], []],
            'SOLVING cleared' => [['SOLVING', 2], ['assignee_user_id' => null]],
        ];
        foreach ($cases as $label => [[$from, $assignee], $extra]) {
            $id = $makeOrder($pdo, $from, $assignee);
            $result = $call($f['router'], 'update-work-order', "Bearer {$token}", $json(['id' => $id, 'status' => 'CANCELLED'] + $extra));
            assert_same(200, $result['status'], "{$label} status:");
            assert_same(['code' => 'CANCELLED', 'name' => 'Cancelado'], $result['body']['work_order']['status'], "{$label} body:");
            assert_same('CANCELLED', $orderRow($pdo, $id)['status'], "{$label} stored:");
            assert_same([$from, 'CANCELLED'], $historyCodes($pdo, $id), "{$label} history:");
        }
    },

    'Scenario 6: closed orders reject every body with 409 WORK_ORDER_CLOSED and change nothing' => function () use ($freshSeeded, $insertToken, $realRouter, $call, $json, $makeOrder, $rowCounts, $closedBody, $orderRow, $historyCodes): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 1, 3600);
        $f = $realRouter();
        $bodies = [
            'no-op' => [],
            'status change' => ['status' => 'PENDING'],
            'same status' => ['status' => 'SOLVED'],
            'priority only' => ['priority' => 'LOW'],
            'reassign' => ['assignee_user_id' => 3],
            'unassign' => ['assignee_user_id' => null],
            'location' => ['location_id' => 61],
            'L3' => ['level3_typology_id' => 3],
        ];
        foreach (['SOLVED' => 2, 'CANCELLED' => null] as $status => $assignee) {
            $id = $makeOrder($pdo, $status, $assignee);
            $beforeRow = $orderRow($pdo, $id);
            $beforeHistory = $historyCodes($pdo, $id);
            $beforeCounts = $rowCounts($pdo);
            foreach ($bodies as $label => $extra) {
                $result = $call($f['router'], 'update-work-order', "Bearer {$token}", $json(['id' => $id] + $extra));
                assert_same(409, $result['status'], "{$status} {$label} status:");
                assert_same($closedBody, $result['body'], "{$status} {$label} body:");
            }
            assert_same($beforeRow, $orderRow($pdo, $id), "{$status} row unchanged:");
            assert_same($beforeHistory, $historyCodes($pdo, $id), "{$status} history unchanged:");
            assert_same($beforeCounts, $rowCounts($pdo), "{$status} counts unchanged:");
        }
    },

    'Scenario 7: location, priority and reassignment edits write no history; L3 change resets the priority to the new default unless one is sent' => function () use ($freshSeeded, $insertToken, $realRouter, $call, $json, $makeOrder, $orderRow, $historyCodes, $lookupId): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 1, 3600);
        $f = $realRouter();
        $id = $makeOrder($pdo, 'ASSIGNED', 2);
        $result = $call($f['router'], 'update-work-order', "Bearer {$token}", $json(['id' => $id, 'location_id' => 61, 'priority' => 'LOW', 'assignee_user_id' => 3]));
        assert_same(200, $result['status'], 'edit status:');
        $row = $orderRow($pdo, $id);
        assert_same([61, 'LOW', 3, 'ASSIGNED', 1], [$row['location_id'], $row['priority'], $row['assignee_user_id'], $row['status'], $row['level3_typology_id']], 'edited fields:');
        assert_same(['ASSIGNED'], $historyCodes($pdo, $id), 'no history entry:');
        assert_same(61, $result['body']['work_order']['location']['id'], 'response location:');
        assert_same('LOW', $result['body']['work_order']['priority']['code'], 'response priority:');
        assert_same(3, $result['body']['work_order']['assignee']['id'], 'response assignee:');

        // L3 1 defaults to HIGH, L3 3 to LOW (seed). Same L3 without priority keeps the stored priority.
        $result = $call($f['router'], 'update-work-order', "Bearer {$token}", $json(['id' => $id, 'level3_typology_id' => 1]));
        assert_same('LOW', $orderRow($pdo, $id)['priority'], 'same L3, priority unchanged:');
        $result = $call($f['router'], 'update-work-order', "Bearer {$token}", $json(['id' => $id, 'priority' => 'MEDIUM']));
        assert_same('MEDIUM', $orderRow($pdo, $id)['priority'], 'priority override:');
        $result = $call($f['router'], 'update-work-order', "Bearer {$token}", $json(['id' => $id, 'level3_typology_id' => 3]));
        assert_same(200, $result['status'], 'L3 change status:');
        $row = $orderRow($pdo, $id);
        assert_same([3, 'LOW'], [$row['level3_typology_id'], $row['priority']], 'L3 change resets to the new default (LOW):');
        $result = $call($f['router'], 'update-work-order', "Bearer {$token}", $json(['id' => $id, 'level3_typology_id' => 1]));
        assert_same('HIGH', $orderRow($pdo, $id)['priority'], 'L3 back to 1 resets to HIGH:');
        $result = $call($f['router'], 'update-work-order', "Bearer {$token}", $json(['id' => $id, 'level3_typology_id' => 3, 'priority' => 'MEDIUM']));
        $row = $orderRow($pdo, $id);
        assert_same([3, 'MEDIUM'], [$row['level3_typology_id'], $row['priority']], 'L3 change with explicit priority keeps the given one:');

        $pdo->prepare('UPDATE level3_typologies SET default_priority_id = ? WHERE id = 1')->execute([$lookupId($pdo, 'priorities', 'MEDIUM')]);
        $call($f['router'], 'update-work-order', "Bearer {$token}", $json(['id' => $id, 'level3_typology_id' => 1]));
        assert_same('MEDIUM', $orderRow($pdo, $id)['priority'], 'default follows the database row after a fixture change:');
        assert_same(['ASSIGNED'], $historyCodes($pdo, $id), 'still no history entry:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 8 (live): unknown ids and codes get the existence 422 with exactly the failing keys; nothing written; 404 for an unknown order' => function () use ($freshSeeded, $insertToken, $realRouter, $call, $json, $validationBody, $rowCounts, $makeOrder, $notFoundBody): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 1, 3600);
        $f = $realRouter();
        $id = $makeOrder($pdo, 'PENDING', null);
        $before = $rowCounts($pdo);
        $location = ['location_id' => 'La localización indicada no existe.'];
        $level3 = ['level3_typology_id' => 'La tipología 3 indicada no existe.'];
        $assignee = ['assignee_user_id' => 'El técnico indicado no existe.'];
        $priority = ['priority' => 'Indica una prioridad válida.'];
        $status = ['status' => 'Indica un estado válido.'];
        $cases = [
            'unknown location' => [['location_id' => 999], $location],
            'unknown L3' => [['level3_typology_id' => 999], $level3],
            'unknown assignee' => [['assignee_user_id' => 999], $assignee],
            'all unknown' => [['location_id' => 999, 'level3_typology_id' => 999, 'assignee_user_id' => 999, 'priority' => 'URGENT', 'status' => 'DONE'], $location + $level3 + $assignee + $priority + $status],
            'location and status' => [['location_id' => 999, 'status' => 'solving'], $location + $status],
        ];
        foreach (['low', 'LOW ', ' LOW', '', 'URGENT', 'Alta', "HIGH\n"] as $code) {
            $cases['priority ' . json_encode($code)] = [['priority' => $code], $priority];
        }
        foreach (['pending', 'PENDING ', 'solving', 'SOLVING ', 'Pendiente', 'Resuelto', '', 'DONE', "SOLVED\n"] as $code) {
            $cases['status ' . json_encode($code)] = [['status' => $code], $status];
        }
        foreach ($cases as $label => [$overrides, $fields]) {
            $result = $call($f['router'], 'update-work-order', "Bearer {$token}", $json(['id' => $id] + $overrides));
            assert_same(422, $result['status'], "{$label} status:");
            assert_same($validationBody($fields), $result['body'], "{$label} body:");
            // A bad reference on an unknown order id is still 422 (existence precedes 404).
            $missing = $call($f['router'], 'update-work-order', "Bearer {$token}", $json(['id' => 4242] + $overrides));
            assert_same($validationBody($fields), $missing['body'], "{$label} on an unknown order:");
        }
        assert_same($before, $rowCounts($pdo), 'row counts unchanged:');

        foreach ([4242, PHP_INT_MAX, 4294967296] as $unknown) {
            $result = $call($f['router'], 'update-work-order', "Bearer {$token}", $json(['id' => $unknown, 'priority' => 'LOW']));
            assert_same(404, $result['status'], "unknown id {$unknown} status:");
            assert_same($notFoundBody, $result['body'], "unknown id {$unknown} body:");
        }
        assert_same($before, $rowCounts($pdo), 'row counts unchanged after 404s:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 9: creator, created_at, description, id-like, status_id, priority_id and user keys are ignored' => function () use ($freshSeeded, $insertToken, $realRouter, $call, $json, $makeOrder, $orderRow, $historyCodes, $history): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 2, 3600);
        $f = $realRouter();
        $id = $makeOrder($pdo, 'PENDING', null, 1, 34, 'HIGH', "  Descripción original ñ\n");
        $before = $orderRow($pdo, $id);
        $ignored = ['creator_user_id' => 4, 'creator' => 4, 'created_at' => '2000-01-01 00:00:00', 'description' => 'otra',
            'status_id' => 5, 'priority_id' => 1, 'changed_by_user_id' => 4, 'user_id' => 4, 'level1_typology_id' => 3, 'level2_typology_id' => 9, 'work_order_id' => 999];
        $result = $call($f['router'], 'update-work-order', "Bearer {$token}", $json(['id' => $id, 'assignee_user_id' => 1] + $ignored));
        assert_same(200, $result['status'], 'status:');
        $row = $orderRow($pdo, $id);
        assert_true($row['description'] === $before['description'], 'description byte-identical:');
        assert_same([$before['creator_user_id'], $before['created_at'], $before['priority'], 'ASSIGNED'], [$row['creator_user_id'], $row['created_at'], $row['priority'], $row['status']], 'creator, created_at, priority untouched, status by lifecycle:');
        $h = $history($pdo, $id);
        assert_same(2, count($h), 'one new history entry:');
        assert_same(2, $h[1][1], 'actor is the token user, not the body:');
        assert_same(['PENDING', 'ASSIGNED'], $historyCodes($pdo, $id), 'history codes:');
    },

    'Scenario 10 and 11: a body with only id is a no-op (200, nothing written); every success equals get-work-order read independently' => function () use ($freshSeeded, $insertToken, $realRouter, $call, $json, $makeOrder, $rowCounts): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 1, 3600);
        $f = $realRouter();
        $id = $makeOrder($pdo, 'ASSIGNED', 2);
        $before = $rowCounts($pdo);
        $catalog = new WorkOrderCatalog(static fn (): PDO => $pdo);
        $expected = $catalog->workOrder($id);
        foreach (['id only' => [], 'ignored keys' => ['description' => 'x', 'creator_user_id' => 3], 'same assignee' => ['assignee_user_id' => 2],
            'same status' => ['status' => 'ASSIGNED'], 'same priority' => ['priority' => 'HIGH'], 'same L3' => ['level3_typology_id' => 1]] as $label => $extra) {
            $result = $call($f['router'], 'update-work-order', "Bearer {$token}", $json(['id' => $id] + $extra));
            assert_same(200, $result['status'], "{$label} status:");
            assert_same(['work_order' => $expected], $result['body'], "{$label} equals the stored detail:");
        }
        assert_same($before, $rowCounts($pdo), 'row counts unchanged:');

        $changed = $call($f['router'], 'update-work-order', "Bearer {$token}", $json(['id' => $id, 'status' => 'SOLVING', 'location_id' => 61]));
        assert_same(200, $changed['status'], 'change status:');
        assert_same(['work_order' => $catalog->workOrder($id)], $changed['body'], 'response equals WorkOrderCatalog::workOrder():');
        // get-work-order adds status.is_closed and lifecycle (ui-edit-work-order); update-work-order does not.
        $read = $call($f['router'], 'get-work-order', "Bearer {$token}", $json(['id' => $id]))['body'];
        unset($read['work_order']['lifecycle'], $read['work_order']['status']['is_closed']);
        assert_same(['work_order' => $catalog->workOrder($id)], $read, 'response equals get-work-order without the edit hints:');
    },

    'Scenario 12: a failing history insert rolls back the update; the exception propagates and the PDO is not in a transaction' => function () use ($freshSeeded, $makeOrder, $orderRow, $historyCodes, $rowCounts): void {
        [$pdo] = $freshSeeded();
        $db = App\Config::loadDefault()['db'];
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', (string) ($db['host'] ?? '127.0.0.1'), (int) ($db['port'] ?? 3306), (string) $db['name']);
        $failing = new class ($dsn, (string) ($db['user'] ?? ''), (string) ($db['password'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]) extends PDO {
            public int $updates = 0;

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                if (str_contains($query, 'UPDATE work_orders')) {
                    $this->updates++;
                }
                if (str_contains($query, 'work_order_status_history')) {
                    throw new RuntimeException('forced history failure');
                }
                return parent::prepare($query, $options);
            }
        };
        $id = $makeOrder($pdo, 'PENDING', null);
        $beforeRow = $orderRow($pdo, $id);
        $beforeCounts = $rowCounts($pdo);
        $handler = new UpdateWorkOrderHandler(static fn (): PDO => $failing);
        $request = (new Request('POST', 'update-work-order', ['id' => $id, 'assignee_user_id' => 2, 'location_id' => 61], []))->withUser(new AuthenticatedUser(1, 'Probe', 'User'));
        assert_throws(static fn () => $handler($request), RuntimeException::class, 'status change with a failing history insert:');
        assert_same(1, $failing->updates, 'the order UPDATE ran before the failure:');
        assert_true(!$failing->inTransaction(), 'PDO not left in a transaction:');
        assert_same($beforeRow, $orderRow($pdo, $id), 'order row unchanged (rolled back):');
        assert_same(['PENDING'], $historyCodes($pdo, $id), 'history unchanged:');
        assert_same($beforeCounts, $rowCounts($pdo), 'row counts unchanged:');
    },

    'Scenario 13: the row lock makes a concurrent update wait (lock-wait error), and sequential replays add one entry only' => function () use ($freshSeeded, $insertToken, $makeOrder, $orderRow, $historyCodes, $realRouter, $call, $json): void {
        [$pdo] = $freshSeeded();
        $db = App\Config::loadDefault()['db'];
        $id = $makeOrder($pdo, 'PENDING', null);
        $connectB = static function () use ($db): PDO {
            $b = App\Db\Connection::fromConfig($db);
            $b->exec('SET SESSION innodb_lock_wait_timeout = 1');
            return $b;
        };
        $handler = new UpdateWorkOrderHandler($connectB);
        $request = (new Request('POST', 'update-work-order', ['id' => $id, 'assignee_user_id' => 2], []))->withUser(new AuthenticatedUser(1, 'Probe', 'User'));

        $a = test_db_connect();
        $a->beginTransaction();
        try {
            $lock = $a->prepare('SELECT status_id FROM work_orders WHERE id = ? FOR UPDATE');
            $lock->execute([$id]);
            $lock->fetchAll();
            $started = microtime(true);
            assert_throws(static fn () => $handler($request), PDOException::class, 'blocked by the row lock:');
            assert_true(microtime(true) - $started >= 0.5, 'it waited for the lock before failing:');
            // A no-op request never writes, so only the locking SELECT itself can make it wait.
            $noop = (new Request('POST', 'update-work-order', ['id' => $id], []))->withUser(new AuthenticatedUser(1, 'Probe', 'User'));
            assert_throws(static fn () => $handler($noop), PDOException::class, 'a no-op request waits for the lock too (the SELECT locks the row):');
        } finally {
            if ($a->inTransaction()) {
                $a->rollBack();
            }
        }
        assert_same('PENDING', $orderRow($pdo, $id)['status'], 'nothing written while locked:');
        assert_same(['PENDING'], $historyCodes($pdo, $id), 'no history while locked:');

        $result = $handler($request);
        assert_same('ASSIGNED', $result['work_order']['status']['code'], 'after the lock is released it succeeds:');
        assert_same(['PENDING', 'ASSIGNED'], $historyCodes($pdo, $id), 'one entry:');

        // Replays see the true current state: the second identical request is a no-op, another user adds nothing.
        $handler($request);
        $other = (new Request('POST', 'update-work-order', ['id' => $id, 'status' => 'ASSIGNED', 'assignee_user_id' => 2], []))->withUser(new AuthenticatedUser(3, 'Other', 'User'));
        $handler($other);
        assert_same(['PENDING', 'ASSIGNED'], $historyCodes($pdo, $id), 'still one ASSIGNED entry:');
    },

    'Scenario 14 (live): unknown and expired tokens get the identical 401 and nothing is written' => function () use ($freshSeeded, $insertToken, $realRouter, $call, $json, $unauthenticated, $rowCounts, $makeOrder, $orderRow): void {
        [$pdo] = $freshSeeded();
        $valid = $insertToken($pdo, 1, 3600);
        $id = $makeOrder($pdo, 'PENDING', null);
        $cases = [
            'never issued' => bin2hex(random_bytes(32)),
            'stored hash as token' => Token::hash($valid),
            'expired 1 second ago' => $insertToken($pdo, 1, -1),
            'expired 1 day ago' => $insertToken($pdo, 2, -86400),
        ];
        $before = $rowCounts($pdo);
        $beforeRow = $orderRow($pdo, $id);
        $f = $realRouter();
        foreach ($cases as $label => $token) {
            $result = $call($f['router'], 'update-work-order', "Bearer {$token}", $json(['id' => $id, 'assignee_user_id' => 2]));
            assert_same(401, $result['status'], "{$label} status:");
            assert_same($unauthenticated, $result['body'], "{$label} body:");
        }
        assert_same($before, $rowCounts($pdo), 'row counts unchanged:');
        assert_same($beforeRow, $orderRow($pdo, $id), 'order unchanged:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 15: over php -S, login, create, assign, start, solve (4 ordered history entries), then 409 closed, 422, 404, 401 (leaves the baseline schema)' => function () use ($freshSeeded, $schemaPath, $unauthenticated, $json, $validationBody, $closedBody, $notFoundBody): void {
        [$pdo, $passwords] = $freshSeeded();
        try {
            $server = start_dev_server(APP_ROOT . '/public');
            try {
                $base = $server['base_url'];
                $login = http_request('POST', "{$base}/api/login", json_encode(['username' => 'pvazquez', 'password' => $passwords['pvazquez']], JSON_THROW_ON_ERROR));
                assert_same(200, $login['status'], 'login status:');
                $token = json_decode($login['body'], true)['token'] ?? null;
                assert_true(is_string($token) && preg_match('/^[0-9a-f]{64}$/D', $token) === 1, 'login token is 64 hex:');
                $auth = ['Authorization' => "Bearer {$token}"];
                $post = static fn (string $endpoint, array $body, array $headers) => http_request('POST', "{$base}/api/{$endpoint}", json_encode($body, JSON_THROW_ON_ERROR), $headers);

                $created = $post('create-work-order', ['location_id' => 34, 'level3_typology_id' => 1, 'description' => 'El aire de la 214 no enfría'], $auth);
                assert_same(200, $created['status'], 'create status:');
                $id = json_decode($created['body'], true)['work_order']['id'];

                $assigned = $post('update-work-order', ['id' => $id, 'assignee_user_id' => 2], $auth);
                assert_same('application/json; charset=utf-8', http_header($assigned['headers'], 'Content-Type'), 'Content-Type:');
                assert_same('no-store', http_header($assigned['headers'], 'Cache-Control'), 'Cache-Control:');
                assert_same(200, $assigned['status'], 'assign status:');
                assert_same('ASSIGNED', json_decode($assigned['body'], true)['work_order']['status']['code'] ?? null, 'assigned:');
                $started = $post('update-work-order', ['id' => $id, 'status' => 'SOLVING'], $auth);
                assert_same(200, $started['status'], 'start status:');
                $solved = $post('update-work-order', ['id' => $id, 'status' => 'SOLVED'], $auth);
                assert_same(200, $solved['status'], 'solve status:');
                $detail = json_decode($solved['body'], true)['work_order'];
                assert_same(['SOLVED'], [$detail['status']['code']], 'solved:');
                assert_same(['PENDING', 'ASSIGNED', 'SOLVING', 'SOLVED'], array_map(static fn (array $h): string => $h['status']['code'], $detail['status_history']), 'history order:');
                assert_same([3, 3, 3, 3], array_map(static fn (array $h): int => $h['user']['id'], $detail['status_history']), 'history users:');

                $closed = $post('update-work-order', ['id' => $id, 'priority' => 'LOW'], $auth);
                assert_same(409, $closed['status'], 'closed status:');
                assert_same($closedBody, json_decode($closed['body'], true), 'closed body:');
                $invalid = $post('update-work-order', ['id' => $id, 'status' => 'solving'], $auth);
                assert_same(422, $invalid['status'], 'invalid status code status:');
                assert_same($validationBody(['status' => 'Indica un estado válido.']), json_decode($invalid['body'], true), 'invalid status body:');
                $unknown = $post('update-work-order', ['id' => 4242], $auth);
                assert_same(404, $unknown['status'], 'unknown order status:');
                assert_same($notFoundBody, json_decode($unknown['body'], true), 'unknown order body:');
                $none = $post('update-work-order', ['id' => $id], []);
                assert_same(401, $none['status'], 'no token status:');
                assert_same($unauthenticated, json_decode($none['body'], true), 'no token body:');
                $get = http_request('GET', "{$base}/api/update-work-order", null, $auth);
                assert_same(405, $get['status'], 'GET status:');
                assert_same('POST', http_header($get['headers'], 'Allow'), 'GET Allow:');
                assert_same(4, (int) $pdo->query('SELECT COUNT(*) FROM work_order_status_history')->fetchColumn(), 'four history rows:');
            } finally {
                stop_dev_server($server);
            }
        } finally {
            test_db_apply_sql_file(test_db_connect(), $schemaPath);
        }
    },
];

return $tests;
