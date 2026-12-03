<?php

declare(strict_types=1);

namespace App\Catalog;

use App\Db\Connection;
use Closure;
use PDO;

/**
 * Read-only location catalog (feature api-location-catalog, ADR 0002 section 3).
 *
 * The single place that queries location types and locations. Used by the endpoints
 * get-location-types / get-locations and, later, by the list_locations read tool, which must
 * reuse these methods instead of writing its own query. SELECT only, explicit columns,
 * no I/O, no logging, no static state.
 */
final class LocationCatalog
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
     * Every location type, ordered by id.
     *
     * @return list<array{id: int, name: string}>
     */
    public function locationTypes(): array
    {
        $pdo = ($this->connect)();
        $select = $pdo->query('SELECT id, name FROM location_types ORDER BY id');
        $types = [];
        foreach ($select->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $types[] = ['id' => (int) $row['id'], 'name' => (string) $row['name']];
        }
        return $types;
    }

    /**
     * Every location with its type, ordered by location id.
     *
     * @return list<array{id: int, name: string, location_type: array{id: int, name: string}}>
     */
    public function locations(): array
    {
        $pdo = ($this->connect)();
        $select = $pdo->query(
            'SELECT l.id, l.name, t.id AS location_type_id, t.name AS location_type_name'
            . ' FROM locations l JOIN location_types t ON t.id = l.location_type_id'
            . ' ORDER BY l.id'
        );
        $locations = [];
        foreach ($select->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $locations[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'location_type' => ['id' => (int) $row['location_type_id'], 'name' => (string) $row['location_type_name']],
            ];
        }
        return $locations;
    }
}
