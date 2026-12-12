<?php

declare(strict_types=1);

namespace App\Catalog;

use App\Db\Connection;
use Closure;
use PDO;

/**
 * Read-only status catalog (feature ui-edit-work-order).
 *
 * The single place that lists the statuses lookup table for the edit hints. SELECT only, explicit
 * columns, no I/O, no logging, no static state. Values and order come from the table.
 */
final class StatusCatalog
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
     * Every status in lifecycle order (sort order ascending).
     *
     * @return list<array{code: string, name: string, is_closed: bool}>
     */
    public function statuses(): array
    {
        $pdo = ($this->connect)();
        $select = $pdo->query('SELECT id, code, name, is_closed FROM statuses ORDER BY sort_order');
        $statuses = [];
        foreach ($select->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $statuses[] = ['code' => (string) $row['code'], 'name' => (string) $row['name'], 'is_closed' => (int) $row['is_closed'] === 1];
        }
        return $statuses;
    }
}
