<?php
// Tests for POST api/get-level-1-typologies, api/get-level-2-typologies, api/get-level-3-typologies,
// the shared read-only App\Catalog\TypologyCatalog and App\Api\BodyField (feature
// api-typology-catalog, docs/specs/api-typology-catalog.md).
// Connection-free tests always run. The live and HTTP tests run only against a disposable hm_*
// database named in config/config.php (db.name); otherwise this file prints one SKIP line for them.
// The in-process route tests use the real route table, whose handlers load config/config.php and
// so reach the same disposable database as test_db_connect().
// Each live test re-applies db/schema.sql first; the last one re-applies it again so the database
// is left at the baseline. Technicians come from App\Db\Seeder::run() with random per-run
// passwords (the real ones in config/config.php are never read). Tokens are never printed.

declare(strict_types=1);

use App\Api\ApiError;
use App\Api\BodyField;
use App\Api\Request;
use App\Api\Router;
use App\Auth\Token;
use App\Catalog\TypologyCatalog;
use App\Db\Seeder;

$schemaPath = APP_ROOT . '/db/schema.sql';
$seedSqlPath = APP_ROOT . '/db/seed.sql';
$usernames = ['jgarcia', 'jmartin', 'pvazquez', 'srodriguez'];

$unauthenticated = ['error' => ['code' => 'UNAUTHENTICATED', 'message' => 'Tu sesión no es válida o ha caducado. Vuelve a iniciar sesión.']];
$internal = ['error' => ['code' => 'INTERNAL_ERROR', 'message' => 'Error interno del servidor.']];
$endpoints = ['get-level-1-typologies', 'get-level-2-typologies', 'get-level-3-typologies'];

/** Parent key and 422 field message of the two filtered endpoints. */
$filtered = [
    'get-level-2-typologies' => ['field' => 'level1_typology_id', 'message' => 'Indica una tipología 1 válida.', 'list' => 'level2_typologies'],
    'get-level-3-typologies' => ['field' => 'level2_typology_id', 'message' => 'Indica una tipología 2 válida.', 'list' => 'level3_typologies'],
];

/** @return array<string, mixed> the exact 422 body for $field */
$validationBody = static fn (string $field, string $message): array => [
    'error' => ['code' => 'VALIDATION_ERROR', 'message' => 'Revisa los campos marcados.', 'fields' => [$field => $message]],
];

/** Invalid parent values as raw JSON fragments (null means: key missing). */
$invalidValues = [
    'missing' => null, 'null' => 'null', 'numeric string' => '"2"', 'empty string' => '""', 'zero' => '0',
    'negative' => '-1', 'fraction' => '1.5', 'integral float' => '2.0', 'exponent' => '1e3', 'true' => 'true',
    'false' => 'false', 'array' => '[1]', 'object' => '{"id":1}',
];

/** Raw body with $field set to the raw JSON $value, or without it when $value is null. */
$bodyWith = static fn (string $field, ?string $value): string => $value === null ? '{"other":1}' : '{"' . $field . '":' . $value . '}';

/** The typology tree of docs/seed-data.md (literals, ids in seed order). */
$expectedL1 = [
    ['id' => 1, 'name' => 'Avería'],
    ['id' => 2, 'name' => 'Preventivo'],
    ['id' => 3, 'name' => 'Petición'],
];
$l2Rows = [
    1 => [1, 'Climatización'], 2 => [1, 'Fontanería'], 3 => [1, 'Iluminación'], 4 => [1, 'Pared'], 5 => [1, 'Tecnología'],
    6 => [2, 'Habitación'], 7 => [2, 'Piscina'], 8 => [2, 'Cocina'],
    9 => [3, 'Menaje'], 10 => [3, 'Aseo'],
];
$l3Rows = [
    1 => [1, 'AC no enfría', 'HIGH'], 2 => [1, 'Ruido en el aire acondicionado', 'MEDIUM'],
    3 => [2, 'Grifo gotea', 'LOW'], 4 => [2, 'Atasco en el WC', 'HIGH'],
    5 => [3, 'Luz principal no funciona', 'HIGH'], 6 => [3, 'Luz baño no funciona', 'MEDIUM'],
    7 => [4, 'Pintura en mal estado', 'LOW'], 8 => [4, 'Grieta', 'MEDIUM'], 9 => [4, 'Suciedad', 'HIGH'],
    10 => [5, 'TV no funciona', 'MEDIUM'], 11 => [5, 'Wifi no funciona', 'HIGH'], 12 => [5, 'Chromecast no funciona', 'HIGH'],
    13 => [6, 'Comprobación general', 'MEDIUM'],
    14 => [7, 'Comprobación PH', 'HIGH'], 15 => [7, 'Vaciado', 'LOW'], 16 => [7, 'Llenado', 'LOW'], 17 => [7, 'Limpieza superficie', 'HIGH'],
    18 => [8, 'Control de plagas', 'HIGH'], 19 => [8, 'Limpieza', 'HIGH'],
    20 => [9, 'Secador de pelo', 'LOW'],
    21 => [10, 'Jabón de mano', 'MEDIUM'], 22 => [10, 'Gel de ducha', 'HIGH'],
];
$priorityNames = ['LOW' => 'Baja', 'MEDIUM' => 'Media', 'HIGH' => 'Alta'];

/** @return list<array{id: int, name: string, level1_typology_id: int}> expected L2 children of $l1 */
$expectedL2 = static function (int $l1) use ($l2Rows): array {
    $list = [];
    foreach ($l2Rows as $id => [$parent, $name]) {
        if ($parent === $l1) {
            $list[] = ['id' => $id, 'name' => $name, 'level1_typology_id' => $parent];
        }
    }
    return $list;
};

/** @return list<array<string, mixed>> expected L3 children of $l2 */
$expectedL3 = static function (int $l2) use ($l3Rows, $priorityNames): array {
    $list = [];
    foreach ($l3Rows as $id => [$parent, $name, $code]) {
        if ($parent === $l2) {
            $list[] = ['id' => $id, 'name' => $name, 'level2_typology_id' => $parent, 'default_priority' => ['code' => $code, 'name' => $priorityNames[$code]]];
        }
    }
    return $list;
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
    $outPath = tempnam(sys_get_temp_dir(), 'tcg');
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

/** PHP (for $runPhp) that echoes which config/DB/catalog classes and files are loaded, as JSON fields. */
$loadedProbe = 'function loaded_state(): array {'
    . '$inc = array_map(static fn ($f) => strtolower(str_replace("\\\\", "/", $f)), get_included_files());'
    . '$cfg = strtolower(str_replace("\\\\", "/", APP_ROOT . "/config/config.php"));'
    . 'return ["config_file" => in_array($cfg, $inc, true), "config_class" => class_exists("App\\\\Config", false),'
    . ' "connection_class" => class_exists("App\\\\Db\\\\Connection", false), "guard_class" => class_exists("App\\\\Auth\\\\TokenGuard", false),'
    . ' "catalog_class" => class_exists("App\\\\Catalog\\\\TypologyCatalog", false)]; }';

$tests = [
    'Scenario 7: routes are exactly the fourteen, the three typology ones protected; requiring routes.php loads nothing' => function () use ($runPhp, $loadedProbe): void {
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
                    'get-users' => true, 'create-work-order' => true, 'get-work-orders' => true, 'get-work-order-inference' => true,
                    'get-work-order' => true, 'get-work-orders-summary' => true, 'update-work-order' => true, 'get-priorities' => true, 'logout' => true,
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

    'Scenario 5 (real handlers, fresh process): a malformed parent id is a 422 before any config, connection or catalog is loaded' => function () use ($runPhp, $loadedProbe, $filtered, $invalidValues, $bodyWith): void {
        $cases = [];
        foreach ($filtered as $endpoint => $spec) {
            foreach ($invalidValues as $label => $value) {
                $cases[] = [$endpoint, "{$endpoint} {$label}", $bodyWith($spec['field'], $value)];
            }
        }
        $cases[] = ['get-level-3-typologies', 'L3 with only level1_typology_id', '{"level1_typology_id":2}'];
        // Raw JSON bodies are decoded in the child (as the Router does), so 2.0 / 1e3 stay floats.
        $code = 'require ' . var_export(APP_ROOT . '/src/bootstrap.php', true) . ';' . $loadedProbe
            . '$r = require APP_ROOT . "/src/Api/routes.php";'
            . '$cases = json_decode(' . var_export(json_encode($cases, JSON_THROW_ON_ERROR), true) . ', true);'
            . '$prop = new ReflectionProperty(App\\Auth\\ProtectedEndpoint::class, "handler");'
            . '$out = [];'
            . 'foreach ($cases as [$endpoint, $label, $raw]) {'
            . ' $body = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);'
            . ' $handler = $prop->getValue($r[$endpoint]);'
            . ' try { $handler(new App\\Api\\Request("POST", $endpoint, $body, [])); $out[$label] = "returned"; }'
            . ' catch (App\\Api\\ApiError $e) { $out[$label] = [$e->status, $e->errorCode, $e->getMessage(), $e->fields]; }'
            . ' catch (Throwable $e) { $out[$label] = get_class($e); } }'
            . 'echo json_encode(["results" => $out] + loaded_state());';
        $result = json_decode($runPhp($code), true);
        assert_true(is_array($result), 'subprocess returned a result:');
        $expected = [];
        foreach ($cases as [$endpoint, $label]) {
            $spec = $filtered[$endpoint];
            $expected[$label] = [422, 'VALIDATION_ERROR', 'Revisa los campos marcados.', [$spec['field'] => $spec['message']]];
        }
        assert_same(
            ['results' => $expected, 'config_file' => false, 'config_class' => false, 'connection_class' => false, 'guard_class' => false, 'catalog_class' => false],
            $result,
            'every malformed id is a 422 and nothing was loaded:'
        );
    },

    'BodyField::positiveId accepts only JSON integers >= 1 and otherwise throws the 422 with only that field' => function () use ($invalidValues, $bodyWith): void {
        foreach (['one' => 1, 'two' => 2, 'max' => PHP_INT_MAX] as $label => $value) {
            assert_same($value, BodyField::positiveId(['level1_typology_id' => $value, 'x' => 'y'], 'level1_typology_id', 'm'), "{$label} accepted:");
        }
        foreach ($invalidValues as $label => $value) {
            $body = json_decode($bodyWith('level2_typology_id', $value), true, 512, JSON_THROW_ON_ERROR);
            $error = assert_throws(static fn () => BodyField::positiveId($body, 'level2_typology_id', 'Indica una tipología 2 válida.'), ApiError::class, "{$label} rejected:");
            assert_same(
                [422, 'VALIDATION_ERROR', 'Revisa los campos marcados.', ['level2_typology_id' => 'Indica una tipología 2 válida.']],
                [$error->status, $error->errorCode, $error->getMessage(), $error->fields],
                "{$label} error:"
            );
        }
        assert_throws(static fn () => BodyField::positiveId(['level1_typology_id' => 5], 'level2_typology_id', 'm'), ApiError::class, 'other keys do not count:');
    },

    'Scenario 5 (probe routes): a throwing catalog connect still gets the 422, not 500, and nothing is logged' => function () use ($call, $filtered, $invalidValues, $bodyWith, $validationBody): void {
        $log = new ArrayObject();
        $catalog = new TypologyCatalog(static fn (): PDO => throw new RuntimeException('database unavailable SECRET-DETAIL'));
        $router = new Router(
            [
                'l2-probe' => static function (Request $request) use ($catalog): array {
                    $id = BodyField::positiveId($request->body, 'level1_typology_id', 'Indica una tipología 1 válida.');
                    return ['level2_typologies' => $catalog->level2Typologies($id)];
                },
                'l3-probe' => static function (Request $request) use ($catalog): array {
                    $id = BodyField::positiveId($request->body, 'level2_typology_id', 'Indica una tipología 2 válida.');
                    return ['level3_typologies' => $catalog->level3Typologies($id)];
                },
            ],
            static function (string $line) use ($log): void {
                $log[] = $line;
            }
        );
        $probes = ['get-level-2-typologies' => 'l2-probe', 'get-level-3-typologies' => 'l3-probe'];
        foreach ($filtered as $endpoint => $spec) {
            foreach ($invalidValues as $label => $value) {
                $result = $call($router, $probes[$endpoint], null, $bodyWith($spec['field'], $value));
                assert_same(422, $result['status'], "{$endpoint} {$label} status:");
                assert_same($validationBody($spec['field'], $spec['message']), $result['body'], "{$endpoint} {$label} body:");
            }
        }
        assert_same(0, count($log), 'nothing logged:');
        assert_same(500, $call($router, 'l2-probe', null, '{"level1_typology_id":1}')['status'], 'a valid id reaches the throwing connect:');
    },

    'Scenario 6: missing or malformed Authorization on all three gets the identical 401, even with an invalid body; nothing logged' => function () use ($realRouter, $call, $endpoints, $unauthenticated): void {
        $f = $realRouter();
        $hex = bin2hex(random_bytes(32));
        $raws = [];
        foreach ($endpoints as $endpoint) {
            foreach (['{}', '{"level1_typology_id":"x","level2_typology_id":0}', '{"level1_typology_id":1,"level2_typology_id":1}'] as $i => $body) {
                foreach (['no header' => null, 'empty' => '', 'Basic' => "Basic {$hex}", 'token alone' => $hex, '63 hex' => 'Bearer ' . substr($hex, 0, 63), 'uppercase' => 'Bearer ' . strtoupper(str_repeat('ab', 32))] as $label => $authorization) {
                    $result = $call($f['router'], $endpoint, $authorization, $body);
                    assert_same(401, $result['status'], "{$endpoint} #{$i} {$label} status:");
                    assert_same($unauthenticated, $result['body'], "{$endpoint} #{$i} {$label} body:");
                    assert_same('application/json; charset=utf-8', $result['headers']['Content-Type'] ?? null, "{$endpoint} {$label} Content-Type:");
                    assert_same('no-store', $result['headers']['Cache-Control'] ?? null, "{$endpoint} {$label} Cache-Control:");
                    assert_same('nosniff', $result['headers']['X-Content-Type-Options'] ?? null, "{$endpoint} {$label} nosniff:");
                    $raws[$result['raw']] = true;
                }
            }
        }
        assert_same(1, count($raws), 'identical raw bodies:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Router errors are unchanged for all three: GET 405 + Allow, bad JSON 400, near-miss names 404' => function () use ($realRouter, $call, $endpoints): void {
        $f = $realRouter();
        $hex = bin2hex(random_bytes(32));
        foreach ($endpoints as $endpoint) {
            $get = $call($f['router'], $endpoint, "Bearer {$hex}", '', 'GET');
            assert_same(405, $get['status'], "{$endpoint} GET status:");
            assert_same('POST', $get['headers']['Allow'] ?? null, "{$endpoint} GET Allow:");
            $bad = $call($f['router'], $endpoint, null, '[1]');
            assert_same(400, $bad['status'], "{$endpoint} bad body status:");
            assert_same('INVALID_JSON', $bad['body']['error']['code'] ?? null, "{$endpoint} bad body code:");
        }
        foreach (['get-level-4-typologies', 'get-level-1-typology', 'get-typologies', 'get-level-0-typologies'] as $name) {
            assert_same(404, $call($f['router'], $name, null)['status'], "{$name} 404:");
        }
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'a failing connection in TypologyCatalog gives the Router 500 with one log line and no detail' => function () use ($internal): void {
        $log = new ArrayObject();
        $catalog = new TypologyCatalog(static fn (): PDO => throw new RuntimeException('database unavailable SECRET-DETAIL'));
        $router = new Router(
            [
                'l1-probe' => static fn (Request $request): array => ['level1_typologies' => $catalog->level1Typologies()],
                'l2-probe' => static fn (Request $request): array => ['level2_typologies' => $catalog->level2Typologies(1)],
                'l3-probe' => static fn (Request $request): array => ['level3_typologies' => $catalog->level3Typologies(1)],
            ],
            static function (string $line) use ($log): void {
                $log[] = $line;
            }
        );
        foreach (['l1-probe', 'l2-probe', 'l3-probe'] as $i => $endpoint) {
            $response = $router->dispatch('POST', ['REQUEST_URI' => "/api/{$endpoint}", 'SCRIPT_NAME' => '/api/index.php'], '{}');
            assert_same(500, $response->status, "{$endpoint} status:");
            assert_same($internal, json_decode($response->body, true), "{$endpoint} body:");
            assert_true(!str_contains($response->body, 'SECRET-DETAIL'), "{$endpoint} no detail in body:");
            assert_same($i + 1, count($log), "{$endpoint} log lines:");
            assert_contains("API {$endpoint}: RuntimeException", $log[$i], "{$endpoint} log line:");
        }
    },

    'TypologyCatalog::fromConfig does not connect until a method is called' => function (): void {
        $catalog = TypologyCatalog::fromConfig(['db' => ['name' => '']]);
        assert_true($catalog instanceof TypologyCatalog, 'built without connecting:');
        assert_throws(static fn () => $catalog->level1Typologies(), RuntimeException::class, 'L1 connects on call:');
        assert_throws(static fn () => $catalog->level2Typologies(1), RuntimeException::class, 'L2 connects on call:');
        assert_throws(static fn () => $catalog->level3Typologies(1), RuntimeException::class, 'L3 connects on call:');
        assert_throws(static fn () => $catalog->level3Typology(1), RuntimeException::class, 'L3 by id connects on call:');
    },

    'level3Typology (api-create-work-order): connects only when called, once per call' => function (): void {
        $calls = 0;
        $catalog = new TypologyCatalog(static function () use (&$calls): PDO {
            $calls++;
            throw new RuntimeException('no database here');
        });
        assert_same(0, $calls, 'no connect at construction:');
        assert_throws(static fn () => $catalog->level3Typology(1), RuntimeException::class, 'connect on call:');
        assert_same(1, $calls, 'one connect per call:');
    },

    'Scenario 8: TypologyCatalog.php has the expected queries and no priority literals (code and name come from the JOIN)' => function (): void {
        $code = (string) file_get_contents(APP_ROOT . '/src/Catalog/TypologyCatalog.php');
        foreach (['LOW', 'MEDIUM', 'HIGH', 'Baja', 'Media', 'Alta'] as $literal) {
            assert_true(preg_match('/\b' . $literal . '\b/i', $code) !== 1, "no {$literal} literal:");
        }
        assert_contains('SELECT id, name FROM level1_typologies ORDER BY id', $code, 'L1 query:');
        assert_contains('WHERE level1_typology_id = ? ORDER BY id', $code, 'L2 filter and order:');
        assert_contains('JOIN priorities p ON p.id = t.default_priority_id', $code, 'L3 priority join:');
        assert_contains('WHERE t.level2_typology_id = ? ORDER BY t.id', $code, 'L3 filter and order:');
        assert_true(preg_match('/ORDER BY\s+(t\.)?name/i', $code) !== 1, 'never ordered by name:');
        assert_contains('JOIN level2_typologies l2 ON l2.id = t.level2_typology_id', $code, 'L3 by id joins its L2:');
        assert_contains('WHERE t.id = ?', $code, 'L3 by id filter:');
    },
];

$skipReason = test_db_skip_reason();
if ($skipReason !== null) {
    echo "SKIP tests/api/typology_catalog_test.php (live tests): {$skipReason}\n";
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

$liveCatalog = static fn (): TypologyCatalog => new TypologyCatalog(static fn (): PDO => test_db_connect());

/** @return array<string, int> table => row count */
$rowCounts = static function (PDO $pdo): array {
    $counts = [];
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $counts[(string) $table] = (int) $pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn();
    }
    ksort($counts);
    return $counts;
};

/** Empty schema (lookup rows only) plus one fixture technician; returns [PDO, raw token]. */
$emptyWithToken = static function () use ($schemaPath, $insertToken): array {
    $pdo = test_db_connect();
    test_db_apply_sql_file($pdo, $schemaPath);
    $pdo->exec("INSERT INTO users (id, username, password_hash, first_name, last_names) VALUES (1, 'fixture', '!', 'Fixture', 'User')");
    return [$pdo, $insertToken($pdo, 1, 3600)];
};

$tests += [
    'Scenarios 1-3 (class): L1, L2 by L1 and L3 by L2 match docs/seed-data.md, int ids, id order, priority code and name' => function () use ($freshSeeded, $liveCatalog, $expectedL1, $expectedL2, $expectedL3, $l2Rows, $l3Rows): void {
        $freshSeeded();
        $catalog = $liveCatalog();
        assert_same($expectedL1, $catalog->level1Typologies(), 'L1:');
        $allL2 = [];
        foreach ([1, 2, 3] as $l1) {
            $list = $catalog->level2Typologies($l1);
            assert_same($expectedL2($l1), $list, "L2 of L1 {$l1}:");
            $allL2 = array_merge($allL2, array_column($list, 'id'));
        }
        assert_same([1, 2, 3, 4, 5], array_column($catalog->level2Typologies(1), 'id'), 'L2 of L1 1 ids:');
        assert_same([6, 7, 8], array_column($catalog->level2Typologies(2), 'id'), 'L2 of L1 2 ids:');
        assert_same([9, 10], array_column($catalog->level2Typologies(3), 'id'), 'L2 of L1 3 ids:');
        assert_same(array_keys($l2Rows), $allL2, 'union of L2 is all 10:');
        $allL3 = [];
        foreach (range(1, 10) as $l2) {
            $list = $catalog->level3Typologies($l2);
            assert_same($expectedL3($l2), $list, "L3 of L2 {$l2}:");
            $allL3 = array_merge($allL3, array_column($list, 'id'));
        }
        assert_same(array_keys($l3Rows), $allL3, 'union of L3 is all 22:');
        $piscina = $catalog->level3Typologies(7);
        assert_same([14, 15, 16, 17], array_column($piscina, 'id'), 'Piscina ids:');
        assert_same(['HIGH', 'LOW', 'LOW', 'HIGH'], array_column(array_column($piscina, 'default_priority'), 'code'), 'Piscina priority codes:');
    },

    'level3Typology (api-create-work-order): every seeded L3 by id with its L2, L1 and default priority; unknown ids give null' => function () use ($freshSeeded, $liveCatalog, $l2Rows, $l3Rows, $priorityNames): void {
        $freshSeeded();
        $catalog = $liveCatalog();
        foreach ($l3Rows as $id => [$l2, $name, $code]) {
            $expected = [
                'id' => $id, 'name' => $name, 'level2_typology_id' => $l2, 'level1_typology_id' => $l2Rows[$l2][0],
                'default_priority' => ['code' => $code, 'name' => $priorityNames[$code]],
            ];
            assert_same($expected, $catalog->level3Typology($id), "L3 {$id}:");
        }
        assert_same(
            ['id' => 1, 'name' => 'AC no enfría', 'level2_typology_id' => 1, 'level1_typology_id' => 1, 'default_priority' => ['code' => 'HIGH', 'name' => 'Alta']],
            $catalog->level3Typology(1),
            'L3 1 literal:'
        );
        foreach ([999, 23, 0, -1] as $unknown) {
            assert_same(null, $catalog->level3Typology($unknown), "unknown {$unknown}:");
        }
    },

    'level3Typology (api-create-work-order): the default priority follows the database row' => function () use ($freshSeeded, $liveCatalog): void {
        [$pdo] = $freshSeeded();
        $mediumId = (int) $pdo->query("SELECT id FROM priorities WHERE code = 'MEDIUM'")->fetchColumn();
        $update = $pdo->prepare('UPDATE level3_typologies SET default_priority_id = ? WHERE id = 3');
        $update->execute([$mediumId]);
        assert_same(['code' => 'MEDIUM', 'name' => 'Media'], $liveCatalog()->level3Typology(3)['default_priority'] ?? null, 'L3 3 default after fixture change:');
    },

    'Scenarios 1-3 (routes): a valid token gets 200 with the contract bodies; extra body keys change nothing' => function () use ($freshSeeded, $insertToken, $realRouter, $call, $expectedL1, $expectedL2, $expectedL3): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 3, 3600);
        $f = $realRouter();
        $auth = "Bearer {$token}";
        foreach (['{}', '', '{"level1_typology_id":2,"user_id":1}'] as $i => $body) {
            $l1 = $call($f['router'], 'get-level-1-typologies', $auth, $body);
            assert_same(200, $l1['status'], "L1 #{$i} status:");
            assert_same(['level1_typologies' => $expectedL1], $l1['body'], "L1 #{$i} body:");
            assert_same('application/json; charset=utf-8', $l1['headers']['Content-Type'] ?? null, "L1 #{$i} Content-Type:");
            assert_same('no-store', $l1['headers']['Cache-Control'] ?? null, "L1 #{$i} Cache-Control:");
            assert_same('nosniff', $l1['headers']['X-Content-Type-Options'] ?? null, "L1 #{$i} nosniff:");
        }
        assert_same('{"level1_typologies":[{"id":1,"name":"Avería"},{"id":2,"name":"Preventivo"},{"id":3,"name":"Petición"}]}', $l1['raw'], 'L1 raw body:');
        foreach ([1, 2, 3] as $id) {
            $l2 = $call($f['router'], 'get-level-2-typologies', $auth, '{"level1_typology_id":' . $id . ',"level2_typology_id":1,"x":"y"}');
            assert_same(200, $l2['status'], "L2 of {$id} status:");
            assert_same(['level2_typologies' => $expectedL2($id)], $l2['body'], "L2 of {$id} body:");
            assert_true(preg_match('/"id":"/', $l2['raw']) !== 1, "L2 of {$id} ids are not strings:");
        }
        assert_same(
            '{"level2_typologies":[{"id":6,"name":"Habitación","level1_typology_id":2},{"id":7,"name":"Piscina","level1_typology_id":2},{"id":8,"name":"Cocina","level1_typology_id":2}]}',
            $call($f['router'], 'get-level-2-typologies', $auth, '{"level1_typology_id":2}')['raw'],
            'L2 of 2 raw body:'
        );
        foreach (range(1, 10) as $id) {
            $l3 = $call($f['router'], 'get-level-3-typologies', $auth, '{"level2_typology_id":' . $id . ',"level1_typology_id":99}');
            assert_same(200, $l3['status'], "L3 of {$id} status:");
            assert_same(['level3_typologies' => $expectedL3($id)], $l3['body'], "L3 of {$id} body:");
            assert_true(preg_match('/"(id|level2_typology_id)":"/', $l3['raw']) !== 1, "L3 of {$id} ids are not strings:");
            assert_true(!str_contains($l3['raw'], 'priority_id'), "L3 of {$id} has no priority id:");
        }
        assert_same(
            '{"level3_typologies":[{"id":1,"name":"AC no enfría","level2_typology_id":1,"default_priority":{"code":"HIGH","name":"Alta"}},{"id":2,"name":"Ruido en el aire acondicionado","level2_typology_id":1,"default_priority":{"code":"MEDIUM","name":"Media"}}]}',
            $call($f['router'], 'get-level-3-typologies', $auth, '{"level2_typology_id":1}')['raw'],
            'L3 of 1 raw body:'
        );
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 4: unknown parents and childless parents give 200 with the empty list (class and routes)' => function () use ($freshSeeded, $insertToken, $schemaPath, $liveCatalog, $realRouter, $call): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 2, 3600);
        $f = $realRouter();
        $catalog = $liveCatalog();
        foreach ([99, 4294967295] as $id) {
            assert_same([], $catalog->level2Typologies($id), "class L2 of {$id}:");
            $result = $call($f['router'], 'get-level-2-typologies', "Bearer {$token}", '{"level1_typology_id":' . $id . '}');
            assert_same(200, $result['status'], "L2 of {$id} status:");
            assert_same('{"level2_typologies":[]}', $result['raw'], "L2 of {$id} raw body:");
        }
        foreach ([99, 4294967295] as $id) {
            assert_same([], $catalog->level3Typologies($id), "class L3 of {$id}:");
            $result = $call($f['router'], 'get-level-3-typologies', "Bearer {$token}", '{"level2_typology_id":' . $id . '}');
            assert_same(200, $result['status'], "L3 of {$id} status:");
            assert_same('{"level3_typologies":[]}', $result['raw'], "L3 of {$id} raw body:");
        }
        assert_same([], $catalog->level2Typologies(0), 'class binds 0 and returns []:');
        assert_same([], $catalog->level3Typologies(-1), 'class binds -1 and returns []:');

        // Childless fixture parents: an L1 with no L2 and an L2 with no L3.
        [$pdo, $token] = (static function () use ($schemaPath, $insertToken): array {
            $pdo = test_db_connect();
            test_db_apply_sql_file($pdo, $schemaPath);
            $pdo->exec("INSERT INTO users (id, username, password_hash, first_name, last_names) VALUES (1, 'fixture', '!', 'Fixture', 'User')");
            $pdo->exec("INSERT INTO level1_typologies (id, name) VALUES (1, 'Con hijos'), (2, 'Sin hijos')");
            $pdo->exec("INSERT INTO level2_typologies (id, level1_typology_id, name) VALUES (1, 1, 'Con hijos'), (2, 1, 'Sin hijos')");
            $pdo->exec("INSERT INTO level3_typologies (id, level2_typology_id, name, default_priority_id) VALUES (1, 1, 'Hoja', 1)");
            return [$pdo, $insertToken($pdo, 1, 3600)];
        })();
        assert_same(2, count($catalog->level2Typologies(1)), 'fixture L1 1 has children:');
        assert_same([], $catalog->level2Typologies(2), 'class childless L1:');
        assert_same(1, count($catalog->level3Typologies(1)), 'fixture L2 1 has a child:');
        assert_same([], $catalog->level3Typologies(2), 'class childless L2:');
        $l2 = $call($f['router'], 'get-level-2-typologies', "Bearer {$token}", '{"level1_typology_id":2}');
        assert_same([200, '{"level2_typologies":[]}'], [$l2['status'], $l2['raw']], 'childless L1 route:');
        $l3 = $call($f['router'], 'get-level-3-typologies', "Bearer {$token}", '{"level2_typology_id":2}');
        assert_same([200, '{"level3_typologies":[]}'], [$l3['status'], $l3['raw']], 'childless L2 route:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 5 (live routes): every malformed parent id gets the exact 422 with a valid token; nothing logged' => function () use ($freshSeeded, $insertToken, $realRouter, $call, $filtered, $invalidValues, $bodyWith, $validationBody): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 1, 3600);
        $f = $realRouter();
        foreach ($filtered as $endpoint => $spec) {
            foreach ($invalidValues as $label => $value) {
                $result = $call($f['router'], $endpoint, "Bearer {$token}", $bodyWith($spec['field'], $value));
                assert_same(422, $result['status'], "{$endpoint} {$label} status:");
                assert_same($validationBody($spec['field'], $spec['message']), $result['body'], "{$endpoint} {$label} body:");
                assert_same('application/json; charset=utf-8', $result['headers']['Content-Type'] ?? null, "{$endpoint} {$label} Content-Type:");
            }
        }
        $empty = $call($f['router'], 'get-level-2-typologies', "Bearer {$token}", '');
        assert_same(422, $empty['status'], 'L2 empty body status:');
        $cross = $call($f['router'], 'get-level-3-typologies', "Bearer {$token}", '{"level1_typology_id":2}');
        assert_same(422, $cross['status'], 'L3 with only level1_typology_id status:');
        assert_same($validationBody('level2_typology_id', 'Indica una tipología 2 válida.'), $cross['body'], 'L3 with only level1_typology_id body:');
        $cross = $call($f['router'], 'get-level-2-typologies', "Bearer {$token}", '{"level2_typology_id":2}');
        assert_same($validationBody('level1_typology_id', 'Indica una tipología 1 válida.'), $cross['body'], 'L2 with only level2_typology_id body:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 6 (live): unknown and expired tokens get the identical 401 on all three, even with an invalid body' => function () use ($freshSeeded, $insertToken, $realRouter, $call, $endpoints, $unauthenticated): void {
        [$pdo] = $freshSeeded();
        $valid = $insertToken($pdo, 1, 3600);
        $cases = [
            'never issued' => bin2hex(random_bytes(32)),
            'stored hash as token' => Token::hash($valid),
            'expired 1 second ago' => $insertToken($pdo, 1, -1),
            'expired 1 day ago' => $insertToken($pdo, 2, -86400),
        ];
        $f = $realRouter();
        $validBodies = ['{}', '{"level1_typology_id":1}', '{"level2_typology_id":1}'];
        foreach ($endpoints as $i => $endpoint) {
            foreach ($cases as $label => $token) {
                foreach ([$validBodies[$i], '{"level1_typology_id":"1","level2_typology_id":0}'] as $j => $body) {
                    $result = $call($f['router'], $endpoint, "Bearer {$token}", $body);
                    assert_same(401, $result['status'], "{$endpoint} {$label} #{$j} status:");
                    assert_same($unauthenticated, $result['body'], "{$endpoint} {$label} #{$j} body:");
                }
            }
            assert_same(200, $call($f['router'], $endpoint, "Bearer {$valid}", $validBodies[$i])['status'], "{$endpoint} the valid token still works:");
        }
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 8 (live): reading through the class and all three endpoints changes no row count' => function () use ($freshSeeded, $insertToken, $liveCatalog, $realRouter, $call, $rowCounts): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 4, 3600);
        $before = $rowCounts($pdo);
        assert_same(12, count($before), 'tables counted:');
        $catalog = $liveCatalog();
        $catalog->level1Typologies();
        $catalog->level2Typologies(1);
        $catalog->level3Typologies(1);
        $f = $realRouter();
        foreach (['get-level-1-typologies' => '{}', 'get-level-2-typologies' => '{"level1_typology_id":1}', 'get-level-3-typologies' => '{"level2_typology_id":1}'] as $endpoint => $body) {
            assert_same(200, $call($f['router'], $endpoint, "Bearer {$token}", $body)['status'], "{$endpoint} status:");
        }
        assert_same($before, $rowCounts($pdo), 'row counts unchanged:');
    },

    'order is by id, not by name (rows inserted out of name order); default priority follows the JOIN' => function () use ($schemaPath, $liveCatalog): void {
        $pdo = test_db_connect();
        test_db_apply_sql_file($pdo, $schemaPath);
        $pdo->exec("INSERT INTO level1_typologies (id, name) VALUES (3, 'Alfa'), (1, 'Zeta'), (2, 'Media')");
        $pdo->exec("INSERT INTO level2_typologies (id, level1_typology_id, name) VALUES (4, 1, 'Bravo'), (1, 1, 'Zulu'), (2, 1, 'Alpha'), (3, 2, 'Mike')");
        $pdo->exec("INSERT INTO level3_typologies (id, level2_typology_id, name, default_priority_id) VALUES (3, 1, 'Aaa', 2), (1, 1, 'Zzz', 1), (2, 1, 'Mmm', 3), (4, 2, 'Bbb', 3)");
        $catalog = $liveCatalog();
        assert_same(
            [['id' => 1, 'name' => 'Zeta'], ['id' => 2, 'name' => 'Media'], ['id' => 3, 'name' => 'Alfa']],
            $catalog->level1Typologies(),
            'L1 by id:'
        );
        assert_same(
            [
                ['id' => 1, 'name' => 'Zulu', 'level1_typology_id' => 1],
                ['id' => 2, 'name' => 'Alpha', 'level1_typology_id' => 1],
                ['id' => 4, 'name' => 'Bravo', 'level1_typology_id' => 1],
            ],
            $catalog->level2Typologies(1),
            'L2 of 1 by id:'
        );
        assert_same(
            [
                ['id' => 1, 'name' => 'Zzz', 'level2_typology_id' => 1, 'default_priority' => ['code' => 'LOW', 'name' => 'Baja']],
                ['id' => 2, 'name' => 'Mmm', 'level2_typology_id' => 1, 'default_priority' => ['code' => 'HIGH', 'name' => 'Alta']],
                ['id' => 3, 'name' => 'Aaa', 'level2_typology_id' => 1, 'default_priority' => ['code' => 'MEDIUM', 'name' => 'Media']],
            ],
            $catalog->level3Typologies(1),
            'L3 of 1 by id with joined priorities:'
        );
        $pdo->exec('UPDATE level3_typologies SET default_priority_id = 1 WHERE id = 2');
        assert_same(['code' => 'LOW', 'name' => 'Baja'], $catalog->level3Typologies(1)[1]['default_priority'], 'changed default_priority_id is followed:');
    },

    'empty catalog gives [] from the class and the empty named lists from the endpoints' => function () use ($emptyWithToken, $liveCatalog, $realRouter, $call): void {
        [, $token] = $emptyWithToken();
        $catalog = $liveCatalog();
        assert_same([], $catalog->level1Typologies(), 'class L1:');
        assert_same([], $catalog->level2Typologies(1), 'class L2:');
        assert_same([], $catalog->level3Typologies(1), 'class L3:');
        $f = $realRouter();
        foreach ([
            'get-level-1-typologies' => ['{}', '{"level1_typologies":[]}'],
            'get-level-2-typologies' => ['{"level1_typology_id":1}', '{"level2_typologies":[]}'],
            'get-level-3-typologies' => ['{"level2_typology_id":1}', '{"level3_typologies":[]}'],
        ] as $endpoint => [$body, $raw]) {
            $result = $call($f['router'], $endpoint, "Bearer {$token}", $body);
            assert_same(200, $result['status'], "{$endpoint} status:");
            assert_same($raw, $result['raw'], "{$endpoint} raw body:");
        }
    },

    'Scenario 9: over php -S, login + all three 200 / no token 401 / invalid body 422 / GET 405 with standard headers (leaves the baseline schema)' => function () use ($freshSeeded, $schemaPath, $expectedL1, $expectedL2, $expectedL3, $endpoints, $unauthenticated, $validationBody): void {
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
                $login = http_request('POST', "{$base}/api/login", json_encode(['username' => 'srodriguez', 'password' => $passwords['srodriguez']], JSON_THROW_ON_ERROR));
                assert_same(200, $login['status'], 'login status:');
                $token = json_decode($login['body'], true)['token'] ?? null;
                assert_true(is_string($token) && preg_match('/^[0-9a-f]{64}$/D', $token) === 1, 'login token is 64 hex:');
                $auth = ['Authorization' => "Bearer {$token}"];

                $l1 = http_request('POST', "{$base}/api/get-level-1-typologies", '{}', $auth);
                $assertHeaders($l1, 'L1');
                assert_same(200, $l1['status'], 'L1 status:');
                assert_same(['level1_typologies' => $expectedL1], json_decode($l1['body'], true), 'L1 body:');
                assert_contains('Avería', $l1['body'], 'L1 raw body unescaped:');

                $l2 = http_request('POST', "{$base}/api/get-level-2-typologies", '{"level1_typology_id":1}', $auth);
                $assertHeaders($l2, 'L2');
                assert_same(200, $l2['status'], 'L2 status:');
                assert_same(['level2_typologies' => $expectedL2(1)], json_decode($l2['body'], true), 'L2 body:');

                $l3 = http_request('POST', "{$base}/api/get-level-3-typologies", '{"level2_typology_id":1}', $auth);
                $assertHeaders($l3, 'L3');
                assert_same(200, $l3['status'], 'L3 status:');
                assert_same(['level3_typologies' => $expectedL3(1)], json_decode($l3['body'], true), 'L3 body:');
                assert_contains('"default_priority":{"code":"HIGH","name":"Alta"}', $l3['body'], 'L3 raw default priority:');
                assert_contains('AC no enfría', $l3['body'], 'L3 raw body unescaped:');

                $bad = http_request('POST', "{$base}/api/get-level-3-typologies", '{"level2_typology_id":"7"}', $auth);
                $assertHeaders($bad, 'L3 invalid');
                assert_same(422, $bad['status'], 'L3 invalid status:');
                assert_same($validationBody('level2_typology_id', 'Indica una tipología 2 válida.'), json_decode($bad['body'], true), 'L3 invalid body:');

                foreach ($endpoints as $endpoint) {
                    $none = http_request('POST', "{$base}/api/{$endpoint}", '{"level1_typology_id":1,"level2_typology_id":1}');
                    $assertHeaders($none, "{$endpoint} no token");
                    assert_same(401, $none['status'], "{$endpoint} no token status:");
                    assert_same($unauthenticated, json_decode($none['body'], true), "{$endpoint} no token body:");

                    $get = http_request('GET', "{$base}/api/{$endpoint}", null, $auth);
                    $assertHeaders($get, "{$endpoint} GET");
                    assert_same(405, $get['status'], "{$endpoint} GET status:");
                    assert_same('POST', http_header($get['headers'], 'Allow'), "{$endpoint} GET Allow:");
                }
            } finally {
                stop_dev_server($server);
            }
        } finally {
            test_db_apply_sql_file(test_db_connect(), $schemaPath);
        }
    },
];

return $tests;
