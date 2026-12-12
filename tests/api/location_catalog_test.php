<?php
// Tests for POST api/get-location-types and POST api/get-locations and the shared read-only
// App\Catalog\LocationCatalog (feature api-location-catalog, docs/specs/api-location-catalog.md).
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
use App\Auth\Token;
use App\Catalog\LocationCatalog;
use App\Db\Seeder;

$schemaPath = APP_ROOT . '/db/schema.sql';
$seedSqlPath = APP_ROOT . '/db/seed.sql';
$usernames = ['jgarcia', 'jmartin', 'pvazquez', 'srodriguez'];

$unauthenticated = ['error' => ['code' => 'UNAUTHENTICATED', 'message' => 'Tu sesión no es válida o ha caducado. Vuelve a iniciar sesión.']];
$internal = ['error' => ['code' => 'INTERNAL_ERROR', 'message' => 'Error interno del servidor.']];
$endpoints = ['get-location-types', 'get-locations'];

/** The 3 location types of docs/seed-data.md, ids 1-3 in seed order. */
$expectedTypes = [
    ['id' => 1, 'name' => 'Habitación'],
    ['id' => 2, 'name' => 'Zona común'],
    ['id' => 3, 'name' => 'Establecimiento'],
];

/** The 67 locations of docs/seed-data.md, built from its ranges (ids 1-67 in seed order). */
$expectedLocations = (static function () use ($expectedTypes): array {
    $names = [];
    foreach ([100, 200, 300] as $floor) {
        for ($room = 1; $room <= 20; $room++) {
            $names[] = [(string) ($floor + $room), 0];
        }
    }
    foreach (['Piscina', 'Recepción', 'Restaurante', 'Gimnasio', 'SPA', 'Cocina'] as $name) {
        $names[] = [$name, 1];
    }
    $names[] = ['Demo Hotel', 2];
    $locations = [];
    foreach ($names as $i => [$name, $typeIndex]) {
        $locations[] = ['id' => $i + 1, 'name' => $name, 'location_type' => $expectedTypes[$typeIndex]];
    }
    return $locations;
})();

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
    $outPath = tempnam(sys_get_temp_dir(), 'lcg');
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

$tests = [
    'Scenario 4: routes are exactly the fourteen of routes.php; every one but login protected; requiring routes.php loads nothing' => function () use ($runPhp): void {
        $code = 'require ' . var_export(APP_ROOT . '/src/bootstrap.php', true) . ';'
            . '$r = require APP_ROOT . "/src/Api/routes.php";'
            . '$p = []; foreach ($r as $k => $h) { $p[$k] = $h instanceof App\\Auth\\ProtectedEndpoint; }'
            . '$inc = array_map(static fn ($f) => strtolower(str_replace("\\\\", "/", $f)), get_included_files());'
            . '$cfg = strtolower(str_replace("\\\\", "/", APP_ROOT . "/config/config.php"));'
            . 'echo json_encode(["protected" => $p, "config_file" => in_array($cfg, $inc, true),'
            . ' "config_class" => class_exists("App\\\\Config", false), "connection_class" => class_exists("App\\\\Db\\\\Connection", false),'
            . ' "guard_class" => class_exists("App\\\\Auth\\\\TokenGuard", false), "catalog_class" => class_exists("App\\\\Catalog\\\\LocationCatalog", false)]);';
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

    'Scenario 5: src/Catalog is SELECT-only with explicit columns, no secrets and no I/O' => function (): void {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APP_ROOT . '/src/Catalog', FilesystemIterator::SKIP_DOTS));
        $files = [];
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        assert_true(count($files) >= 1, 'src/Catalog files found:');
        $patterns = [
            // Writes and DDL.
            '/\b(INSERT|UPDATE|DELETE|REPLACE|DROP|ALTER|TRUNCATE|CREATE)\b/i',
            // Column wildcards: SELECT *, alias.*, "* FROM".
            '/\bSELECT\s+\*/i', '/\w\.\*/', '/\*\s*FROM\b/i',
            // Secrets must never be selected.
            '/password/i', '/\busername\b/i', '/token/i',
            // I/O and logging (same list as the src/Auth scan in tests/api/login_test.php, plus more).
            '/\berror_log\s*\(/', '/\becho\b/', '/\bprint\b/', '/\bprint_r\s*\(/', '/\bvar_dump\s*\(/', '/\bheader\s*\(/',
            '/\bexit\b/', '/\bdie\b/', '/\bfile_put_contents\s*\(/', '/\bfwrite\s*\(/', '/\bfopen\s*\(/',
            '/\bfile_get_contents\s*\(/', '/\bSTD(IN|OUT|ERR)\b/', '/php:\/\//', '/\bstatic\s+\$/', '/\bstatic\s+(private|public|protected)\s+\$/',
        ];
        foreach ($files as $path) {
            $code = (string) file_get_contents($path);
            foreach ($patterns as $pattern) {
                assert_true(preg_match($pattern, $code) !== 1, basename($path) . " matches {$pattern}:");
            }
            assert_true(preg_match('/\bSELECT\b/', $code) === 1, basename($path) . ' issues SELECTs:');
        }
        $code = (string) file_get_contents(APP_ROOT . '/src/Catalog/LocationCatalog.php');
        assert_contains('SELECT id, name FROM location_types ORDER BY id', $code, 'types query:');
        assert_contains('ORDER BY l.id', $code, 'locations order:');
    },

    'Scenario 3: missing or malformed Authorization on both endpoints gets the identical 401, nothing logged' => function () use ($realRouter, $call, $endpoints, $unauthenticated): void {
        $f = $realRouter();
        $hex = bin2hex(random_bytes(32));
        $raws = [];
        foreach ($endpoints as $endpoint) {
            foreach (['no header' => null, 'empty' => '', 'Basic' => "Basic {$hex}", 'token alone' => $hex, '63 hex' => 'Bearer ' . substr($hex, 0, 63), 'uppercase' => 'Bearer ' . strtoupper(str_repeat('ab', 32))] as $label => $authorization) {
                $result = $call($f['router'], $endpoint, $authorization);
                assert_same(401, $result['status'], "{$endpoint} {$label} status:");
                assert_same($unauthenticated, $result['body'], "{$endpoint} {$label} body:");
                assert_same('application/json; charset=utf-8', $result['headers']['Content-Type'] ?? null, "{$endpoint} {$label} Content-Type:");
                assert_same('no-store', $result['headers']['Cache-Control'] ?? null, "{$endpoint} {$label} Cache-Control:");
                assert_same('nosniff', $result['headers']['X-Content-Type-Options'] ?? null, "{$endpoint} {$label} nosniff:");
                $raws[$result['raw']] = true;
            }
        }
        assert_same(1, count($raws), 'identical raw bodies:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Router errors are unchanged for both endpoints: GET 405 + Allow, bad JSON 400, unknown 404' => function () use ($realRouter, $call, $endpoints): void {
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
        assert_same(404, $call($f['router'], 'get-location', null)['status'], 'near-miss name 404:');
        assert_same(404, $call($f['router'], 'get-locations-types', null)['status'], 'near-miss name 404 (2):');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'a failing connection in LocationCatalog gives the Router 500 with one log line and no detail' => function () use ($internal): void {
        $log = new ArrayObject();
        $catalog = new LocationCatalog(static fn (): PDO => throw new RuntimeException('database unavailable SECRET-DETAIL'));
        $router = new Router(
            [
                'types-probe' => static fn (Request $request): array => ['location_types' => $catalog->locationTypes()],
                'locations-probe' => static fn (Request $request): array => ['locations' => $catalog->locations()],
            ],
            static function (string $line) use ($log): void {
                $log[] = $line;
            }
        );
        foreach (['types-probe', 'locations-probe'] as $i => $endpoint) {
            $response = $router->dispatch('POST', ['REQUEST_URI' => "/api/{$endpoint}", 'SCRIPT_NAME' => '/api/index.php'], '{}');
            assert_same(500, $response->status, "{$endpoint} status:");
            assert_same($internal, json_decode($response->body, true), "{$endpoint} body:");
            assert_true(!str_contains($response->body, 'SECRET-DETAIL'), "{$endpoint} no detail in body:");
            assert_same($i + 1, count($log), "{$endpoint} log lines:");
            assert_contains("API {$endpoint}: RuntimeException", $log[$i], "{$endpoint} log line:");
        }
    },

    'LocationCatalog::fromConfig does not connect until a method is called' => function (): void {
        $catalog = LocationCatalog::fromConfig(['db' => ['name' => '']]);
        assert_true($catalog instanceof LocationCatalog, 'built without connecting:');
        assert_throws(static fn () => $catalog->locations(), RuntimeException::class, 'connect happens on call:');
    },
];

$skipReason = test_db_skip_reason();
if ($skipReason !== null) {
    echo "SKIP tests/api/location_catalog_test.php (live tests): {$skipReason}\n";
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

$liveCatalog = static fn (): LocationCatalog => new LocationCatalog(static fn (): PDO => test_db_connect());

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
    'Scenario 1 and 2 (class): seeded types and locations match docs/seed-data.md, int ids, id order' => function () use ($freshSeeded, $liveCatalog, $expectedTypes, $expectedLocations): void {
        $freshSeeded();
        $catalog = $liveCatalog();
        assert_same($expectedTypes, $catalog->locationTypes(), 'location types:');
        $locations = $catalog->locations();
        assert_same(67, count($locations), 'location count:');
        assert_same($expectedLocations, $locations, 'locations:');
        assert_same(['id' => 34, 'name' => '214', 'location_type' => ['id' => 1, 'name' => 'Habitación']], $locations[33], 'id 34:');
        assert_same(['id' => 61, 'name' => 'Piscina', 'location_type' => ['id' => 2, 'name' => 'Zona común']], $locations[60], 'id 61:');
    },

    'Scenario 1 and 2 (routes): a valid token gets 200 with the contract bodies; body keys change nothing' => function () use ($freshSeeded, $insertToken, $realRouter, $call, $expectedTypes, $expectedLocations): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 3, 3600);
        $f = $realRouter();
        foreach (['{}', '', json_encode(['location_type_id' => 2, 'limit' => 1, 'user_id' => 1], JSON_THROW_ON_ERROR)] as $i => $body) {
            $types = $call($f['router'], 'get-location-types', "Bearer {$token}", $body);
            assert_same(200, $types['status'], "types #{$i} status:");
            assert_same(['location_types' => $expectedTypes], $types['body'], "types #{$i} body:");
            assert_same('application/json; charset=utf-8', $types['headers']['Content-Type'] ?? null, "types #{$i} Content-Type:");

            $locations = $call($f['router'], 'get-locations', "Bearer {$token}", $body);
            assert_same(200, $locations['status'], "locations #{$i} status:");
            assert_same(['locations' => $expectedLocations], $locations['body'], "locations #{$i} body:");
            assert_same('no-store', $locations['headers']['Cache-Control'] ?? null, "locations #{$i} Cache-Control:");
            foreach ([$types['raw'], $locations['raw']] as $j => $raw) {
                assert_contains('"name":"Habitación"', $raw, "#{$i}.{$j} unescaped UTF-8:");
                assert_true(!str_contains($raw, '\\u00f3'), "#{$i}.{$j} no \\u escapes:");
                assert_true(preg_match('/"id":"/', $raw) !== 1, "#{$i}.{$j} ids are not strings:");
            }
        }
        assert_contains('{"id":1,"name":"101","location_type":{"id":1,"name":"Habitación"}}', $locations['raw'], 'raw first item:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 3 (live): unknown and expired tokens get the identical 401 on both endpoints' => function () use ($freshSeeded, $insertToken, $realRouter, $call, $endpoints, $unauthenticated): void {
        [$pdo] = $freshSeeded();
        $valid = $insertToken($pdo, 1, 3600);
        $cases = [
            'never issued' => bin2hex(random_bytes(32)),
            'stored hash as token' => Token::hash($valid),
            'expired 1 second ago' => $insertToken($pdo, 1, -1),
            'expired 1 day ago' => $insertToken($pdo, 2, -86400),
        ];
        $f = $realRouter();
        foreach ($endpoints as $endpoint) {
            foreach ($cases as $label => $token) {
                $result = $call($f['router'], $endpoint, "Bearer {$token}");
                assert_same(401, $result['status'], "{$endpoint} {$label} status:");
                assert_same($unauthenticated, $result['body'], "{$endpoint} {$label} body:");
            }
            assert_same(200, $call($f['router'], $endpoint, "Bearer {$valid}")['status'], "{$endpoint} the valid token still works:");
        }
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 5 (live): reading the catalog through the class and both endpoints changes no row count' => function () use ($freshSeeded, $insertToken, $liveCatalog, $realRouter, $call, $endpoints, $rowCounts): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 4, 3600);
        $before = $rowCounts($pdo);
        assert_same(12, count($before), 'tables counted:');
        $catalog = $liveCatalog();
        $catalog->locationTypes();
        $catalog->locations();
        $f = $realRouter();
        foreach ($endpoints as $endpoint) {
            assert_same(200, $call($f['router'], $endpoint, "Bearer {$token}")['status'], "{$endpoint} status:");
        }
        assert_same($before, $rowCounts($pdo), 'row counts unchanged:');
    },

    'order is by id, not by name or type (rows inserted out of name and type order)' => function () use ($schemaPath, $liveCatalog): void {
        $pdo = test_db_connect();
        test_db_apply_sql_file($pdo, $schemaPath);
        $pdo->exec("INSERT INTO location_types (id, name) VALUES (3, 'Alfa'), (1, 'Zeta'), (2, 'Media')");
        $pdo->exec("INSERT INTO locations (id, name, location_type_id) VALUES (4, 'Bravo', 1), (1, 'Zulu', 2), (2, 'Alpha', 1), (3, 'Mike', 3)");
        $catalog = $liveCatalog();
        assert_same(
            [['id' => 1, 'name' => 'Zeta'], ['id' => 2, 'name' => 'Media'], ['id' => 3, 'name' => 'Alfa']],
            $catalog->locationTypes(),
            'types by id:'
        );
        assert_same(
            [
                ['id' => 1, 'name' => 'Zulu', 'location_type' => ['id' => 2, 'name' => 'Media']],
                ['id' => 2, 'name' => 'Alpha', 'location_type' => ['id' => 1, 'name' => 'Zeta']],
                ['id' => 3, 'name' => 'Mike', 'location_type' => ['id' => 3, 'name' => 'Alfa']],
                ['id' => 4, 'name' => 'Bravo', 'location_type' => ['id' => 1, 'name' => 'Zeta']],
            ],
            $catalog->locations(),
            'locations by id:'
        );
    },

    'Scenario 6: empty catalog gives [] from the class and {"location_types":[]} / {"locations":[]} from the endpoints' => function () use ($schemaPath, $insertToken, $liveCatalog, $realRouter, $call): void {
        $pdo = test_db_connect();
        test_db_apply_sql_file($pdo, $schemaPath);
        $catalog = $liveCatalog();
        assert_same([], $catalog->locationTypes(), 'class types:');
        assert_same([], $catalog->locations(), 'class locations:');
        $pdo->exec("INSERT INTO users (id, username, password_hash, first_name, last_names) VALUES (1, 'fixture', '!', 'Fixture', 'User')");
        $token = $insertToken($pdo, 1, 3600);
        $f = $realRouter();
        $types = $call($f['router'], 'get-location-types', "Bearer {$token}");
        assert_same(200, $types['status'], 'types status:');
        assert_same('{"location_types":[]}', $types['raw'], 'types raw body:');
        $locations = $call($f['router'], 'get-locations', "Bearer {$token}");
        assert_same(200, $locations['status'], 'locations status:');
        assert_same('{"locations":[]}', $locations['raw'], 'locations raw body:');
    },

    'Scenario 7: over php -S, login + both endpoints 200 / no token 401 / GET 405 with standard headers (leaves the baseline schema)' => function () use ($freshSeeded, $schemaPath, $expectedTypes, $expectedLocations, $endpoints, $unauthenticated): void {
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

                $types = http_request('POST', "{$base}/api/get-location-types", '{}', ['Authorization' => "Bearer {$token}"]);
                $assertHeaders($types, 'types');
                assert_same(200, $types['status'], 'types status:');
                assert_same(['location_types' => $expectedTypes], json_decode($types['body'], true), 'types body:');
                assert_contains('Habitación', $types['body'], 'types raw body unescaped:');

                $locations = http_request('POST', "{$base}/api/get-locations", '{}', ['Authorization' => "Bearer {$token}"]);
                $assertHeaders($locations, 'locations');
                assert_same(200, $locations['status'], 'locations status:');
                assert_same(['locations' => $expectedLocations], json_decode($locations['body'], true), 'locations body:');
                assert_contains('Habitación', $locations['body'], 'locations raw body unescaped:');

                foreach ($endpoints as $endpoint) {
                    $none = http_request('POST', "{$base}/api/{$endpoint}", '{}');
                    $assertHeaders($none, "{$endpoint} no token");
                    assert_same(401, $none['status'], "{$endpoint} no token status:");
                    assert_same($unauthenticated, json_decode($none['body'], true), "{$endpoint} no token body:");

                    $get = http_request('GET', "{$base}/api/{$endpoint}", null, ['Authorization' => "Bearer {$token}"]);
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
