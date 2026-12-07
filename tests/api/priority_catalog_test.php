<?php
// Tests for POST api/get-priorities and the read-only App\Catalog\PriorityCatalog
// (feature api-get-priorities, docs/specs/api-get-priorities.md).
// Connection-free tests always run. The live and HTTP tests run only against a disposable hm_*
// database named in config/config.php (db.name); otherwise this file prints one SKIP line for them.
// The in-process route tests use the real route table, whose handlers load config/config.php and
// so reach the same disposable database as test_db_connect().
// Each live test re-applies db/schema.sql first; the last one re-applies it again so the database
// is left at the baseline. Nothing here writes to the priorities table. Technicians come from
// App\Db\Seeder::run() with random per-run passwords (the real ones in config/config.php are never
// read). Secrets are only checked with !str_contains, never printed.

declare(strict_types=1);

use App\Api\Request;
use App\Api\Router;
use App\Auth\Token;
use App\Catalog\PriorityCatalog;
use App\Db\Seeder;

$schemaPath = APP_ROOT . '/db/schema.sql';
$seedSqlPath = APP_ROOT . '/db/seed.sql';
$usernames = ['jgarcia', 'jmartin', 'pvazquez', 'srodriguez'];

$unauthenticated = ['error' => ['code' => 'UNAUTHENTICATED', 'message' => 'Tu sesión no es válida o ha caducado. Vuelve a iniciar sesión.']];
$internal = ['error' => ['code' => 'INTERNAL_ERROR', 'message' => 'Error interno del servidor.']];

/** The schema rows, most urgent first (literals, not read back). */
$expectedPriorities = [
    ['code' => 'HIGH', 'name' => 'Alta'],
    ['code' => 'MEDIUM', 'name' => 'Media'],
    ['code' => 'LOW', 'name' => 'Baja'],
];
$expectedRaw = '{"priorities":[{"code":"HIGH","name":"Alta"},{"code":"MEDIUM","name":"Media"},{"code":"LOW","name":"Baja"}]}';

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
    $outPath = tempnam(sys_get_temp_dir(), 'pcg');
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
    'Scenario 5: routes are the thirteen existing plus get-priorities, then logout; every one but login protected; requiring routes.php loads nothing' => function () use ($runPhp): void {
        $code = 'require ' . var_export(APP_ROOT . '/src/bootstrap.php', true) . ';'
            . '$r = require APP_ROOT . "/src/Api/routes.php";'
            . '$p = []; foreach ($r as $k => $h) { $p[$k] = $h instanceof App\\Auth\\ProtectedEndpoint; }'
            . '$inc = array_map(static fn ($f) => strtolower(str_replace("\\\\", "/", $f)), get_included_files());'
            . '$cfg = strtolower(str_replace("\\\\", "/", APP_ROOT . "/config/config.php"));'
            . 'echo json_encode(["protected" => $p, "config_file" => in_array($cfg, $inc, true),'
            . ' "config_class" => class_exists("App\\\\Config", false), "connection_class" => class_exists("App\\\\Db\\\\Connection", false),'
            . ' "guard_class" => class_exists("App\\\\Auth\\\\TokenGuard", false), "catalog_class" => class_exists("App\\\\Catalog\\\\PriorityCatalog", false)]);';
        $result = json_decode($runPhp($code), true);
        assert_true(is_array($result), 'subprocess returned a result:');
        assert_same(
            [
                'protected' => [
                    'login' => false, 'get-location-types' => true, 'get-locations' => true,
                    'get-level-1-typologies' => true, 'get-level-2-typologies' => true, 'get-level-3-typologies' => true,
                    'get-users' => true, 'create-work-order' => true, 'get-work-orders' => true, 'get-work-order-inference' => true,
                    'get-work-order' => true, 'get-work-orders-summary' => true, 'update-work-order' => true,
                    'get-priorities' => true,
                    'logout' => true,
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
        assert_same(15, count($result['protected']), 'fifteen routes:');
        assert_same('logout', array_key_last($result['protected']), 'logout is last:');
        assert_same('get-priorities', array_keys($result['protected'])[13], 'get-priorities is just before logout:');
    },

    'Scenario 6: PriorityCatalog.php issues exactly SELECT code, name FROM priorities ORDER BY sort_order DESC, hard-codes no code or name' => function (): void {
        $code = (string) file_get_contents(APP_ROOT . '/src/Catalog/PriorityCatalog.php');
        assert_contains("'SELECT code, name FROM priorities ORDER BY sort_order DESC'", $code, 'priorities query:');
        assert_same(1, preg_match_all("/'SELECT\\b/i", $code), 'exactly one SELECT literal:');
        assert_same(1, preg_match_all('/->query\s*\(/', $code), 'exactly one query call:');
        assert_true(preg_match('/\bWHERE\b/i', $code) !== 1, 'no WHERE filter:');
        assert_true(preg_match('/\b(prepare|exec)\s*\(/', $code) !== 1, 'no prepare/exec:');
        foreach (['HIGH', 'MEDIUM', 'LOW', 'Alta', 'Media', 'Baja'] as $word) {
            assert_true(!str_contains($code, $word), "no hard-coded {$word}:");
        }
    },

    'Scenario 3: missing or malformed Authorization gets the identical 401, nothing logged' => function () use ($realRouter, $call, $unauthenticated, $assertStandardHeaders): void {
        $f = $realRouter();
        $hex = bin2hex(random_bytes(32));
        $raws = [];
        foreach (['no header' => null, 'empty' => '', 'Basic' => "Basic {$hex}", 'token alone' => $hex, '63 hex' => 'Bearer ' . substr($hex, 0, 63), 'uppercase' => 'Bearer ' . strtoupper(str_repeat('ab', 32))] as $label => $authorization) {
            $result = $call($f['router'], 'get-priorities', $authorization);
            assert_same(401, $result['status'], "{$label} status:");
            assert_same($unauthenticated, $result['body'], "{$label} body:");
            $assertStandardHeaders($result['headers'], $label);
            $raws[$result['raw']] = true;
        }
        assert_same(1, count($raws), 'identical raw bodies:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 4: Router errors for get-priorities: GET 405 + Allow, bad JSON 400 before the token check, near-miss names 404' => function () use ($realRouter, $call): void {
        $f = $realRouter();
        $hex = bin2hex(random_bytes(32));
        $get = $call($f['router'], 'get-priorities', "Bearer {$hex}", '', 'GET');
        assert_same(405, $get['status'], 'GET status:');
        assert_same('POST', $get['headers']['Allow'] ?? null, 'GET Allow:');
        foreach (['{bad', '[1]', '"x"'] as $body) {
            $bad = $call($f['router'], 'get-priorities', null, $body);
            assert_same(400, $bad['status'], "{$body} status:");
            assert_same('INVALID_JSON', $bad['body']['error']['code'] ?? null, "{$body} code:");
        }
        foreach (['get-priority', 'get-priorities/', 'priorities'] as $name) {
            assert_same(404, $call($f['router'], $name, null)['status'], "near-miss {$name} 404:");
        }
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'a failing connection in PriorityCatalog gives the Router 500 with one log line and no detail' => function () use ($internal): void {
        $log = new ArrayObject();
        $catalog = new PriorityCatalog(static fn (): PDO => throw new RuntimeException('database unavailable SECRET-DETAIL'));
        $router = new Router(
            ['priorities-probe' => static fn (Request $request): array => ['priorities' => $catalog->priorities()]],
            static function (string $line) use ($log): void {
                $log[] = $line;
            }
        );
        $response = $router->dispatch('POST', ['REQUEST_URI' => '/api/priorities-probe', 'SCRIPT_NAME' => '/api/index.php'], '{}');
        assert_same(500, $response->status, 'status:');
        assert_same($internal, json_decode($response->body, true), 'body:');
        assert_true(!str_contains($response->body, 'SECRET-DETAIL'), 'no detail in body:');
        assert_same(1, count($log), 'log lines:');
        assert_contains('API priorities-probe: RuntimeException', $log[0], 'log line:');
    },

    'PriorityCatalog::fromConfig does not connect until a method is called' => function (): void {
        $catalog = PriorityCatalog::fromConfig(['db' => ['name' => '']]);
        assert_true($catalog instanceof PriorityCatalog, 'built without connecting:');
        assert_throws(static fn () => $catalog->priorities(), RuntimeException::class, 'connect happens on call:');
    },
];

$skipReason = test_db_skip_reason();
if ($skipReason !== null) {
    echo "SKIP tests/api/priority_catalog_test.php (live tests): {$skipReason}\n";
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

$liveCatalog = static fn (): PriorityCatalog => new PriorityCatalog(static fn (): PDO => test_db_connect());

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
    'Scenario 1 (class): the three schema priorities, code and name only, most urgent first' => function () use ($freshSeeded, $liveCatalog, $expectedPriorities): void {
        $freshSeeded();
        $priorities = $liveCatalog()->priorities();
        assert_same($expectedPriorities, $priorities, 'priorities:');
        foreach ($priorities as $i => $priority) {
            assert_same(['code', 'name'], array_keys($priority), "item {$i} keys:");
        }
    },

    'Scenario 1 (routes): a valid token gets every priority; body keys change nothing' => function () use ($freshSeeded, $insertToken, $realRouter, $call, $expectedPriorities, $expectedRaw, $assertStandardHeaders): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 1, 3600);
        $f = $realRouter();
        foreach (['{}', '', '{"id":1,"code":"LOW","limit":1}'] as $i => $body) {
            $result = $call($f['router'], 'get-priorities', "Bearer {$token}", $body);
            assert_same(200, $result['status'], "#{$i} status:");
            assert_same(['priorities' => $expectedPriorities], $result['body'], "#{$i} body:");
            assert_same($expectedRaw, $result['raw'], "#{$i} raw body:");
            $assertStandardHeaders($result['headers'], "#{$i}");
            assert_true(preg_match('/"id"/', $result['raw']) !== 1, "#{$i} no id:");
        }
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 2: class and route equal the test\'s own query ORDER BY sort_order DESC; no integer id' => function () use ($freshSeeded, $insertToken, $liveCatalog, $realRouter, $call): void {
        [$pdo] = $freshSeeded();
        $expected = [];
        foreach ($pdo->query('SELECT code, name FROM priorities ORDER BY sort_order DESC')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $expected[] = ['code' => (string) $row['code'], 'name' => (string) $row['name']];
        }
        assert_same(3, count($expected), 'rows in the table:');
        assert_same($expected, $liveCatalog()->priorities(), 'class:');
        $token = $insertToken($pdo, 2, 3600);
        $f = $realRouter();
        $result = $call($f['router'], 'get-priorities', "Bearer {$token}");
        assert_same(200, $result['status'], 'route status:');
        assert_same(['priorities' => $expected], $result['body'], 'route:');
        foreach ($result['body']['priorities'] as $i => $item) {
            assert_true(!array_key_exists('id', $item) && !array_key_exists('sort_order', $item), "item {$i} has no id or sort_order:");
            foreach ($item as $value) {
                assert_true(is_string($value), "item {$i} values are strings:");
            }
        }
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
            $result = $call($f['router'], 'get-priorities', "Bearer {$token}");
            assert_same(401, $result['status'], "{$label} status:");
            assert_same($unauthenticated, $result['body'], "{$label} body:");
        }
        assert_same(200, $call($f['router'], 'get-priorities', "Bearer {$valid}")['status'], 'the valid token still works:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 6 (live): reading priorities through the class and the endpoint changes no row count' => function () use ($freshSeeded, $insertToken, $liveCatalog, $realRouter, $call, $rowCounts): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 4, 3600);
        $before = $rowCounts($pdo);
        assert_same(12, count($before), 'tables counted:');
        assert_same(3, $before['priorities'] ?? null, 'priorities rows:');
        $liveCatalog()->priorities();
        $f = $realRouter();
        assert_same(200, $call($f['router'], 'get-priorities', "Bearer {$token}")['status'], 'status:');
        assert_same($before, $rowCounts($pdo), 'row counts unchanged:');
    },

    'Scenario 7: over php -S, login + get-priorities 200 / no token 401 / GET 405 with standard headers (leaves the baseline schema)' => function () use ($freshSeeded, $schemaPath, $expectedPriorities, $expectedRaw, $unauthenticated): void {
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

                $priorities = http_request('POST', "{$base}/api/get-priorities", '{}', ['Authorization' => "Bearer {$token}"]);
                $assertHeaders($priorities, 'priorities');
                assert_same(200, $priorities['status'], 'priorities status:');
                assert_same(['priorities' => $expectedPriorities], json_decode($priorities['body'], true), 'priorities body:');
                assert_same($expectedRaw, $priorities['body'], 'raw body:');
                assert_true(!str_contains($priorities['body'], $token), 'raw body has no token:');

                $none = http_request('POST', "{$base}/api/get-priorities", '{}');
                $assertHeaders($none, 'no token');
                assert_same(401, $none['status'], 'no token status:');
                assert_same($unauthenticated, json_decode($none['body'], true), 'no token body:');

                $get = http_request('GET', "{$base}/api/get-priorities", null, ['Authorization' => "Bearer {$token}"]);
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
