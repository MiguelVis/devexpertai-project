<?php
// Tests for POST api/create-work-order and App\WorkOrder\CreateWorkOrderHandler
// (feature api-create-work-order, docs/specs/api-create-work-order.md).
// Connection-free tests always run. The live and HTTP tests run only against a disposable hm_*
// database named in config/config.php (db.name); otherwise this file prints one SKIP line for them.
// The in-process route tests use the real route table, whose handlers load config/config.php and
// so reach the same disposable database as test_db_connect().
// Each live test re-applies db/schema.sql first; the last one re-applies it again so the database
// is left at the baseline. Technicians come from App\Db\Seeder::run() with random per-run
// passwords (the real ones in config/config.php are never read). Tokens are never printed.

declare(strict_types=1);

use App\Api\Request;
use App\Api\Router;
use App\Auth\AuthenticatedUser;
use App\Auth\Token;
use App\Db\Seeder;
use App\WorkOrder\CreateWorkOrderHandler;

$schemaPath = APP_ROOT . '/db/schema.sql';
$seedSqlPath = APP_ROOT . '/db/seed.sql';
$usernames = ['jgarcia', 'jmartin', 'pvazquez', 'srodriguez'];

$unauthenticated = ['error' => ['code' => 'UNAUTHENTICATED', 'message' => 'Tu sesión no es válida o ha caducado. Vuelve a iniciar sesión.']];
$internal = ['error' => ['code' => 'INTERNAL_ERROR', 'message' => 'Error interno del servidor.']];

/** @return array<string, mixed> the exact 422 body for $fields */
$validationBody = static fn (array $fields): array => [
    'error' => ['code' => 'VALIDATION_ERROR', 'message' => 'Revisa los campos marcados.', 'fields' => $fields],
];

$shapeMessages = [
    'location_id' => 'Indica una localización válida.',
    'level3_typology_id' => 'Indica una tipología 3 válida.',
    'assignee_user_id' => 'Indica un técnico válido.',
    'priority' => 'Indica una prioridad válida.',
    'description' => 'La descripción es obligatoria.',
];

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
 * A Router with one probe route that calls $handler as technician $userId (no token check),
 * plus its capturing logger.
 *
 * @return array{router: Router, log: ArrayObject}
 */
$probeRouter = static function (CreateWorkOrderHandler $handler, int $userId = 1): array {
    $log = new ArrayObject();
    $user = new AuthenticatedUser($userId, 'Probe', 'User');
    $router = new Router(
        ['create-probe' => static fn (Request $request): array => $handler($request->withUser($user))],
        static function (string $line) use ($log): void {
            $log[] = $line;
        }
    );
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
    $outPath = tempnam(sys_get_temp_dir(), 'cwo');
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

/** A valid body (seed ids) with $overrides merged in; a null override value removes the key. */
$validBody = static function (array $overrides = []): array {
    $body = ['location_id' => 34, 'level3_typology_id' => 1, 'description' => 'El aire de la 214 no enfría'];
    foreach ($overrides as $key => $value) {
        if ($value === null) {
            unset($body[$key]);
        } else {
            $body[$key] = $value;
        }
    }
    return $body;
};

$json = static fn (array $body): string => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);

$tests = [
    'Scenario 8: routes are exactly the fourteen, all but login protected; requiring routes.php loads no config, DB, guard or handler' => function () use ($runPhp): void {
        $code = 'require ' . var_export(APP_ROOT . '/src/bootstrap.php', true) . ';'
            . '$r = require APP_ROOT . "/src/Api/routes.php";'
            . '$p = []; foreach ($r as $k => $h) { $p[$k] = $h instanceof App\\Auth\\ProtectedEndpoint; }'
            . '$inc = array_map(static fn ($f) => strtolower(str_replace("\\\\", "/", $f)), get_included_files());'
            . '$cfg = strtolower(str_replace("\\\\", "/", APP_ROOT . "/config/config.php"));'
            . 'echo json_encode(["protected" => $p, "config_file" => in_array($cfg, $inc, true),'
            . ' "config_class" => class_exists("App\\\\Config", false), "connection_class" => class_exists("App\\\\Db\\\\Connection", false),'
            . ' "guard_class" => class_exists("App\\\\Auth\\\\TokenGuard", false),'
            . ' "handler_class" => class_exists("App\\\\WorkOrder\\\\CreateWorkOrderHandler", false)]);';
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
                'handler_class' => false,
            ],
            $result,
            'routes and loaded classes:'
        );
    },

    'Scenario 5: malformed bodies get the 422 with every failing key and the handler never connects' => function () use ($probeRouter, $call, $validationBody, $shapeMessages, $json, $validBody): void {
        $calls = 0;
        $handler = new CreateWorkOrderHandler(static function () use (&$calls): PDO {
            $calls++;
            throw new RuntimeException('must not connect');
        });
        $f = $probeRouter($handler);
        $badIds = ['null' => null, 'numeric string' => '34', 'integral float' => 34.0, 'fraction' => 1.5, 'zero' => 0,
            'negative' => -1, 'true' => true, 'false' => false, 'array' => [34], 'empty array' => [], 'object' => ['id' => 34], 'empty string' => ''];
        $cases = [];
        $cases['empty body'] = ['{}', ['location_id', 'level3_typology_id', 'description']];
        $cases['empty raw body'] = ['', ['location_id', 'level3_typology_id', 'description']];
        foreach (['location_id', 'level3_typology_id'] as $field) {
            $missing = $validBody();
            unset($missing[$field]);
            $cases["{$field} missing"] = [$json($missing), [$field]];
            foreach ($badIds as $label => $value) {
                $body = $validBody();
                $body[$field] = $value;
                $cases["{$field} {$label}"] = [$json($body), [$field]];
            }
        }
        foreach ($badIds as $label => $value) {
            if ($value === null) {
                continue; // null means unassigned
            }
            $body = $validBody();
            $body['assignee_user_id'] = $value;
            $cases["assignee_user_id {$label}"] = [$json($body), ['assignee_user_id']];
        }
        foreach (['int' => 1, 'true' => true, 'false' => false, 'array' => ['LOW'], 'empty array' => [], 'object' => ['code' => 'LOW'], 'float' => 1.0] as $label => $value) {
            $body = $validBody();
            $body['priority'] = $value;
            $cases["priority {$label}"] = [$json($body), ['priority']];
        }
        foreach (['missing' => 'MISSING', 'null' => null, 'int' => 5, 'empty' => '', 'spaces' => '   ', 'whitespace' => " \t\r\n", 'array' => ['texto'], 'true' => true] as $label => $value) {
            $body = $validBody();
            if ($value === 'MISSING') {
                unset($body['description']);
            } else {
                $body['description'] = $value;
            }
            $cases["description {$label}"] = [$json($body), ['description']];
        }
        $cases['description 65536 spaces'] = [$json($validBody(['description' => str_repeat(' ', 65536)])), ['description']];
        $cases['everything wrong'] = ['{"location_id":"34","level3_typology_id":0,"assignee_user_id":1.0,"priority":3,"description":" "}',
            ['location_id', 'level3_typology_id', 'assignee_user_id', 'priority', 'description']];

        foreach ($cases as $label => [$raw, $failing]) {
            $expected = [];
            foreach ($failing as $field) {
                $expected[$field] = $shapeMessages[$field];
            }
            $result = $call($f['router'], 'create-probe', null, $raw);
            assert_same(422, $result['status'], "{$label} status:");
            assert_same($validationBody($expected), $result['body'], "{$label} body:");
        }

        $tooLong = $call($f['router'], 'create-probe', null, $json($validBody(['description' => str_repeat('a', 65536)])));
        assert_same($validationBody(['description' => 'La descripción es demasiado larga.']), $tooLong['body'], '65536 bytes:');
        $tooLongMultibyte = $call($f['router'], 'create-probe', null, $json($validBody(['description' => str_repeat('ñ', 32768)])));
        assert_same($validationBody(['description' => 'La descripción es demasiado larga.']), $tooLongMultibyte['body'], '32768 x ñ = 65536 bytes:');
        $tooLongAll = $call($f['router'], 'create-probe', null, '{"description":"' . str_repeat('a', 65536) . '"}');
        assert_same(
            $validationBody(['location_id' => $shapeMessages['location_id'], 'level3_typology_id' => $shapeMessages['level3_typology_id'], 'description' => 'La descripción es demasiado larga.']),
            $tooLongAll['body'],
            'too long with missing ids:'
        );

        assert_same(0, $calls, 'connect never called:');
        assert_same(0, count($f['log']), 'nothing logged:');

        // Well-formed bodies do reach the connection (proves the counter works).
        foreach (['minimal' => $validBody(), 'assignee and priority' => $validBody(['assignee_user_id' => 1, 'priority' => 'LOW']),
            '65535 bytes' => $validBody(['description' => str_repeat('a', 65535)])] as $label => $body) {
            $before = $calls;
            $result = $call($f['router'], 'create-probe', null, $json($body));
            assert_same(500, $result['status'], "{$label} reaches connect (500 from the throwing connect):");
            assert_same($before + 1, $calls, "{$label} connected once:");
        }
        $nulls = $call($f['router'], 'create-probe', null, '{"location_id":34,"level3_typology_id":1,"assignee_user_id":null,"priority":null,"description":"x"}');
        assert_same(500, $nulls['status'], 'explicit nulls for the optional keys are well-formed:');
    },

    'the handler takes the creator from requireUser(): unwrapped it fails before validating or connecting' => function (): void {
        $calls = 0;
        $handler = new CreateWorkOrderHandler(static function () use (&$calls): PDO {
            $calls++;
            throw new RuntimeException('must not connect');
        });
        assert_throws(static fn () => $handler(new Request('POST', 'create-work-order', ['creator_user_id' => 1], [])), LogicException::class, 'no user:');
        assert_same(0, $calls, 'no connect:');
    },

    'Scenario 8: missing or malformed Authorization gets the identical 401 before any validation, nothing logged' => function () use ($realRouter, $call, $unauthenticated, $assertStandardHeaders): void {
        $f = $realRouter();
        $hex = bin2hex(random_bytes(32));
        $raws = [];
        $headers = ['no header' => null, 'empty' => '', 'Basic' => "Basic {$hex}", 'token alone' => $hex,
            '63 hex' => 'Bearer ' . substr($hex, 0, 63), 'uppercase' => 'Bearer ' . strtoupper(str_repeat('ab', 32))];
        foreach ($headers as $label => $authorization) {
            foreach (['{}', '{"location_id":"x","description":""}', '{"location_id":34,"level3_typology_id":1,"description":"x"}'] as $i => $body) {
                $result = $call($f['router'], 'create-work-order', $authorization, $body);
                assert_same(401, $result['status'], "{$label} #{$i} status:");
                assert_same($unauthenticated, $result['body'], "{$label} #{$i} body:");
                $assertStandardHeaders($result['headers'], "{$label} #{$i}");
                $raws[$result['raw']] = true;
            }
        }
        assert_same(1, count($raws), 'identical raw bodies:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Router errors are unchanged for create-work-order: GET 405 + Allow, bad JSON 400, near-miss names 404' => function () use ($realRouter, $call): void {
        $f = $realRouter();
        $hex = bin2hex(random_bytes(32));
        $get = $call($f['router'], 'create-work-order', "Bearer {$hex}", '', 'GET');
        assert_same(405, $get['status'], 'GET status:');
        assert_same('POST', $get['headers']['Allow'] ?? null, 'GET Allow:');
        foreach (['[1]', '[]', '"x"', 'null', '{bad'] as $raw) {
            $bad = $call($f['router'], 'create-work-order', "Bearer {$hex}", $raw);
            assert_same(400, $bad['status'], "{$raw} status:");
            assert_same('INVALID_JSON', $bad['body']['error']['code'] ?? null, "{$raw} code:");
        }
        foreach (['create-work-orders', 'create-workorder', 'create-work-order-', 'Create-work-order', 'work-order'] as $name) {
            assert_same(404, $call($f['router'], $name, "Bearer {$hex}")['status'], "near-miss {$name} 404:");
        }
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'source scan: src/WorkOrder resolves codes by DB lookup, uses one UTC_TIMESTAMP and a transaction, no names, ids, defaults or I/O' => function (): void {
        $files = glob(APP_ROOT . '/src/WorkOrder/*.php') ?: [];
        assert_same(['CreateWorkOrderHandler.php', 'UpdateWorkOrderHandler.php', 'WorkOrderEditHints.php', 'WorkOrderLifecycle.php'], array_map('basename', $files), 'src/WorkOrder files:');
        $code = (string) file_get_contents(APP_ROOT . '/src/WorkOrder/CreateWorkOrderHandler.php');
        assert_contains("'SELECT id, code, name FROM priorities WHERE code = ?'", $code, 'priority lookup:');
        assert_contains("'SELECT id, code, name FROM statuses WHERE code = ?'", $code, 'status lookup:');
        assert_contains("'SELECT UTC_TIMESTAMP()'", $code, 'one UTC clock read:');
        assert_same(1, substr_count($code, 'UTC_TIMESTAMP()'), 'UTC_TIMESTAMP() appears once:');
        foreach (['beginTransaction()', 'commit()', 'rollBack()', 'inTransaction()', '$request->requireUser()', '=== $code',
            '->level3Typology(', '->locations()', '->assignableUsers()'] as $needle) {
            assert_contains($needle, $code, "uses {$needle}:");
        }
        foreach (['Pendiente', 'Asignado', 'En resolución', 'Resuelto', 'Cancelado', 'Baja', 'Media', 'Alta'] as $name) {
            assert_true(preg_match('/\b' . preg_quote($name, '/') . '\b/u', $code) !== 1, "no {$name} name:");
        }
        $patterns = ['/CURRENT_TIMESTAMP/i', '/\bNOW\s*\(/i', '/\bstrcasecmp\b/', '/\bstrtoupper\b/', '/\bstrtolower\b/',
            '/\berror_log\s*\(/', '/\becho\b/', '/\bprint\b/', '/\bheader\s*\(/', '/\bexit\b/', '/\bdie\b/', '/\bstatic\s+\$/',
            '/\bfile_put_contents\s*\(/', '/\bfwrite\s*\(/', '/\bSTD(IN|OUT|ERR)\b/', '/php:\/\//', "/body\\[\\s*'(creator|creator_user_id|user_id|status|status_id|priority_id|created_at|id)'/"];
        foreach ($patterns as $pattern) {
            assert_true(preg_match($pattern, $code) !== 1, "no match for {$pattern}:");
        }
        // No hard-coded status/priority ids: every INSERT value is a placeholder, every bound value a variable,
        // and no integer literal is assigned or returned outside a const.
        assert_same(2, preg_match_all('/VALUES \(([^)]*)\)/', $code, $values), 'two INSERT VALUES clauses:');
        foreach ($values[1] as $i => $list) {
            assert_true(preg_match('/^[?,\s]+$/D', $list) === 1, "VALUES #{$i} holds only placeholders:");
        }
        preg_match_all('/->bindValue\(\s*\d+\s*,\s*([^,]+),/', $code, $bound);
        assert_true(count($bound[1]) >= 12, 'bindValue calls found:');
        foreach ($bound[1] as $i => $value) {
            assert_true(str_starts_with(trim($value), '$'), "bound value #{$i} is a variable:");
        }
        foreach (preg_split('/\R/', $code) ?: [] as $n => $line) {
            if (str_contains($line, 'const ') || str_starts_with($line, 'declare(')) {
                continue;
            }
            $literalValue = '/(?<![=!<>])(=>|=(?![=>])|\?\?|\breturn)\s*-?\d+\s*[;,\]\)]|\?(?!\?)\s*-?\d+\s*:|:\s*-?\d+\s*;/';
            assert_true(preg_match($literalValue, $line) !== 1, 'no integer literal value on line ' . ($n + 1) . ':');
        }
    },
];

$skipReason = test_db_skip_reason();
if ($skipReason !== null) {
    echo "SKIP tests/api/create_work_order_test.php (live tests): {$skipReason}\n";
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

/** @return array<string, int> table => row count */
$rowCounts = static function (PDO $pdo): array {
    $counts = [];
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $counts[(string) $table] = (int) $pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn();
    }
    ksort($counts);
    return $counts;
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

/** @return array<string, mixed>|null the work_orders row with its seconds behind UTC_TIMESTAMP() */
$orderRow = static function (PDO $pdo, int $id): ?array {
    $select = $pdo->prepare(
        'SELECT id, created_at, creator_user_id, assignee_user_id, status_id, location_id, level3_typology_id, priority_id,'
        . ' description, LENGTH(description) AS description_bytes, TIMESTAMPDIFF(SECOND, created_at, UTC_TIMESTAMP()) AS age'
        . ' FROM work_orders WHERE id = ?'
    );
    $select->execute([$id]);
    $row = $select->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
};

/** @return list<array<string, mixed>> history rows of work order $id */
$historyRows = static function (PDO $pdo, int $id): array {
    $select = $pdo->prepare('SELECT work_order_id, status_id, changed_at, changed_by_user_id FROM work_order_status_history WHERE work_order_id = ? ORDER BY id');
    $select->execute([$id]);
    return $select->fetchAll(PDO::FETCH_ASSOC);
};

/** "YYYY-MM-DD HH:MM:SS" -> "YYYY-MM-DDTHH:MM:SSZ" */
$isoUtc = static fn (string $value): string => str_replace(' ', 'T', $value) . 'Z';

$tests += [
    'Scenario 1: with an assignee the order is ASSIGNED with the L3 default priority, one history row, UTC created_at' => function () use ($freshSeeded, $insertToken, $realRouter, $call, $json, $lookupId, $orderRow, $historyRows, $isoUtc, $assertStandardHeaders): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 1, 3600);
        $f = $realRouter();
        $result = $call($f['router'], 'create-work-order', "Bearer {$token}", $json(['location_id' => 34, 'level3_typology_id' => 1, 'assignee_user_id' => 1, 'description' => 'El aire de la 214 no enfría']));
        assert_same(200, $result['status'], 'status:');
        $assertStandardHeaders($result['headers'], 'create');
        $order = $result['body']['work_order'] ?? null;
        assert_true(is_array($order), 'work_order object:');
        assert_same(['work_order'], array_keys($result['body']), 'top-level keys:');
        assert_same(['id', 'created_at', 'status', 'priority'], array_keys($order), 'work_order keys:');
        assert_true(is_int($order['id']) && $order['id'] >= 1, 'id is a positive int:');
        assert_true(preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', (string) $order['created_at']) === 1, 'created_at format:');
        assert_same(['code' => 'ASSIGNED', 'name' => 'Asignado'], $order['status'], 'status:');
        assert_same(['code' => 'HIGH', 'name' => 'Alta'], $order['priority'], 'priority:');
        assert_contains('"name":"Asignado"', $result['raw'], 'raw unescaped:');

        $row = $orderRow($pdo, $order['id']);
        assert_true($row !== null, 'row stored:');
        assert_same(1, (int) $row['creator_user_id'], 'creator:');
        assert_same(1, (int) $row['assignee_user_id'], 'assignee:');
        assert_same($lookupId($pdo, 'statuses', 'ASSIGNED'), (int) $row['status_id'], 'status_id:');
        assert_same($lookupId($pdo, 'priorities', 'HIGH'), (int) $row['priority_id'], 'priority_id:');
        assert_same(34, (int) $row['location_id'], 'location:');
        assert_same(1, (int) $row['level3_typology_id'], 'L3:');
        assert_same('El aire de la 214 no enfría', $row['description'], 'description:');
        assert_true((int) $row['age'] >= 0 && (int) $row['age'] <= 60, 'created_at within 60 s of UTC_TIMESTAMP() (age ' . (int) $row['age'] . '):');
        assert_same($isoUtc((string) $row['created_at']), $order['created_at'], 'response created_at equals the row:');

        $history = $historyRows($pdo, $order['id']);
        assert_same(1, count($history), 'one history row:');
        assert_same((int) $row['status_id'], (int) $history[0]['status_id'], 'history status:');
        assert_same(1, (int) $history[0]['changed_by_user_id'], 'history changed_by:');
        assert_same($row['created_at'], $history[0]['changed_at'], 'changed_at = created_at:');
        assert_same(1, (int) $pdo->query('SELECT COUNT(*) FROM work_orders')->fetchColumn(), 'one order in total:');
        assert_same(1, (int) $pdo->query('SELECT COUNT(*) FROM work_order_status_history')->fetchColumn(), 'one history row in total:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 2: without an assignee (absent or null) the order is PENDING with a NULL assignee and one PENDING history row' => function () use ($freshSeeded, $insertToken, $realRouter, $call, $json, $lookupId, $orderRow, $historyRows): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 3, 3600);
        $f = $realRouter();
        $pending = $lookupId($pdo, 'statuses', 'PENDING');
        $bodies = [
            'absent' => ['location_id' => 61, 'level3_typology_id' => 15, 'description' => 'Vaciar la piscina'],
            'null' => ['location_id' => 61, 'level3_typology_id' => 15, 'assignee_user_id' => null, 'description' => 'Vaciar la piscina'],
        ];
        foreach ($bodies as $label => $body) {
            $result = $call($f['router'], 'create-work-order', "Bearer {$token}", $json($body));
            assert_same(200, $result['status'], "{$label} status:");
            assert_same(['code' => 'PENDING', 'name' => 'Pendiente'], $result['body']['work_order']['status'] ?? null, "{$label} status body:");
            assert_same(['code' => 'LOW', 'name' => 'Baja'], $result['body']['work_order']['priority'] ?? null, "{$label} priority body:");
            $id = $result['body']['work_order']['id'];
            $row = $orderRow($pdo, $id);
            assert_same(null, $row['assignee_user_id'], "{$label} assignee NULL:");
            assert_same(3, (int) $row['creator_user_id'], "{$label} creator:");
            assert_same($pending, (int) $row['status_id'], "{$label} status_id:");
            $history = $historyRows($pdo, $id);
            assert_same(1, count($history), "{$label} one history row:");
            assert_same($pending, (int) $history[0]['status_id'], "{$label} history PENDING:");
            assert_same(3, (int) $history[0]['changed_by_user_id'], "{$label} history changed_by:");
            assert_same($row['created_at'], $history[0]['changed_at'], "{$label} changed_at = created_at:");
        }
        assert_same(2, (int) $pdo->query('SELECT COUNT(*) FROM work_order_status_history')->fetchColumn(), 'two history rows in total:');
    },

    'Scenario 3: omitted/null priority takes the L3 default from the DB, a provided code is kept' => function () use ($freshSeeded, $insertToken, $realRouter, $call, $json, $lookupId, $orderRow): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 2, 3600);
        $f = $realRouter();
        $cases = [
            'omitted, L3 3' => [['level3_typology_id' => 3], 'LOW', 'Baja'],
            'null, L3 3' => [['level3_typology_id' => 3, 'priority' => null], 'LOW', 'Baja'],
            'omitted, L3 1' => [['level3_typology_id' => 1], 'HIGH', 'Alta'],
            'null, L3 1' => [['level3_typology_id' => 1, 'priority' => null], 'HIGH', 'Alta'],
            'LOW on L3 1' => [['level3_typology_id' => 1, 'priority' => 'LOW'], 'LOW', 'Baja'],
            'MEDIUM on L3 3' => [['level3_typology_id' => 3, 'priority' => 'MEDIUM'], 'MEDIUM', 'Media'],
            'HIGH on L3 3' => [['level3_typology_id' => 3, 'priority' => 'HIGH'], 'HIGH', 'Alta'],
        ];
        foreach ($cases as $label => [$extra, $code, $name]) {
            $result = $call($f['router'], 'create-work-order', "Bearer {$token}", $json(['location_id' => 34, 'description' => "caso {$label}"] + $extra));
            assert_same(200, $result['status'], "{$label} status:");
            assert_same(['code' => $code, 'name' => $name], $result['body']['work_order']['priority'] ?? null, "{$label} priority body:");
            assert_same($lookupId($pdo, 'priorities', $code), (int) $orderRow($pdo, $result['body']['work_order']['id'])['priority_id'], "{$label} priority_id:");
        }
        $update = $pdo->prepare('UPDATE level3_typologies SET default_priority_id = ? WHERE id = 3');
        $update->execute([$lookupId($pdo, 'priorities', 'MEDIUM')]);
        $changed = $call($f['router'], 'create-work-order', "Bearer {$token}", $json(['location_id' => 34, 'level3_typology_id' => 3, 'description' => 'default cambiado']));
        assert_same(200, $changed['status'], 'after fixture change status:');
        assert_same(['code' => 'MEDIUM', 'name' => 'Media'], $changed['body']['work_order']['priority'] ?? null, 'default follows the DB row:');
        assert_same($lookupId($pdo, 'priorities', 'MEDIUM'), (int) $orderRow($pdo, $changed['body']['work_order']['id'])['priority_id'], 'stored MEDIUM:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 4: unknown ids and priority codes get the existence 422 with exactly the failing keys; nothing written' => function () use ($freshSeeded, $insertToken, $realRouter, $call, $json, $validationBody, $rowCounts, $validBody): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 1, 3600);
        $f = $realRouter();
        $before = $rowCounts($pdo);
        $location = ['location_id' => 'La localización indicada no existe.'];
        $level3 = ['level3_typology_id' => 'La tipología 3 indicada no existe.'];
        $assignee = ['assignee_user_id' => 'El técnico indicado no existe.'];
        $priority = ['priority' => 'Indica una prioridad válida.'];
        $cases = [
            'unknown location' => [['location_id' => 999], $location],
            'location 68' => [['location_id' => 68], $location],
            'unknown L3' => [['level3_typology_id' => 999], $level3],
            'L3 23' => [['level3_typology_id' => 23], $level3],
            'unknown assignee' => [['assignee_user_id' => 999], $assignee],
            'assignee 5' => [['assignee_user_id' => 5], $assignee],
            'unknown L3 with omitted priority' => [['level3_typology_id' => 999, 'priority' => null], $level3],
            'all unknown' => [['location_id' => 999, 'level3_typology_id' => 999, 'assignee_user_id' => 999, 'priority' => 'URGENT'], $location + $level3 + $assignee + $priority],
            'location and priority' => [['location_id' => 999, 'priority' => 'low'], $location + $priority],
        ];
        foreach (['low', 'Low', 'LOW ', ' LOW', '', 'URGENT', 'Alta', 'medium', "HIGH\n", 'HIGH ', 'Media'] as $code) {
            $cases['priority ' . json_encode($code)] = [['priority' => $code], $priority];
        }
        foreach ($cases as $label => [$overrides, $fields]) {
            $body = $validBody();
            foreach ($overrides as $key => $value) {
                $body[$key] = $value;
            }
            $result = $call($f['router'], 'create-work-order', "Bearer {$token}", $json($body));
            assert_same(422, $result['status'], "{$label} status:");
            assert_same($validationBody($fields), $result['body'], "{$label} body:");
        }
        assert_same($before, $rowCounts($pdo), 'row counts unchanged:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 5 (live): a 65535-byte description and padded or non-ASCII text are stored verbatim' => function () use ($freshSeeded, $insertToken, $realRouter, $call, $json, $orderRow): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 4, 3600);
        $f = $realRouter();
        $max = str_repeat('a', 65533) . 'ñ';
        assert_same(65535, strlen($max), 'fixture is 65535 bytes:');
        foreach (['65535 bytes' => $max, 'padded' => '  texto  ', 'newlines' => "línea 1\nlínea 2\n", 'non-ASCII' => 'Grifo de la piscina, señal rota'] as $label => $description) {
            $result = $call($f['router'], 'create-work-order', "Bearer {$token}", $json(['location_id' => 61, 'level3_typology_id' => 3, 'description' => $description]));
            assert_same(200, $result['status'], "{$label} status:");
            $row = $orderRow($pdo, $result['body']['work_order']['id']);
            assert_true($row['description'] === $description, "{$label} stored byte-identical:");
            assert_same(strlen($description), (int) $row['description_bytes'], "{$label} stored length:");
        }
    },

    'Scenario 6: creator only from the token; body creator/status/priority_id/created_at/id keys have no effect' => function () use ($freshSeeded, $insertToken, $realRouter, $call, $json, $lookupId, $orderRow, $historyRows): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 2, 3600);
        $f = $realRouter();
        $ignored = ['creator_user_id' => 1, 'creator' => 1, 'user_id' => 3, 'status' => 'SOLVED', 'status_id' => 4, 'priority_id' => 1,
            'created_at' => '2000-01-01 00:00:00', 'id' => 999, 'level1_typology_id' => 3, 'level2_typology_id' => 9];
        $without = $call($f['router'], 'create-work-order', "Bearer {$token}", $json(['location_id' => 34, 'level3_typology_id' => 1, 'description' => 'sin asignar'] + $ignored));
        assert_same(200, $without['status'], 'without assignee status:');
        $with = $call($f['router'], 'create-work-order', "Bearer {$token}", $json(['location_id' => 34, 'level3_typology_id' => 3, 'assignee_user_id' => 4, 'priority' => 'MEDIUM', 'description' => 'asignada'] + $ignored));
        assert_same(200, $with['status'], 'with assignee status:');
        $expectations = [
            'without' => [$without, 'PENDING', 'HIGH', null, 1],
            'with' => [$with, 'ASSIGNED', 'MEDIUM', 4, 3],
        ];
        $ids = [];
        foreach ($expectations as $label => [$result, $status, $priority, $assignee, $l3]) {
            $id = $result['body']['work_order']['id'];
            $ids[] = $id;
            assert_true($id !== 999, "{$label} id is not the body id:");
            assert_same($status, $result['body']['work_order']['status']['code'], "{$label} status code:");
            assert_same($priority, $result['body']['work_order']['priority']['code'], "{$label} priority code:");
            $row = $orderRow($pdo, $id);
            assert_same(2, (int) $row['creator_user_id'], "{$label} creator is the token user:");
            assert_same($assignee, $row['assignee_user_id'] === null ? null : (int) $row['assignee_user_id'], "{$label} assignee:");
            assert_same($lookupId($pdo, 'statuses', $status), (int) $row['status_id'], "{$label} status_id:");
            assert_same($lookupId($pdo, 'priorities', $priority), (int) $row['priority_id'], "{$label} priority_id:");
            assert_same($l3, (int) $row['level3_typology_id'], "{$label} L3:");
            assert_true((int) $row['age'] >= 0 && (int) $row['age'] <= 60, "{$label} created_at near now:");
            $history = $historyRows($pdo, $id);
            assert_same(1, count($history), "{$label} one history row:");
            assert_same(2, (int) $history[0]['changed_by_user_id'], "{$label} history changed_by is the token user:");
        }
        assert_same([1, 2], $ids, 'auto ids:');
        assert_same(0, (int) $pdo->query('SELECT COUNT(*) FROM work_orders WHERE id = 999')->fetchColumn(), 'no row 999:');
    },

    'Scenario 7: a failing history insert rolls back the work order; Router 500 with one log line and no detail' => function () use ($freshSeeded, $probeRouter, $call, $json, $internal, $rowCounts, $validBody): void {
        [$pdo] = $freshSeeded();
        $db = App\Config::loadDefault()['db'];
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', (string) ($db['host'] ?? '127.0.0.1'), (int) ($db['port'] ?? 3306), (string) $db['name']);
        $failing = new class ($dsn, (string) ($db['user'] ?? ''), (string) ($db['password'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]) extends PDO {
            public int $orderInserts = 0;

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                if (str_contains($query, 'INSERT INTO work_orders')) {
                    $this->orderInserts++;
                }
                if (str_contains($query, 'work_order_status_history')) {
                    throw new RuntimeException('forced history failure SECRET-DETAIL');
                }
                return parent::prepare($query, $options);
            }
        };
        $before = $rowCounts($pdo);
        foreach (['with assignee' => $validBody(['assignee_user_id' => 2]), 'without assignee' => $validBody()] as $label => $body) {
            $f = $probeRouter(new CreateWorkOrderHandler(static fn (): PDO => $failing), 1);
            $result = $call($f['router'], 'create-probe', null, $json($body));
            assert_same(500, $result['status'], "{$label} status:");
            assert_same($internal, $result['body'], "{$label} body:");
            assert_true(!str_contains($result['raw'], 'SECRET-DETAIL'), "{$label} no detail in body:");
            assert_same(1, count($f['log']), "{$label} one log line:");
            assert_contains('API create-probe: RuntimeException', $f['log'][0], "{$label} log line:");
            assert_true(!$failing->inTransaction(), "{$label} PDO not left in a transaction:");
        }
        assert_same(2, $failing->orderInserts, 'the work order insert was prepared before the failure:');
        assert_same($before, $rowCounts($pdo), 'row counts unchanged (rolled back):');
        assert_same(0, (int) $pdo->query('SELECT COUNT(*) FROM work_orders')->fetchColumn(), 'no work order:');
    },

    'Scenario 8 (live): unknown and expired tokens get the identical 401 and nothing is written' => function () use ($freshSeeded, $insertToken, $realRouter, $call, $json, $unauthenticated, $rowCounts, $validBody): void {
        [$pdo] = $freshSeeded();
        $valid = $insertToken($pdo, 1, 3600);
        $cases = [
            'never issued' => bin2hex(random_bytes(32)),
            'stored hash as token' => Token::hash($valid),
            'expired 1 second ago' => $insertToken($pdo, 1, -1),
            'expired 1 day ago' => $insertToken($pdo, 2, -86400),
        ];
        $before = $rowCounts($pdo);
        $f = $realRouter();
        foreach ($cases as $label => $token) {
            $result = $call($f['router'], 'create-work-order', "Bearer {$token}", $json($validBody()));
            assert_same(401, $result['status'], "{$label} status:");
            assert_same($unauthenticated, $result['body'], "{$label} body:");
        }
        assert_same($before, $rowCounts($pdo), 'row counts unchanged:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 9: over php -S, login + create 200 ASSIGNED/PENDING, unknown location 422, no token 401, GET 405 (leaves the baseline schema)' => function () use ($freshSeeded, $schemaPath, $unauthenticated, $json, $validationBody): void {
        [$pdo, $passwords] = $freshSeeded();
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

                $assigned = http_request('POST', "{$base}/api/create-work-order", $json(['location_id' => 34, 'level3_typology_id' => 1, 'assignee_user_id' => 1, 'description' => 'El aire de la 214 no enfría']), $auth);
                $assertHeaders($assigned, 'assigned');
                assert_same(200, $assigned['status'], 'assigned status:');
                $assignedBody = json_decode($assigned['body'], true);
                assert_same(['code' => 'ASSIGNED', 'name' => 'Asignado'], $assignedBody['work_order']['status'] ?? null, 'assigned status body:');
                assert_same(['code' => 'HIGH', 'name' => 'Alta'], $assignedBody['work_order']['priority'] ?? null, 'assigned priority body:');

                $description = 'Grifo de la piscina, señal rota';
                $pending = http_request('POST', "{$base}/api/create-work-order", $json(['location_id' => 61, 'level3_typology_id' => 3, 'description' => $description]), $auth);
                $assertHeaders($pending, 'pending');
                assert_same(200, $pending['status'], 'pending status:');
                $pendingBody = json_decode($pending['body'], true);
                assert_same(['code' => 'PENDING', 'name' => 'Pendiente'], $pendingBody['work_order']['status'] ?? null, 'pending status body:');
                assert_same(['code' => 'LOW', 'name' => 'Baja'], $pendingBody['work_order']['priority'] ?? null, 'pending priority body:');

                $select = $pdo->prepare('SELECT creator_user_id, description FROM work_orders WHERE id = ?');
                $select->execute([$pendingBody['work_order']['id']]);
                $row = $select->fetch(PDO::FETCH_ASSOC);
                assert_true(is_array($row) && $row['description'] === $description, 'non-ASCII description stored byte-identical:');
                assert_same(3, (int) $row['creator_user_id'], 'creator is the logged-in technician:');
                assert_same(2, (int) $pdo->query('SELECT COUNT(*) FROM work_order_status_history')->fetchColumn(), 'two history rows:');

                $unknown = http_request('POST', "{$base}/api/create-work-order", $json(['location_id' => 999, 'level3_typology_id' => 1, 'description' => 'x']), $auth);
                $assertHeaders($unknown, 'unknown');
                assert_same(422, $unknown['status'], 'unknown location status:');
                assert_same($validationBody(['location_id' => 'La localización indicada no existe.']), json_decode($unknown['body'], true), 'unknown location body:');

                $none = http_request('POST', "{$base}/api/create-work-order", $json(['location_id' => 34, 'level3_typology_id' => 1, 'description' => 'x']));
                $assertHeaders($none, 'no token');
                assert_same(401, $none['status'], 'no token status:');
                assert_same($unauthenticated, json_decode($none['body'], true), 'no token body:');

                $get = http_request('GET', "{$base}/api/create-work-order", null, $auth);
                $assertHeaders($get, 'GET');
                assert_same(405, $get['status'], 'GET status:');
                assert_same('POST', http_header($get['headers'], 'Allow'), 'GET Allow:');

                assert_same(2, (int) $pdo->query('SELECT COUNT(*) FROM work_orders')->fetchColumn(), 'only the two successful orders stored:');
            } finally {
                stop_dev_server($server);
            }
        } finally {
            test_db_apply_sql_file(test_db_connect(), $schemaPath);
        }
    },
];

return $tests;
