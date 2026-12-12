<?php

declare(strict_types=1);

namespace App\AiPrefill;

use App\Catalog\LocationCatalog;
use App\Catalog\TypologyCatalog;
use App\Catalog\UserCatalog;
use App\Prefill\PrefillAnswer;
use Closure;
use PDO;

/**
 * Checks the ids an AI Prefill answer proposed against the database
 * (feature api-work-order-inference, docs/specs/api-work-order-inference.md, "Validation rules").
 *
 * Every LLM id reaches a response only through here. Reads go through the shared App\Catalog
 * classes (no query of its own). Rules, in order; each blanked value gets exactly one note:
 *
 * 1. location must be a known location;
 * 2. L1 must be a known level 1 typology;
 * 3. L2 must be known, the validated L1 must be set, and the L2 must belong to it;
 * 4. L3 must be known, the validated L2 must be set, and the L3 must belong to it;
 * 5. priority is the validated L3's default priority (null without an L3; never from the model);
 * 6. assignee must be a known user.
 *
 * The hierarchy is checked top-down only: a blanked L1 or L2 blanks the levels below it, and a
 * valid L3 is never used to fill a missing L1 or L2. Notes are fixed Spanish texts that may hold
 * the rejected ids (model output) and never the description. No I/O, no logging, no writes.
 */
final class PrefillValidator
{
    /**
     * @param Closure(): PDO $connect the caller passes a closure returning one shared connection
     */
    public function __construct(private readonly Closure $connect)
    {
    }

    public function validate(PrefillAnswer $answer): ValidatedPrefill
    {
        $typologies = new TypologyCatalog($this->connect);
        $notes = [];

        // 1. Location.
        $location = null;
        if ($answer->locationId !== null) {
            $location = self::findById((new LocationCatalog($this->connect))->locations(), $answer->locationId);
            if ($location === null) {
                $notes[] = 'Localización ' . $answer->locationId . ' no encontrada.';
            }
        }

        // 2. L1.
        $level1 = null;
        if ($answer->level1TypologyId !== null) {
            $level1 = self::findById($typologies->level1Typologies(), $answer->level1TypologyId);
            if ($level1 === null) {
                $notes[] = 'Tipología 1 ' . $answer->level1TypologyId . ' no encontrada.';
            }
        }

        // 3. L2, under the validated L1.
        $level2 = null;
        if ($answer->level2TypologyId !== null) {
            $id = $answer->level2TypologyId;
            $row = self::findById($typologies->allLevel2Typologies(), $id);
            if ($row === null) {
                $notes[] = 'Tipología 2 ' . $id . ' no encontrada.';
            } elseif ($level1 === null) {
                $notes[] = 'Tipología 2 ' . $id . ' descartada: la tipología 1 está vacía.';
            } elseif ($row['level1_typology_id'] !== $level1['id']) {
                $notes[] = 'Tipología 2 ' . $id . ' descartada: no pertenece a la tipología 1 ' . $level1['id'] . '.';
            } else {
                $level2 = ['id' => $row['id'], 'name' => $row['name']];
            }
        }

        // 4. L3, under the validated L2; 5. priority from the validated L3 only.
        $level3 = null;
        $priority = null;
        if ($answer->level3TypologyId !== null) {
            $id = $answer->level3TypologyId;
            $row = $typologies->level3Typology($id);
            if ($row === null) {
                $notes[] = 'Tipología 3 ' . $id . ' no encontrada.';
            } elseif ($level2 === null) {
                $notes[] = 'Tipología 3 ' . $id . ' descartada: la tipología 2 está vacía.';
            } elseif ($row['level2_typology_id'] !== $level2['id']) {
                $notes[] = 'Tipología 3 ' . $id . ' descartada: no pertenece a la tipología 2 ' . $level2['id'] . '.';
            } else {
                $level3 = ['id' => $row['id'], 'name' => $row['name']];
                $priority = ['code' => $row['default_priority']['code'], 'name' => $row['default_priority']['name']];
            }
        }

        // 6. Assignee.
        $assignee = null;
        if ($answer->assigneeUserId !== null) {
            $assignee = self::findById((new UserCatalog($this->connect))->assignableUsers(), $answer->assigneeUserId);
            if ($assignee === null) {
                $notes[] = 'Técnico ' . $answer->assigneeUserId . ' no encontrado.';
            }
        }

        if ($level1 !== null) {
            $level1 = ['id' => $level1['id'], 'name' => $level1['name']];
        }
        if ($assignee !== null) {
            $assignee = ['id' => $assignee['id'], 'first_name' => $assignee['first_name'], 'last_names' => $assignee['last_names']];
        }

        return new ValidatedPrefill($location, $level1, $level2, $level3, $priority, $assignee, $notes);
    }

    /**
     * The row whose id is exactly $id (int comparison with ===), or null.
     *
     * @template T of array{id: int}
     * @param list<T> $rows
     * @return T|null
     */
    private static function findById(array $rows, int $id): ?array
    {
        foreach ($rows as $row) {
            if ($row['id'] === $id) {
                return $row;
            }
        }
        return null;
    }
}
