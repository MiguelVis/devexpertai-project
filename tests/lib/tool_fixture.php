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
 * Adds the work-order fixture of mcp-work-order-tools on top of tool_fixture_apply(): work orders
 * 101-106 (explicit ids and UTC created_at), the status history of 103 and one auth_tokens row
 * with a random hash. Status and priority ids are looked up by code.
 *
 * @return array{token_hash: string}
 */
function tool_fixture_work_orders(PDO $pdo): array
{
    $statuses = $pdo->query('SELECT code, id FROM statuses')->fetchAll(PDO::FETCH_KEY_PAIR);
    $priorities = $pdo->query('SELECT code, id FROM priorities')->fetchAll(PDO::FETCH_KEY_PAIR);
    $insert = $pdo->prepare(
        'INSERT INTO work_orders (id, created_at, status_id, priority_id, location_id, level3_typology_id, creator_user_id, assignee_user_id, description)'
        . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    foreach (tool_fixture_work_order_rows() as [$id, $createdAt, $status, $priority, $location, $level3, $creator, $assignee, $description]) {
        $insert->execute([$id, $createdAt, $statuses[$status], $priorities[$priority], $location, $level3, $creator, $assignee, $description]);
    }

    $history = $pdo->prepare('INSERT INTO work_order_status_history (id, work_order_id, status_id, changed_at, changed_by_user_id) VALUES (?, ?, ?, ?, ?)');
    // Inserted out of id order; same-second tie between 51 and 52 (lower id first).
    $history->execute([53, 103, $statuses['SOLVING'], '2026-02-02 10:00:00', 8]);
    $history->execute([52, 103, $statuses['ASSIGNED'], '2026-02-01 12:00:00', 3]);
    $history->execute([51, 103, $statuses['PENDING'], '2026-02-01 12:00:00', 3]);

    $tokenHash = hash('sha256', random_bytes(32));
    $pdo->prepare('INSERT INTO auth_tokens (user_id, token_hash, created_at, expires_at) VALUES (3, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL 1 DAY)')
        ->execute([$tokenHash]);

    return ['token_hash' => $tokenHash];
}

/**
 * The work-order fixture rows: [id, created_at, status, priority, location, L3, creator, assignee, description].
 *
 * @return list<array{0: int, 1: string, 2: string, 3: string, 4: int, 5: int, 6: int, 7: int|null, 8: string}>
 */
function tool_fixture_work_order_rows(): array
{
    return [
        [104, '2026-02-01 12:00:00', 'SOLVED', 'HIGH', 4, 25, 8, 8, 'Chispa en el cuadro del almacén'],
        [101, '2026-01-10 08:00:00', 'PENDING', 'HIGH', 3, 30, 3, null, '  Fuga bajo el lavabo, baño Ñ  '],
        [106, '2026-03-01 00:00:00', 'PENDING', 'LOW', 9, 20, 3, null, 'Goteo leve'],
        [102, '2026-01-15 09:30:00', 'ASSIGNED', 'HIGH', 9, 12, 8, 3, 'Cortocircuito en la sala'],
        [103, '2026-02-01 12:00:00', 'SOLVING', 'MEDIUM', 3, 20, 3, 8, 'Goteo del grifo "frío"'],
        [105, '2026-02-28 23:59:59', 'CANCELLED', 'LOW', 3, 30, 8, null, 'Fuga revisada: era condensación'],
    ];
}

/**
 * Adds $count extra PENDING / LOW work orders (ids 201...) at location 3, L3 30, before 2026.
 */
function tool_fixture_extra_work_orders(PDO $pdo, int $count): void
{
    $status = (int) $pdo->query("SELECT id FROM statuses WHERE code = 'PENDING'")->fetchColumn();
    $priority = (int) $pdo->query("SELECT id FROM priorities WHERE code = 'LOW'")->fetchColumn();
    $insert = $pdo->prepare(
        'INSERT INTO work_orders (id, created_at, status_id, priority_id, location_id, level3_typology_id, creator_user_id, assignee_user_id, description)'
        . ' VALUES (?, ?, ?, ?, 3, 30, 8, NULL, ?)'
    );
    for ($i = 1; $i <= $count; $i++) {
        $insert->execute([200 + $i, sprintf('2025-12-%02d 10:00:00', $i), $status, $priority, "Extra {$i}"]);
    }
}

/**
 * The pinned get_work_order payload of work order 103.
 *
 * @return array<string, mixed>
 */
function tool_fixture_work_order_103(): array
{
    $inigo = ['id' => 3, 'first_name' => 'Íñigo', 'last_names' => 'Pérez Ruiz'];
    $zoe = ['id' => 8, 'first_name' => 'Zoe', 'last_names' => ''];
    return ['work_order' => [
        'id' => 103,
        'created_at' => '2026-02-01T12:00:00Z',
        'status' => ['code' => 'SOLVING', 'name' => 'En resolución'],
        'priority' => ['code' => 'MEDIUM', 'name' => 'Media'],
        'location' => ['id' => 3, 'name' => 'Cuarto 1', 'location_type' => ['id' => 5, 'name' => 'Tipo B']],
        'level1_typology' => ['id' => 2, 'name' => 'Alfa'],
        'level2_typology' => ['id' => 4, 'name' => 'Fontanería'],
        'level3_typology' => ['id' => 20, 'name' => 'Goteo'],
        'creator' => $inigo,
        'assignee' => $zoe,
        'description' => 'Goteo del grifo "frío"',
        'status_history' => [
            ['changed_at' => '2026-02-01T12:00:00Z', 'status' => ['code' => 'PENDING', 'name' => 'Pendiente'], 'user' => $inigo],
            ['changed_at' => '2026-02-01T12:00:00Z', 'status' => ['code' => 'ASSIGNED', 'name' => 'Asignado'], 'user' => $inigo],
            ['changed_at' => '2026-02-02T10:00:00Z', 'status' => ['code' => 'SOLVING', 'name' => 'En resolución'], 'user' => $zoe],
        ],
    ]];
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
        // list_location_types (mcp-work-order-tools repair 2026-12-06): ordered by id although inserted 5 then 2.
        'location_types' => ['location_types' => [
            ['id' => 2, 'name' => 'Tipo A'],
            ['id' => 5, 'name' => 'Tipo B'],
        ]],
    ];
}
