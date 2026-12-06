<?php

declare(strict_types=1);

namespace App\Tools;

use App\Catalog\WorkOrderCatalog;
use App\Catalog\WorkOrderListCriteria;

/**
 * The two read-only work-order tools for MCP clients (feature mcp-work-order-tools, ADR 0002 and
 * its 2026-12-03 amendment): list_work_orders and get_work_order. Neither is offered to AI Prefill
 * (forPrefill false). Each handler only validates its arguments and calls one WorkOrderCatalog
 * method (the single query per concept); no queries here. Argument checks are hand-written (no
 * JSON Schema engine), run in a fixed order (first failure wins) and their messages never repeat
 * the received values.
 *
 * STATUS_CODES / PRIORITY_CODES are copies of the codes of the lookup tables statuses / priorities
 * in sort_order, kept equal to db/schema.sql and the live tables by tests. They are constants
 * because tools/list must not open a connection.
 */
final class WorkOrderTools
{
    /** @var list<string> */
    public const STATUS_CODES = ['PENDING', 'ASSIGNED', 'SOLVING', 'SOLVED', 'CANCELLED'];

    /** @var list<string> */
    public const PRIORITY_CODES = ['LOW', 'MEDIUM', 'HIGH'];

    /** @var list<string> id filters of list_work_orders, in contract order */
    public const ID_ARGUMENTS = [
        'location_id', 'location_type_id', 'level1_typology_id', 'level2_typology_id', 'level3_typology_id',
        'assignee_user_id', 'creator_user_id',
    ];

    /** @var list<string> every list_work_orders argument, in contract (and schema) order */
    public const LIST_ARGUMENTS = [
        'status', 'priority', 'open_only',
        'location_id', 'location_type_id', 'level1_typology_id', 'level2_typology_id', 'level3_typology_id',
        'assignee_user_id', 'creator_user_id', 'created_from', 'created_to', 'limit', 'offset',
    ];

    public const DEFAULT_LIMIT = 20;
    public const MAX_LIMIT = 100;

    public const DATE_PATTERN = '^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}:\d{2}Z)?$';

    public const UNKNOWN_LIST_ARGUMENT = 'Unknown argument. Allowed arguments: status, priority, open_only, location_id,'
        . ' location_type_id, level1_typology_id, level2_typology_id, level3_typology_id, assignee_user_id,'
        . ' creator_user_id, created_from, created_to, limit, offset.';
    public const INVALID_OPEN_ONLY = '"open_only" must be true or false.';
    /** sprintf template; %s is the argument name (never the received value). */
    public const INVALID_ID_TEMPLATE = '"%s" must be an integer >= 1. Omit it to skip this filter.';
    /** sprintf template; %s is the argument name (never the received value). */
    public const INVALID_DATE_TEMPLATE = '"%s" must be a UTC date YYYY-MM-DD or date-time YYYY-MM-DDTHH:MM:SSZ.';
    public const DATES_REVERSED = '"created_from" must not be later than "created_to".';
    public const INVALID_LIMIT = '"limit" must be an integer from 1 to 100 (default 20).';
    public const INVALID_OFFSET = '"offset" must be an integer >= 0 (default 0).';

    public const UNKNOWN_DETAIL_ARGUMENT = 'Unknown argument. Allowed arguments: id.';
    public const INVALID_WORK_ORDER_ID = '"id" is required and must be an integer >= 1.';
    public const WORK_ORDER_NOT_FOUND = 'No work order has this id. Use list_work_orders to find work order ids.';

    /**
     * The tools in their pinned order.
     *
     * @return list<Tool>
     */
    public static function tools(WorkOrderCatalog $catalog): array
    {
        return [
            new Tool(
                'list_work_orders',
                'Lists hotel work orders, newest first (created_at, then id, both descending).'
                . ' Every filter is optional; the filters given are combined with AND.'
                . ' "status" takes one status code (' . implode(', ', self::STATUS_CODES) . ')'
                . ' and "priority" one priority code (' . implode(', ', self::PRIORITY_CODES) . ').'
                . ' "open_only": true keeps only work orders whose status is not closed.'
                . ' Take location_type_id from list_location_types, and the location_id,'
                . ' level1/level2/level3_typology_id, assignee_user_id and creator_user_id values from the "id" fields'
                . ' of list_locations, list_typologies and list_assignable_users; never invent ids. "created_from" and "created_to" are inclusive UTC bounds:'
                . ' a date YYYY-MM-DD (the whole day) or a date-time YYYY-MM-DDTHH:MM:SSZ.'
                . ' Results come in pages: "limit" (1 to 100, default 20) and "offset" (default 0);'
                . ' read "total" (every match) and "has_more" to fetch the next page.'
                . ' Returns {"work_orders":[{"id","created_at","status","priority","location","level1_typology",'
                . '"level2_typology","level3_typology","creator","assignee","description"}],"total","limit","offset","has_more"}.'
                . ' Descriptions are returned as written. Use a work order "id" with get_work_order for its status history.',
                self::listSchema(),
                false,
                static fn (array $arguments): array => self::listWorkOrders($catalog, $arguments),
            ),
            new Tool(
                'get_work_order',
                'Returns one work order in full: the list_work_orders item fields plus "status_history", every status'
                . ' it entered, oldest first, as {"changed_at","status":{"code","name"},"user":{"id","first_name","last_names"}}.'
                . ' Pass the work order "id" from list_work_orders; never invent ids. An unknown id is a tool error.'
                . ' Returns {"work_order":{...}}.',
                [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Work order id from list_work_orders.'],
                    ],
                    'required' => ['id'],
                    'additionalProperties' => false,
                ],
                false,
                static fn (array $arguments): array => self::getWorkOrder($catalog, $arguments),
            ),
        ];
    }

    /** Argument error for a status that is not one of STATUS_CODES. */
    public static function invalidStatusMessage(): string
    {
        return '"status" must be one of: ' . implode(', ', self::STATUS_CODES) . '. Omit it to list every status.';
    }

    /** Argument error for a priority that is not one of PRIORITY_CODES. */
    public static function invalidPriorityMessage(): string
    {
        return '"priority" must be one of: ' . implode(', ', self::PRIORITY_CODES) . '. Omit it to list every priority.';
    }

    /**
     * @return array<string, mixed>
     */
    private static function listSchema(): array
    {
        $id = static fn (string $description): array => ['type' => 'integer', 'minimum' => 1, 'description' => $description];
        $date = static fn (string $description): array => ['type' => 'string', 'pattern' => self::DATE_PATTERN, 'description' => $description];
        return [
            'type' => 'object',
            'properties' => [
                'status' => ['type' => 'string', 'enum' => self::STATUS_CODES, 'description' => 'Only work orders with this status code.'],
                'priority' => ['type' => 'string', 'enum' => self::PRIORITY_CODES, 'description' => 'Only work orders with this priority code.'],
                'open_only' => ['type' => 'boolean', 'description' => 'true: only work orders whose status is not closed. false: no filter.'],
                'location_id' => $id('Only work orders at this location (id from list_locations).'),
                'location_type_id' => $id('Only work orders at locations of this type (id from list_location_types).'),
                'level1_typology_id' => $id('Only work orders under this level 1 typology (id from list_typologies).'),
                'level2_typology_id' => $id('Only work orders under this level 2 typology (id from list_typologies).'),
                'level3_typology_id' => $id('Only work orders with this level 3 typology (id from list_typologies).'),
                'assignee_user_id' => $id('Only work orders assigned to this user (id from list_assignable_users).'),
                'creator_user_id' => $id('Only work orders opened by this user (id from list_assignable_users).'),
                'created_from' => $date('Only work orders with created_at at or after this UTC date (00:00:00) or date-time.'),
                'created_to' => $date('Only work orders with created_at at or before this UTC date (23:59:59) or date-time.'),
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT, 'default' => self::DEFAULT_LIMIT, 'description' => 'Page size.'],
                'offset' => ['type' => 'integer', 'minimum' => 0, 'default' => 0, 'description' => 'Number of matching work orders to skip.'],
            ],
            'additionalProperties' => false,
        ];
    }

    /**
     * Validates list_work_orders arguments (in the contract's order) and reads one page.
     *
     * @param array<array-key, mixed> $arguments
     * @return array<string, mixed>
     */
    private static function listWorkOrders(WorkOrderCatalog $catalog, array $arguments): array
    {
        foreach (array_keys($arguments) as $key) {
            // Integer keys (from {"1":...}) are unknown too: strict comparison.
            if (!in_array($key, self::LIST_ARGUMENTS, true)) {
                throw new ToolArgumentException(self::UNKNOWN_LIST_ARGUMENT);
            }
        }

        if (array_key_exists('status', $arguments) && !in_array($arguments['status'], self::STATUS_CODES, true)) {
            throw new ToolArgumentException(self::invalidStatusMessage());
        }
        if (array_key_exists('priority', $arguments) && !in_array($arguments['priority'], self::PRIORITY_CODES, true)) {
            throw new ToolArgumentException(self::invalidPriorityMessage());
        }
        if (array_key_exists('open_only', $arguments) && !is_bool($arguments['open_only'])) {
            throw new ToolArgumentException(self::INVALID_OPEN_ONLY);
        }

        $ids = [];
        foreach (self::ID_ARGUMENTS as $key) {
            if (!array_key_exists($key, $arguments)) {
                $ids[$key] = null;
                continue;
            }
            $value = $arguments[$key];
            if (!is_int($value) || $value < 1) {
                throw new ToolArgumentException(sprintf(self::INVALID_ID_TEMPLATE, $key));
            }
            $ids[$key] = $value;
        }

        $createdFrom = self::utcBound($arguments, 'created_from', '00:00:00');
        $createdTo = self::utcBound($arguments, 'created_to', '23:59:59');
        if ($createdFrom !== null && $createdTo !== null && strcmp($createdFrom, $createdTo) > 0) {
            throw new ToolArgumentException(self::DATES_REVERSED);
        }

        $limit = self::DEFAULT_LIMIT;
        if (array_key_exists('limit', $arguments)) {
            $limit = $arguments['limit'];
            if (!is_int($limit) || $limit < 1 || $limit > self::MAX_LIMIT) {
                throw new ToolArgumentException(self::INVALID_LIMIT);
            }
        }
        $offset = 0;
        if (array_key_exists('offset', $arguments)) {
            $offset = $arguments['offset'];
            if (!is_int($offset) || $offset < 0) {
                throw new ToolArgumentException(self::INVALID_OFFSET);
            }
        }

        $criteria = new WorkOrderListCriteria(
            statusCode: $arguments['status'] ?? null,
            priorityCode: $arguments['priority'] ?? null,
            openOnly: ($arguments['open_only'] ?? false) === true,
            locationId: $ids['location_id'],
            locationTypeId: $ids['location_type_id'],
            level1TypologyId: $ids['level1_typology_id'],
            level2TypologyId: $ids['level2_typology_id'],
            level3TypologyId: $ids['level3_typology_id'],
            assigneeUserId: $ids['assignee_user_id'],
            creatorUserId: $ids['creator_user_id'],
            createdFrom: $createdFrom,
            createdTo: $createdTo,
        );
        $page = $catalog->workOrderPage($criteria, $limit, $offset);

        return [
            'work_orders' => $page['work_orders'],
            'total' => $page['total'],
            'limit' => $limit,
            'offset' => $offset,
            'has_more' => $offset + count($page['work_orders']) < $page['total'],
        ];
    }

    /**
     * The created_from / created_to argument as "YYYY-MM-DD HH:MM:SS" (a bare date gets $dayTime),
     * null when absent.
     *
     * @param array<array-key, mixed> $arguments
     */
    private static function utcBound(array $arguments, string $key, string $dayTime): ?string
    {
        if (!array_key_exists($key, $arguments)) {
            return null;
        }
        $value = $arguments[$key];
        $error = sprintf(self::INVALID_DATE_TEMPLATE, $key);
        if (!is_string($value) || preg_match('/' . self::DATE_PATTERN . '/D', $value) !== 1) {
            throw new ToolArgumentException($error);
        }
        $year = (int) substr($value, 0, 4);
        $month = (int) substr($value, 5, 2);
        $day = (int) substr($value, 8, 2);
        if ($year < 1000 || !checkdate($month, $day, $year)) {
            throw new ToolArgumentException($error);
        }
        if (strlen($value) === 10) {
            return $value . ' ' . $dayTime;
        }
        $hour = (int) substr($value, 11, 2);
        $minute = (int) substr($value, 14, 2);
        $second = (int) substr($value, 17, 2);
        if ($hour > 23 || $minute > 59 || $second > 59) {
            throw new ToolArgumentException($error);
        }
        return substr($value, 0, 10) . ' ' . substr($value, 11, 8);
    }

    /**
     * Validates get_work_order arguments and reads the work order.
     *
     * @param array<array-key, mixed> $arguments
     * @return array<string, mixed>
     */
    private static function getWorkOrder(WorkOrderCatalog $catalog, array $arguments): array
    {
        foreach (array_keys($arguments) as $key) {
            if ($key !== 'id') {
                throw new ToolArgumentException(self::UNKNOWN_DETAIL_ARGUMENT);
            }
        }
        $id = $arguments['id'] ?? null;
        if (!is_int($id) || $id < 1) {
            throw new ToolArgumentException(self::INVALID_WORK_ORDER_ID);
        }
        $workOrder = $catalog->workOrder($id);
        if ($workOrder === null) {
            throw new ToolArgumentException(self::WORK_ORDER_NOT_FOUND);
        }
        return ['work_order' => $workOrder];
    }
}
