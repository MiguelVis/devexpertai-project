<?php
// Test-owned catalog fixture for the read tools (feature mcp-read-tools; auto-loaded by
// tests/run.php). Explicit ids, inserted out of id and name order on purpose; never the seed.
// Usernames and password hashes are random per run and only checked with !str_contains.

declare(strict_types=1);

/**
 * Applies db/schema.sql to $pdo and inserts the fixture.
 *
 * @return array{usernames: list<string>, hashes: list<string>}
 */
function tool_fixture_apply(PDO $pdo): array
{
    test_db_apply_sql_file($pdo, APP_ROOT . '/db/schema.sql');

    $pdo->exec("INSERT INTO location_types (id, name) VALUES (5, 'Tipo B')");
    $pdo->exec("INSERT INTO location_types (id, name) VALUES (2, 'Tipo A')");
    $pdo->exec("INSERT INTO locations (id, name, location_type_id) VALUES (9, 'Sala Z', 2)");
    $pdo->exec("INSERT INTO locations (id, name, location_type_id) VALUES (3, 'Cuarto 1', 5)");
    $pdo->exec("INSERT INTO locations (id, name, location_type_id) VALUES (4, 'Almacén Ñ', 2)");
    $pdo->exec("INSERT INTO level1_typologies (id, name) VALUES (7, 'Zeta')");
    $pdo->exec("INSERT INTO level1_typologies (id, name) VALUES (2, 'Alfa')");
    $pdo->exec("INSERT INTO level2_typologies (id, level1_typology_id, name) VALUES (11, 7, 'Eléctrica')");
    $pdo->exec("INSERT INTO level2_typologies (id, level1_typology_id, name) VALUES (4, 2, 'Fontanería')");
    $pdo->exec("INSERT INTO level2_typologies (id, level1_typology_id, name) VALUES (6, 2, 'Vacía')");
    $pdo->exec("INSERT INTO level3_typologies (id, level2_typology_id, name, default_priority_id) VALUES (30, 4, 'Fuga', 3)");
    $pdo->exec("INSERT INTO level3_typologies (id, level2_typology_id, name, default_priority_id) VALUES (12, 11, 'Corto', 1)");
    $pdo->exec("INSERT INTO level3_typologies (id, level2_typology_id, name, default_priority_id) VALUES (20, 4, 'Goteo', 2)");
    $pdo->exec("INSERT INTO level3_typologies (id, level2_typology_id, name, default_priority_id) VALUES (25, 11, 'Chispa', 3)");

    $usernames = [];
    $hashes = [];
    $insert = $pdo->prepare('INSERT INTO users (id, username, password_hash, first_name, last_names) VALUES (?, ?, ?, ?, ?)');
    foreach ([[8, 'Zoe', ''], [3, 'Íñigo', 'Pérez Ruiz']] as [$id, $firstName, $lastNames]) {
        $username = 'fx' . bin2hex(random_bytes(6));
        $hash = password_hash(bin2hex(random_bytes(12)), PASSWORD_DEFAULT);
        $insert->execute([$id, $username, $hash, $firstName, $lastNames]);
        $usernames[] = $username;
        $hashes[] = $hash;
    }

    return ['usernames' => $usernames, 'hashes' => $hashes];
}

/**
 * Expected tool payloads for the fixture, keyed by a short label.
 *
 * @return array<string, array<string, mixed>>
 */
function tool_fixture_expected(): array
{
    $low = ['code' => 'LOW', 'name' => 'Baja'];
    $medium = ['code' => 'MEDIUM', 'name' => 'Media'];
    $high = ['code' => 'HIGH', 'name' => 'Alta'];
    return [
        'locations' => ['locations' => [
            ['id' => 3, 'name' => 'Cuarto 1', 'location_type' => ['id' => 5, 'name' => 'Tipo B']],
            ['id' => 4, 'name' => 'Almacén Ñ', 'location_type' => ['id' => 2, 'name' => 'Tipo A']],
            ['id' => 9, 'name' => 'Sala Z', 'location_type' => ['id' => 2, 'name' => 'Tipo A']],
        ]],
        'level1' => ['typologies' => [
            ['id' => 2, 'name' => 'Alfa'],
            ['id' => 7, 'name' => 'Zeta'],
        ]],
        'level2_all' => ['typologies' => [
            ['id' => 4, 'name' => 'Fontanería', 'level1_typology_id' => 2, 'level1_typology_name' => 'Alfa'],
            ['id' => 6, 'name' => 'Vacía', 'level1_typology_id' => 2, 'level1_typology_name' => 'Alfa'],
            ['id' => 11, 'name' => 'Eléctrica', 'level1_typology_id' => 7, 'level1_typology_name' => 'Zeta'],
        ]],
        'level2_of_2' => ['typologies' => [
            ['id' => 4, 'name' => 'Fontanería', 'level1_typology_id' => 2],
            ['id' => 6, 'name' => 'Vacía', 'level1_typology_id' => 2],
        ]],
        'level2_of_7' => ['typologies' => [
            ['id' => 11, 'name' => 'Eléctrica', 'level1_typology_id' => 7],
        ]],
        'level3_all' => ['typologies' => [
            ['id' => 12, 'name' => 'Corto', 'level2_typology_id' => 11, 'level2_typology_name' => 'Eléctrica', 'level1_typology_id' => 7, 'level1_typology_name' => 'Zeta', 'default_priority' => $low],
            ['id' => 20, 'name' => 'Goteo', 'level2_typology_id' => 4, 'level2_typology_name' => 'Fontanería', 'level1_typology_id' => 2, 'level1_typology_name' => 'Alfa', 'default_priority' => $medium],
            ['id' => 25, 'name' => 'Chispa', 'level2_typology_id' => 11, 'level2_typology_name' => 'Eléctrica', 'level1_typology_id' => 7, 'level1_typology_name' => 'Zeta', 'default_priority' => $high],
            ['id' => 30, 'name' => 'Fuga', 'level2_typology_id' => 4, 'level2_typology_name' => 'Fontanería', 'level1_typology_id' => 2, 'level1_typology_name' => 'Alfa', 'default_priority' => $high],
        ]],
        'level3_of_4' => ['typologies' => [
            ['id' => 20, 'name' => 'Goteo', 'level2_typology_id' => 4, 'default_priority' => $medium],
            ['id' => 30, 'name' => 'Fuga', 'level2_typology_id' => 4, 'default_priority' => $high],
        ]],
        'level3_of_11' => ['typologies' => [
            ['id' => 12, 'name' => 'Corto', 'level2_typology_id' => 11, 'default_priority' => $low],
            ['id' => 25, 'name' => 'Chispa', 'level2_typology_id' => 11, 'default_priority' => $high],
        ]],
        'empty' => ['typologies' => []],
        'users' => ['users' => [
            ['id' => 3, 'first_name' => 'Íñigo', 'last_names' => 'Pérez Ruiz'],
            ['id' => 8, 'first_name' => 'Zoe', 'last_names' => ''],
        ]],
    ];
}
