<?php

declare(strict_types=1);

namespace App\Catalog;

use App\Db\Connection;
use Closure;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * Read-only work-order list, page and detail (features api-get-work-orders, api-get-work-order and
 * mcp-work-order-tools, ADR 0002 section 3 and its 2026-12-03 amendment). workOrder() reads one
 * work order with its status history for the endpoint get-work-order and the get_work_order read
 * tool.
 *
 * The single place that lists work orders. workOrders() is used by the endpoint get-work-orders and
 * workOrderPage() by the list_work_orders read tool; both share the columns, joins, order and item
 * shape. workOrders() lists every work order, newest first (created_at, then id, both descending),
 * with status and priority as {code, name} from the lookup tables, the location with its type, the
 * L1/L2/L3 typology (L1 and L2 derived through the L3 parents), the creator and the assignee (null
 * when unassigned) as {id, first_name, last_names}, and the description verbatim. Only explicit
 * columns are selected; never login or credential columns. created_at is stored in UTC and is
 * returned as YYYY-MM-DDTHH:MM:SSZ with no time-zone conversion. SELECT only, no I/O, no logging,
 * no static state.
 *
 * workOrderPage() (mcp-work-order-tools) takes a WorkOrderListCriteria (every filter optional) plus
 * a limit and offset: the set filters become bound placeholders ANDed into a WHERE between the
 * joins and ORDER_BY, a COUNT over the same joins and WHERE gives the total, and LIMIT/OFFSET
 * follow ORDER_BY. The SQL of workOrders() and workOrder() is unchanged.
 *
 * summary() (api-get-work-orders-summary, docs/specs/api-get-work-orders-summary.md) counts work
 * orders per status (every statuses row, zeros included, by sort_order ascending) and open work
 * orders per priority (every priorities row, zeros included, by sort_order descending). Open means
 * the status has is_closed = 0; no status or priority code or id is named here. Codes and names
 * come from the lookup tables. Two constant SELECTs, no parameters.
 */
final class WorkOrderCatalog
{
    /** Columns and joins of every work-order read; a WHERE clause may follow it. */
    private const SELECT_FROM = 'SELECT w.id, w.created_at, w.description,'
        . ' s.code AS status_code, s.name AS status_name,'
        . ' p.code AS priority_code, p.name AS priority_name,'
        . ' l.id AS location_id, l.name AS location_name,'
        . ' lt.id AS location_type_id, lt.name AS location_type_name,'
        . ' t1.id AS level1_id, t1.name AS level1_name,'
        . ' t2.id AS level2_id, t2.name AS level2_name,'
        . ' t3.id AS level3_id, t3.name AS level3_name,'
        . ' c.id AS creator_id, c.first_name AS creator_first_name, c.last_names AS creator_last_names,'
        . ' a.id AS assignee_id, a.first_name AS assignee_first_name, a.last_names AS assignee_last_names'
        . self::FROM_JOINS;

    /** Joins of every work-order read (list, detail, page and its count); a WHERE clause may follow it. */
    private const FROM_JOINS = ' FROM work_orders w'
        . ' JOIN statuses s ON s.id = w.status_id'
        . ' JOIN priorities p ON p.id = w.priority_id'
        . ' JOIN locations l ON l.id = w.location_id'
        . ' JOIN location_types lt ON lt.id = l.location_type_id'
        . ' JOIN level3_typologies t3 ON t3.id = w.level3_typology_id'
        . ' JOIN level2_typologies t2 ON t2.id = t3.level2_typology_id'
        . ' JOIN level1_typologies t1 ON t1.id = t2.level1_typology_id'
        . ' JOIN users c ON c.id = w.creator_user_id'
        . ' LEFT JOIN users a ON a.id = w.assignee_user_id';

    /** Newest first; the id breaks ties between orders saved in the same second. */
    private const ORDER_BY = ' ORDER BY w.created_at DESC, w.id DESC';

    /** Status history of one work order, oldest first; the id breaks same-second ties. */
    private const STATUS_HISTORY = 'SELECT h.changed_at,'
        . ' s.code AS status_code, s.name AS status_name,'
        . ' u.id AS user_id, u.first_name AS user_first_name, u.last_names AS user_last_names'
        . ' FROM work_order_status_history h'
        . ' JOIN statuses s ON s.id = h.status_id'
        . ' JOIN users u ON u.id = h.changed_by_user_id'
        . ' WHERE h.work_order_id = ?'
        . ' ORDER BY h.changed_at ASC, h.id ASC';

    /** Work orders per status: one row per statuses row (LEFT JOIN keeps zeros), lifecycle order. */
    private const STATUS_COUNTS = 'SELECT s.code, s.name, COUNT(w.id) AS work_order_count'
        . ' FROM statuses s LEFT JOIN work_orders w ON w.status_id = s.id'
        . ' GROUP BY s.id, s.code, s.name, s.sort_order ORDER BY s.sort_order ASC';

    /** Open work orders per priority: one row per priorities row (zeros kept), most urgent first. */
    private const OPEN_PRIORITY_COUNTS = 'SELECT p.code, p.name, COUNT(o.id) AS work_order_count'
        . ' FROM priorities p LEFT JOIN (SELECT w.id, w.priority_id FROM work_orders w'
        . ' JOIN statuses s ON s.id = w.status_id WHERE s.is_closed = 0) o ON o.priority_id = p.id'
        . ' GROUP BY p.id, p.code, p.name, p.sort_order ORDER BY p.sort_order DESC';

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
     * Every work order, newest first.
     *
     * @return list<array<string, mixed>> items in the shape documented in docs/specs/api-get-work-orders.md
     */
    public function workOrders(): array
    {
        $pdo = ($this->connect)();
        $select = $pdo->query(self::SELECT_FROM . self::ORDER_BY);
        $items = [];
        foreach ($select->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $items[] = self::item($row);
        }
        return $items;
    }

    /**
     * One work order with its status history, or null when no work order has that id.
     *
     * The detail is the workOrders() item for that id (same keys, shapes and order) followed by
     * status_history: a list of {changed_at, status {code, name}, user {id, first_name, last_names}},
     * oldest first (changed_at, then id, both ascending), only rows of this work order, [] when it
     * has none. changed_at is stored in UTC and returned like created_at. The get_work_order read
     * tool must reuse this method and its shape instead of writing its own query.
     *
     * @return array<string, mixed>|null
     */
    public function workOrder(int $id): ?array
    {
        $pdo = ($this->connect)();
        $select = $pdo->prepare(self::SELECT_FROM . ' WHERE w.id = ?');
        $select->bindValue(1, $id, PDO::PARAM_INT);
        $select->execute();
        $row = $select->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        $history = $pdo->prepare(self::STATUS_HISTORY);
        $history->bindValue(1, $id, PDO::PARAM_INT);
        $history->execute();
        $entries = [];
        foreach ($history->fetchAll(PDO::FETCH_ASSOC) as $entry) {
            $entries[] = self::historyEntry($entry);
        }
        return self::item($row) + ['status_history' => $entries];
    }

    /**
     * One page of the work orders matching $criteria, newest first, and the number of matches.
     *
     * Items are the workOrders() items. total counts every match, ignoring $limit and $offset. The
     * count and the page are two statements without a transaction: a work order saved between
     * them may make total differ by one (accepted for the PoC).
     *
     * @return array{work_orders: list<array<string, mixed>>, total: int}
     */
    public function workOrderPage(WorkOrderListCriteria $criteria, int $limit, int $offset): array
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('limit must be >= 1.');
        }
        if ($offset < 0) {
            throw new InvalidArgumentException('offset must be >= 0.');
        }

        /** @var list<array{0: string, 1: int|string, 2: int}> $conditions [SQL, value, PDO type] */
        $conditions = [];
        foreach ([
            ['s.code = ?', $criteria->statusCode, PDO::PARAM_STR],
            ['p.code = ?', $criteria->priorityCode, PDO::PARAM_STR],
            ['w.location_id = ?', $criteria->locationId, PDO::PARAM_INT],
            ['l.location_type_id = ?', $criteria->locationTypeId, PDO::PARAM_INT],
            ['t2.level1_typology_id = ?', $criteria->level1TypologyId, PDO::PARAM_INT],
            ['t3.level2_typology_id = ?', $criteria->level2TypologyId, PDO::PARAM_INT],
            ['w.level3_typology_id = ?', $criteria->level3TypologyId, PDO::PARAM_INT],
            ['w.assignee_user_id = ?', $criteria->assigneeUserId, PDO::PARAM_INT],
            ['w.creator_user_id = ?', $criteria->creatorUserId, PDO::PARAM_INT],
            ['w.created_at >= ?', $criteria->createdFrom, PDO::PARAM_STR],
            ['w.created_at <= ?', $criteria->createdTo, PDO::PARAM_STR],
        ] as [$sql, $value, $type]) {
            if ($value !== null) {
                $conditions[] = [$sql, $value, $type];
            }
        }

        $clauses = array_column($conditions, 0);
        if ($criteria->openOnly) {
            $clauses[] = 's.is_closed = 0';
        }
        $where = $clauses === [] ? '' : ' WHERE ' . implode(' AND ', $clauses);

        $pdo = ($this->connect)();

        $count = $pdo->prepare('SELECT COUNT(w.id) AS total' . self::FROM_JOINS . $where);
        $position = 1;
        foreach ($conditions as [, $value, $type]) {
            $count->bindValue($position++, $value, $type);
        }
        $count->execute();
        $total = (int) $count->fetchColumn();

        $page = $pdo->prepare(self::SELECT_FROM . $where . self::ORDER_BY . ' LIMIT ? OFFSET ?');
        $position = 1;
        foreach ($conditions as [, $value, $type]) {
            $page->bindValue($position++, $value, $type);
        }
        $page->bindValue($position++, $limit, PDO::PARAM_INT);
        $page->bindValue($position, $offset, PDO::PARAM_INT);
        $page->execute();
        $items = [];
        foreach ($page->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $items[] = self::item($row);
        }

        return ['work_orders' => $items, 'total' => $total];
    }

    /**
     * Work orders per status and open work orders per priority, for the dashboard.
     *
     * The two groups are two statements without a transaction: a work order saved between them may
     * make them differ by one (accepted for the PoC).
     *
     * @return array{
     *     by_status: list<array{code: string, name: string, count: int}>,
     *     open_by_priority: list<array{code: string, name: string, count: int}>
     * }
     */
    public function summary(): array
    {
        $pdo = ($this->connect)();
        $byStatus = [];
        foreach ($pdo->query(self::STATUS_COUNTS)->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $byStatus[] = self::countEntry($row);
        }
        $openByPriority = [];
        foreach ($pdo->query(self::OPEN_PRIORITY_COUNTS)->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $openByPriority[] = self::countEntry($row);
        }
        return ['by_status' => $byStatus, 'open_by_priority' => $openByPriority];
    }

    /**
     * @param array<string, mixed> $row one row of STATUS_COUNTS or OPEN_PRIORITY_COUNTS
     * @return array{code: string, name: string, count: int}
     */
    private static function countEntry(array $row): array
    {
        return [
            'code' => (string) $row['code'],
            'name' => (string) $row['name'],
            'count' => (int) $row['work_order_count'],
        ];
    }

    /**
     * @param array<string, mixed> $row one row of STATUS_HISTORY
     * @return array<string, mixed>
     */
    private static function historyEntry(array $row): array
    {
        return [
            'changed_at' => self::utcIso((string) $row['changed_at']),
            'status' => ['code' => (string) $row['status_code'], 'name' => (string) $row['status_name']],
            'user' => [
                'id' => (int) $row['user_id'],
                'first_name' => (string) $row['user_first_name'],
                'last_names' => (string) $row['user_last_names'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $row one row of SELECT_FROM
     * @return array<string, mixed>
     */
    private static function item(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'created_at' => self::utcIso((string) $row['created_at']),
            'status' => ['code' => (string) $row['status_code'], 'name' => (string) $row['status_name']],
            'priority' => ['code' => (string) $row['priority_code'], 'name' => (string) $row['priority_name']],
            'location' => [
                'id' => (int) $row['location_id'],
                'name' => (string) $row['location_name'],
                'location_type' => ['id' => (int) $row['location_type_id'], 'name' => (string) $row['location_type_name']],
            ],
            'level1_typology' => ['id' => (int) $row['level1_id'], 'name' => (string) $row['level1_name']],
            'level2_typology' => ['id' => (int) $row['level2_id'], 'name' => (string) $row['level2_name']],
            'level3_typology' => ['id' => (int) $row['level3_id'], 'name' => (string) $row['level3_name']],
            'creator' => [
                'id' => (int) $row['creator_id'],
                'first_name' => (string) $row['creator_first_name'],
                'last_names' => (string) $row['creator_last_names'],
            ],
            'assignee' => $row['assignee_id'] === null ? null : [
                'id' => (int) $row['assignee_id'],
                'first_name' => (string) $row['assignee_first_name'],
                'last_names' => (string) $row['assignee_last_names'],
            ],
            'description' => (string) $row['description'],
        ];
    }

    /** The stored UTC DATETIME "YYYY-MM-DD HH:MM:SS" as "YYYY-MM-DDTHH:MM:SSZ", unconverted. */
    private static function utcIso(string $value): string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value) !== 1) {
            throw new RuntimeException('Unexpected work order datetime format');
        }
        return str_replace(' ', 'T', $value) . 'Z';
    }
}
