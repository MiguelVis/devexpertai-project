<?php

declare(strict_types=1);

namespace App\Tools;

use App\Catalog\LocationCatalog;
use App\Catalog\TypologyCatalog;
use App\Catalog\UserCatalog;
use stdClass;

/**
 * The read-only catalog tools (feature mcp-read-tools, ADR 0002 sections 2 and 3, and the
 * mcp-work-order-tools repair of 2026-12-06). tools() gives the three prefill catalog tools
 * list_locations, list_typologies and list_assignable_users, all offered to AI Prefill;
 * mcpOnlyTools() gives list_location_types, for MCP clients only (not offered to AI Prefill).
 * Each handler only validates its arguments and calls one App\Catalog method (the single query
 * per concept); no queries here. Argument checks are hand-written (no JSON Schema engine) and
 * their messages never repeat the received values.
 */
final class CatalogTools
{
    public const NO_ARGUMENTS = 'This tool takes no arguments.';
    public const UNKNOWN_TYPOLOGY_ARGUMENT = 'Unknown argument. Allowed arguments: level, parent_id.';
    public const INVALID_LEVEL = '"level" is required and must be the integer 1, 2 or 3.';
    public const INVALID_PARENT_ID = '"parent_id" must be an integer >= 1. Omit it to list every item of the level.';
    public const LEVEL1_WITH_PARENT = 'Level 1 typologies have no parent. Omit "parent_id".';

    /**
     * The tools in their pinned order.
     *
     * @return list<Tool>
     */
    public static function tools(LocationCatalog $locations, TypologyCatalog $typologies, UserCatalog $users): array
    {
        return [
            new Tool(
                'list_locations',
                'Lists every hotel location (rooms and common areas) with its location type, ordered by id.'
                . ' Returns {"locations":[{"id","name","location_type":{"id","name"}}]}.'
                . ' Use a location "id" from this list as the location of a work order; never invent ids.',
                self::noArgumentsSchema(),
                true,
                static function (array $arguments) use ($locations): array {
                    self::requireNoArguments($arguments);
                    return ['locations' => $locations->locations()];
                },
            ),
            new Tool(
                'list_typologies',
                'Lists the maintenance typologies of one level of the three-level tree'
                . ' (level 1 > level 2 > level 3), ordered by id. Pass "level" (1, 2 or 3) and, for levels 2 and 3,'
                . ' optionally "parent_id" (the id of a level 1 or level 2 typology) to get only its children.'
                . ' Without "parent_id", every typology of that level is returned with the ids and names of its'
                . ' ancestors. Level 3 items include the default priority {"code","name"}.'
                . ' Returns {"typologies":[...]}; an unknown or childless parent gives an empty list.'
                . ' A work order needs a level 3 typology: use an "id" from this tool, never invent ids.',
                [
                    'type' => 'object',
                    'properties' => [
                        'level' => ['type' => 'integer', 'enum' => [1, 2, 3]],
                        'parent_id' => ['type' => 'integer', 'minimum' => 1],
                    ],
                    'required' => ['level'],
                    'additionalProperties' => false,
                ],
                true,
                static fn (array $arguments): array => ['typologies' => self::typologies($typologies, $arguments)],
            ),
            new Tool(
                'list_assignable_users',
                'Lists every user who can be assigned a work order (the hotel technicians), ordered by id.'
                . ' Returns {"users":[{"id","first_name","last_names"}]}.'
                . ' Use a user "id" from this list as the assignee of a work order; never invent ids.',
                self::noArgumentsSchema(),
                true,
                static function (array $arguments) use ($users): array {
                    self::requireNoArguments($arguments);
                    return ['users' => $users->assignableUsers()];
                },
            ),
        ];
    }

    /**
     * The catalog tools for MCP clients only (forPrefill false): list_location_types.
     *
     * @return list<Tool>
     */
    public static function mcpOnlyTools(LocationCatalog $locations): array
    {
        return [
            new Tool(
                'list_location_types',
                'Lists every location type (for example rooms, common areas or the hotel itself), ordered by id.'
                . ' Returns {"location_types":[{"id","name"}]}.'
                . ' Use a location type "id" as the "location_type_id" filter of list_work_orders; never invent ids.',
                self::noArgumentsSchema(),
                false,
                static function (array $arguments) use ($locations): array {
                    self::requireNoArguments($arguments);
                    return ['location_types' => $locations->locationTypes()];
                },
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function noArgumentsSchema(): array
    {
        return ['type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false];
    }

    /**
     * @param array<array-key, mixed> $arguments
     */
    private static function requireNoArguments(array $arguments): void
    {
        if ($arguments !== []) {
            throw new ToolArgumentException(self::NO_ARGUMENTS);
        }
    }

    /**
     * Validates list_typologies arguments (in the contract's order) and picks the catalog method.
     *
     * @param array<array-key, mixed> $arguments
     * @return list<array<string, mixed>>
     */
    private static function typologies(TypologyCatalog $catalog, array $arguments): array
    {
        foreach (array_keys($arguments) as $key) {
            // Integer keys (from {"1":...}) are unknown too: strict comparison.
            if (!in_array($key, ['level', 'parent_id'], true)) {
                throw new ToolArgumentException(self::UNKNOWN_TYPOLOGY_ARGUMENT);
            }
        }

        $level = $arguments['level'] ?? null;
        if (!is_int($level) || $level < 1 || $level > 3) {
            throw new ToolArgumentException(self::INVALID_LEVEL);
        }

        $hasParent = array_key_exists('parent_id', $arguments);
        $parentId = $arguments['parent_id'] ?? null;
        if ($hasParent && (!is_int($parentId) || $parentId < 1)) {
            throw new ToolArgumentException(self::INVALID_PARENT_ID);
        }

        if ($level === 1) {
            if ($hasParent) {
                throw new ToolArgumentException(self::LEVEL1_WITH_PARENT);
            }
            return $catalog->level1Typologies();
        }

        /** @var int|null $parentId */
        if ($level === 2) {
            return $hasParent ? $catalog->level2Typologies($parentId) : $catalog->allLevel2Typologies();
        }
        return $hasParent ? $catalog->level3Typologies($parentId) : $catalog->allLevel3Typologies();
    }
}
