<?php
// Tests for POST api/login (feature api-login, docs/specs/api-login.md).
// Connection-free tests always run. The live and HTTP tests run only against a disposable hm_*
// database named in config/config.php (db.name); otherwise this file prints one SKIP line for them.
// Each live test re-applies db/schema.sql first; the last one re-applies it again so the database
// is left at the baseline (lookup rows only).
// Technicians come from App\Db\Seeder::run() with random per-run passwords: the real passwords in
// config/config.php seed.technician_passwords are never read. Passwords, tokens and hashes are
// compared only with assert_true and a label (assert_same would print them on failure).

declare(strict_types=1);

use App\Api\ApiError;
use App\Api\Request;
use App\Api\Response;
use App\Api\Router;
use App\Auth\LoginHandler;
use App\Auth\Token;
use App\Db\Seeder;

$schemaPath = APP_ROOT . '/db/schema.sql';
$seedSqlPath = APP_ROOT . '/db/seed.sql';
$usernames = ['jgarcia', 'jmartin', 'pvazquez', 'srodriguez'];

$invalidCredentials = ['error' => ['code' => 'INVALID_CREDENTIALS', 'message' => 'Usuario o contraseña incorrectos.']];

/** @return array<string, string> username => random password */
$randomPasswords = static function () use ($usernames): array {
    $passwords = [];
    foreach ($usernames as $username) {
        $passwords[$username] = bin2hex(random_bytes(12));
    }
    return $passwords;
};

/**
 * Dispatches POST api/login with $body (array => JSON, string => raw) through a Router holding $handler.
 *
 * @return array{status: int, body: array<string, mixed>, raw: string, response: Response, log: ArrayObject}
 */
$dispatch = static function (callable $handler, array|string $body): array {
    $log = new ArrayObject();
    $router = new Router(['login' => $handler], static function (string $line) use ($log): void {
        $log[] = $line;
    });
    $raw = is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR);
    $response = $router->dispatch('POST', ['REQUEST_URI' => '/api/login', 'SCRIPT_NAME' => '/api/index.php'], $raw);
    $decoded = json_decode($response->body, true);
    return [
        'status' => $response->status,
        'body' => is_array($decoded) ? $decoded : [],
        'raw' => $response->body,
        'response' => $response,
        'log' => $log,
    ];
};

/** Asserts the 422 shape with exactly $fields failing. */
$assertValidation = static function (array $result, array $fields, string $label): void {
    $messages = ['username' => 'El usuario es obligatorio.', 'password' => 'La contraseña es obligatoria.'];
    $expectedFields = [];
    foreach ($fields as $field) {
        $expectedFields[$field] = $messages[$field];
    }
    assert_same(422, $result['status'], "{$label} status:");
    assert_same(
        ['error' => ['code' => 'VALIDATION_ERROR', 'message' => 'Revisa los campos marcados.', 'fields' => $expectedFields]],
        $result['body'],
        "{$label} body:"
    );
};

$tests = [
    'Scenario 4: missing, non-string or empty fields get 422 with exactly the failing fields, without connecting' => function () use ($dispatch, $assertValidation): void {
        $calls = 0;
        $handler = new LoginHandler(static function () use (&$calls): PDO {
            $calls++;
            throw new RuntimeException('connection factory must not be called');
        });
        $good = 'someone';
        $cases = [
            'empty body' => ['', ['username', 'password']],
            'whitespace body' => ['  ', ['username', 'password']],
            '{}' => [[], ['username', 'password']],
            'only username' => [['username' => $good], ['password']],
            'only password' => [['password' => 'pw'], ['username']],
            'username spaces' => [['username' => '  ', 'password' => 'pw'], ['username']],
            'username empty' => [['username' => '', 'password' => 'pw'], ['username']],
            'password empty' => [['username' => $good, 'password' => ''], ['password']],
            'both empty' => [['username' => '', 'password' => ''], ['username', 'password']],
        ];
        $nonStrings = ['123' => 123, 'null' => null, 'true' => true, '[]' => [], '{}' => new stdClass(), 'list' => ['a']];
        foreach ($nonStrings as $label => $value) {
            $cases["username {$label}"] = [['username' => $value, 'password' => 'pw'], ['username']];
            $cases["password {$label}"] = [['username' => $good, 'password' => $value], ['password']];
        }
        foreach ($cases as $label => [$body, $fields]) {
            $raw = is_string($body) ? $body : json_encode((object) $body, JSON_THROW_ON_ERROR);
            $assertValidation($dispatch($handler, $raw), $fields, $label);
        }
        assert_same(0, $calls, 'Connection factory calls:');
    },

    'a password of spaces is not a validation error (it reaches the credential check)' => function () use ($dispatch): void {
        $calls = 0;
        $handler = new LoginHandler(static function () use (&$calls): PDO {
            $calls++;
            throw new RuntimeException('connection reached');
        });
        $result = $dispatch($handler, ['username' => 'jgarcia', 'password' => '   ']);
        assert_same(500, $result['status'], 'status:');
        assert_same(1, $calls, 'Connection factory calls:');
    },

    'token lifetime: constructor rejects < 1, fromConfig defaults to 8 and rejects non-int or < 1 without connecting' => function (): void {
        foreach ([0, -1] as $ttl) {
            assert_throws(static fn () => new LoginHandler(static fn (): PDO => throw new RuntimeException('no'), $ttl), InvalidArgumentException::class, "ttl {$ttl}:");
        }
        $db = ['host' => '127.0.0.1', 'port' => 1, 'name' => 'hm_never_used', 'user' => 'nobody', 'password' => ''];
        $ttlOf = static function (LoginHandler $handler): int {
            return (new ReflectionProperty(LoginHandler::class, 'ttlHours'))->getValue($handler);
        };
        assert_same(8, $ttlOf(LoginHandler::fromConfig(['db' => $db])), 'no auth key:');
        assert_same(8, $ttlOf(LoginHandler::fromConfig(['db' => $db, 'auth' => []])), 'no token_ttl_hours:');
        assert_same(3, $ttlOf(LoginHandler::fromConfig(['db' => $db, 'auth' => ['token_ttl_hours' => 3]])), 'ttl 3:');
        foreach ([0, '8', -1, 8.0, null, true] as $bad) {
            assert_throws(
                static fn () => LoginHandler::fromConfig(['db' => $db, 'auth' => ['token_ttl_hours' => $bad]]),
                RuntimeException::class,
                'ttl ' . var_export($bad, true) . ':'
            );
        }
    },

    'Token::generate gives 64 lowercase hex chars, distinct; Token::hash is SHA-256' => function (): void {
        $seen = [];
        for ($i = 0; $i < 100; $i++) {
            $token = Token::generate();
            assert_true(preg_match('/^[0-9a-f]{64}$/D', $token) === 1, 'token format:');
            $seen[$token] = true;
        }
        assert_same(100, count($seen), 'distinct tokens:');
        $token = Token::generate();
        assert_true(Token::hash($token) === hash('sha256', $token), 'hash is sha256:');
        assert_true(preg_match('/^[0-9a-f]{64}$/D', Token::hash($token)) === 1, 'hash format:');
        assert_same('e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855', Token::hash(''), 'known vector:');
    },

    'Scenario 7: a failing connection gives 500 with one log line and leaks no password' => function () use ($dispatch): void {
        $sentinel = 'SENTINEL-' . bin2hex(random_bytes(8));
        $handler = new LoginHandler(static fn (): PDO => throw new RuntimeException('database unavailable'));
        $result = $dispatch($handler, ['username' => 'jgarcia', 'password' => $sentinel]);
        assert_same(500, $result['status'], 'status:');
        assert_same(['error' => ['code' => 'INTERNAL_ERROR', 'message' => 'Error interno del servidor.']], $result['body']);
        assert_same(1, count($result['log']), 'log lines:');
        assert_contains('API login: RuntimeException: database unavailable', $result['log'][0]);
        assert_true(!str_contains($result['raw'], $sentinel), 'password not in response:');
        assert_true(!str_contains($result['log'][0], $sentinel), 'password not in log line:');
    },

    'src/Auth has no I/O or logging calls' => function (): void {
        $files = glob(APP_ROOT . '/src/Auth/*.php') ?: [];
        assert_true(count($files) >= 2, 'src/Auth files found:');
        foreach ($files as $file) {
            $code = (string) file_get_contents($file);
            foreach (['/\berror_log\s*\(/', '/\becho\b/', '/\bprint\b/', '/\bprint_r\s*\(/', '/\bvar_dump\s*\(/', '/\bheader\s*\(/', '/\bexit\b/', '/\bdie\b/', '/\bfile_put_contents\s*\(/', '/\bfwrite\s*\(/'] as $pattern) {
                assert_true(preg_match($pattern, $code) !== 1, basename($file) . " matches {$pattern}:");
            }
        }
    },

    'requiring routes.php loads no config and no login classes' => function (): void {
        $code = 'require ' . var_export(APP_ROOT . '/src/bootstrap.php', true) . ';'
            . '$r = require APP_ROOT . "/src/Api/routes.php";'
            . '$inc = array_map(static fn ($f) => strtolower(str_replace("\\\\", "/", $f)), get_included_files());'
            . '$cfg = strtolower(str_replace("\\\\", "/", APP_ROOT . "/config/config.php"));'
            . 'echo json_encode(["keys" => array_keys($r), "config_file" => in_array($cfg, $inc, true),'
            . ' "config_class" => class_exists("App\\\\Config", false), "handler_class" => class_exists("App\\\\Auth\\\\LoginHandler", false),'
            . ' "connection_class" => class_exists("App\\\\Db\\\\Connection", false)]);';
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
        assert_same(
            ['keys' => ['login', 'get-location-types', 'get-locations', 'get-level-1-typologies', 'get-level-2-typologies', 'get-level-3-typologies', 'get-users', 'create-work-order', 'get-work-orders', 'get-work-order-inference', 'get-work-order', 'get-work-orders-summary', 'update-work-order', 'get-priorities', 'logout'], 'config_file' => false, 'config_class' => false, 'handler_class' => false, 'connection_class' => false],
            json_decode($output, true),
            'subprocess result:'
        );
    },
];

$skipReason = test_db_skip_reason();
if ($skipReason !== null) {
    echo "SKIP tests/api/login_test.php (live tests): {$skipReason}\n";
    return $tests;
}

/** Fresh schema seeded by Seeder::run with $passwords; returns the PDO. */
$freshSeeded = static function (array $passwords) use ($schemaPath, $seedSqlPath): PDO {
    $pdo = test_db_connect();
    test_db_apply_sql_file($pdo, $schemaPath);
    Seeder::run($pdo, $seedSqlPath, $passwords);
    return $pdo;
};

$tokenCount = static fn (PDO $pdo): int => (int) $pdo->query('SELECT COUNT(*) FROM auth_tokens')->fetchColumn();

$connectFactory = static fn (): Closure => static fn (): PDO => test_db_connect();

/** Asserts the 200 shape and the stored row for $token; returns the row. */
$assertIssued = static function (PDO $pdo, array $result, int $ttlHours, string $label): array {
    assert_same(200, $result['status'], "{$label} status:");
    $body = $result['body'];
    assert_same(['token', 'expires_at', 'user'], array_keys($body), "{$label} keys:");
    $token = $body['token'];
    assert_true(is_string($token) && preg_match('/^[0-9a-f]{64}$/D', $token) === 1, "{$label} token is 64 hex:");
    assert_true(is_string($body['expires_at']) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $body['expires_at']) === 1, "{$label} expires_at format:");

    $select = $pdo->prepare(
        'SELECT id, user_id, token_hash, expires_at, TIMESTAMPDIFF(SECOND, created_at, expires_at) AS ttl,'
        . ' ABS(TIMESTAMPDIFF(SECOND, created_at, UTC_TIMESTAMP())) AS age FROM auth_tokens WHERE token_hash = ?'
    );
    $select->execute([hash('sha256', $token)]);
    $rows = $select->fetchAll();
    assert_same(1, count($rows), "{$label} one row with the token's SHA-256:");
    $row = $rows[0];
    assert_true($row['token_hash'] !== $token, "{$label} raw token not stored:");
    assert_same($ttlHours * 3600, (int) $row['ttl'], "{$label} expires_at - created_at:");
    assert_true((int) $row['age'] <= 60, "{$label} created_at within 60 s of UTC_TIMESTAMP():");
    assert_same(str_replace(' ', 'T', (string) $row['expires_at']) . 'Z', $body['expires_at'], "{$label} expires_at matches the row:");
    $raw = $pdo->prepare('SELECT COUNT(*) FROM auth_tokens WHERE token_hash = ?');
    $raw->execute([$token]);
    assert_same(0, (int) $raw->fetchColumn(), "{$label} no row holds the raw token:");
    return $row;
};

$tests += [
    'Scenario 1: valid credentials return a token stored only as its SHA-256, 8 h in UTC' => function () use ($freshSeeded, $randomPasswords, $dispatch, $connectFactory, $assertIssued, $tokenCount): void {
        $passwords = $randomPasswords();
        $pdo = $freshSeeded($passwords);
        $result = $dispatch(new LoginHandler($connectFactory()), ['username' => 'jgarcia', 'password' => $passwords['jgarcia'], 'extra' => 'ignored']);
        $row = $assertIssued($pdo, $result, 8, 'jgarcia');
        assert_same(['id' => 1, 'first_name' => 'Juan', 'last_names' => 'García Solo'], $result['body']['user'], 'user:');
        assert_same(1, (int) $row['user_id'], 'user_id:');
        assert_same(1, $tokenCount($pdo), 'token rows:');
        assert_true(!str_contains($result['raw'], $passwords['jgarcia']), 'password not echoed:');
        assert_true(!str_contains($result['raw'], 'password_hash') && !str_contains($result['raw'], 'username'), 'no username or hash in response:');
        assert_same(0, count($result['log']), 'nothing logged:');
    },

    'Scenario 2: wrong password, other password, trailing space and unknown user get the identical 401 and no token' => function () use ($freshSeeded, $randomPasswords, $dispatch, $connectFactory, $tokenCount, $invalidCredentials): void {
        $passwords = $randomPasswords();
        $pdo = $freshSeeded($passwords);
        $handler = new LoginHandler($connectFactory());
        $cases = [
            'wrong password' => ['username' => 'jgarcia', 'password' => 'wrong-' . bin2hex(random_bytes(4))],
            'other technician password' => ['username' => 'jgarcia', 'password' => $passwords['jmartin']],
            'trailing space' => ['username' => 'jgarcia', 'password' => $passwords['jgarcia'] . ' '],
            'leading space' => ['username' => 'jgarcia', 'password' => ' ' . $passwords['jgarcia']],
            'unknown user' => ['username' => 'nobody', 'password' => $passwords['jgarcia']],
            'unknown user, no password match' => ['username' => 'jgarcia2', 'password' => 'x'],
        ];
        $raws = [];
        foreach ($cases as $label => $body) {
            $result = $dispatch($handler, $body);
            assert_same(401, $result['status'], "{$label} status:");
            assert_same($invalidCredentials, $result['body'], "{$label} body:");
            assert_same(0, count($result['log']), "{$label} nothing logged:");
            assert_true(!str_contains($result['raw'], (string) $body['password']), "{$label} password not echoed:");
            $raws[$result['raw']] = true;
        }
        assert_same(1, count($raws), 'identical raw bodies:');
        assert_same(0, $tokenCount($pdo), 'token rows:');
    },

    'Scenario 3: placeholder users from seed.sql (hash !) cannot log in' => function () use ($schemaPath, $seedSqlPath, $dispatch, $connectFactory, $tokenCount, $invalidCredentials): void {
        $pdo = test_db_connect();
        test_db_apply_sql_file($pdo, $schemaPath);
        test_db_apply_sql_file($pdo, $seedSqlPath);
        $handler = new LoginHandler($connectFactory());
        foreach (['!', 'x', 'CHANGE_ME', bin2hex(random_bytes(8))] as $i => $password) {
            $result = $dispatch($handler, ['username' => 'jgarcia', 'password' => $password]);
            assert_same(401, $result['status'], "#{$i} status:");
            assert_same($invalidCredentials, $result['body'], "#{$i} body:");
        }
        assert_same(0, $tokenCount($pdo), 'token rows:');
    },

    'Scenario 5: repeated and case-insensitive trimmed logins give distinct tokens and rows' => function () use ($freshSeeded, $randomPasswords, $dispatch, $connectFactory, $assertIssued, $tokenCount): void {
        $passwords = $randomPasswords();
        $pdo = $freshSeeded($passwords);
        $handler = new LoginHandler($connectFactory());
        $tokens = [];
        foreach (['jgarcia', 'jgarcia', ' JGarcia '] as $i => $username) {
            $result = $dispatch($handler, ['username' => $username, 'password' => $passwords['jgarcia']]);
            $assertIssued($pdo, $result, 8, "login #{$i}");
            assert_same(1, $result['body']['user']['id'], "login #{$i} user id:");
            $tokens[$result['body']['token']] = true;
        }
        assert_same(3, count($tokens), 'distinct tokens:');
        assert_same(3, (int) $pdo->query('SELECT COUNT(*) FROM auth_tokens WHERE user_id = 1')->fetchColumn(), 'rows for user 1:');
        assert_same(3, $tokenCount($pdo), 'token rows:');

        $result = $dispatch($handler, ['username' => 'srodriguez', 'password' => $passwords['srodriguez']]);
        $assertIssued($pdo, $result, 8, 'srodriguez');
        assert_same(4, $result['body']['user']['id'], 'srodriguez user id:');
    },

    'a 1-hour lifetime stores expires_at exactly 3600 s after created_at' => function () use ($freshSeeded, $randomPasswords, $dispatch, $connectFactory, $assertIssued): void {
        $passwords = $randomPasswords();
        $pdo = $freshSeeded($passwords);
        $result = $dispatch(new LoginHandler($connectFactory(), 1), ['username' => 'pvazquez', 'password' => $passwords['pvazquez']]);
        $assertIssued($pdo, $result, 1, 'ttl 1');
    },

    'Scenario 6: over php -S, POST good -> 200, bad -> 401, GET -> 405 (leaves the baseline schema)' => function () use ($freshSeeded, $randomPasswords, $schemaPath, $assertIssued, $tokenCount, $invalidCredentials): void {
        $passwords = $randomPasswords();
        $pdo = $freshSeeded($passwords);
        $server = start_dev_server(APP_ROOT . '/public');
        try {
            $base = $server['base_url'];
            $assertHeaders = static function (array $response, string $label): void {
                assert_same('application/json; charset=utf-8', http_header($response['headers'], 'Content-Type'), "{$label} Content-Type:");
                assert_same('no-store', http_header($response['headers'], 'Cache-Control'), "{$label} Cache-Control:");
                assert_same('nosniff', http_header($response['headers'], 'X-Content-Type-Options'), "{$label} nosniff:");
            };

            $good = http_request('POST', "{$base}/api/login", json_encode(['username' => 'jmartin', 'password' => $passwords['jmartin']], JSON_THROW_ON_ERROR));
            $assertHeaders($good, 'good');
            $decoded = json_decode($good['body'], true);
            $assertIssued($pdo, ['status' => $good['status'], 'body' => is_array($decoded) ? $decoded : []], 8, 'http good');
            assert_same(2, $decoded['user']['id'], 'http user id:');

            $bad = http_request('POST', "{$base}/api/login", json_encode(['username' => 'jmartin', 'password' => 'nope'], JSON_THROW_ON_ERROR));
            $assertHeaders($bad, 'bad');
            assert_same(401, $bad['status'], 'bad status:');
            assert_same($invalidCredentials, json_decode($bad['body'], true), 'bad body:');

            $empty = http_request('POST', "{$base}/api/login", '{}');
            assert_same(422, $empty['status'], '{} status:');

            $get = http_request('GET', "{$base}/api/login");
            $assertHeaders($get, 'GET');
            assert_same(405, $get['status'], 'GET status:');
            assert_same('POST', http_header($get['headers'], 'Allow'), 'GET Allow:');

            assert_same(1, $tokenCount($pdo), 'token rows after the HTTP calls:');
        } finally {
            stop_dev_server($server);
            test_db_apply_sql_file(test_db_connect(), $schemaPath);
        }
    },
];

return $tests;
