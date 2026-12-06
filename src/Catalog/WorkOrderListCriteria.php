<?php

declare(strict_types=1);

namespace App\Catalog;

use InvalidArgumentException;

/**
 * Filters of the two SELECT statements of WorkOrderCatalog::workOrderPage() (feature
 * mcp-work-order-tools); a plain value object with no queries of its own. Every filter is
 * optional: null (or openOnly false) means no filter; the set ones are ANDed. statusCode and
 * priorityCode are lookup codes compared in SQL (an unknown code just matches nothing).
 * createdFrom / createdTo are inclusive UTC bounds "YYYY-MM-DD HH:MM:SS" on work_orders.created_at.
 * Callers validate their own input; the checks here are defensive only.
 */
final readonly class WorkOrderListCriteria
{
    public function __construct(
        public ?string $statusCode = null,
        public ?string $priorityCode = null,
        public bool $openOnly = false,
        public ?int $locationId = null,
        public ?int $locationTypeId = null,
        public ?int $level1TypologyId = null,
        public ?int $level2TypologyId = null,
        public ?int $level3TypologyId = null,
        public ?int $assigneeUserId = null,
        public ?int $creatorUserId = null,
        public ?string $createdFrom = null,
        public ?string $createdTo = null,
    ) {
        foreach ([$locationId, $locationTypeId, $level1TypologyId, $level2TypologyId, $level3TypologyId, $assigneeUserId, $creatorUserId] as $id) {
            if ($id !== null && $id < 1) {
                throw new InvalidArgumentException('Work order list criteria ids must be >= 1.');
            }
        }
        foreach ([$createdFrom, $createdTo] as $datetime) {
            if ($datetime !== null && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $datetime) !== 1) {
                throw new InvalidArgumentException('Work order list criteria datetimes must be YYYY-MM-DD HH:MM:SS.');
            }
        }
    }
}
