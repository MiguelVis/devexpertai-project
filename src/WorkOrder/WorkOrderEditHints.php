<?php

declare(strict_types=1);

namespace App\WorkOrder;

use App\Catalog\StatusCatalog;

/**
 * Edit hints for the work order UI (feature ui-edit-work-order, docs/specs/ui-edit-work-order.md).
 *
 * Adds to the catalog output of get-work-orders / get-work-order: status.is_closed (from the
 * statuses table) and, for the detail, a lifecycle block derived from WorkOrderLifecycle. The
 * catalog and the MCP read tools are untouched: this is called only from the two route closures.
 * Reads only (one statuses read per call); a status code missing from the table is treated as
 * closed with no lifecycle (fail-safe: the UI offers no edit).
 */
final class WorkOrderEditHints
{
    public function __construct(private readonly StatusCatalog $statuses)
    {
    }

    /**
     * @param array<string, mixed> $config full config array (key db)
     */
    public static function fromConfig(array $config): self
    {
        return new self(StatusCatalog::fromConfig($config));
    }

    /**
     * @param list<array<string, mixed>> $items work order list items
     * @return list<array<string, mixed>>
     */
    public function forList(array $items): array
    {
        $table = $this->table();
        $out = [];
        foreach ($items as $item) {
            $out[] = self::withClosed($item, $table);
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $item work order detail
     * @return array<string, mixed>
     */
    public function forDetail(array $item): array
    {
        $table = $this->table();
        $item = self::withClosed($item, $table);
        $code = (string) $item['status']['code'];
        $item['lifecycle'] = isset($table[$code]) && !$table[$code]['is_closed'] ? self::lifecycle($code, $table) : null;
        return $item;
    }

    /**
     * @return array<string, array{code: string, name: string, is_closed: bool}> by code
     */
    private function table(): array
    {
        $table = [];
        foreach ($this->statuses->statuses() as $status) {
            $table[$status['code']] = $status;
        }
        return $table;
    }

    /**
     * @param array<string, mixed> $item
     * @param array<string, array{code: string, name: string, is_closed: bool}> $table
     * @return array<string, mixed>
     */
    private static function withClosed(array $item, array $table): array
    {
        $code = (string) $item['status']['code'];
        $item['status']['is_closed'] = isset($table[$code]) ? $table[$code]['is_closed'] : true;
        return $item;
    }

    /**
     * @param array<string, array{code: string, name: string, is_closed: bool}> $table in sort order
     * @return array{statuses: list<array{code: string, name: string, assignee: string}>, implicit: array{assign: ?string, unassign: ?string}}
     */
    private static function lifecycle(string $current, array $table): array
    {
        $next = WorkOrderLifecycle::nextStatuses($current);
        $codes = [$current];
        foreach ($table as $code => $status) {
            if (in_array($code, $next, true)) {
                $codes[] = $code;
            }
        }
        $statuses = [];
        foreach ($codes as $code) {
            $statuses[] = ['code' => $code, 'name' => $table[$code]['name'], 'assignee' => WorkOrderLifecycle::assigneeRule($code)];
        }
        return [
            'statuses' => $statuses,
            'implicit' => [
                'assign' => WorkOrderLifecycle::implicitOnAssign($current),
                'unassign' => WorkOrderLifecycle::implicitOnUnassign($current),
            ],
        ];
    }
}
