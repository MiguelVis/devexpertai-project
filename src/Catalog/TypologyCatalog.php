<?php

declare(strict_types=1);

namespace App\Catalog;

use App\Db\Connection;
use Closure;
use PDO;

/**
 * Read-only typology catalog (feature api-typology-catalog, ADR 0002 section 3).
 *
 * The single place that queries the typology tree (L1 -> L2 -> L3) and each L3's default
 * priority. Used by the endpoints get-level-1/2/3-typologies and, later, by the list_typologies
 * read tool, which must reuse these methods instead of writing its own query. SELECT only,
 * explicit columns, no I/O, no logging, no static state. Ids are not validated here: any int is
 * bound, and an unknown parent simply yields an empty list. Callers validate their own input.
 */
final class TypologyCatalog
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
     * Every level 1 typology, ordered by id.
     *
     * @return list<array{id: int, name: string}>
     */
    public function level1Typologies(): array
    {
        $pdo = ($this->connect)();
        $select = $pdo->query('SELECT id, name FROM level1_typologies ORDER BY id');
        $typologies = [];
        foreach ($select->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $typologies[] = ['id' => (int) $row['id'], 'name' => (string) $row['name']];
        }
        return $typologies;
    }

    /**
     * The level 2 children of one level 1 typology, ordered by id.
     *
     * @return list<array{id: int, name: string, level1_typology_id: int}>
     */
    public function level2Typologies(int $level1TypologyId): array
    {
        $pdo = ($this->connect)();
        $select = $pdo->prepare(
            'SELECT id, name, level1_typology_id FROM level2_typologies'
            . ' WHERE level1_typology_id = ? ORDER BY id'
        );
        $select->bindValue(1, $level1TypologyId, PDO::PARAM_INT);
        $select->execute();
        $typologies = [];
        foreach ($select->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $typologies[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'level1_typology_id' => (int) $row['level1_typology_id'],
            ];
        }
        return $typologies;
    }

    /**
     * The level 3 children of one level 2 typology with their default priority (code is the
     * internal value, name is display text only), ordered by id.
     *
     * @return list<array{id: int, name: string, level2_typology_id: int, default_priority: array{code: string, name: string}}>
     */
    public function level3Typologies(int $level2TypologyId): array
    {
        $pdo = ($this->connect)();
        $select = $pdo->prepare(
            'SELECT t.id, t.name, t.level2_typology_id,'
            . ' p.code AS default_priority_code, p.name AS default_priority_name'
            . ' FROM level3_typologies t JOIN priorities p ON p.id = t.default_priority_id'
            . ' WHERE t.level2_typology_id = ? ORDER BY t.id'
        );
        $select->bindValue(1, $level2TypologyId, PDO::PARAM_INT);
        $select->execute();
        $typologies = [];
        foreach ($select->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $typologies[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'level2_typology_id' => (int) $row['level2_typology_id'],
                'default_priority' => [
                    'code' => (string) $row['default_priority_code'],
                    'name' => (string) $row['default_priority_name'],
                ],
            ];
        }
        return $typologies;
    }

    /**
     * Every level 2 typology with its level 1 parent's id and name, ordered by id
     * (feature mcp-read-tools: list_typologies level 2 without a parent).
     *
     * @return list<array{id: int, name: string, level1_typology_id: int, level1_typology_name: string}>
     */
    public function allLevel2Typologies(): array
    {
        $pdo = ($this->connect)();
        $select = $pdo->query(
            'SELECT t2.id, t2.name, t1.id AS level1_typology_id, t1.name AS level1_typology_name'
            . ' FROM level2_typologies t2 JOIN level1_typologies t1 ON t1.id = t2.level1_typology_id'
            . ' ORDER BY t2.id'
        );
        $typologies = [];
        foreach ($select->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $typologies[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'level1_typology_id' => (int) $row['level1_typology_id'],
                'level1_typology_name' => (string) $row['level1_typology_name'],
            ];
        }
        return $typologies;
    }

    /**
     * Every level 3 typology with its level 2 and level 1 ancestors (ids and names) and its
     * default priority (code and name from the JOIN), ordered by id
     * (feature mcp-read-tools: list_typologies level 3 without a parent).
     *
     * @return list<array{id: int, name: string, level2_typology_id: int, level2_typology_name: string, level1_typology_id: int, level1_typology_name: string, default_priority: array{code: string, name: string}}>
     */
    public function allLevel3Typologies(): array
    {
        $pdo = ($this->connect)();
        $select = $pdo->query(
            'SELECT t3.id, t3.name, t2.id AS level2_typology_id, t2.name AS level2_typology_name,'
            . ' t1.id AS level1_typology_id, t1.name AS level1_typology_name,'
            . ' p.code AS default_priority_code, p.name AS default_priority_name'
            . ' FROM level3_typologies t3'
            . ' JOIN level2_typologies t2 ON t2.id = t3.level2_typology_id'
            . ' JOIN level1_typologies t1 ON t1.id = t2.level1_typology_id'
            . ' JOIN priorities p ON p.id = t3.default_priority_id'
            . ' ORDER BY t3.id'
        );
        $typologies = [];
        foreach ($select->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $typologies[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'level2_typology_id' => (int) $row['level2_typology_id'],
                'level2_typology_name' => (string) $row['level2_typology_name'],
                'level1_typology_id' => (int) $row['level1_typology_id'],
                'level1_typology_name' => (string) $row['level1_typology_name'],
                'default_priority' => [
                    'code' => (string) $row['default_priority_code'],
                    'name' => (string) $row['default_priority_name'],
                ],
            ];
        }
        return $typologies;
    }

    /**
     * One level 3 typology by id with its parent ids (L2, and L1 via the L2) and its default
     * priority (code is the internal value, name is display text only), or null when unknown.
     *
     * @return array{id: int, name: string, level2_typology_id: int, level1_typology_id: int, default_priority: array{code: string, name: string}}|null
     */
    public function level3Typology(int $id): ?array
    {
        $pdo = ($this->connect)();
        $select = $pdo->prepare(
            'SELECT t.id, t.name, t.level2_typology_id, l2.level1_typology_id,'
            . ' p.code AS default_priority_code, p.name AS default_priority_name'
            . ' FROM level3_typologies t'
            . ' JOIN level2_typologies l2 ON l2.id = t.level2_typology_id'
            . ' JOIN priorities p ON p.id = t.default_priority_id'
            . ' WHERE t.id = ?'
        );
        $select->bindValue(1, $id, PDO::PARAM_INT);
        $select->execute();
        $row = $select->fetch(PDO::FETCH_ASSOC);
        $select->closeCursor();
        if (!is_array($row)) {
            return null;
        }
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'level2_typology_id' => (int) $row['level2_typology_id'],
            'level1_typology_id' => (int) $row['level1_typology_id'],
            'default_priority' => [
                'code' => (string) $row['default_priority_code'],
                'name' => (string) $row['default_priority_name'],
            ],
        ];
    }
}
