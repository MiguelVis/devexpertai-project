<?php
// Tests for POST api/logout and App\Auth\LogoutHandler (feature api-logout, docs/specs/api-logout.md).
// Connection-free tests always run. The live and HTTP tests run only against a disposable hm_*
// database named in config/config.php (db.name); otherwise this file prints one SKIP line for them.
// The in-process route tests use the real route table, whose handlers load config/config.php and
// so reach the same disposable database as test_db_connect().
// Each live test re-applies db/schema.sql first; the last one re-applies it again so the database
// is left at the baseline. Technicians come from App\Db\Seeder::run() with random per-run
// passwords (the real ones in config/config.php are never read); tokens are inserted directly
// with Token::hash(). Tokens and hashes are only compared, never printed.

declare(strict_types=1);

use App\Api\Request;
use App\Api\Router;
use App\Auth\LogoutHandler;
use App\Auth\Token;
use App\Db\Seeder;

$schemaPath = APP_ROOT . '/db/schema.sql';
$seedSqlPath = APP_ROOT . '/db/seed.sql';
$usernames = ['jgarcia', 'jmartin', 'pvazquez', 'srodriguez'];

$unauthenticated = ['error' => ['code' => 'UNAUTHENTICATED', 'message' => 'Tu sesión no es válida o ha caducado. Vuelve a iniciar sesión.']];
$invalidJson = ['error' => ['code' => 'INVALID_JSON', 'message' => 'El cuerpo de la petición debe ser un objeto JSON.']];

/** @return array{router: Router, log: ArrayObject} */
$realRouter = static function (): array {
    $log = new ArrayObject();
    $router = new Router(require APP_ROOT . '/src/Api/routes.php', static function (string $line) use ($log): void {
        $log[] = $line;
    });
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
    $outPath = tempnam(sys_get_temp_dir(), 'lgo');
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
    'Scenario 6 (source): LogoutHandler has no output, logging or SELECT *; its only SQL is one prepared DELETE by token_hash' => function (): void {
        $code = (string) file_get_contents(APP_ROOT . '/src/Auth/LogoutHandler.php');
        $stripped = preg_replace('~/\*.*?\*/~s', '', $code) ?? $code;
        foreach (['echo', 'print', 'error_log', 'header(', 'exit', 'die(', 'var_dump', 'print_r', 'SELECT *', 'INSERT', 'UPDATE', '$request->body', 'requireUser'] as $needle) {
            assert_true(!str_contains($stripped, $needle), "no {$needle}:");
        }
        assert_same(1, substr_count($code, "prepare('DELETE FROM auth_tokens WHERE token_hash = ?')"), 'one prepared DELETE by token_hash:');
        assert_same(1, preg_match_all('/prepare\(|query\(|exec\(/', $code), 'one statement only:');
        assert_contains('Token::hash($token)', $code, 'binds the hash:');
    },

    'Scenario 6 (source): routes.php registers logout as a ProtectedEndpoint, last; requiring it loads no config, DB, guard or handler' => function () use ($runPhp): void {
        $code = 'require ' . var_export(APP_ROOT . '/src/bootstrap.php', true) . ';'
            . '$r = require APP_ROOT . "/src/Api/routes.php";'
            . 'echo json_encode(["last" => array_key_last($r), "protected" => $r["logout"] instanceof App\\Auth\\ProtectedEndpoint,'
            . ' "config_class" => class_exists("App\\\\Config", false), "connection_class" => class_exists("App\\\\Db\\\\Connection", false),'
            . ' "guard_class" => class_exists("App\\\\Auth\\\\TokenGuard", false), "handler_class" => class_exists("App\\\\Auth\\\\LogoutHandler", false)]);';
        $result = json_decode($runPhp($code), true);
        assert_true(is_array($result), 'subprocess returned a result:');
        assert_same(['last' => 'logout', 'protected' => true, 'config_class' => false, 'connection_class' => false, 'guard_class' => false, 'handler_class' => false], $result, 'logout route:');
    },

    'Scenario 5 (no DB): GET 405 + Allow, unreadable body 400 before the token check, near-miss names 404' => function () use ($realRouter, $call, $invalidJson): void {
        $f = $realRouter();
        $hex = bin2hex(random_bytes(32));
        $get = $call($f['router'], 'logout', "Bearer {$hex}", '', 'GET');
        assert_same(405, $get['status'], 'GET status:');
        assert_same('POST', $get['headers']['Allow'] ?? null, 'GET Allow:');
        foreach (['{bad', '[1]'] as $body) {
            $bad = $call($f['router'], 'logout', "Bearer {$hex}", $body);
            assert_same(400, $bad['status'], "{$body} status:");
            assert_same($invalidJson, $bad['body'], "{$body} body:");
        }
        foreach (['logout/', 'log-out', 'Logout', 'logouts', 'logout-all'] as $name) {
            assert_same(404, $call($f['router'], $name, "Bearer {$hex}")['status'], "near-miss {$name} 404:");
        }
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 4 (no DB): missing or malformed Authorization gets the identical 401 before any connection' => function () use ($realRouter, $call, $unauthenticated): void {
        $f = $realRouter();
        $hex = bin2hex(random_bytes(32));
        $raws = [];
        foreach (['no header' => null, 'empty' => '', 'Basic' => "Basic {$hex}", 'token alone' => $hex, '63 hex' => 'Bearer ' . substr($hex, 0, 63)] as $label => $authorization) {
            $result = $call($f['router'], 'logout', $authorization);
            assert_same(401, $result['status'], "{$label} status:");
            assert_same($unauthenticated, $result['body'], "{$label} body:");
            $raws[$result['raw']] = true;
        }
        assert_same(1, count($raws), 'identical raw bodies:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'handler: a request without a bearer token is 401 and never connects; fromConfig is lazy' => function () use ($unauthenticated): void {
        $connects = 0;
        $handler = new LogoutHandler(static function () use (&$connects): PDO {
            $connects++;
            throw new RuntimeException('no database');
        });
        $error = null;
        try {
            $handler(new Request('POST', 'logout', [], []));
        } catch (App\Api\ApiError $e) {
            $error = $e;
        }
        assert_true($error !== null && $error->status === 401, 'no token is 401:');
        assert_same(0, $connects, 'no connect without a token:');
        $fromConfig = LogoutHandler::fromConfig(['db' => ['name' => '']]);
        assert_true($fromConfig instanceof LogoutHandler, 'fromConfig does not connect:');
    },
];

$skipReason = test_db_skip_reason();
if ($skipReason !== null) {
    echo "SKIP tests/api/logout_test.php (live tests): {$skipReason}\n";
    return $tests;
}

/** @return array{0: PDO, 1: array<string, string>} */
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

/** Number of auth_tokens rows for the hash of $token. */
$rowsFor = static function (PDO $pdo, string $token): int {
    $select = $pdo->prepare('SELECT COUNT(*) FROM auth_tokens WHERE token_hash = ?');
    $select->execute([Token::hash($token)]);
    return (int) $select->fetchColumn();
};

$totalRows = static fn (PDO $pdo): int => (int) $pdo->query('SELECT COUNT(*) FROM auth_tokens')->fetchColumn();

$tests += [
    'Scenario 1: get-users 200, logout 200 {"logged_out":true}, get-users 401; the row is gone' => function () use ($freshSeeded, $insertToken, $rowsFor, $realRouter, $call, $unauthenticated): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 1, 3600);
        $f = $realRouter();
        assert_same(1, $rowsFor($pdo, $token), 'row exists before:');
        assert_same(200, $call($f['router'], 'get-users', "Bearer {$token}")['status'], 'before status:');
        $out = $call($f['router'], 'logout', "Bearer {$token}");
        assert_same(200, $out['status'], 'logout status:');
        assert_same('{"logged_out":true}', $out['raw'], 'logout raw body:');
        assert_true(preg_match('/[0-9a-f]{64}/', $out['raw']) !== 1, 'no 64-hex in the body:');
        assert_same(0, $rowsFor($pdo, $token), 'row gone:');
        $after = $call($f['router'], 'get-users', "Bearer {$token}");
        assert_same(401, $after['status'], 'after status:');
        assert_same($unauthenticated, $after['body'], 'after body:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 2: other tokens survive (same user second session and another user)' => function () use ($freshSeeded, $insertToken, $rowsFor, $totalRows, $realRouter, $call): void {
        [$pdo] = $freshSeeded();
        $t1 = $insertToken($pdo, 1, 3600);
        $t2 = $insertToken($pdo, 1, 3600);
        $t3 = $insertToken($pdo, 2, 3600);
        $f = $realRouter();
        assert_same(200, $call($f['router'], 'logout', "Bearer {$t1}")['status'], 'T1 logout:');
        assert_same(2, $totalRows($pdo), 'two rows remain:');
        foreach (['T2' => $t2, 'T3' => $t3] as $label => $token) {
            assert_same(1, $rowsFor($pdo, $token), "{$label} row intact:");
            assert_same(200, $call($f['router'], 'get-users', "Bearer {$token}")['status'], "{$label} still works:");
        }
        assert_same(401, $call($f['router'], 'get-users', "Bearer {$t1}")['status'], 'T1 is dead:');
    },

    'Scenario 3: a second logout with the same token is 401 and changes nothing' => function () use ($freshSeeded, $insertToken, $totalRows, $realRouter, $call, $unauthenticated): void {
        [$pdo] = $freshSeeded();
        $t1 = $insertToken($pdo, 1, 3600);
        $t2 = $insertToken($pdo, 3, 3600);
        $f = $realRouter();
        assert_same(200, $call($f['router'], 'logout', "Bearer {$t1}")['status'], 'first logout:');
        $again = $call($f['router'], 'logout', "Bearer {$t1}");
        assert_same(401, $again['status'], 'second status:');
        assert_same($unauthenticated, $again['body'], 'second body:');
        assert_same(1, $totalRows($pdo), 'only the other row remains:');
        assert_same(200, $call($f['router'], 'get-users', "Bearer {$t2}")['status'], 'other token works:');
    },

    'Scenario 4 (live): unknown and expired tokens get the identical 401 and no live row is touched' => function () use ($freshSeeded, $insertToken, $totalRows, $realRouter, $call, $unauthenticated): void {
        [$pdo] = $freshSeeded();
        $valid = $insertToken($pdo, 1, 3600);
        $expired = $insertToken($pdo, 2, -1);
        $f = $realRouter();
        $rows = $totalRows($pdo);
        assert_same(2, $rows, 'two rows before:');
        $raws = [];
        foreach (['never issued' => bin2hex(random_bytes(32)), 'stored hash as token' => Token::hash($valid), 'expired' => $expired] as $label => $token) {
            $result = $call($f['router'], 'logout', "Bearer {$token}");
            assert_same(401, $result['status'], "{$label} status:");
            assert_same($unauthenticated, $result['body'], "{$label} body:");
            $raws[$result['raw']] = true;
        }
        assert_same(1, count($raws), 'identical raw bodies:');
        assert_same($rows, $totalRows($pdo), 'no row deleted:');
        assert_same(200, $call($f['router'], 'get-users', "Bearer {$valid}")['status'], 'the live token still works:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 5 (live): unreadable JSON with a valid token is 400 and does not revoke it; body keys are ignored' => function () use ($freshSeeded, $insertToken, $rowsFor, $realRouter, $call, $invalidJson): void {
        [$pdo] = $freshSeeded();
        $t1 = $insertToken($pdo, 1, 3600);
        $t2 = $insertToken($pdo, 2, 3600);
        $f = $realRouter();
        foreach (['{bad', '[1]'] as $body) {
            $bad = $call($f['router'], 'logout', "Bearer {$t1}", $body);
            assert_same(400, $bad['status'], "{$body} status:");
            assert_same($invalidJson, $bad['body'], "{$body} body:");
            assert_same(1, $rowsFor($pdo, $t1), "{$body} token not revoked:");
        }
        $get = $call($f['router'], 'logout', "Bearer {$t1}", '', 'GET');
        assert_same(405, $get['status'], 'GET status:');
        assert_same(1, $rowsFor($pdo, $t1), 'GET did not revoke:');

        $body = json_encode(['token' => $t2, 'user_id' => 2, 'token_hash' => Token::hash($t2)], JSON_THROW_ON_ERROR);
        $out = $call($f['router'], 'logout', "Bearer {$t1}", $body);
        assert_same(200, $out['status'], 'logout with foreign keys:');
        assert_same(0, $rowsFor($pdo, $t1), 'T1 revoked:');
        assert_same(1, $rowsFor($pdo, $t2), 'T2 untouched:');
        assert_same(200, $call($f['router'], 'get-users', "Bearer {$t2}")['status'], 'T2 still works:');
        foreach (['', '{}'] as $empty) {
            $t3 = $insertToken($pdo, 3, 3600);
            assert_same(200, $call($f['router'], 'logout', "Bearer {$t3}", $empty)['status'], "'{$empty}' body accepted:");
        }
    },

    'Scenario 1-6 (HTTP): over php -S, login -> get-users 200 -> logout 200 -> same token 401 -> second logout 401 -> GET 405 (leaves the baseline schema)' => function () use ($freshSeeded, $schemaPath, $unauthenticated): void {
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
                assert_same(200, http_request('POST', "{$base}/api/get-users", '{}', $auth)['status'], 'get-users before:');

                $out = http_request('POST', "{$base}/api/logout", '{}', $auth);
                assert_same(200, $out['status'], 'logout status:');
                assert_same('{"logged_out":true}', $out['body'], 'logout body:');
                assert_same('application/json; charset=utf-8', http_header($out['headers'], 'Content-Type'), 'Content-Type:');
                assert_same('no-store', http_header($out['headers'], 'Cache-Control'), 'Cache-Control:');
                assert_true(!str_contains($out['body'], $token), 'body has no token:');
                assert_same(0, (int) $pdo->query('SELECT COUNT(*) FROM auth_tokens')->fetchColumn(), 'no token row remains:');

                $after = http_request('POST', "{$base}/api/get-users", '{}', $auth);
                assert_same(401, $after['status'], 'get-users after:');
                assert_same($unauthenticated, json_decode($after['body'], true), 'after body:');
                $again = http_request('POST', "{$base}/api/logout", '{}', $auth);
                assert_same(401, $again['status'], 'second logout:');
                $get = http_request('GET', "{$base}/api/logout", null, $auth);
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
