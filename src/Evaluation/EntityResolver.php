<?php

declare(strict_types=1);

namespace App\Evaluation;

use App\Auth\AuthenticatedUser;
use App\Catalog\LocationCatalog;
use App\Catalog\TypologyCatalog;
use App\Catalog\UserCatalog;

/**
 * Maps the names of the evaluation set to the ids of the current database, and checks ids
 * independently of the validator (feature ai-evaluation-set, docs/specs/ai-evaluation-set.md).
 *
 * Built once from the three read catalogs (no SQL of its own): location by name, level 1 by name,
 * level 2 by (level 1, name), level 3 by (level 2, name), technician by "<first name> <last names>".
 * Names survive re-seeding; a rename or a missing entity is reported by problems().
 */
final class EntityResolver
{
    /**
     * @param array<string, int> $locationByName
     * @param array<int, string> $locationNames
     * @param array<string, int> $level1ByName
     * @param array<int, string> $level1Names
     * @param array<string, int> $level2ByKey      "<level1 id>|<name>" => id
     * @param array<int, array{name: string, level1: int}> $level2ById
     * @param array<string, int> $level3ByKey      "<level2 id>|<name>" => id
     * @param array<int, array{name: string, level2: int, priority: string}> $level3ById
     * @param array<string, int> $userByName
     * @param array<int, string> $userNames
     * @param array<int, array{0: string, 1: string}> $userParts id => [first name, last names]
     */
    private function __construct(
        private readonly array $locationByName,
        private readonly array $locationNames,
        private readonly array $level1ByName,
        private readonly array $level1Names,
        private readonly array $level2ByKey,
        private readonly array $level2ById,
        private readonly array $level3ByKey,
        private readonly array $level3ById,
        private readonly array $userByName,
        private readonly array $userNames,
        private readonly array $userParts,
    ) {
    }

    /**
     * One call to each catalog.
     */
    public static function fromCatalogs(LocationCatalog $locations, TypologyCatalog $typologies, UserCatalog $users): self
    {
        return self::fromData(
            $locations->locations(),
            $typologies->level1Typologies(),
            $typologies->allLevel2Typologies(),
            $typologies->allLevel3Typologies(),
            $users->assignableUsers(),
        );
    }

    /**
     * From the catalog result shapes (pure; used by fromCatalogs() and by tests).
     *
     * @param list<array{id: int, name: string}> $locations
     * @param list<array{id: int, name: string}> $level1
     * @param list<array{id: int, name: string, level1_typology_id: int}> $level2
     * @param list<array{id: int, name: string, level2_typology_id: int, default_priority: array{code: string}}> $level3
     * @param list<array{id: int, first_name: string, last_names: string}> $users
     */
    public static function fromData(array $locations, array $level1, array $level2, array $level3, array $users): self
    {
        $locationByName = [];
        $locationNames = [];
        foreach ($locations as $row) {
            $locationByName[$row['name']] = $row['id'];
            $locationNames[$row['id']] = $row['name'];
        }
        $level1ByName = [];
        $level1Names = [];
        foreach ($level1 as $row) {
            $level1ByName[$row['name']] = $row['id'];
            $level1Names[$row['id']] = $row['name'];
        }
        $level2ByKey = [];
        $level2ById = [];
        foreach ($level2 as $row) {
            $level2ByKey[$row['level1_typology_id'] . '|' . $row['name']] = $row['id'];
            $level2ById[$row['id']] = ['name' => $row['name'], 'level1' => $row['level1_typology_id']];
        }
        $level3ByKey = [];
        $level3ById = [];
        foreach ($level3 as $row) {
            $level3ByKey[$row['level2_typology_id'] . '|' . $row['name']] = $row['id'];
            $level3ById[$row['id']] = [
                'name' => $row['name'],
                'level2' => $row['level2_typology_id'],
                'priority' => $row['default_priority']['code'],
            ];
        }
        $userByName = [];
        $userNames = [];
        $userParts = [];
        foreach ($users as $row) {
            $name = self::userName($row['first_name'], $row['last_names']);
            $userByName[$name] = $row['id'];
            $userNames[$row['id']] = $name;
            $userParts[$row['id']] = [$row['first_name'], $row['last_names']];
        }
        return new self(
            $locationByName,
            $locationNames,
            $level1ByName,
            $level1Names,
            $level2ByKey,
            $level2ById,
            $level3ByKey,
            $level3ById,
            $userByName,
            $userNames,
            $userParts,
        );
    }

    /**
     * Unresolved references, one line each ("e09: location "421""), in sample order.
     * Empty when every reference of every sample resolves.
     *
     * @param list<array{id: string, creator: string, expected: array<string, ?string>}> $samples
     * @return list<string>
     */
    public function problems(array $samples): array
    {
        $problems = [];
        foreach ($samples as $sample) {
            $resolved = $this->lookup($sample);
            foreach ($resolved['problems'] as $problem) {
                $problems[] = $sample['id'] . ': ' . $problem;
            }
        }
        return $problems;
    }

    /**
     * @param array{id: string, tags: list<string>, creator: string, description: string, expected: array<string, ?string>} $sample
     * @throws EvaluationException when a reference does not resolve (see problems())
     */
    public function resolve(array $sample): ResolvedSample
    {
        $lookup = $this->lookup($sample);
        if ($lookup['problems'] !== []) {
            throw new EvaluationException($sample['id'] . ': ' . implode('; ', $lookup['problems']));
        }
        /** @var AuthenticatedUser $creator */
        $creator = $lookup['creator'];
        return new ResolvedSample($sample['id'], $sample['tags'], $sample['description'], $creator, $lookup['expected']);
    }

    /**
     * Ids in a returned prefill (the endpoint's six-key response shape) that fail the check
     * against the catalogs: unknown location, level, assignee, a level that does not chain to the
     * level above, or a priority that is not the level 3 default.
     *
     * @param array<string, mixed> $prefill
     */
    public function returnedInvalidIds(array $prefill): int
    {
        $invalid = 0;
        $locationId = self::idOf($prefill['location'] ?? null);
        if ($locationId !== null && !isset($this->locationNames[$locationId])) {
            $invalid++;
        }
        $level1Id = self::idOf($prefill['level1_typology'] ?? null);
        if ($level1Id !== null && !isset($this->level1Names[$level1Id])) {
            $invalid++;
        }
        $level2Id = self::idOf($prefill['level2_typology'] ?? null);
        $level2 = $level2Id === null ? null : ($this->level2ById[$level2Id] ?? null);
        if ($level2Id !== null && ($level2 === null || $level2['level1'] !== $level1Id)) {
            $invalid++;
        }
        $level3Id = self::idOf($prefill['level3_typology'] ?? null);
        $level3 = $level3Id === null ? null : ($this->level3ById[$level3Id] ?? null);
        if ($level3Id !== null && ($level3 === null || $level3['level2'] !== $level2Id)) {
            $invalid++;
        }
        $priority = $prefill['priority'] ?? null;
        if ($priority !== null) {
            $code = is_array($priority) ? ($priority['code'] ?? null) : null;
            if ($level3 === null || $code !== $level3['priority']) {
                $invalid++;
            }
        }
        $assigneeId = self::idOf($prefill['assignee'] ?? null);
        if ($assigneeId !== null && !isset($this->userNames[$assigneeId])) {
            $invalid++;
        }
        return $invalid;
    }

    /**
     * The display label of a field value: the entity name, or the priority code. An id that is
     * not in the catalogs is shown as "#<id>". null stays null.
     */
    public function label(string $field, int|string|null $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if ($field === 'priority') {
            return (string) $value;
        }
        $id = (int) $value;
        $name = match ($field) {
            'location' => $this->locationNames[$id] ?? null,
            'level1' => $this->level1Names[$id] ?? null,
            'level2' => $this->level2ById[$id]['name'] ?? null,
            'level3' => $this->level3ById[$id]['name'] ?? null,
            'assignee' => $this->userNames[$id] ?? null,
            default => null,
        };
        return $name ?? '#' . $id;
    }

    /**
     * @param array{id: string, creator: string, expected: array<string, ?string>} $sample
     * @return array{problems: list<string>, creator: ?AuthenticatedUser, expected: array<string, int|string|null>}
     */
    private function lookup(array $sample): array
    {
        $problems = [];
        $expected = array_fill_keys(EvaluationSet::FIELDS, null);
        $names = $sample['expected'];

        $creator = null;
        $creatorId = $this->userByName[$sample['creator']] ?? null;
        if ($creatorId === null) {
            $problems[] = 'creator "' . $sample['creator'] . '"';
        } else {
            [$first, $last] = $this->userParts[$creatorId];
            $creator = new AuthenticatedUser($creatorId, $first, $last);
        }

        if ($names['location'] !== null) {
            $expected['location'] = $this->locationByName[$names['location']] ?? null;
            if ($expected['location'] === null) {
                $problems[] = 'location "' . $names['location'] . '"';
            }
        }

        $level1Id = null;
        if ($names['level1'] !== null) {
            $level1Id = $this->level1ByName[$names['level1']] ?? null;
            if ($level1Id === null) {
                $problems[] = 'level1 "' . $names['level1'] . '"';
            }
            $expected['level1'] = $level1Id;
        }
        $level2Id = null;
        if ($names['level2'] !== null) {
            $level2Id = $level1Id === null ? null : ($this->level2ByKey[$level1Id . '|' . $names['level2']] ?? null);
            if ($level2Id === null) {
                $problems[] = 'level2 "' . $names['level2'] . '"';
            }
            $expected['level2'] = $level2Id;
        }
        if ($names['level3'] !== null) {
            $level3Id = $level2Id === null ? null : ($this->level3ByKey[$level2Id . '|' . $names['level3']] ?? null);
            if ($level3Id === null) {
                $problems[] = 'level3 "' . $names['level3'] . '"';
            } elseif ($this->level3ById[$level3Id]['priority'] !== $names['priority']) {
                $problems[] = 'priority "' . (string) $names['priority'] . '" is not the default of level3 "' . $names['level3'] . '"';
            }
            $expected['level3'] = $level3Id;
        }
        $expected['priority'] = $names['priority'];

        if ($names['assignee'] !== null) {
            $expected['assignee'] = $this->userByName[$names['assignee']] ?? null;
            if ($expected['assignee'] === null) {
                $problems[] = 'assignee "' . $names['assignee'] . '"';
            }
        }

        return ['problems' => $problems, 'creator' => $creator, 'expected' => $expected];
    }

    private static function userName(string $firstName, string $lastNames): string
    {
        return trim($firstName . ' ' . $lastNames);
    }

    private static function idOf(mixed $entity): ?int
    {
        return is_array($entity) && is_int($entity['id'] ?? null) ? $entity['id'] : null;
    }
}
