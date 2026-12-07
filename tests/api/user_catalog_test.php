<?php
// Tests for POST api/get-users and the shared read-only App\Catalog\UserCatalog
// (feature api-get-users, docs/specs/api-get-users.md).
// Connection-free tests always run. The live and HTTP tests run only against a disposable hm_*
// database named in config/config.php (db.name); otherwise this file prints one SKIP line for them.
// The in-process route tests use the real route table, whose handlers load config/config.php and
// so reach the same disposable database as test_db_connect().
// Each live test re-applies db/schema.sql first; the last one re-applies it again so the database
// is left at the baseline. Technicians come from App\Db\Seeder::run() with random per-run
// passwords (the real ones in config/config.php are never read); fixture users get random
// usernames and hashes of random passwords. Secrets are only checked with !str_contains, never printed.

declare(strict_types=1);

use App\Api\Request;
use App\Api\Router;
use App\Auth\Token;
use App\Catalog\UserCatalog;
use App\Db\Seeder;

$schemaPath = APP_ROOT . '/db/schema.sql';
$seedSqlPath = APP_ROOT . '/db/seed.sql';
$usernames = ['jgarcia', 'jmartin', 'pvazquez', 'srodriguez'];

$unauthenticated = ['error' => ['code' => 'UNAUTHENTICATED', 'message' => 'Tu sesión no es válida o ha caducado. Vuelve a iniciar sesión.']];
$internal = ['error' => ['code' => 'INTERNAL_ERROR', 'message' => 'Error interno del servidor.']];

/** The 4 technicians of db/seed.sql / docs/seed-data.md, ids 1-4 (literals, not read back). */
$expectedUsers = [
    ['id' => 1, 'first_name' => 'Juan', 'last_names' => 'García Solo'],
    ['id' => 2, 'first_name' => 'Juan', 'last_names' => 'Martín Ruiz'],
    ['id' => 3, 'first_name' => 'Pablo', 'last_names' => 'Vázquez González'],
    ['id' => 4, 'first_name' => 'Sebastián', 'last_names' => 'Rodríguez'],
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
    $outPath = tempnam(sys_get_temp_dir(), 'ucg');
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

$tests = [
    'Scenario 4: routes are exactly the fourteen of routes.php; every one but login protected; requiring routes.php loads nothing' => function () use ($runPhp): void {
        $code = 'require ' . var_export(APP_ROOT . '/src/bootstrap.php', true) . ';'
            . '$r = require APP_ROOT . "/src/Api/routes.php";'
            . '$p = []; foreach ($r as $k => $h) { $p[$k] = $h instanceof App\\Auth\\ProtectedEndpoint; }'
            . '$inc = array_map(static fn ($f) => strtolower(str_replace("\\\\", "/", $f)), get_included_files());'
            . '$cfg = strtolower(str_replace("\\\\", "/", APP_ROOT . "/config/config.php"));'
            . 'echo json_encode(["protected" => $p, "config_file" => in_array($cfg, $inc, true),'
            . ' "config_class" => class_exists("App\\\\Config", false), "connection_class" => class_exists("App\\\\Db\\\\Connection", false),'
            . ' "guard_class" => class_exists("App\\\\Auth\\\\TokenGuard", false), "catalog_class" => class_exists("App\\\\Catalog\\\\UserCatalog", false)]);';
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

    'Scenario 5: UserCatalog.php issues exactly SELECT id, first_name, last_names FROM users ORDER BY id and nothing else' => function (): void {
        $code = (string) file_get_contents(APP_ROOT . '/src/Catalog/UserCatalog.php');
        assert_contains("'SELECT id, first_name, last_names FROM users ORDER BY id'", $code, 'users query:');
        assert_same(1, preg_match_all("/'SELECT\\b/i", $code), 'exactly one SELECT literal:');
        assert_same(1, preg_match_all('/->query\s*\(/', $code), 'exactly one query call:');
        assert_true(preg_match('/\bWHERE\b/i', $code) !== 1, 'no WHERE filter:');
        assert_true(preg_match('/\b(prepare|exec)\s*\(/', $code) !== 1, 'no prepare/exec:');
    },

    'Scenario 3: missing or malformed Authorization gets the identical 401, nothing logged' => function () use ($realRouter, $call, $unauthenticated, $assertStandardHeaders): void {
        $f = $realRouter();
        $hex = bin2hex(random_bytes(32));
        $raws = [];
        foreach (['no header' => null, 'empty' => '', 'Basic' => "Basic {$hex}", 'token alone' => $hex, '63 hex' => 'Bearer ' . substr($hex, 0, 63), 'uppercase' => 'Bearer ' . strtoupper(str_repeat('ab', 32))] as $label => $authorization) {
            $result = $call($f['router'], 'get-users', $authorization);
            assert_same(401, $result['status'], "{$label} status:");
            assert_same($unauthenticated, $result['body'], "{$label} body:");
            $assertStandardHeaders($result['headers'], $label);
            $raws[$result['raw']] = true;
        }
        assert_same(1, count($raws), 'identical raw bodies:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Router errors are unchanged for get-users: GET 405 + Allow, bad JSON 400, near-miss names 404' => function () use ($realRouter, $call): void {
        $f = $realRouter();
        $hex = bin2hex(random_bytes(32));
        $get = $call($f['router'], 'get-users', "Bearer {$hex}", '', 'GET');
        assert_same(405, $get['status'], 'GET status:');
        assert_same('POST', $get['headers']['Allow'] ?? null, 'GET Allow:');
        $bad = $call($f['router'], 'get-users', null, '[1]');
        assert_same(400, $bad['status'], 'bad body status:');
        assert_same('INVALID_JSON', $bad['body']['error']['code'] ?? null, 'bad body code:');
        assert_same(404, $call($f['router'], 'get-user', null)['status'], 'near-miss get-user 404:');
        assert_same(404, $call($f['router'], 'get-users-list', null)['status'], 'near-miss get-users-list 404:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'a failing connection in UserCatalog gives the Router 500 with one log line and no detail' => function () use ($internal): void {
        $log = new ArrayObject();
        $catalog = new UserCatalog(static fn (): PDO => throw new RuntimeException('database unavailable SECRET-DETAIL'));
        $router = new Router(
            ['users-probe' => static fn (Request $request): array => ['users' => $catalog->assignableUsers()]],
            static function (string $line) use ($log): void {
                $log[] = $line;
            }
        );
        $response = $router->dispatch('POST', ['REQUEST_URI' => '/api/users-probe', 'SCRIPT_NAME' => '/api/index.php'], '{}');
        assert_same(500, $response->status, 'status:');
        assert_same($internal, json_decode($response->body, true), 'body:');
        assert_true(!str_contains($response->body, 'SECRET-DETAIL'), 'no detail in body:');
        assert_same(1, count($log), 'log lines:');
        assert_contains('API users-probe: RuntimeException', $log[0], 'log line:');
    },

    'UserCatalog::fromConfig does not connect until a method is called' => function (): void {
        $catalog = UserCatalog::fromConfig(['db' => ['name' => '']]);
        assert_true($catalog instanceof UserCatalog, 'built without connecting:');
        assert_throws(static fn () => $catalog->assignableUsers(), RuntimeException::class, 'connect happens on call:');
    },
];

$skipReason = test_db_skip_reason();
if ($skipReason !== null) {
    echo "SKIP tests/api/user_catalog_test.php (live tests): {$skipReason}\n";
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

$liveCatalog = static fn (): UserCatalog => new UserCatalog(static fn (): PDO => test_db_connect());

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
    'Scenario 1 (class): the seeded technicians with id, first name and last names only, int ids, id order' => function () use ($freshSeeded, $liveCatalog, $expectedUsers): void {
        $freshSeeded();
        $users = $liveCatalog()->assignableUsers();
        assert_same($expectedUsers, $users, 'users:');
        foreach ($users as $i => $user) {
            assert_same(['id', 'first_name', 'last_names'], array_keys($user), "item {$i} keys:");
            assert_true(is_int($user['id']), "item {$i} id is int:");
        }
    },

    'Scenario 1 (routes): a valid token for user 1 gets every user, the caller included; body keys change nothing' => function () use ($freshSeeded, $insertToken, $realRouter, $call, $expectedUsers, $assertStandardHeaders): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 1, 3600);
        $f = $realRouter();
        $raws = [];
        foreach (['{}', '', '{"user_id":2,"username":"jgarcia","limit":1}'] as $i => $body) {
            $result = $call($f['router'], 'get-users', "Bearer {$token}", $body);
            assert_same(200, $result['status'], "#{$i} status:");
            assert_same(['users' => $expectedUsers], $result['body'], "#{$i} body:");
            $assertStandardHeaders($result['headers'], "#{$i}");
            assert_contains('{"id":1,"first_name":"Juan","last_names":"García Solo"}', $result['raw'], "#{$i} caller included, raw item:");
            assert_contains('"first_name":"Sebastián"', $result['raw'], "#{$i} unescaped UTF-8:");
            assert_true(!str_contains($result['raw'], '\\u00'), "#{$i} no \\u escapes:");
            assert_true(preg_match('/"id":"/', $result['raw']) !== 1, "#{$i} ids are not strings:");
            $raws[$result['raw']] = true;
        }
        assert_same(1, count($raws), 'identical bodies whatever the body keys:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 2: no username, password hash or token reaches the class result or the response' => function () use ($freshSeeded, $insertToken, $insertFixtureUser, $liveCatalog, $realRouter, $call): void {
        [$pdo] = $freshSeeded();
        $insertFixtureUser($pdo, 5, 'Probe', 'Uno');
        $insertFixtureUser($pdo, 6, 'Probe', 'Dos');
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

        $classResult = $liveCatalog()->assignableUsers();
        assert_same(6, count($classResult), 'class count incl. fixtures:');
        assert_same(['id' => 5, 'first_name' => 'Probe', 'last_names' => 'Uno'], $classResult[4], 'fixture 5:');
        assert_same(['id' => 6, 'first_name' => 'Probe', 'last_names' => 'Dos'], $classResult[5], 'fixture 6:');
        $classJson = json_encode($classResult, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $f = $realRouter();
        $raws = ['class' => $classJson];
        foreach ($tokens as $i => $token) {
            $result = $call($f['router'], 'get-users', "Bearer {$token}");
            assert_same(200, $result['status'], "route #{$i} status:");
            assert_same(['users' => $classResult], $result['body'], "route #{$i} body equals class:");
            $raws["route #{$i}"] = $result['raw'];
        }
        foreach ($raws as $label => $raw) {
            foreach ($secrets as $j => $secret) {
                assert_true(!str_contains($raw, $secret), "{$label} contains no secret #{$j}:");
            }
            assert_true(!str_contains($raw, '$2y$'), "{$label} no bcrypt prefix:");
            foreach (['"username"', '"password_hash"', '"token"', '"token_hash"'] as $key) {
                assert_true(!str_contains($raw, $key), "{$label} no {$key} key:");
            }
        }
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 3 (live): unknown and expired tokens get the identical 401' => function () use ($freshSeeded, $insertToken, $realRouter, $call, $unauthenticated): void {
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
            $result = $call($f['router'], 'get-users', "Bearer {$token}");
            assert_same(401, $result['status'], "{$label} status:");
            assert_same($unauthenticated, $result['body'], "{$label} body:");
        }
        assert_same(200, $call($f['router'], 'get-users', "Bearer {$valid}")['status'], 'the valid token still works:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 5 (live): reading users through the class and the endpoint changes no row count' => function () use ($freshSeeded, $insertToken, $liveCatalog, $realRouter, $call, $rowCounts): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 4, 3600);
        $before = $rowCounts($pdo);
        assert_same(12, count($before), 'tables counted:');
        $liveCatalog()->assignableUsers();
        $f = $realRouter();
        assert_same(200, $call($f['router'], 'get-users', "Bearer {$token}")['status'], 'status:');
        assert_same($before, $rowCounts($pdo), 'row counts unchanged:');
    },

    'Scenario 6: order is by id, not by name (rows inserted out of name order); "" last names kept' => function () use ($schemaPath, $insertToken, $insertFixtureUser, $liveCatalog, $realRouter, $call): void {
        $pdo = test_db_connect();
        test_db_apply_sql_file($pdo, $schemaPath);
        $insertFixtureUser($pdo, 3, 'Ana', 'Álvarez');
        $insertFixtureUser($pdo, 1, 'Zoe', '');
        $insertFixtureUser($pdo, 2, 'Ana', 'Pérez');
        $expected = [
            ['id' => 1, 'first_name' => 'Zoe', 'last_names' => ''],
            ['id' => 2, 'first_name' => 'Ana', 'last_names' => 'Pérez'],
            ['id' => 3, 'first_name' => 'Ana', 'last_names' => 'Álvarez'],
        ];
        assert_same($expected, $liveCatalog()->assignableUsers(), 'class by id:');
        $token = $insertToken($pdo, 2, 3600);
        $f = $realRouter();
        $result = $call($f['router'], 'get-users', "Bearer {$token}");
        assert_same(200, $result['status'], 'route status:');
        assert_same(['users' => $expected], $result['body'], 'route by id:');
        assert_contains('{"id":1,"first_name":"Zoe","last_names":""}', $result['raw'], 'raw empty last names:');
    },

    'Scenario 6: a freshly applied schema with no users gives [] from the class' => function () use ($schemaPath, $liveCatalog): void {
        $pdo = test_db_connect();
        test_db_apply_sql_file($pdo, $schemaPath);
        assert_same([], $liveCatalog()->assignableUsers(), 'class empty:');
    },

    'Scenario 7: over php -S, login + get-users 200 / no token 401 / GET 405 with standard headers (leaves the baseline schema)' => function () use ($freshSeeded, $schemaPath, $expectedUsers, $usernames, $unauthenticated): void {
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

                $users = http_request('POST', "{$base}/api/get-users", '{}', ['Authorization' => "Bearer {$token}"]);
                $assertHeaders($users, 'users');
                assert_same(200, $users['status'], 'users status:');
                assert_same(['users' => $expectedUsers], json_decode($users['body'], true), 'users body:');
                assert_contains('"first_name":"Sebastián"', $users['body'], 'raw body unescaped:');
                foreach ($usernames as $i => $username) {
                    assert_true(!str_contains($users['body'], $username), "raw body has no seeded username #{$i}:");
                }
                assert_true(!str_contains($users['body'], $token), 'raw body has no token:');

                $none = http_request('POST', "{$base}/api/get-users", '{}');
                $assertHeaders($none, 'no token');
                assert_same(401, $none['status'], 'no token status:');
                assert_same($unauthenticated, json_decode($none['body'], true), 'no token body:');

                $get = http_request('GET', "{$base}/api/get-users", null, ['Authorization' => "Bearer {$token}"]);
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
