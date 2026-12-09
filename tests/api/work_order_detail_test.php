<?php
// Tests for POST api/get-work-order and App\Catalog\WorkOrderCatalog::workOrder()
// (feature api-get-work-order, docs/specs/api-get-work-order.md).
// Connection-free tests always run. The live and HTTP tests run only against a disposable hm_*
// database named in config/config.php (db.name); otherwise this file prints one SKIP line for them.
// The in-process route tests use the real route table, whose handlers load config/config.php and
// so reach the same disposable database as test_db_connect().
// Each live test re-applies db/schema.sql first; the last one re-applies it again so the database
// is left at the baseline. Technicians come from App\Db\Seeder::run() with random per-run
// passwords (the real ones in config/config.php are never read); fixture users get random
// usernames and hashes of random passwords. Secrets are only checked with !str_contains, never printed.
// Expected values are literals built from docs/seed-data.md and the fixtures, not read back.
// A malformed id is the standard 422 VALIDATION_ERROR (400 is only the Router's INVALID_JSON for an
// unreadable request; user decision 2026-12-04).

declare(strict_types=1);

use App\Api\ApiError;
use App\Api\BodyField;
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
$notFound = ['error' => ['code' => 'WORK_ORDER_NOT_FOUND', 'message' => 'Parte de trabajo no encontrado.']];
$idMessage = 'Indica un parte de trabajo válido.';
$validation = ['error' => ['code' => 'VALIDATION_ERROR', 'message' => 'Revisa los campos marcados.', 'fields' => ['id' => $idMessage]]];

$detailKeys = ['id', 'created_at', 'status', 'priority', 'location', 'level1_typology', 'level2_typology', 'level3_typology', 'creator', 'assignee', 'description', 'status_history', 'lifecycle'];
$entryKeys = ['changed_at', 'status', 'user'];

/** Raw JSON values of "id" that must be rejected (null = key missing). */
$invalidIds = [
    'missing' => null, 'null' => 'null', 'numeric string' => '"1"', 'empty string' => '""', 'zero' => '0',
    'negative' => '-1', 'fraction' => '1.5', 'integral float' => '1.0', 'exponent' => '1e3', 'true' => 'true',
    'false' => 'false', 'array' => '[1]', 'object' => '{"id":1}',
];

/** Raw body with "id" set to the raw JSON $value, or without it when $value is null. */
$bodyWithId = static fn (?string $value): string => $value === null ? '{"work_order_id":1}' : '{"id":' . $value . '}';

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
];

/** Seed L3 typologies used here: id => [L1, L2, L3] items. */
$seedTypologies = [
    1 => [['id' => 1, 'name' => 'Avería'], ['id' => 1, 'name' => 'Climatización'], ['id' => 1, 'name' => 'AC no enfría']],
    15 => [['id' => 2, 'name' => 'Preventivo'], ['id' => 7, 'name' => 'Piscina'], ['id' => 15, 'name' => 'Vaciado']],
];

/**
 * One expected list item (without status_history), keys in contract order.
 *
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

/** One expected status history entry. */
$expectedEntry = static fn (string $changedAt, string $status, array $user): array => ['changed_at' => $changedAt, 'status' => $statuses[$status], 'user' => $user];

/**
 * The route adds status.is_closed and a final lifecycle key (ui-edit-work-order) to the catalog detail;
 * the catalog does not. Literals from docs/domain-model.md and db/schema.sql, not computed by the code under test.
 *
 * @param array<string, mixed> $detail
 * @return array<string, mixed>
 */
$hintDetail = static function (array $detail): array {
    $names = ['PENDING' => 'Pendiente', 'ASSIGNED' => 'Asignado', 'SOLVING' => 'En resolución', 'SOLVED' => 'Resuelto', 'CANCELLED' => 'Cancelado'];
    $rules = ['PENDING' => 'forbidden', 'ASSIGNED' => 'required', 'SOLVING' => 'required', 'SOLVED' => 'required', 'CANCELLED' => 'any'];
    $lifecycles = [
        'PENDING' => [['PENDING', 'ASSIGNED', 'CANCELLED'], 'ASSIGNED', null],
        'ASSIGNED' => [['ASSIGNED', 'PENDING', 'SOLVING', 'CANCELLED'], null, 'PENDING'],
        'SOLVING' => [['SOLVING', 'SOLVED', 'CANCELLED'], null, null],
    ];
    $code = $detail['status']['code'];
    $detail['status']['is_closed'] = !isset($lifecycles[$code]);
    if (isset($lifecycles[$code])) {
        [$codes, $assign, $unassign] = $lifecycles[$code];
        $detail['lifecycle'] = [
            'statuses' => array_map(static fn (string $c): array => ['code' => $c, 'name' => $names[$c], 'assignee' => $rules[$c]], $codes),
            'implicit' => ['assign' => $assign, 'unassign' => $unassign],
        ];
    } else {
        $detail['lifecycle'] = null;
    }
    return $detail;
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
    $outPath = tempnam(sys_get_temp_dir(), 'wod');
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

/** PHP (for $runPhp) that returns which config/DB/guard/catalog classes and files are loaded. */
$loadedProbe = 'function loaded_state(): array {'
    . '$inc = array_map(static fn ($f) => strtolower(str_replace("\\\\", "/", $f)), get_included_files());'
    . '$cfg = strtolower(str_replace("\\\\", "/", APP_ROOT . "/config/config.php"));'
    . 'return ["config_file" => in_array($cfg, $inc, true), "config_class" => class_exists("App\\\\Config", false),'
    . ' "connection_class" => class_exists("App\\\\Db\\\\Connection", false), "guard_class" => class_exists("App\\\\Auth\\\\TokenGuard", false),'
    . ' "catalog_class" => class_exists("App\\\\Catalog\\\\WorkOrderCatalog", false)]; }';

$assertStandardHeaders = static function (array $headers, string $label): void {
    assert_same('application/json; charset=utf-8', $headers['Content-Type'] ?? null, "{$label} Content-Type:");
    assert_same('no-store', $headers['Cache-Control'] ?? null, "{$label} Cache-Control:");
    assert_same('nosniff', $headers['X-Content-Type-Options'] ?? null, "{$label} nosniff:");
};

$json = static fn (array $body): string => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

$tests = [
    'Scenario 8: routes are exactly the fourteen, get-work-order protected; requiring routes.php loads nothing' => function () use ($runPhp, $loadedProbe): void {
        $code = 'require ' . var_export(APP_ROOT . '/src/bootstrap.php', true) . ';' . $loadedProbe
            . '$r = require APP_ROOT . "/src/Api/routes.php";'
            . '$p = []; foreach ($r as $k => $h) { $p[$k] = $h instanceof App\\Auth\\ProtectedEndpoint; }'
            . 'echo json_encode(["protected" => $p] + loaded_state() + ["body_field_class" => class_exists("App\\\\Api\\\\BodyField", false)]);';
        $result = json_decode($runPhp($code), true);
        assert_true(is_array($result), 'subprocess returned a result:');
        assert_same(
            [
                'protected' => [
                    'login' => false, 'get-location-types' => true, 'get-locations' => true,
                    'get-level-1-typologies' => true, 'get-level-2-typologies' => true, 'get-level-3-typologies' => true,
                    'get-users' => true, 'create-work-order' => true, 'get-work-orders' => true, 'get-work-order-inference' => true, 'get-work-order' => true, 'get-work-orders-summary' => true, 'update-work-order' => true, 'get-priorities' => true, 'logout' => true,
                ],
                'config_file' => false,
                'config_class' => false,
                'connection_class' => false,
                'guard_class' => false,
                'catalog_class' => false,
                'body_field_class' => false,
            ],
            $result,
            'routes and loaded classes:'
        );
    },

    'Scenario 5 (real handler, fresh process): a malformed id is a 422 VALIDATION_ERROR before any config, connection or catalog is loaded' => function () use ($runPhp, $loadedProbe, $invalidIds, $bodyWithId, $idMessage): void {
        $cases = [];
        foreach ($invalidIds as $label => $value) {
            $cases[] = [$label, $bodyWithId($value)];
        }
        // Raw JSON bodies are decoded in the child (as the Router does), so 1.0 / 1e3 stay floats.
        $code = 'require ' . var_export(APP_ROOT . '/src/bootstrap.php', true) . ';' . $loadedProbe
            . '$r = require APP_ROOT . "/src/Api/routes.php";'
            . '$cases = json_decode(' . var_export(json_encode($cases, JSON_THROW_ON_ERROR), true) . ', true);'
            . '$prop = new ReflectionProperty(App\\Auth\\ProtectedEndpoint::class, "handler");'
            . '$handler = $prop->getValue($r["get-work-order"]);'
            . '$out = [];'
            . 'foreach ($cases as [$label, $raw]) {'
            . ' $body = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);'
            . ' try { $handler(new App\\Api\\Request("POST", "get-work-order", $body, [])); $out[$label] = "returned"; }'
            . ' catch (App\\Api\\ApiError $e) { $out[$label] = [$e->status, $e->errorCode, $e->getMessage(), $e->fields]; }'
            . ' catch (Throwable $e) { $out[$label] = get_class($e); } }'
            . 'echo json_encode(["results" => $out] + loaded_state());';
        $result = json_decode($runPhp($code), true);
        assert_true(is_array($result), 'subprocess returned a result:');
        $expected = [];
        foreach (array_keys($invalidIds) as $label) {
            $expected[$label] = [422, 'VALIDATION_ERROR', 'Revisa los campos marcados.', ['id' => $idMessage]];
        }
        assert_same(
            ['results' => $expected, 'config_file' => false, 'config_class' => false, 'connection_class' => false, 'guard_class' => false, 'catalog_class' => false],
            $result,
            'every malformed id is a 422 and nothing was loaded:'
        );
    },

    'Scenario 5 (consistency): BodyField::positiveId throws the same 422 for the same values' => function () use ($invalidIds, $bodyWithId, $idMessage): void {
        foreach ($invalidIds as $label => $value) {
            $body = json_decode($bodyWithId($value), true, 512, JSON_THROW_ON_ERROR);
            $error = assert_throws(static fn () => BodyField::positiveId($body, 'id', $idMessage), ApiError::class, "{$label} rejected:");
            assert_same(
                [422, 'VALIDATION_ERROR', 'Revisa los campos marcados.', ['id' => $idMessage]],
                [$error->status, $error->errorCode, $error->getMessage(), $error->fields],
                "{$label} error:"
            );
        }
        assert_same(7, BodyField::positiveId(['id' => 7], 'id', $idMessage), 'valid id accepted:');
    },

    'Scenario 7: missing or malformed Authorization gets the identical 401, also with an invalid id; nothing logged' => function () use ($realRouter, $call, $unauthenticated, $assertStandardHeaders): void {
        $f = $realRouter();
        $hex = bin2hex(random_bytes(32));
        $raws = [];
        $headers = ['no header' => null, 'empty' => '', 'Basic' => "Basic {$hex}", 'token alone' => $hex, '63 hex' => 'Bearer ' . substr($hex, 0, 63), 'uppercase' => 'Bearer ' . strtoupper(str_repeat('ab', 32))];
        foreach ($headers as $label => $authorization) {
            foreach (['valid id' => '{"id":1}', 'string id' => '{"id":"1"}', 'missing id' => '{}'] as $bodyLabel => $body) {
                $result = $call($f['router'], 'get-work-order', $authorization, $body);
                assert_same(401, $result['status'], "{$label} / {$bodyLabel} status:");
                assert_same($unauthenticated, $result['body'], "{$label} / {$bodyLabel} body:");
                $assertStandardHeaders($result['headers'], "{$label} / {$bodyLabel}");
                $raws[$result['raw']] = true;
            }
        }
        assert_same(1, count($raws), 'identical raw bodies:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Router errors are unchanged for get-work-order: GET 405 + Allow, [1] 400 INVALID_JSON (not VALIDATION_ERROR), near-miss names 404' => function () use ($realRouter, $call): void {
        $f = $realRouter();
        $hex = bin2hex(random_bytes(32));
        $get = $call($f['router'], 'get-work-order', "Bearer {$hex}", '', 'GET');
        assert_same(405, $get['status'], 'GET status:');
        assert_same('POST', $get['headers']['Allow'] ?? null, 'GET Allow:');
        foreach (['no token' => null, 'some token' => "Bearer {$hex}"] as $label => $authorization) {
            $bad = $call($f['router'], 'get-work-order', $authorization, '[1]');
            assert_same(400, $bad['status'], "{$label} bad body status:");
            assert_same('INVALID_JSON', $bad['body']['error']['code'] ?? null, "{$label} bad body code:");
            assert_true(!isset($bad['body']['error']['fields']), "{$label} bad body has no fields:");
        }
        foreach (['get-workorder', 'get-work-order-detail', 'work-order'] as $name) {
            $miss = $call($f['router'], $name, "Bearer {$hex}", '{"id":1}');
            assert_same(404, $miss['status'], "near-miss {$name} 404:");
            assert_same('NOT_FOUND', $miss['body']['error']['code'] ?? null, "near-miss {$name} code:");
        }
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'a failing connection in WorkOrderCatalog::workOrder gives the Router 500 with one log line and no detail' => function () use ($internal): void {
        $log = new ArrayObject();
        $catalog = new WorkOrderCatalog(static fn (): PDO => throw new RuntimeException('database unavailable SECRET-DETAIL'));
        $router = new Router(
            ['work-order-probe' => static fn (Request $request): array => ['work_order' => $catalog->workOrder(1)]],
            static function (string $line) use ($log): void {
                $log[] = $line;
            }
        );
        $response = $router->dispatch('POST', ['REQUEST_URI' => '/api/work-order-probe', 'SCRIPT_NAME' => '/api/index.php'], '{"id":1}');
        assert_same(500, $response->status, 'status:');
        assert_same($internal, json_decode($response->body, true), 'body:');
        assert_true(!str_contains($response->body, 'SECRET-DETAIL'), 'no detail in body:');
        assert_same(1, count($log), 'log lines:');
        assert_contains('API work-order-probe: RuntimeException', $log[0], 'log line:');
    },

    'WorkOrderCatalog::fromConfig does not connect until workOrder() is called' => function (): void {
        $catalog = WorkOrderCatalog::fromConfig(['db' => ['name' => '']]);
        assert_true($catalog instanceof WorkOrderCatalog, 'built without connecting:');
        assert_throws(static fn () => $catalog->workOrder(1), RuntimeException::class, 'connect happens on call:');
    },

    'source check: workOrder() reuses SELECT_FROM, binds the id, orders history by changed_at then id ascending, converts no time' => function (): void {
        $code = (string) file_get_contents(APP_ROOT . '/src/Catalog/WorkOrderCatalog.php');
        foreach (["self::SELECT_FROM . ' WHERE w.id = ?'", "' ORDER BY h.changed_at ASC, h.id ASC'", 'JOIN statuses s ON s.id = h.status_id',
            'JOIN users u ON u.id = h.changed_by_user_id', "' WHERE h.work_order_id = ?'", 'PDO::PARAM_INT', 'self::item($row)'] as $needle) {
            assert_contains($needle, $code, "contains {$needle}:");
        }
        assert_same(2, preg_match_all('/bindValue\(1, \$id, PDO::PARAM_INT\)/', $code), 'id bound twice as int:');
        foreach (['/\{\$id\}/', '/\.\s*\$id\b/', '/"[^"]*\$id[^"]*"/', '/\bNOW\s*\(/i', '/CONVERT_TZ/i', '/DateTime/', '/\bdate\s*\(/', '/\bstrtotime\s*\(/', '/time_zone/i', '/\bsprintf\s*\(/'] as $pattern) {
            assert_true(preg_match($pattern, $code) !== 1, "no match for {$pattern}:");
        }
        foreach (['Pendiente', 'Asignado', 'En resolución', 'Resuelto', 'Cancelado', "'PENDING'", "'ASSIGNED'", "'SOLVED'"] as $name) {
            assert_true(!str_contains($code, $name), "no hard-coded {$name}:");
        }
    },
];

$skipReason = test_db_skip_reason();
if ($skipReason !== null) {
    echo "SKIP tests/api/work_order_detail_test.php (live tests): {$skipReason}\n";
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

/** Inserts a fixture status history row with an explicit id; status resolved by code. */
$insertHistory = static function (PDO $pdo, int $id, int $workOrderId, string $status, string $changedAt, int $userId) use ($lookupId): void {
    $insert = $pdo->prepare('INSERT INTO work_order_status_history (id, work_order_id, status_id, changed_at, changed_by_user_id) VALUES (?, ?, ?, ?, ?)');
    $insert->execute([$id, $workOrderId, $lookupId($pdo, 'statuses', $status), $changedAt, $userId]);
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

/** The work order detail without status_history (the matching workOrders() item). */
$withoutHistory = static function (array $detail): array {
    unset($detail['status_history']);
    return $detail;
};

$tests += [
    'Scenario 1: orders created through create-work-order come back in full with one history entry each' => function () use ($hintDetail, $freshSeeded, $insertToken, $realRouter, $call, $json, $expectedItem, $expectedEntry, $seedUsers, $detailKeys, $entryKeys, $assertStandardHeaders, $liveCatalog, $withoutHistory): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 1, 3600);
        $f = $realRouter();
        $bodies = [
            ['location_id' => 34, 'level3_typology_id' => 1, 'assignee_user_id' => 2, 'description' => 'El aire de la 214 no enfría'],
            ['location_id' => 61, 'level3_typology_id' => 15, 'description' => 'Vaciar la piscina'],
        ];
        $created = [];
        foreach ($bodies as $i => $body) {
            $result = $call($f['router'], 'create-work-order', "Bearer {$token}", $json($body));
            assert_same(200, $result['status'], "create #{$i} status:");
            $created[] = $result['body']['work_order'];
        }
        assert_same([1, 2], array_column($created, 'id'), 'created ids:');

        $expected = [
            1 => $expectedItem(1, $created[0]['created_at'], 'ASSIGNED', 'HIGH', 34, 1, $seedUsers[1], $seedUsers[2], 'El aire de la 214 no enfría')
                + ['status_history' => [$expectedEntry($created[0]['created_at'], 'ASSIGNED', $seedUsers[1])]],
            2 => $expectedItem(2, $created[1]['created_at'], 'PENDING', 'LOW', 61, 15, $seedUsers[1], null, 'Vaciar la piscina')
                + ['status_history' => [$expectedEntry($created[1]['created_at'], 'PENDING', $seedUsers[1])]],
        ];
        $listById = [];
        foreach ($liveCatalog()->workOrders() as $item) {
            $listById[$item['id']] = $item;
        }
        foreach ($expected as $id => $detail) {
            $result = $call($f['router'], 'get-work-order', "Bearer {$token}", '{"id":' . $id . '}');
            assert_same(200, $result['status'], "#{$id} status:");
            $assertStandardHeaders($result['headers'], "#{$id}");
            assert_same(['work_order'], array_keys($result['body']), "#{$id} top-level keys:");
            assert_same(['work_order' => $hintDetail($detail)], $result['body'], "#{$id} body:");
            assert_same($detailKeys, array_keys($result['body']['work_order']), "#{$id} detail keys:");
            foreach ($result['body']['work_order']['status_history'] as $j => $entry) {
                assert_same($entryKeys, array_keys($entry), "#{$id} entry {$j} keys:");
                assert_true(preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $entry['changed_at']) === 1, "#{$id} entry {$j} changed_at format:");
            }
            $routeDetail = $withoutHistory($result['body']['work_order']);
            unset($routeDetail['lifecycle'], $routeDetail['status']['is_closed']);
            assert_same($listById[$id], $routeDetail, "#{$id} equals the list item (without the edit hints):");
            assert_same($detail, $liveCatalog()->workOrder($id), "#{$id} class equals the route:");
            assert_contains('"location_type":{"id":', $result['raw'], "#{$id} raw has location type:");
            assert_true(preg_match('/"id":"/', $result['raw']) !== 1, "#{$id} ids are not strings:");
        }
        $second = $call($f['router'], 'get-work-order', "Bearer {$token}", '{"id":2}');
        assert_contains('"assignee":null', $second['raw'], 'raw null assignee:');
        assert_contains('"name":"Zona común"', $second['raw'], 'raw unescaped:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 2: history is changed_at ASC then id ASC, with status and user, only this order; no rows gives []' => function () use ($freshSeeded, $insertToken, $insertOrder, $insertHistory, $liveCatalog, $realRouter, $call, $expectedEntry, $seedUsers): void {
        [$pdo] = $freshSeeded();
        $insertOrder($pdo, 1, '2026-01-01 09:00:00', 1, 3, 'CANCELLED', 'HIGH', 34, 1, 'uno');
        $insertOrder($pdo, 2, '2026-01-15 00:00:00', 4, 1, 'ASSIGNED', 'LOW', 61, 15, 'dos');
        $insertOrder($pdo, 3, '2026-01-20 00:00:00', 2, null, 'PENDING', 'LOW', 61, 15, 'tres');
        // Ids deliberately out of changed_at order; rows 3 and 5 share one changed_at.
        $insertHistory($pdo, 1, 1, 'ASSIGNED', '2026-02-01 10:00:00', 2);
        $insertHistory($pdo, 2, 1, 'PENDING', '2026-01-01 09:00:00', 1);
        $insertHistory($pdo, 3, 1, 'SOLVING', '2026-03-01 12:00:00', 3);
        $insertHistory($pdo, 4, 2, 'PENDING', '2026-01-15 00:00:00', 4);
        $insertHistory($pdo, 5, 1, 'SOLVED', '2026-03-01 12:00:00', 4);
        $insertHistory($pdo, 6, 2, 'ASSIGNED', '2026-01-16 00:00:00', 1);
        $insertHistory($pdo, 7, 1, 'CANCELLED', '2026-01-20 08:00:00', 2);
        $insertHistory($pdo, 8, 2, 'SOLVING', '2026-01-01 00:00:00', 3);

        $expected1 = [
            $expectedEntry('2026-01-01T09:00:00Z', 'PENDING', $seedUsers[1]),
            $expectedEntry('2026-01-20T08:00:00Z', 'CANCELLED', $seedUsers[2]),
            $expectedEntry('2026-02-01T10:00:00Z', 'ASSIGNED', $seedUsers[2]),
            $expectedEntry('2026-03-01T12:00:00Z', 'SOLVING', $seedUsers[3]),
            $expectedEntry('2026-03-01T12:00:00Z', 'SOLVED', $seedUsers[4]),
        ];
        $expected2 = [
            $expectedEntry('2026-01-01T00:00:00Z', 'SOLVING', $seedUsers[3]),
            $expectedEntry('2026-01-15T00:00:00Z', 'PENDING', $seedUsers[4]),
            $expectedEntry('2026-01-16T00:00:00Z', 'ASSIGNED', $seedUsers[1]),
        ];
        $catalog = $liveCatalog();
        assert_same($expected1, $catalog->workOrder(1)['status_history'] ?? null, 'order 1 history:');
        assert_same($expected2, $catalog->workOrder(2)['status_history'] ?? null, 'order 2 history:');
        assert_same([], $catalog->workOrder(3)['status_history'] ?? null, 'order 3 history empty:');

        $token = $insertToken($pdo, 3, 3600);
        $f = $realRouter();
        $route1 = $call($f['router'], 'get-work-order', "Bearer {$token}", '{"id":1}');
        assert_same(200, $route1['status'], 'route 1 status:');
        assert_same($expected1, $route1['body']['work_order']['status_history'] ?? null, 'route 1 history:');
        $route3 = $call($f['router'], 'get-work-order', "Bearer {$token}", '{"id":3}');
        assert_same(200, $route3['status'], 'route 3 status:');
        assert_contains('"status_history":[]', $route3['raw'], 'route 3 raw empty history:');
    },

    'Scenario 3: UTC created_at and changed_at come back unconverted whatever the PHP and DB session time zones' => function () use ($freshSeeded, $insertOrder, $insertHistory): void {
        [$pdo] = $freshSeeded();
        $insertOrder($pdo, 1, '2026-03-29 02:30:00', 1, null, 'PENDING', 'LOW', 34, 1, 'hora inexistente en Madrid');
        $insertHistory($pdo, 1, 1, 'PENDING', '2026-03-29 02:30:00', 1);
        $insertHistory($pdo, 2, 1, 'CANCELLED', '2026-12-31 23:59:59', 2);
        $previous = date_default_timezone_get();
        date_default_timezone_set('Europe/Madrid');
        try {
            $catalog = new WorkOrderCatalog(static function (): PDO {
                $pdo = test_db_connect();
                $pdo->exec("SET time_zone = '+01:00'");
                return $pdo;
            });
            $detail = $catalog->workOrder(1);
            assert_same('2026-03-29T02:30:00Z', $detail['created_at'] ?? null, 'created_at:');
            assert_same(['2026-03-29T02:30:00Z', '2026-12-31T23:59:59Z'], array_column($detail['status_history'] ?? [], 'changed_at'), 'changed_at:');
        } finally {
            date_default_timezone_set($previous);
        }
    },

    'Scenario 4: unknown ids (incl. above INT UNSIGNED and PHP_INT_MAX) get the 404; workOrder() returns null; nothing logged' => function () use ($freshSeeded, $insertToken, $insertOrder, $liveCatalog, $realRouter, $call, $notFound, $assertStandardHeaders): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 2, 3600);
        $f = $realRouter();
        $empty = $call($f['router'], 'get-work-order', "Bearer {$token}", '{"id":1}');
        assert_same(404, $empty['status'], 'empty table status:');
        assert_same($notFound, $empty['body'], 'empty table body:');
        assert_same(null, $liveCatalog()->workOrder(1), 'empty table class null:');

        $insertOrder($pdo, 1, '2026-06-01 12:00:00', 1, 2, 'ASSIGNED', 'HIGH', 34, 1, 'existe');
        $insertOrder($pdo, 2, '2026-06-02 12:00:00', 1, null, 'PENDING', 'LOW', 61, 15, 'existe también');
        foreach ([999, 4294967296, PHP_INT_MAX] as $id) {
            $result = $call($f['router'], 'get-work-order', "Bearer {$token}", '{"id":' . $id . '}');
            assert_same(404, $result['status'], "{$id} status:");
            assert_same($notFound, $result['body'], "{$id} body:");
            $assertStandardHeaders($result['headers'], (string) $id);
            assert_same(null, $liveCatalog()->workOrder($id), "{$id} class null:");
        }
        assert_same(200, $call($f['router'], 'get-work-order', "Bearer {$token}", '{"id":2}')['status'], 'existing id still 200:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 5 (live): malformed ids through the real routes are 422 VALIDATION_ERROR, as on other endpoints; no row count changes' => function () use ($freshSeeded, $insertToken, $insertOrder, $realRouter, $call, $invalidIds, $bodyWithId, $validation, $rowCounts, $assertStandardHeaders): void {
        [$pdo] = $freshSeeded();
        $insertOrder($pdo, 1, '2026-06-01 12:00:00', 1, 2, 'ASSIGNED', 'HIGH', 34, 1, 'existe');
        $token = $insertToken($pdo, 1, 3600);
        $before = $rowCounts($pdo);
        $f = $realRouter();
        foreach ($invalidIds as $label => $value) {
            $result = $call($f['router'], 'get-work-order', "Bearer {$token}", $bodyWithId($value));
            assert_same(422, $result['status'], "{$label} status:");
            assert_same($validation, $result['body'], "{$label} body:");
            $assertStandardHeaders($result['headers'], $label);
        }
        $l2 = $call($f['router'], 'get-level-2-typologies', "Bearer {$token}", '{"level1_typology_id":"1"}');
        assert_same(422, $l2['status'], 'get-level-2-typologies also 422:');
        assert_same('VALIDATION_ERROR', $l2['body']['error']['code'] ?? null, 'get-level-2-typologies code:');
        $create = $call($f['router'], 'create-work-order', "Bearer {$token}", '{}');
        assert_same(422, $create['status'], 'create-work-order also 422:');
        assert_same(0, count($f['log']), 'nothing logged:');
        assert_same($before, $rowCounts($pdo), 'row counts unchanged:');
    },

    'Scenario 6: no username, password hash or token reaches the class result or the response; other body keys are ignored' => function () use ($hintDetail, $freshSeeded, $insertToken, $insertFixtureUser, $insertOrder, $insertHistory, $liveCatalog, $realRouter, $call): void {
        [$pdo] = $freshSeeded();
        $insertFixtureUser($pdo, 5, 'Probe', 'Uno');
        $insertFixtureUser($pdo, 6, 'Probe', 'Dos');
        $insertFixtureUser($pdo, 7, 'Probe', 'Tres');
        $insertOrder($pdo, 1, '2026-05-01 09:00:00', 5, 6, 'SOLVING', 'HIGH', 34, 1, 'sonda uno');
        $insertOrder($pdo, 2, '2026-05-02 09:00:00', 6, null, 'PENDING', 'LOW', 61, 15, 'sonda dos');
        $insertHistory($pdo, 1, 1, 'ASSIGNED', '2026-05-01 09:00:00', 5);
        $insertHistory($pdo, 2, 1, 'SOLVING', '2026-05-01 10:00:00', 7);
        $insertHistory($pdo, 3, 2, 'PENDING', '2026-05-02 09:00:00', 6);
        $tokens = [$insertToken($pdo, 5, 3600), $insertToken($pdo, 6, 3600), $insertToken($pdo, 7, 3600)];
        $secrets = [];
        foreach ($pdo->query('SELECT username, password_hash FROM users')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $secrets[] = (string) $row['username'];
            $secrets[] = (string) $row['password_hash'];
        }
        foreach ($pdo->query('SELECT token_hash FROM auth_tokens')->fetchAll(PDO::FETCH_COLUMN) as $hash) {
            $secrets[] = (string) $hash;
        }
        $secrets = array_merge($secrets, $tokens);
        assert_same(7 * 2 + 3 + 3, count($secrets), 'secrets collected:');

        $classResult = $liveCatalog()->workOrder(1);
        assert_same([5, 7], array_column(array_column($classResult['status_history'] ?? [], 'user'), 'id'), 'class history users:');
        $classJson = json_encode($classResult, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $f = $realRouter();
        $raws = ['class' => $classJson];
        $bodies = ['{"id":1}', '{"id":1,"work_order_id":2,"username":"x","status":"SOLVED"}'];
        foreach ($tokens as $i => $token) {
            foreach ($bodies as $j => $body) {
                $result = $call($f['router'], 'get-work-order', "Bearer {$token}", $body);
                assert_same(200, $result['status'], "route #{$i}/{$j} status:");
                assert_same(['work_order' => $hintDetail($classResult)], $result['body'], "route #{$i}/{$j} body equals class plus the edit hints:");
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

    'Scenario 7 (live): unknown and expired tokens get the identical 401, also with an invalid id' => function () use ($freshSeeded, $insertToken, $insertOrder, $realRouter, $call, $unauthenticated): void {
        [$pdo] = $freshSeeded();
        $insertOrder($pdo, 1, '2026-06-01 12:00:00', 1, 2, 'ASSIGNED', 'HIGH', 34, 1, 'existe');
        $valid = $insertToken($pdo, 1, 3600);
        $cases = [
            'never issued' => bin2hex(random_bytes(32)),
            'stored hash as token' => Token::hash($valid),
            'expired 1 second ago' => $insertToken($pdo, 1, -1),
            'expired 1 day ago' => $insertToken($pdo, 2, -86400),
        ];
        $f = $realRouter();
        foreach ($cases as $label => $token) {
            foreach (['{"id":1}', '{"id":"1"}', '{"id":0}'] as $j => $body) {
                $result = $call($f['router'], 'get-work-order', "Bearer {$token}", $body);
                assert_same(401, $result['status'], "{$label} #{$j} status:");
                assert_same($unauthenticated, $result['body'], "{$label} #{$j} body:");
            }
        }
        assert_same(200, $call($f['router'], 'get-work-order', "Bearer {$valid}", '{"id":1}')['status'], 'the valid token still works:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 8 (live): reading through the class and the route changes no row count' => function () use ($freshSeeded, $insertToken, $insertOrder, $insertHistory, $liveCatalog, $realRouter, $call, $rowCounts): void {
        [$pdo] = $freshSeeded();
        $insertOrder($pdo, 1, '2026-06-01 12:00:00', 1, 2, 'ASSIGNED', 'HIGH', 34, 1, 'lectura');
        $insertHistory($pdo, 1, 1, 'ASSIGNED', '2026-06-01 12:00:00', 1);
        $token = $insertToken($pdo, 4, 3600);
        $before = $rowCounts($pdo);
        assert_same(12, count($before), 'tables counted:');
        $f = $realRouter();
        $liveCatalog()->workOrder(1);
        $liveCatalog()->workOrder(999);
        assert_same(200, $call($f['router'], 'get-work-order', "Bearer {$token}", '{"id":1}')['status'], '200:');
        assert_same(404, $call($f['router'], 'get-work-order', "Bearer {$token}", '{"id":999}')['status'], '404:');
        assert_same(422, $call($f['router'], 'get-work-order', "Bearer {$token}", '{"id":"1"}')['status'], '422:');
        assert_same($before, $rowCounts($pdo), 'row counts unchanged:');
    },

    'Scenario 9: over php -S, login + get-work-order 200 / unknown 404 / bad id 422 / [1] INVALID_JSON / no token 401 / GET 405 (leaves the baseline schema)' => function () use ($hintDetail, $freshSeeded, $schemaPath, $usernames, $unauthenticated, $notFound, $validation, $insertOrder, $insertHistory, $expectedItem, $expectedEntry, $seedUsers): void {
        [$pdo, $passwords] = $freshSeeded();
        $insertOrder($pdo, 1, '2026-07-01 08:00:00', 1, 4, 'ASSIGNED', 'HIGH', 34, 1, 'El aire de la 214 no enfría');
        $insertHistory($pdo, 1, 1, 'PENDING', '2026-07-01 08:00:00', 1);
        $insertHistory($pdo, 2, 1, 'ASSIGNED', '2026-07-01 08:05:00', 3);
        $expected = ['work_order' => $hintDetail($expectedItem(1, '2026-07-01T08:00:00Z', 'ASSIGNED', 'HIGH', 34, 1, $seedUsers[1], $seedUsers[4], 'El aire de la 214 no enfría') + ['status_history' => [
            $expectedEntry('2026-07-01T08:00:00Z', 'PENDING', $seedUsers[1]),
            $expectedEntry('2026-07-01T08:05:00Z', 'ASSIGNED', $seedUsers[3]),
        ]])];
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

                $detail = http_request('POST', "{$base}/api/get-work-order", '{"id":1}', $auth);
                $assertHeaders($detail, 'detail');
                assert_same(200, $detail['status'], 'detail status:');
                assert_same($expected, json_decode($detail['body'], true), 'detail body:');
                assert_contains('"name":"Habitación"', $detail['body'], 'raw body unescaped:');
                foreach ($usernames as $i => $username) {
                    assert_true(!str_contains($detail['body'], $username), "raw body has no seeded username #{$i}:");
                }
                assert_true(!str_contains($detail['body'], $token), 'raw body has no token:');
                assert_true(!str_contains($detail['body'], '$2y$'), 'raw body has no bcrypt prefix:');

                $unknown = http_request('POST', "{$base}/api/get-work-order", '{"id":999}', $auth);
                $assertHeaders($unknown, 'unknown');
                assert_same(404, $unknown['status'], 'unknown status:');
                assert_same($notFound, json_decode($unknown['body'], true), 'unknown body:');

                $badId = http_request('POST', "{$base}/api/get-work-order", '{"id":"1"}', $auth);
                $assertHeaders($badId, 'bad id');
                assert_same(422, $badId['status'], 'bad id status:');
                assert_same($validation, json_decode($badId['body'], true), 'bad id body:');

                $badJson = http_request('POST', "{$base}/api/get-work-order", '[1]', $auth);
                $assertHeaders($badJson, 'bad JSON');
                assert_same(400, $badJson['status'], 'bad JSON status:');
                assert_same('INVALID_JSON', json_decode($badJson['body'], true)['error']['code'] ?? null, 'bad JSON code:');

                $none = http_request('POST', "{$base}/api/get-work-order", '{"id":1}');
                $assertHeaders($none, 'no token');
                assert_same(401, $none['status'], 'no token status:');
                assert_same($unauthenticated, json_decode($none['body'], true), 'no token body:');

                $get = http_request('GET', "{$base}/api/get-work-order", null, $auth);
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
