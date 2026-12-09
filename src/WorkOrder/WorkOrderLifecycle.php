<?php

declare(strict_types=1);

namespace App\WorkOrder;

use App\Api\ApiError;

/**
 * The guided work order lifecycle of docs/domain-model.md "States and Lifecycles"
 * (feature api-update-work-order, docs/specs/api-update-work-order.md). Pure rules: no SQL, no I/O.
 *
 * Transitions: PENDING -> ASSIGNED, CANCELLED; ASSIGNED -> PENDING, SOLVING, CANCELLED;
 * SOLVING -> SOLVED, CANCELLED. SOLVED and CANCELLED are closed (the caller rejects them first,
 * from statuses.is_closed). Staying in the same status is always allowed by the transition table;
 * the assignee invariants of the target status still apply.
 */
final class WorkOrderLifecycle
{
    public const PENDING = 'PENDING';
    public const ASSIGNED = 'ASSIGNED';
    public const SOLVING = 'SOLVING';
    public const SOLVED = 'SOLVED';
    public const CANCELLED = 'CANCELLED';

    private const ALLOWED = [
        self::PENDING => [self::ASSIGNED, self::CANCELLED],
        self::ASSIGNED => [self::PENDING, self::SOLVING, self::CANCELLED],
        self::SOLVING => [self::SOLVED, self::CANCELLED],
    ];

    private const NEEDS_ASSIGNEE = [self::ASSIGNED, self::SOLVING, self::SOLVED];

    /**
     * Returns the status code the order ends up in, or throws a 409 INVALID_STATUS_TRANSITION.
     *
     * @param string      $current         stored status code
     * @param string|null $requested       requested status code, null when the request has none
     * @param int|null    $assigneeAfter   assignee once the request is applied (stored one when absent)
     * @throws ApiError
     */
    public static function resolve(string $current, ?string $requested, ?int $assigneeAfter): string
    {
        if ($requested !== null) {
            $target = $requested;
        } elseif ($current === self::PENDING && $assigneeAfter !== null) {
            $target = self::ASSIGNED;
        } elseif ($current === self::ASSIGNED && $assigneeAfter === null) {
            $target = self::PENDING;
        } else {
            $target = $current;
        }

        if ($target !== $current && !in_array($target, self::ALLOWED[$current] ?? [], true)) {
            throw self::conflict('Ese cambio de estado no está permitido para este parte.');
        }
        if (in_array($target, self::NEEDS_ASSIGNEE, true) && $assigneeAfter === null) {
            throw self::conflict('El estado indicado requiere un técnico asignado.');
        }
        if ($target === self::PENDING && $assigneeAfter !== null) {
            throw self::conflict('El estado indicado no admite técnico asignado.');
        }
        return $target;
    }

    /**
     * Statuses the lifecycle allows from $current (without $current itself), in table order; [] for a
     * closed or unknown status. Feeds the edit UI hints (feature ui-edit-work-order).
     *
     * @return list<string>
     */
    public static function nextStatuses(string $current): array
    {
        return self::ALLOWED[$current] ?? [];
    }

    /**
     * The assignee invariant of a status: 'required', 'forbidden' or 'any' (UI hints only).
     */
    public static function assigneeRule(string $code): string
    {
        if (in_array($code, self::NEEDS_ASSIGNEE, true)) {
            return 'required';
        }
        return $code === self::PENDING ? 'forbidden' : 'any';
    }

    /**
     * The status the server derives when an assignee is set and no status is sent, or null when it
     * stays the same (or the change is not allowed). Calls resolve(): no second copy of the rules.
     */
    public static function implicitOnAssign(string $current): ?string
    {
        return self::implicit($current, 1);
    }

    /**
     * Likewise when the assignee is cleared and no status is sent.
     */
    public static function implicitOnUnassign(string $current): ?string
    {
        return self::implicit($current, null);
    }

    private static function implicit(string $current, ?int $assigneeAfter): ?string
    {
        try {
            $target = self::resolve($current, null, $assigneeAfter);
        } catch (ApiError) {
            return null;
        }
        return $target === $current ? null : $target;
    }

    private static function conflict(string $message): ApiError
    {
        return new ApiError(409, 'INVALID_STATUS_TRANSITION', $message);
    }
}
