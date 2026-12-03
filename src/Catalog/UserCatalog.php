<?php

declare(strict_types=1);

namespace App\Catalog;

use App\Db\Connection;
use Closure;
use PDO;

/**
 * Read-only user catalog (feature api-get-users, ADR 0002 section 3).
 *
 * The single place that lists users as possible assignees. Used by the endpoint get-users and,
 * later, by the list_assignable_users read tool, which must reuse assignableUsers() instead of
 * writing its own query. Every user is listed (no filter, no service account). Only id, first
 * name and last names are selected; never login or credential columns. SELECT only, explicit
 * columns, no I/O, no logging, no static state.
 */
final class UserCatalog
{
    /**
     * @param Closure(): PDO $connect called once per method call
     */
    public function __construct(private readonly Closure $connect)
    {
    }

    /**
     * @param array<string, mixed> $config full config array (key db)
     */
    public static function fromConfig(array $config): self
    {
        $db = is_array($config['db'] ?? null) ? $config['db'] : [];
        return new self(static fn (): PDO => Connection::fromConfig($db));
    }

    /**
     * Every user as a possible assignee, ordered by id.
     *
     * @return list<array{id: int, first_name: string, last_names: string}>
     */
    public function assignableUsers(): array
    {
        $pdo = ($this->connect)();
        $select = $pdo->query('SELECT id, first_name, last_names FROM users ORDER BY id');
        $users = [];
        foreach ($select->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $users[] = [
                'id' => (int) $row['id'],
                'first_name' => (string) $row['first_name'],
                'last_names' => (string) $row['last_names'],
            ];
        }
        return $users;
    }
}
