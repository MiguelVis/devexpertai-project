<?php
// Tests for the seed (feature db-seed-data): App\Db\Seeder and the db/seed.php CLI.
// The config-validation and CLI refusal tests need no database and always run. The live tests run
// only against a disposable hm_* database named in config/config.php (db.name); otherwise this
// file prints one SKIP line for them. Each live test re-applies db/schema.sql first, and the last
// one re-applies it again so the database is left at the baseline (lookup rows only).
// Passwords are random per run and never passed to assert_same (it prints its values).

declare(strict_types=1);

use App\Db\SeedError;
use App\Db\Seeder;

$schemaPath = APP_ROOT . '/db/schema.sql';
$seedSqlPath = APP_ROOT . '/db/seed.sql';
$usernames = ['jgarcia', 'jmartin', 'pvazquez', 'srodriguez'];

/** @return array<string, string> username => random password */
$randomPasswords = static function () use ($usernames): array {
    $passwords = [];
    foreach ($usernames as $username) {
        $passwords[$username] = bin2hex(random_bytes(12));
    }
    return $passwords;
};

/**
 * Runs db/seed.php with the given arguments (array-form proc_open, stdout/stderr to temp files,
 * deadline, always terminated).
 *
 * @param list<string> $args
 * @return array{exit: int, stdout: string, stderr: string}
 */
$runCli = static function (array $args, float $timeoutSeconds = 15.0): array {
    $outPath = tempnam(sys_get_temp_dir(), 'sdo');
    $errPath = tempnam(sys_get_temp_dir(), 'sde');
    if ($outPath === false || $errPath === false) {
        throw new RuntimeException('Could not create a temporary file');
    }
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $process = proc_open(
        array_merge([PHP_BINARY, APP_ROOT . '/db/seed.php'], $args),
        [0 => ['file', $null, 'r'], 1 => ['file', $outPath, 'w'], 2 => ['file', $errPath, 'w']],
        $pipes
    );
    if (!is_resource($process)) {
        @unlink($outPath);
        @unlink($errPath);
        throw new RuntimeException('Could not start db/seed.php');
    }
    $exit = null;
    try {
        $deadline = microtime(true) + $timeoutSeconds;
        while (microtime(true) < $deadline) {
            $status = proc_get_status($process);
            if ($status['running'] === false) {
                $exit = (int) $status['exitcode'];
                break;
            }
            usleep(20_000);
        }
        if ($exit === null) {
            proc_terminate($process);
        }
    } finally {
        proc_close($process);
        $stdout = (string) file_get_contents($outPath);
        $stderr = (string) file_get_contents($errPath);
        @unlink($outPath);
        @unlink($errPath);
    }
    if ($exit === null) {
        throw new TestFailure("db/seed.php did not finish within {$timeoutSeconds} s");
    }
    return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr];
};

/** Writes a temporary config file returning $config and returns its path. */
$writeTempConfig = static function (array $config): string {
    $path = tempnam(sys_get_temp_dir(), 'sdc');
    if ($path === false) {
        throw new RuntimeException('Could not create a temporary file');
    }
    file_put_contents($path, "<?php\nreturn " . var_export($config, true) . ";\n");
    return $path;
};

// Dummy db section: never reached by the refusal paths (a connection attempt would fail with
// "Seed failed", not "Seed refused").
$dummyDb = ['host' => '127.0.0.1', 'port' => 1, 'name' => 'hm_never_used', 'user' => 'nobody', 'password' => '', 'charset' => 'utf8mb4'];

$tests = [
    'technicianPasswords accepts 4 real passwords and returns them unchanged' => function () use ($randomPasswords): void {
        $passwords = $randomPasswords();
        $passwords['jmartin'] = ' with spaces ';
        $result = Seeder::technicianPasswords(['seed' => ['technician_passwords' => $passwords]]);
        assert_true($result === $passwords, 'Returned passwords equal the configured ones (values not shown):');
    },

    'technicianPasswords refuses a missing, non-array or empty key (Scenario 4)' => function (): void {
        $configs = [
            'no seed key' => [],
            'seed not an array' => ['seed' => 'x'],
            'no technician_passwords' => ['seed' => []],
            'technician_passwords not an array' => ['seed' => ['technician_passwords' => 'secret-value']],
            'technician_passwords empty' => ['seed' => ['technician_passwords' => []]],
        ];
        foreach ($configs as $label => $config) {
            $e = assert_throws(fn () => Seeder::technicianPasswords($config), SeedError::class, "{$label}:");
            assert_contains('seed.technician_passwords', $e->getMessage(), "{$label}:");
            assert_true(!str_contains($e->getMessage(), 'secret-value'), "{$label}: message holds no config value:");
        }
    },

    'technicianPasswords refuses empty, whitespace, non-string and CHANGE_ME values naming only usernames (Scenario 4)' => function () use ($randomPasswords): void {
        foreach (['' => 'empty', '  ' => 'spaces', 'CHANGE_ME' => 'placeholder', ' CHANGE_ME ' => 'padded placeholder'] as $bad => $label) {
            $passwords = $randomPasswords();
            $passwords['pvazquez'] = $bad;
            $e = assert_throws(fn () => Seeder::technicianPasswords(['seed' => ['technician_passwords' => $passwords]]), SeedError::class, "{$label}:");
            $message = $e->getMessage();
            assert_contains('seed.technician_passwords', $message, "{$label}:");
            assert_contains('pvazquez', $message, "{$label}:");
            foreach (['jgarcia', 'jmartin', 'srodriguez'] as $good) {
                assert_true(!str_contains($message, $good), "{$label}: {$good} not named:");
                assert_true(!str_contains($message, $passwords[$good]), "{$label}: password of {$good} not in message:");
            }
        }
        foreach ([123, null, true, ['x']] as $i => $bad) {
            $passwords = $randomPasswords();
            $passwords['jgarcia'] = $bad;
            $e = assert_throws(fn () => Seeder::technicianPasswords(['seed' => ['technician_passwords' => $passwords]]), SeedError::class, "non-string #{$i}:");
            assert_contains('jgarcia', $e->getMessage(), "non-string #{$i}:");
        }
        $passwords = $randomPasswords();
        $passwords['jgarcia'] = 'CHANGE_ME';
        $passwords['pvazquez'] = '';
        $e = assert_throws(fn () => Seeder::technicianPasswords(['seed' => ['technician_passwords' => $passwords]]), SeedError::class);
        assert_same(
            'set a real password in config/config.php seed.technician_passwords for: jgarcia, pvazquez (CHANGE_ME or empty).',
            $e->getMessage()
        );
    },

    'CLI refuses a CHANGE_ME password before connecting and prints no password' => function () use ($runCli, $writeTempConfig, $dummyDb, $randomPasswords): void {
        $passwords = $randomPasswords();
        $passwords['jgarcia'] = 'CHANGE_ME';
        $path = $writeTempConfig(['db' => $dummyDb, 'seed' => ['technician_passwords' => $passwords]]);
        try {
            $result = $runCli(["--config={$path}"]);
        } finally {
            @unlink($path);
        }
        $output = $result['stdout'] . $result['stderr'];
        assert_same(1, $result['exit'], 'Exit code:');
        assert_same('', $result['stdout'], 'STDOUT:');
        assert_contains('Seed refused: ', $result['stderr']);
        assert_contains('jgarcia', $result['stderr']);
        assert_same(1, substr_count(trim($result['stderr']), "\n") + 1, 'One error line:');
        foreach (['jmartin', 'pvazquez', 'srodriguez'] as $username) {
            assert_true(!str_contains($output, $passwords[$username]), "Password of {$username} not in output:");
        }
    },

    'CLI refuses a config without a seed key before connecting' => function () use ($runCli, $writeTempConfig, $dummyDb): void {
        $path = $writeTempConfig(['db' => $dummyDb]);
        try {
            $result = $runCli(["--config={$path}"]);
        } finally {
            @unlink($path);
        }
        assert_same(1, $result['exit'], 'Exit code:');
        assert_same('', $result['stdout'], 'STDOUT:');
        assert_contains('Seed refused: ', $result['stderr']);
        assert_contains('seed.technician_passwords', $result['stderr']);
    },

    'CLI rejects unknown arguments with usage and exit 2, and a missing config with exit 1' => function () use ($runCli): void {
        foreach ([['--bogus'], ['--config='], ['extra']] as $args) {
            $result = $runCli($args);
            assert_same(2, $result['exit'], 'Exit code for ' . implode(' ', $args) . ':');
            assert_contains('Usage: php db/seed.php', $result['stderr']);
        }
        $result = $runCli(['--config=' . APP_ROOT . '/config/does-not-exist.php']);
        assert_same(1, $result['exit'], 'Exit code for a missing config:');
        assert_contains('Seed failed: Config file not found', $result['stderr']);
    },
];

$skipReason = test_db_skip_reason();
if ($skipReason !== null) {
    echo "SKIP tests/db/seed_test.php (live tests): {$skipReason}\n";
    return $tests;
}

$allTables = [
    'ai_prefill_log', 'auth_tokens', 'level1_typologies', 'level2_typologies', 'level3_typologies',
    'location_types', 'locations', 'priorities', 'statuses', 'users', 'work_order_status_history', 'work_orders',
];
$seededCounts = [
    'location_types' => 3, 'locations' => 67, 'level1_typologies' => 3, 'level2_typologies' => 10,
    'level3_typologies' => 22, 'users' => 4, 'statuses' => 5, 'priorities' => 3,
];
$baselineCounts = ['statuses' => 5, 'priorities' => 3];

$fresh = static function () use ($schemaPath): PDO {
    $pdo = test_db_connect();
    test_db_apply_sql_file($pdo, $schemaPath);
    return $pdo;
};

$assertCounts = static function (PDO $pdo, array $expected, string $label) use ($allTables): void {
    foreach ($allTables as $table) {
        assert_same($expected[$table] ?? 0, (int) $pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn(), "{$label} {$table} row count:");
    }
};

$lookupRows = static function (PDO $pdo): array {
    return [
        $pdo->query('SELECT * FROM statuses ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
        $pdo->query('SELECT * FROM priorities ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
    ];
};

/**
 * Expected data parsed from docs/seed-data.md (the authoritative source).
 *
 * @return array{types: list<string>, locations: list<array{0: string, 1: string}>, l1: list<string>, l2: list<array{0: string, 1: string}>, l3: list<array{0: string, 1: string, 2: string, 3: string}>, users: list<array{0: string, 1: string, 2: string}>}
 */
$expectedFromDoc = static function (): array {
    $doc = (string) file_get_contents(APP_ROOT . '/docs/seed-data.md');
    $section = static function (string $heading) use ($doc): string {
        $start = strpos($doc, "## {$heading}");
        assert_true($start !== false, "docs/seed-data.md has section {$heading}:");
        $next = strpos($doc, "\n## ", $start + 3);
        return $next === false ? substr($doc, $start) : substr($doc, $start, $next - $start);
    };
    $l1 = $l2 = $l3 = [];
    $currentL1 = $currentL2 = '';
    foreach (preg_split('/\R/', $section('Typologies')) ?: [] as $line) {
        if (preg_match('/^- (.+)$/u', $line, $m)) {
            $currentL1 = trim($m[1]);
            $l1[] = $currentL1;
        } elseif (preg_match('/^  - (.+)$/u', $line, $m)) {
            $currentL2 = trim($m[1]);
            $l2[] = [$currentL1, $currentL2];
        } elseif (preg_match('/^    - (.+) — (LOW|MEDIUM|HIGH)$/u', $line, $m)) {
            $l3[] = [$currentL1, $currentL2, trim($m[1]), $m[2]];
        }
    }
    $rows = static function (string $text): array {
        $result = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (preg_match('/^\|(.+)\|$/u', trim($line), $m)) {
                $cells = array_map('trim', explode('|', $m[1]));
                if (preg_match('/^-+$/', $cells[0]) === 1) {
                    continue;
                }
                $result[] = $cells;
            }
        }
        array_shift($result); // header
        return $result;
    };
    $types = $locations = [];
    foreach ($rows($section('Locations')) as [$type, $list]) {
        $types[] = $type;
        $list = trim((string) preg_replace('/\(.*\)/u', '', $list));
        foreach (array_map('trim', explode(',', $list)) as $item) {
            if (preg_match('/^(\d+)–(\d+)$/u', $item, $m)) {
                for ($n = (int) $m[1]; $n <= (int) $m[2]; $n++) {
                    $locations[] = [(string) $n, $type];
                }
            } else {
                $locations[] = [$item, $type];
            }
        }
    }
    $users = [];
    foreach ($rows($section('Users')) as [$username, $first, $last]) {
        $users[] = [$username, $first, $last];
    }
    return ['types' => $types, 'locations' => $locations, 'l1' => $l1, 'l2' => $l2, 'l3' => $l3, 'users' => $users];
};

$tests += [
    'seed after a fresh schema loads exactly the counts and leaves the lookups and other tables untouched (Scenario 1)' => function () use ($fresh, $seedSqlPath, $randomPasswords, $assertCounts, $seededCounts, $lookupRows): void {
        $pdo = $fresh();
        $lookupsBefore = $lookupRows($pdo);
        $counts = Seeder::run($pdo, $seedSqlPath, $randomPasswords());
        assert_same(
            ['location_types' => 3, 'locations' => 67, 'level1_typologies' => 3, 'level2_typologies' => 10, 'level3_typologies' => 22, 'users' => 4],
            $counts,
            'Returned counts:'
        );
        assert_same(
            'Seeded hm_x: 3 location types, 67 locations, 3/10/22 typologies, 4 technicians.',
            Seeder::summary('hm_x', $counts),
            'Summary line:'
        );
        $assertCounts($pdo, $seededCounts, 'After seed:');
        assert_same($lookupsBefore, $lookupRows($pdo), 'statuses and priorities unchanged:');
    },

    'seeded data equals docs/seed-data.md (Scenario 2)' => function () use ($fresh, $seedSqlPath, $randomPasswords, $expectedFromDoc): void {
        $pdo = $fresh();
        Seeder::run($pdo, $seedSqlPath, $randomPasswords());
        $expected = $expectedFromDoc();
        assert_same(3, count($expected['types']), 'Doc location types:');
        assert_same(67, count($expected['locations']), 'Doc locations:');
        assert_same(22, count($expected['l3']), 'Doc L3 typologies:');

        assert_same($expected['types'], $pdo->query('SELECT name FROM location_types ORDER BY id')->fetchAll(PDO::FETCH_COLUMN), 'Location types:');
        $locations = $pdo->query(
            'SELECT l.name, t.name AS type FROM locations l JOIN location_types t ON t.id = l.location_type_id ORDER BY l.id'
        )->fetchAll(PDO::FETCH_NUM);
        assert_same($expected['locations'], $locations, 'Locations with their type:');
        assert_same(0, (int) $pdo->query(
            'SELECT COUNT(*) FROM locations l LEFT JOIN location_types t ON t.id = l.location_type_id WHERE t.id IS NULL'
        )->fetchColumn(), 'Locations without a type:');

        assert_same($expected['l1'], $pdo->query('SELECT name FROM level1_typologies ORDER BY id')->fetchAll(PDO::FETCH_COLUMN), 'L1 typologies:');
        $l2 = $pdo->query(
            'SELECT l1.name, l2.name FROM level2_typologies l2 JOIN level1_typologies l1 ON l1.id = l2.level1_typology_id ORDER BY l2.id'
        )->fetchAll(PDO::FETCH_NUM);
        assert_same($expected['l2'], $l2, 'L2 typologies under their L1:');
        $l3 = $pdo->query(
            'SELECT l1.name, l2.name, l3.name, p.code FROM level3_typologies l3'
            . ' JOIN level2_typologies l2 ON l2.id = l3.level2_typology_id'
            . ' JOIN level1_typologies l1 ON l1.id = l2.level1_typology_id'
            . ' JOIN priorities p ON p.id = l3.default_priority_id ORDER BY l3.id'
        )->fetchAll(PDO::FETCH_NUM);
        assert_same($expected['l3'], $l3, 'L3 typologies with L1/L2 and default priority code:');

        $users = $pdo->query('SELECT username, first_name, last_names FROM users ORDER BY id')->fetchAll(PDO::FETCH_NUM);
        assert_same($expected['users'], $users, 'Technicians:');
        assert_same(
            [['jgarcia', 'Juan', 'García Solo'], ['jmartin', 'Juan', 'Martín Ruiz'], ['pvazquez', 'Pablo', 'Vázquez González'], ['srodriguez', 'Sebastián', 'Rodríguez']],
            $users,
            'Technicians (literal):'
        );
        assert_same('53656261737469C3A16E', $pdo->query("SELECT HEX(first_name) FROM users WHERE username = 'srodriguez'")->fetchColumn(), 'Sebastián stored as UTF-8:');
    },

    'technician passwords are stored as distinct password_hash values (Scenario 3)' => function () use ($fresh, $seedSqlPath, $randomPasswords, $usernames): void {
        $pdo = $fresh();
        $passwords = $randomPasswords();
        Seeder::run($pdo, $seedSqlPath, $passwords);
        $hashes = $pdo->query('SELECT username, password_hash FROM users ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
        assert_true(array_keys($hashes) === $usernames, 'Hashes for the 4 technicians:');
        foreach ($hashes as $username => $hash) {
            $other = $passwords[$usernames[(array_search($username, $usernames, true) + 1) % 4]];
            assert_true($hash !== '!', "{$username} hash is not the placeholder:");
            assert_true(password_get_info($hash)['algo'] !== null, "{$username} hash is a password_hash value:");
            assert_true(password_verify($passwords[$username], $hash), "{$username} own password verifies:");
            assert_true(!password_verify($other, $hash), "{$username} another technician's password does not verify:");
            assert_true(!str_contains($hash, $passwords[$username]), "{$username} hash does not contain the password:");
        }
        assert_true(count(array_unique($hashes)) === 4, 'The 4 hashes are distinct:');
    },

    'username mismatch rolls back and names only the usernames (Scenario 5)' => function () use ($fresh, $seedSqlPath, $randomPasswords, $assertCounts, $baselineCounts): void {
        $pdo = $fresh();
        $passwords = $randomPasswords();
        unset($passwords['srodriguez']);
        $e = assert_throws(fn () => Seeder::run($pdo, $seedSqlPath, $passwords), SeedError::class, 'Missing username:');
        assert_same(
            'config/config.php seed.technician_passwords does not match the seeded technicians: missing srodriguez.',
            $e->getMessage()
        );
        assert_true(!$pdo->inTransaction(), 'Transaction closed:');
        $assertCounts($pdo, $baselineCounts, 'After missing username:');

        $passwords = $randomPasswords();
        $passwords['intruso'] = bin2hex(random_bytes(12));
        $e = assert_throws(fn () => Seeder::run($pdo, $seedSqlPath, $passwords), SeedError::class, 'Extra username:');
        assert_same(
            'config/config.php seed.technician_passwords does not match the seeded technicians: unknown intruso.',
            $e->getMessage()
        );
        foreach ($passwords as $username => $password) {
            assert_true(!str_contains($e->getMessage(), $password), "Password of {$username} not in message:");
        }
        $assertCounts($pdo, $baselineCounts, 'After extra username:');
    },

    'seed refuses a non-empty database without changes and is repeatable after the schema (Scenario 6)' => function () use ($fresh, $seedSqlPath, $schemaPath, $randomPasswords, $assertCounts, $seededCounts, $baselineCounts): void {
        $pdo = $fresh();
        $name = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        Seeder::run($pdo, $seedSqlPath, $randomPasswords());
        $hashesBefore = $pdo->query('SELECT username, password_hash FROM users ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
        $e = assert_throws(fn () => Seeder::run($pdo, $seedSqlPath, $randomPasswords()), SeedError::class, 'Second run:');
        assert_same("database {$name} is not empty. Apply db/schema.sql first (drop-and-create).", $e->getMessage());
        $assertCounts($pdo, $seededCounts, 'After refused second run:');
        $hashesAfter = $pdo->query('SELECT username, password_hash FROM users ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
        assert_true($hashesBefore === $hashesAfter, 'Password hashes unchanged by the refused run:');

        // Any single non-lookup row is enough to refuse.
        test_db_apply_sql_file($pdo, $schemaPath);
        $pdo->exec("INSERT INTO location_types (name) VALUES ('Otro')");
        assert_throws(fn () => Seeder::run($pdo, $seedSqlPath, $randomPasswords()), SeedError::class, 'One location type row:');
        $assertCounts($pdo, ['location_types' => 1] + $baselineCounts, 'After refused run on one row:');

        // Repeatable: schema again, then seed succeeds.
        test_db_apply_sql_file($pdo, $schemaPath);
        Seeder::run($pdo, $seedSqlPath, $randomPasswords());
        $assertCounts($pdo, $seededCounts, 'After schema + seed again:');

        // Leave the database at the baseline schema.
        test_db_apply_sql_file($pdo, $schemaPath);
        $assertCounts($pdo, $baselineCounts, 'Baseline at the end:');
    },
];

return $tests;
