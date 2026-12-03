<?php
// Tests for the token guard of protected endpoints (feature api-token-guard,
// docs/specs/api-token-guard.md). The protected `guard-probe` endpoint exists only here and in
// the test-only docroot tests/fixtures/token-guard-docroot.
// Connection-free tests always run. The live and HTTP tests run only against a disposable hm_*
// database named in config/config.php (db.name); otherwise this file prints one SKIP line for them.
// Each live test re-applies db/schema.sql first; the last one re-applies it again so the database
// is left at the baseline. Technicians come from App\Db\Seeder::run() with random per-run
// passwords (the real ones in config/config.php are never read). Tokens and hashes are compared
// only with assert_true and a label, never printed.

declare(strict_types=1);

use App\Api\Request;
use App\Api\Router;
use App\Auth\AuthenticatedUser;
use App\Auth\LoginHandler;
use App\Auth\ProtectedEndpoint;
use App\Auth\Token;
use App\Auth\TokenGuard;
use App\Db\Seeder;

$schemaPath = APP_ROOT . '/db/schema.sql';
$seedSqlPath = APP_ROOT . '/db/seed.sql';
$usernames = ['jgarcia', 'jmartin', 'pvazquez', 'srodriguez'];

$unauthenticated = ['error' => ['code' => 'UNAUTHENTICATED', 'message' => 'Tu sesión no es válida o ha caducado. Vuelve a iniciar sesión.']];
$internal = ['error' => ['code' => 'INTERNAL_ERROR', 'message' => 'Error interno del servidor.']];

/**
 * A Router with `guard-probe` = ProtectedEndpoint($guardFactory, probe) and a capturing logger.
 * The probe records each Request it gets and echoes the user.
 *
 * @param Closure(): TokenGuard $guardFactory
 * @return array{router: Router, calls: ArrayObject, log: ArrayObject}
 */
$probeRouter = static function (Closure $guardFactory): array {
    $calls = new ArrayObject();
    $log = new ArrayObject();
    $probe = static function (Request $request) use ($calls): array {
        $calls[] = $request;
        return ['user' => $request->requireUser()->toArray()];
    };
    $router = new Router(
        ['guard-probe' => new ProtectedEndpoint($guardFactory, $probe)],
        static function (string $line) use ($log): void {
            $log[] = $line;
        }
    );
    return ['router' => $router, 'calls' => $calls, 'log' => $log];
};

/**
 * Dispatches $method api/guard-probe with an optional Authorization header.
 *
 * @return array{status: int, body: array<string, mixed>, raw: string, headers: array<string, string>}
 */
$callProbe = static function (Router $router, ?string $authorization, string $rawBody = '{}', string $method = 'POST', string $endpoint = 'guard-probe'): array {
    $server = ['REQUEST_URI' => "/api/{$endpoint}", 'SCRIPT_NAME' => '/api/index.php'];
    if ($authorization !== null) {
        $server['HTTP_AUTHORIZATION'] = $authorization;
    }
    $response = $router->dispatch($method, $server, $rawBody);
    $decoded = json_decode($response->body, true);
    return ['status' => $response->status, 'body' => is_array($decoded) ? $decoded : [], 'raw' => $response->body, 'headers' => $response->headers];
};

/** A guard factory that counts its calls and fails the test if a connection is attempted. */
$countingFactory = static function (ArrayObject $counter): Closure {
    return static function () use ($counter): TokenGuard {
        $counter[] = true;
        return new TokenGuard(static fn (): PDO => throw new RuntimeException('connection must not be opened'));
    };
};

/** Runs PHP code in a fresh process; returns its STDOUT. */
$runPhp = static function (string $code): string {
    $outPath = tempnam(sys_get_temp_dir(), 'tgd');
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
    'Scenario 1: missing or malformed Authorization gets the identical 401 without config, connection or handler' => function () use ($probeRouter, $callProbe, $countingFactory, $unauthenticated): void {
        $factoryCalls = new ArrayObject();
        $f = $probeRouter($countingFactory($factoryCalls));
        $hex = bin2hex(random_bytes(32));
        $cases = [
            'no header' => [null, '{}'],
            'empty' => ['', '{}'],
            'spaces only' => ['   ', '{}'],
            'Bearer' => ['Bearer', '{}'],
            'Bearer + space' => ['Bearer ', '{}'],
            'Basic' => ["Basic {$hex}", '{}'],
            'Token' => ["Token {$hex}", '{}'],
            'token alone' => [$hex, '{}'],
            '63 hex' => ['Bearer ' . substr($hex, 0, 63), '{}'],
            '65 hex' => ["Bearer {$hex}a", '{}'],
            'uppercase hex' => ['Bearer ' . strtoupper(str_repeat('ab', 32)), '{}'],
            'extra part' => ["Bearer {$hex} extra", '{}'],
            'non-hex 64' => ['Bearer ' . str_repeat('zq', 32), '{}'],
            'tab separator' => ["Bearer\t{$hex}", '{}'],
            'Bearer: prefix' => ["Bearer: {$hex}", '{}'],
            'token only in body' => [null, json_encode(['token' => $hex], JSON_THROW_ON_ERROR)],
        ];
        $raws = [];
        foreach ($cases as $label => [$authorization, $body]) {
            $result = $callProbe($f['router'], $authorization, $body);
            assert_same(401, $result['status'], "{$label} status:");
            assert_same($unauthenticated, $result['body'], "{$label} body:");
            assert_same('application/json; charset=utf-8', $result['headers']['Content-Type'] ?? null, "{$label} Content-Type:");
            assert_same('no-store', $result['headers']['Cache-Control'] ?? null, "{$label} Cache-Control:");
            $raws[$result['raw']] = true;
        }
        assert_same(1, count($raws), 'identical raw bodies:');
        assert_same(0, count($f['calls']), 'handler calls:');
        assert_same(0, count($factoryCalls), 'guard factory calls:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'bearerToken: scheme is case-insensitive, surrounding and repeated spaces are allowed' => function (): void {
        $hex = bin2hex(random_bytes(32));
        $request = static fn (?string $value): Request => new Request('POST', 'guard-probe', [], $value === null ? [] : ['authorization' => $value]);
        foreach (["Bearer {$hex}", "bearer {$hex}", "BEARER {$hex}", "BeArEr {$hex}", "  Bearer   {$hex}  ", "Bearer {$hex}\r\n"] as $i => $value) {
            assert_true(TokenGuard::bearerToken($request($value)) === $hex, "accepted #{$i}:");
        }
        foreach ([null, '', 'Bearer', "Bearer {$hex} x", "Basic {$hex}", 'Bearer ' . strtoupper($hex)] as $i => $value) {
            assert_true(TokenGuard::bearerToken($request($value)) === null, "rejected #{$i}:");
        }
    },

    'check order: 405 and 404 before the token, 400 bad JSON before 401, no guard factory call' => function () use ($probeRouter, $callProbe, $countingFactory, $unauthenticated): void {
        $factoryCalls = new ArrayObject();
        $f = $probeRouter($countingFactory($factoryCalls));
        $hex = bin2hex(random_bytes(32));
        $get = $callProbe($f['router'], null, '{}', 'GET');
        assert_same(405, $get['status'], 'GET status:');
        assert_same('POST', $get['headers']['Allow'] ?? null, 'GET Allow:');
        assert_same(405, $callProbe($f['router'], "Bearer {$hex}", '{}', 'GET')['status'], 'GET with token:');
        assert_same(404, $callProbe($f['router'], null, '{}', 'POST', 'no-such')['status'], '404 without token:');
        assert_same(404, $callProbe($f['router'], "Bearer {$hex}", '{}', 'POST', 'no-such')['status'], '404 with token:');
        $bad = $callProbe($f['router'], null, '{bad');
        assert_same(400, $bad['status'], 'bad JSON status:');
        assert_same('INVALID_JSON', $bad['body']['error']['code'] ?? null, 'bad JSON code:');
        assert_same($unauthenticated, $callProbe($f['router'], null, '{}')['body'], 'then 401:');
        assert_same(0, count($factoryCalls), 'guard factory calls:');
        assert_same(0, count($f['calls']), 'handler calls:');
    },

    'unauthenticated() is the single 401 UNAUTHENTICATED error' => function () use ($unauthenticated): void {
        $error = TokenGuard::unauthenticated();
        assert_same(401, $error->status, 'status:');
        assert_same($unauthenticated['error']['code'], $error->errorCode, 'code:');
        assert_same($unauthenticated['error']['message'], $error->getMessage(), 'message:');
        assert_same([], $error->fields, 'fields:');
    },

    'Scenario 5: a failing connection or config gives 500 with one log line and leaks no token or hash' => function () use ($probeRouter, $callProbe, $internal): void {
        $sentinel = bin2hex(random_bytes(32));
        $factories = [
            'connection' => static fn (): TokenGuard => new TokenGuard(static fn (): PDO => throw new RuntimeException('database unavailable')),
            'config' => static fn (): TokenGuard => throw new RuntimeException('Config file not found'),
        ];
        foreach ($factories as $label => $factory) {
            $f = $probeRouter($factory);
            $result = $callProbe($f['router'], "Bearer {$sentinel}");
            assert_same(500, $result['status'], "{$label} status:");
            assert_same($internal, $result['body'], "{$label} body:");
            assert_same(1, count($f['log']), "{$label} log lines:");
            assert_contains('API guard-probe: RuntimeException', $f['log'][0], "{$label} log line:");
            foreach ([$result['raw'], $f['log'][0]] as $i => $text) {
                assert_true(!str_contains($text, $sentinel), "{$label} #{$i} token not leaked:");
                assert_true(!str_contains($text, Token::hash($sentinel)), "{$label} #{$i} hash not leaked:");
            }
            assert_same(0, count($f['calls']), "{$label} handler calls:");
        }
    },

    'src/Auth classes: AuthenticatedUser holds only id and names; TokenGuard reads only via a prepared SELECT' => function (): void {
        $props = array_map(static fn (ReflectionProperty $p): string => $p->getName(), (new ReflectionClass(AuthenticatedUser::class))->getProperties());
        assert_same(['id', 'firstName', 'lastNames'], $props, 'AuthenticatedUser properties:');
        $code = (string) file_get_contents(APP_ROOT . '/src/Auth/TokenGuard.php');
        assert_true(preg_match('/\b(INSERT|UPDATE|DELETE|REPLACE)\b/', $code) !== 1, 'TokenGuard has no writes:');
        assert_true(!str_contains($code, 'NOW()'), 'TokenGuard does not use NOW():');
        assert_contains('t.expires_at > UTC_TIMESTAMP()', $code, 'strict UTC expiry:');
        assert_contains('Token::hash($token)', $code, 'lookup by hash:');
    },

    'Scenario 6: every route except login is a ProtectedEndpoint; requiring routes.php loads nothing' => function () use ($runPhp): void {
        $code = 'require ' . var_export(APP_ROOT . '/src/bootstrap.php', true) . ';'
            . '$r = require APP_ROOT . "/src/Api/routes.php";'
            . '$p = []; foreach ($r as $k => $h) { $p[$k] = $h instanceof App\\Auth\\ProtectedEndpoint; }'
            . '$inc = array_map(static fn ($f) => strtolower(str_replace("\\\\", "/", $f)), get_included_files());'
            . '$cfg = strtolower(str_replace("\\\\", "/", APP_ROOT . "/config/config.php"));'
            . 'echo json_encode(["protected" => $p, "config_file" => in_array($cfg, $inc, true),'
            . ' "config_class" => class_exists("App\\\\Config", false), "login_class" => class_exists("App\\\\Auth\\\\LoginHandler", false),'
            . ' "connection_class" => class_exists("App\\\\Db\\\\Connection", false), "guard_class" => class_exists("App\\\\Auth\\\\TokenGuard", false)]);';
        $result = json_decode($runPhp($code), true);
        assert_true(is_array($result) && is_array($result['protected'] ?? null), 'subprocess returned a result:');
        assert_true(array_key_exists('login', $result['protected']), 'login is registered:');
        assert_same(false, $result['protected']['login'], 'login is not protected:');
        assert_true(!array_key_exists('guard-probe', $result['protected']), 'no guard-probe in production routes:');
        foreach ($result['protected'] as $name => $isProtected) {
            if ($name !== 'login') {
                assert_same(true, $isProtected, "{$name} is wrapped in ProtectedEndpoint:");
            }
        }
        unset($result['protected']);
        assert_same(
            ['config_file' => false, 'config_class' => false, 'login_class' => false, 'connection_class' => false, 'guard_class' => false],
            $result,
            'nothing loaded:'
        );
    },

    'guard-probe exists only under tests/ (never in public/ or src/)' => function (): void {
        foreach (['public', 'src'] as $dir) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APP_ROOT . "/{$dir}", FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file->isFile() && in_array($file->getExtension(), ['php', 'js', 'html', 'htaccess'], true)) {
                    assert_true(!str_contains((string) file_get_contents($file->getPathname()), 'guard-probe'), "{$dir}: " . $file->getFilename() . ' mentions guard-probe:');
                }
            }
        }
        assert_true(is_file(APP_ROOT . '/tests/fixtures/token-guard-docroot/api/index.php'), 'fixture docroot exists:');
    },
];

$skipReason = test_db_skip_reason();
if ($skipReason !== null) {
    echo "SKIP tests/api/token_guard_test.php (live tests): {$skipReason}\n";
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

/** Inserts a token for $userId expiring $seconds after UTC_TIMESTAMP() (same statement); returns the raw token. */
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

$liveFactory = static fn (): Closure => static fn (): TokenGuard => new TokenGuard(static fn (): PDO => test_db_connect());

$tests += [
    'Scenario 2: unknown well-formed tokens (and a stored hash sent as token) get 401' => function () use ($freshSeeded, $insertToken, $probeRouter, $callProbe, $liveFactory, $unauthenticated): void {
        [$pdo] = $freshSeeded();
        $valid = $insertToken($pdo, 1, 3600);
        $f = $probeRouter($liveFactory());
        $cases = ['never issued' => bin2hex(random_bytes(32)), 'stored hash as token' => Token::hash($valid)];
        foreach ($cases as $label => $token) {
            $result = $callProbe($f['router'], "Bearer {$token}");
            assert_same(401, $result['status'], "{$label} status:");
            assert_same($unauthenticated, $result['body'], "{$label} body:");
        }
        assert_same(0, count($f['calls']), 'handler calls:');
        assert_same(0, count($f['log']), 'nothing logged:');
        assert_same(200, $callProbe($f['router'], "Bearer {$valid}")['status'], 'the issued token still works:');
    },

    'Scenario 3: expired tokens get 401 (UTC, strict expires_at > UTC_TIMESTAMP())' => function () use ($freshSeeded, $insertToken, $probeRouter, $callProbe, $unauthenticated): void {
        [$pdo] = $freshSeeded();
        // Pin this session's clock so UTC_TIMESTAMP() is identical at insert and lookup time:
        // then expires_at = UTC_TIMESTAMP() exactly, and only a strict '>' rejects it.
        $pinned = test_db_connect();
        $pinned->exec('SET timestamp = UNIX_TIMESTAMP()');
        $pinnedFactory = static fn (): TokenGuard => new TokenGuard(static fn (): PDO => $pinned);
        $f = $probeRouter($pinnedFactory);
        $cases = ['1 second ago' => -1, '1 day ago' => -86400, 'exactly now' => 0];
        foreach ($cases as $label => $seconds) {
            $token = $insertToken($pinned, 2, $seconds);
            $result = $callProbe($f['router'], "Bearer {$token}");
            assert_same(401, $result['status'], "{$label} status:");
            assert_same($unauthenticated, $result['body'], "{$label} body:");
        }
        assert_same(0, count($f['calls']), 'handler calls:');
        $future = $insertToken($pinned, 2, 1);
        $result = $callProbe($f['router'], "Bearer {$future}");
        assert_same(200, $result['status'], '1 second in the future is still valid:');
        assert_same(2, $result['body']['user']['id'] ?? null, 'future token user:');
        unset($pdo);
    },

    'Scenario 4: valid tokens give the handler the token technician; the body cannot change it' => function () use ($freshSeeded, $insertToken, $probeRouter, $callProbe, $liveFactory): void {
        [$pdo, $passwords] = $freshSeeded();
        $login = (new LoginHandler(static fn (): PDO => test_db_connect()))(
            new Request('POST', 'login', ['username' => 'jgarcia', 'password' => $passwords['jgarcia']], [])
        );
        $loginToken = $login['token'];
        // 30 minutes: rejected if the lookup used NOW() with a DB session time zone ahead of UTC.
        $soonToken = $insertToken($pdo, 4, 1800);
        $f = $probeRouter($liveFactory());

        $cases = [
            'login token, lowercase bearer, extra spaces' => ["  bearer    {$loginToken} ", ['id' => 1, 'first_name' => 'Juan', 'last_names' => 'García Solo']],
            'login token, standard header' => ["Bearer {$loginToken}", ['id' => 1, 'first_name' => 'Juan', 'last_names' => 'García Solo']],
            'srodriguez 30-minute token' => ["Bearer {$soonToken}", ['id' => 4, 'first_name' => 'Sebastián', 'last_names' => 'Rodríguez']],
        ];
        foreach ($cases as $label => [$authorization, $user]) {
            $result = $callProbe($f['router'], $authorization, json_encode(['user_id' => 2, 'user' => ['id' => 2]], JSON_THROW_ON_ERROR));
            assert_same(200, $result['status'], "{$label} status:");
            assert_same(['user' => $user], $result['body'], "{$label} body:");
            assert_true(!str_contains($result['raw'], 'username') && !str_contains($result['raw'], 'password') && !str_contains($result['raw'], 'token'), "{$label} no username, hash or token in body:");
        }
        assert_same(3, count($f['calls']), 'handler calls:');
        foreach ($f['calls'] as $i => $request) {
            assert_true($request->user instanceof AuthenticatedUser, "call #{$i} has a user:");
            assert_same(['user_id' => 2, 'user' => ['id' => 2]], $request->body, "call #{$i} body passed unchanged:");
        }
        assert_same(0, count($f['log']), 'nothing logged:');
        assert_same(2, (int) $pdo->query('SELECT COUNT(*) FROM auth_tokens')->fetchColumn(), 'the guard writes nothing:');
    },

    'a token whose technician was deleted (cascade) gets 401' => function () use ($freshSeeded, $insertToken, $probeRouter, $callProbe, $liveFactory, $unauthenticated): void {
        [$pdo] = $freshSeeded();
        $token = $insertToken($pdo, 3, 3600);
        $f = $probeRouter($liveFactory());
        assert_same(200, $callProbe($f['router'], "Bearer {$token}")['status'], 'before delete:');
        $pdo->exec('DELETE FROM users WHERE id = 3');
        $result = $callProbe($f['router'], "Bearer {$token}");
        assert_same(401, $result['status'], 'after delete status:');
        assert_same($unauthenticated, $result['body'], 'after delete body:');
    },

    'Scenario 7: over php -S, login + guard-probe 200 / no header 401 / expired 401 / GET 405; public/ has no guard-probe (leaves the baseline schema)' => function () use ($freshSeeded, $insertToken, $schemaPath, $unauthenticated): void {
        [$pdo, $passwords] = $freshSeeded();
        $assertHeaders = static function (array $response, string $label): void {
            assert_same('application/json; charset=utf-8', http_header($response['headers'], 'Content-Type'), "{$label} Content-Type:");
            assert_same('no-store', http_header($response['headers'], 'Cache-Control'), "{$label} Cache-Control:");
            assert_same('nosniff', http_header($response['headers'], 'X-Content-Type-Options'), "{$label} nosniff:");
        };
        try {
            $server = start_dev_server(APP_ROOT . '/tests/fixtures/token-guard-docroot');
            try {
                $base = $server['base_url'];
                $login = http_request('POST', "{$base}/api/login", json_encode(['username' => 'jmartin', 'password' => $passwords['jmartin']], JSON_THROW_ON_ERROR));
                assert_same(200, $login['status'], 'login status:');
                $token = json_decode($login['body'], true)['token'] ?? null;
                assert_true(is_string($token) && preg_match('/^[0-9a-f]{64}$/D', $token) === 1, 'login token is 64 hex:');

                $ok = http_request('POST', "{$base}/api/guard-probe", '{}', ['Authorization' => "Bearer {$token}"]);
                $assertHeaders($ok, 'valid');
                assert_same(200, $ok['status'], 'valid status:');
                assert_same(['user' => ['id' => 2, 'first_name' => 'Juan', 'last_names' => 'Martín Ruiz']], json_decode($ok['body'], true), 'valid body:');

                $none = http_request('POST', "{$base}/api/guard-probe", '{}');
                $assertHeaders($none, 'no header');
                assert_same(401, $none['status'], 'no header status:');
                assert_same($unauthenticated, json_decode($none['body'], true), 'no header body:');

                $expired = $insertToken($pdo, 2, -1);
                $old = http_request('POST', "{$base}/api/guard-probe", '{}', ['Authorization' => "Bearer {$expired}"]);
                assert_same(401, $old['status'], 'expired status:');
                assert_same($unauthenticated, json_decode($old['body'], true), 'expired body:');

                $get = http_request('GET', "{$base}/api/guard-probe", null, ['Authorization' => "Bearer {$token}"]);
                $assertHeaders($get, 'GET');
                assert_same(405, $get['status'], 'GET status:');
                assert_same('POST', http_header($get['headers'], 'Allow'), 'GET Allow:');
            } finally {
                stop_dev_server($server);
            }

            $public = start_dev_server(APP_ROOT . '/public');
            try {
                $missing = http_request('POST', "{$public['base_url']}/api/guard-probe", '{}', ['Authorization' => 'Bearer ' . bin2hex(random_bytes(32))]);
                assert_same(404, $missing['status'], 'public/ guard-probe status:');
                assert_same('NOT_FOUND', json_decode($missing['body'], true)['error']['code'] ?? null, 'public/ guard-probe code:');
            } finally {
                stop_dev_server($public);
            }
        } finally {
            test_db_apply_sql_file(test_db_connect(), $schemaPath);
        }
    },
];

return $tests;
