<?php
// Connection-free tests for the db/seed.sql format and content rules (feature db-seed-data).

declare(strict_types=1);

$seedPath = APP_ROOT . '/db/seed.sql';

$readSeed = static function () use ($seedPath): string {
    $sql = file_get_contents($seedPath);
    assert_true(is_string($sql) && $sql !== '', 'seed.sql readable:');
    return $sql;
};

return [
    'db/seed.sql is UTF-8 without BOM, names no database and follows the splittable format' => function () use ($readSeed): void {
        $sql = $readSeed();
        assert_true(!str_starts_with($sql, "\xEF\xBB\xBF"), 'No UTF-8 BOM:');
        assert_same(1, preg_match('//u', $sql), 'Valid UTF-8:');
        assert_same(0, preg_match('/\b(CREATE|DROP)\s+DATABASE\b/i', $sql), 'No CREATE/DROP DATABASE anywhere:');
        $code = implode("\n", test_db_split_sql($sql));
        foreach (['/^\s*USE\s/im', '/\bDELIMITER\b/i', '/\bSCHEMA\b/i'] as $pattern) {
            assert_same(0, preg_match($pattern, $code), "Forbidden pattern {$pattern}:");
        }
        foreach (preg_split('/\R/', $sql) ?: [] as $n => $line) {
            $trimmed = trim($line);
            if (str_starts_with($trimmed, '--')) {
                assert_true(!str_contains($trimmed, ';'), 'Semicolon in comment on line ' . ($n + 1) . ':');
            } elseif (str_contains($trimmed, ';')) {
                assert_true(str_ends_with($trimmed, ';') && substr_count($trimmed, ';') === 1, 'Semicolon not at line end on line ' . ($n + 1) . ':');
            }
        }
    },

    'db/seed.sql has only SET NAMES and one INSERT per seeded table, in FK order' => function () use ($readSeed): void {
        $statements = test_db_split_sql($readSeed());
        assert_same('SET NAMES utf8mb4', $statements[0] ?? null, 'First statement:');
        $tables = [];
        foreach (array_slice($statements, 1) as $statement) {
            assert_same(1, preg_match('/^INSERT INTO ([a-z0-9_]+) \(/', $statement, $m), 'Statement is an INSERT INTO <table> (:');
            $tables[] = $m[1];
            // Only INSERT ... VALUES: no other DML or DDL keyword inside the statement.
            assert_same(0, preg_match('/\b(UPDATE|DELETE|REPLACE|CREATE|ALTER|DROP|TRUNCATE|SELECT)\b/i', $statement), "Forbidden keyword in INSERT INTO {$m[1]}:");
        }
        assert_same(
            ['location_types', 'locations', 'level1_typologies', 'level2_typologies', 'level3_typologies', 'users'],
            $tables,
            'INSERT tables:'
        );
        assert_same(0, preg_match('/\b(statuses|priorities)\b/i', implode("\n", $statements)), 'No write to statuses or priorities:');
    },

    'db/seed.sql holds no password hash and every technician has the placeholder' => function () use ($readSeed): void {
        $sql = $readSeed();
        // Markers built by concatenation so a repo-wide grep for hash prefixes finds no false hit here.
        foreach (['$2' . 'y$', '$2' . 'a$', '$2' . 'b$', '$' . 'argon2'] as $marker) {
            assert_true(!str_contains($sql, $marker), "No {$marker} substring:");
        }
        $users = array_values(array_filter(test_db_split_sql($sql), fn (string $s): bool => str_starts_with($s, 'INSERT INTO users ')));
        assert_same(1, count($users), 'users INSERT count:');
        assert_same(4, preg_match_all("/^\s*\(\d+, '[a-z]+', '([^']*)', /m", $users[0], $m), 'users row count:');
        assert_same(['!', '!', '!', '!'], $m[1], 'users password_hash values:');
    },

    'db/seed.php lives outside the web root' => function (): void {
        assert_true(is_file(APP_ROOT . '/db/seed.php'), 'db/seed.php exists:');
        assert_true(!is_file(APP_ROOT . '/public/seed.php') && !is_file(APP_ROOT . '/public/db/seed.php'), 'No seed runner under public/:');
    },
];
