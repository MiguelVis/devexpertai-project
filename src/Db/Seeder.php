<?php

declare(strict_types=1);

namespace App\Db;

use PDO;
use Throwable;

/**
 * Loads db/seed.sql and stores each technician's password_hash() (feature db-seed-data).
 * Passwords come only from config seed.technician_passwords. No message, return value or
 * output of this class ever contains a password or a hash.
 */
final class Seeder
{
    public const PLACEHOLDER = 'CHANGE_ME';

    /** Placeholder password_hash written by db/seed.sql (not a valid hash). */
    public const SQL_HASH_PLACEHOLDER = '!';

    /** Every table except the lookup tables statuses and priorities (written only by db/schema.sql). */
    public const DATA_TABLES = [
        'location_types',
        'locations',
        'level1_typologies',
        'level2_typologies',
        'level3_typologies',
        'users',
        'auth_tokens',
        'work_orders',
        'work_order_status_history',
        'ai_prefill_log',
    ];

    /** Tables loaded by db/seed.sql, with the label used in the summary. */
    public const SEEDED_TABLES = [
        'location_types',
        'locations',
        'level1_typologies',
        'level2_typologies',
        'level3_typologies',
        'users',
    ];

    /**
     * Validates config seed.technician_passwords without touching any database.
     *
     * @param array<string, mixed> $config
     * @return array<string, string> username => password
     * @throws SeedError naming only the config key and usernames
     */
    public static function technicianPasswords(array $config): array
    {
        $seed = $config['seed'] ?? null;
        $passwords = is_array($seed) ? ($seed['technician_passwords'] ?? null) : null;
        if (!is_array($passwords) || $passwords === []) {
            throw new SeedError(
                'set seed.technician_passwords in config/config.php (username => password for each technician).'
            );
        }

        $bad = [];
        $result = [];
        foreach ($passwords as $username => $password) {
            $username = (string) $username;
            if (
                !is_string($password)
                || trim($password) === ''
                || trim($password) === self::PLACEHOLDER
                || trim($username) === ''
            ) {
                $bad[] = $username;
                continue;
            }
            $result[$username] = $password;
        }
        if ($bad !== []) {
            throw new SeedError(
                'set a real password in config/config.php seed.technician_passwords for: '
                . implode(', ', $bad) . ' (CHANGE_ME or empty).'
            );
        }
        return $result;
    }

    /**
     * Applies db/seed.sql and stores the technicians' password hashes in one transaction.
     *
     * @param array<string, string> $passwords username => password (from technicianPasswords())
     * @return array<string, int> row count per seeded table
     * @throws SeedError when the database is not empty or the usernames do not match
     */
    public static function run(PDO $pdo, string $seedSqlPath, array $passwords): array
    {
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $sql = @file_get_contents($seedSqlPath);
        if (!is_string($sql) || $sql === '') {
            throw new SeedError("could not read {$seedSqlPath}.");
        }

        foreach (self::DATA_TABLES as $table) {
            if ((int) $pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn() !== 0) {
                $name = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
                throw new SeedError("database {$name} is not empty. Apply db/schema.sql first (drop-and-create).");
            }
        }

        $pdo->beginTransaction();
        try {
            foreach (SqlScript::split($sql) as $statement) {
                $pdo->exec($statement);
            }

            $seeded = $pdo->query('SELECT username FROM users ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
            $seeded = array_map('strval', $seeded);
            $configured = array_map('strval', array_keys($passwords));
            $missing = array_values(array_diff($seeded, $configured));
            $unknown = array_values(array_diff($configured, $seeded));
            if ($missing !== [] || $unknown !== []) {
                $parts = [];
                if ($missing !== []) {
                    $parts[] = 'missing ' . implode(', ', $missing);
                }
                if ($unknown !== []) {
                    $parts[] = 'unknown ' . implode(', ', $unknown);
                }
                throw new SeedError(
                    'config/config.php seed.technician_passwords does not match the seeded technicians: '
                    . implode('; ', $parts) . '.'
                );
            }

            $update = $pdo->prepare('UPDATE users SET password_hash = ? WHERE username = ?');
            foreach ($seeded as $username) {
                $update->execute([password_hash($passwords[$username], PASSWORD_DEFAULT), $username]);
                if ($update->rowCount() !== 1) {
                    throw new SeedError("could not store the password hash of {$username}.");
                }
            }
            $left = $pdo->prepare('SELECT COUNT(*) FROM users WHERE password_hash = ?');
            $left->execute([self::SQL_HASH_PLACEHOLDER]);
            if ((int) $left->fetchColumn() !== 0) {
                throw new SeedError('some technicians still have the placeholder password hash.');
            }

            $counts = [];
            foreach (self::SEEDED_TABLES as $table) {
                $counts[$table] = (int) $pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
            }
            $pdo->commit();
            return $counts;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * One-line summary of run()'s counts (no config values).
     *
     * @param array<string, int> $counts
     */
    public static function summary(string $database, array $counts): string
    {
        return sprintf(
            'Seeded %s: %d location types, %d locations, %d/%d/%d typologies, %d technicians.',
            $database,
            $counts['location_types'] ?? 0,
            $counts['locations'] ?? 0,
            $counts['level1_typologies'] ?? 0,
            $counts['level2_typologies'] ?? 0,
            $counts['level3_typologies'] ?? 0,
            $counts['users'] ?? 0
        );
    }
}
