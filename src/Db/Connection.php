<?php

declare(strict_types=1);

namespace App\Db;

use PDO;
use RuntimeException;

/**
 * Builds the application's PDO connection from the config 'db' section
 * (same DSN and options as db/seed.php). Never includes the password in a message.
 */
final class Connection
{
    /**
     * @param array<string, mixed> $db config 'db' section (host, port, name, user, password)
     */
    public static function fromConfig(array $db): PDO
    {
        $name = $db['name'] ?? null;
        if (!is_string($name) || trim($name) === '') {
            throw new RuntimeException('Config db.name is missing.');
        }
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            (string) ($db['host'] ?? '127.0.0.1'),
            (int) ($db['port'] ?? 3306),
            $name
        );
        return new PDO($dsn, (string) ($db['user'] ?? ''), (string) ($db['password'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }
}
