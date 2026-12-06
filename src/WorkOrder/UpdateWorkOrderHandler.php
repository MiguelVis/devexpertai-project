<?php

declare(strict_types=1);

namespace App\WorkOrder;

use App\Api\ApiError;
use App\Api\BodyField;
use App\Api\Request;
use App\Catalog\LocationCatalog;
use App\Catalog\TypologyCatalog;
use App\Catalog\UserCatalog;
use App\Catalog\WorkOrderCatalog;
use App\Db\Connection;
use Closure;
use PDO;
use RuntimeException;
use Throwable;

/**
 * POST api/update-work-order (feature api-update-work-order, docs/specs/api-update-work-order.md).
 *
 * PATCH semantics: an absent key leaves the field unchanged. Editable: location_id,
 * level3_typology_id, priority (code), assignee_user_id (null unassigns) and status (code); every
 * other key is ignored. The acting technician is only Request::requireUser(). Order: shape 422
 * (before connecting), existence 422, then in one transaction the work order row is locked
 * (SELECT ... FOR UPDATE), 404, closed 409, lifecycle 409 (WorkOrderLifecycle), the UPDATE and,
 * only when the status changes, one status history entry (acting user, UTC from one
 * database clock read). The response is WorkOrderCatalog::workOrder() read after the commit.
 * No I/O, no logging, no static state.
 */
final class UpdateWorkOrderHandler
{
    /**
     * @param Closure(): PDO $connect called once per request, only after the shape checks pass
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
     * @return array{work_order: array<string, mixed>}
     */
    public function __invoke(Request $request): array
    {
        $actor = $request->requireUser();
        $body = $request->body;

        // Phase 1: shape, before any connection. Every failing key is reported together.
        $fields = [];
        $id = self::positiveId($body, 'id', 'Indica un parte de trabajo válido.', $fields);
        $hasLocation = array_key_exists('location_id', $body);
        $locationId = $hasLocation ? self::positiveId($body, 'location_id', 'Indica una localización válida.', $fields) : null;
        $hasLevel3 = array_key_exists('level3_typology_id', $body);
        $level3Id = $hasLevel3 ? self::positiveId($body, 'level3_typology_id', 'Indica una tipología 3 válida.', $fields) : null;
        $hasAssignee = array_key_exists('assignee_user_id', $body);
        $assigneeId = null;
        if ($hasAssignee && $body['assignee_user_id'] !== null) {
            $assigneeId = self::positiveId($body, 'assignee_user_id', 'Indica un técnico válido.', $fields);
        }
        $hasPriority = array_key_exists('priority', $body);
        $priorityCode = $hasPriority ? $body['priority'] : null;
        if ($hasPriority && !is_string($priorityCode)) {
            $fields['priority'] = 'Indica una prioridad válida.';
        }
        $hasStatus = array_key_exists('status', $body);
        $statusCode = $hasStatus ? $body['status'] : null;
        if ($hasStatus && !is_string($statusCode)) {
            $fields['status'] = 'Indica un estado válido.';
        }
        if ($fields !== []) {
            throw self::validationError($fields);
        }
        /** @var int $id */
        /** @var string|null $priorityCode */
        /** @var string|null $statusCode */

        // Phase 2: existence, on one connection shared by every read and write.
        $pdo = ($this->connect)();
        $shared = static fn (): PDO => $pdo;

        if ($locationId !== null) {
            $locationIds = array_column((new LocationCatalog($shared))->locations(), 'id');
            if (!in_array($locationId, $locationIds, true)) {
                $fields['location_id'] = 'La localización indicada no existe.';
            }
        }
        $level3Typology = null;
        if ($level3Id !== null) {
            $level3Typology = (new TypologyCatalog($shared))->level3Typology($level3Id);
            if ($level3Typology === null) {
                $fields['level3_typology_id'] = 'La tipología 3 indicada no existe.';
            }
        }
        if ($assigneeId !== null) {
            $userIds = array_column((new UserCatalog($shared))->assignableUsers(), 'id');
            if (!in_array($assigneeId, $userIds, true)) {
                $fields['assignee_user_id'] = 'El técnico indicado no existe.';
            }
        }
        $priority = null;
        if ($priorityCode !== null) {
            $priority = self::lookupByCode($pdo, 'SELECT id, code, name FROM priorities WHERE code = ?', $priorityCode);
            if ($priority === null) {
                $fields['priority'] = 'Indica una prioridad válida.';
            }
        }
        if ($statusCode !== null) {
            if (self::lookupByCode($pdo, 'SELECT id, code, name FROM statuses WHERE code = ?', $statusCode) === null) {
                $fields['status'] = 'Indica un estado válido.';
            }
        }
        if ($fields !== []) {
            throw self::validationError($fields);
        }

        // The L3's default priority, used only when the L3 changes and no priority was sent.
        $defaultPriority = null;
        if ($level3Typology !== null && $priority === null) {
            $defaultCode = $level3Typology['default_priority']['code'];
            $defaultPriority = self::lookupByCode($pdo, 'SELECT id, code, name FROM priorities WHERE code = ?', $defaultCode);
            if ($defaultPriority === null) {
                throw new RuntimeException('The L3 default priority code could not be resolved.');
            }
        }

        // Write: lock the row, validate against the true current state, update, record the status change.
        $pdo->beginTransaction();
        try {
            $select = $pdo->prepare(
                'SELECT status_id, assignee_user_id, location_id, level3_typology_id, priority_id'
                . ' FROM work_orders WHERE id = ? FOR UPDATE'
            );
            $select->bindValue(1, $id, PDO::PARAM_INT);
            $select->execute();
            $row = $select->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                throw new ApiError(404, 'WORK_ORDER_NOT_FOUND', 'Parte de trabajo no encontrado.');
            }
            $storedStatusId = (int) $row['status_id'];
            $storedAssignee = $row['assignee_user_id'] === null ? null : (int) $row['assignee_user_id'];

            $storedStatus = $pdo->prepare('SELECT id, code, is_closed FROM statuses WHERE id = ?');
            $storedStatus->bindValue(1, $storedStatusId, PDO::PARAM_INT);
            $storedStatus->execute();
            $current = $storedStatus->fetch(PDO::FETCH_ASSOC);
            if (!is_array($current)) {
                throw new RuntimeException('The stored status of the work order does not exist.');
            }
            if ((int) $current['is_closed'] === 1) {
                throw new ApiError(409, 'WORK_ORDER_CLOSED', 'El parte de trabajo está cerrado y ya no se puede modificar.');
            }

            $assigneeAfter = $hasAssignee ? $assigneeId : $storedAssignee;
            $targetCode = WorkOrderLifecycle::resolve((string) $current['code'], $statusCode, $assigneeAfter);
            $statusChanged = $targetCode !== (string) $current['code'];
            $targetStatusId = $storedStatusId;
            if ($statusChanged) {
                $target = self::lookupByCode($pdo, 'SELECT id, code, name FROM statuses WHERE code = ?', $targetCode);
                if ($target === null) {
                    throw new RuntimeException('The target status code could not be resolved.');
                }
                $targetStatusId = $target['id'];
            }

            $locationAfter = $locationId ?? (int) $row['location_id'];
            $level3After = $level3Id ?? (int) $row['level3_typology_id'];
            $priorityAfter = (int) $row['priority_id'];
            if ($priority !== null) {
                $priorityAfter = $priority['id'];
            } elseif ($defaultPriority !== null && $level3Id !== (int) $row['level3_typology_id']) {
                $priorityAfter = $defaultPriority['id'];
            }

            $changed = $statusChanged
                || $assigneeAfter !== $storedAssignee
                || $locationAfter !== (int) $row['location_id']
                || $level3After !== (int) $row['level3_typology_id']
                || $priorityAfter !== (int) $row['priority_id'];

            if ($changed) {
                $update = $pdo->prepare(
                    'UPDATE work_orders SET status_id = ?, assignee_user_id = ?, location_id = ?,'
                    . ' level3_typology_id = ?, priority_id = ? WHERE id = ?'
                );
                $update->bindValue(1, $targetStatusId, PDO::PARAM_INT);
                $update->bindValue(2, $assigneeAfter, $assigneeAfter === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                $update->bindValue(3, $locationAfter, PDO::PARAM_INT);
                $update->bindValue(4, $level3After, PDO::PARAM_INT);
                $update->bindValue(5, $priorityAfter, PDO::PARAM_INT);
                $update->bindValue(6, $id, PDO::PARAM_INT);
                $update->execute();
            }

            if ($statusChanged) {
                $now = $pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
                if (!is_string($now) || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $now) !== 1) {
                    throw new RuntimeException('Could not read the database UTC clock.');
                }
                $insertHistory = $pdo->prepare(
                    'INSERT INTO work_order_status_history (work_order_id, status_id, changed_at, changed_by_user_id)'
                    . ' VALUES (?, ?, ?, ?)'
                );
                $insertHistory->bindValue(1, $id, PDO::PARAM_INT);
                $insertHistory->bindValue(2, $targetStatusId, PDO::PARAM_INT);
                $insertHistory->bindValue(3, $now, PDO::PARAM_STR);
                $insertHistory->bindValue(4, $actor->id, PDO::PARAM_INT);
                $insertHistory->execute();
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $workOrder = (new WorkOrderCatalog($shared))->workOrder($id);
        if ($workOrder === null) {
            throw new RuntimeException('The updated work order could not be read back.');
        }
        return ['work_order' => $workOrder];
    }

    /**
     * BodyField::positiveId with this endpoint's message, collecting the failure into $fields.
     *
     * @param array<string, mixed>  $body
     * @param array<string, string> $fields
     */
    private static function positiveId(array $body, string $field, string $message, array &$fields): ?int
    {
        try {
            return BodyField::positiveId($body, $field, $message);
        } catch (ApiError $e) {
            $fields += $e->fields;
            return null;
        }
    }

    /**
     * Runs a "SELECT id, code, name FROM <lookup> WHERE code = ?" query and keeps the row only
     * when its code equals $code exactly (the column collation ignores case and trailing spaces).
     *
     * @return array{id: int, code: string, name: string}|null
     */
    private static function lookupByCode(PDO $pdo, string $sql, string $code): ?array
    {
        $select = $pdo->prepare($sql);
        $select->bindValue(1, $code, PDO::PARAM_STR);
        $select->execute();
        $rows = $select->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            if ((string) $row['code'] === $code) {
                return ['id' => (int) $row['id'], 'code' => (string) $row['code'], 'name' => (string) $row['name']];
            }
        }
        return null;
    }

    /**
     * @param array<string, string> $fields
     */
    private static function validationError(array $fields): ApiError
    {
        return new ApiError(422, 'VALIDATION_ERROR', 'Revisa los campos marcados.', $fields);
    }
}
