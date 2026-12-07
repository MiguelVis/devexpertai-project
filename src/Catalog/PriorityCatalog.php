<?php

declare(strict_types=1);

namespace App\Catalog;

use App\Db\Connection;
use Closure;
use PDO;

/**
 * Read-only priority catalog (feature api-get-priorities).
 *
 * The single place that queries the priorities lookup table. Used by the endpoint
 * get-priorities. SELECT only, explicit columns, no I/O, no logging, no static state.
 * Values and order come from the table, never from the code.
 */
final class PriorityCatalog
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
     * Every priority, most urgent first (sort order descending).
     *
     * @return list<array{code: string, name: string}>
     */
    public function priorities(): array
    {
        $pdo = ($this->connect)();
        $select = $pdo->query('SELECT code, name FROM priorities ORDER BY sort_order DESC');
        $priorities = [];
        foreach ($select->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $priorities[] = ['code' => (string) $row['code'], 'name' => (string) $row['name']];
        }
        return $priorities;
    }
}
