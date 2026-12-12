<?php

declare(strict_types=1);

namespace App\WorkOrder;

use App\Api\ApiError;
use App\Api\BodyField;
use App\Api\Request;
use App\Catalog\LocationCatalog;
use App\Catalog\TypologyCatalog;
use App\Catalog\UserCatalog;
use App\Db\Connection;
use Closure;
use PDO;
use RuntimeException;
use Throwable;

/**
 * POST api/create-work-order (feature api-create-work-order, docs/specs/api-create-work-order.md).
 *
 * Saves one work order and its first status history entry in one transaction. The creator is
 * always the token's technician (Request::requireUser()), never a body key. Location, L3 typology
 * and assignee are checked against the database through the shared read-only catalog classes.
 * Status and priority are stored as integer foreign keys resolved from their code by a database
 * lookup and an exact PHP comparison (the code column collation is case-insensitive): status is
 * ASSIGNED with an assignee, else PENDING; priority is the given code or the L3 default.
 * created_at and changed_at get the same database UTC clock value, read once in the transaction.
 * No I/O, no logging, no static state.
 */
final class CreateWorkOrderHandler
{
    private const STATUS_WITH_ASSIGNEE = 'ASSIGNED';
    private const STATUS_WITHOUT_ASSIGNEE = 'PENDING';
    private const MAX_DESCRIPTION_BYTES = 65535;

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
     * @return array{work_order: array{id: int, created_at: string, status: array{code: string, name: string}, priority: array{code: string, name: string}}}
     */
    public function __invoke(Request $request): array
    {
        $creator = $request->requireUser();
        $body = $request->body;

        // Phase 1: shape, before any connection. Every failing key is reported together.
        $fields = [];
        $locationId = self::positiveId($body, 'location_id', 'Indica una localización válida.', $fields);
        $level3TypologyId = self::positiveId($body, 'level3_typology_id', 'Indica una tipología 3 válida.', $fields);
        $assigneeId = null;
        if (($body['assignee_user_id'] ?? null) !== null) {
            $assigneeId = self::positiveId($body, 'assignee_user_id', 'Indica un técnico válido.', $fields);
        }
        $priorityCode = $body['priority'] ?? null;
        if ($priorityCode !== null && !is_string($priorityCode)) {
            $fields['priority'] = 'Indica una prioridad válida.';
        }
        $description = $body['description'] ?? null;
        if (!is_string($description) || trim($description) === '') {
            $fields['description'] = 'La descripción es obligatoria.';
        } elseif (strlen($description) > self::MAX_DESCRIPTION_BYTES) {
            $fields['description'] = 'La descripción es demasiado larga.';
        }
        if ($fields !== []) {
            throw self::validationError($fields);
        }
        /** @var int $locationId */
        /** @var int $level3TypologyId */
        /** @var string|null $priorityCode */
        /** @var string $description */

        // Phase 2: existence, on one connection shared by every read and write.
        $pdo = ($this->connect)();
        $shared = static fn (): PDO => $pdo;

        $locationIds = array_column((new LocationCatalog($shared))->locations(), 'id');
        if (!in_array($locationId, $locationIds, true)) {
            $fields['location_id'] = 'La localización indicada no existe.';
        }
        $level3Typology = (new TypologyCatalog($shared))->level3Typology($level3TypologyId);
        if ($level3Typology === null) {
            $fields['level3_typology_id'] = 'La tipología 3 indicada no existe.';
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
        if ($fields !== []) {
            throw self::validationError($fields);
        }
        /** @var array{default_priority: array{code: string, name: string}} $level3Typology */

        if ($priority === null) {
            $defaultCode = $level3Typology['default_priority']['code'];
            $priority = self::lookupByCode($pdo, 'SELECT id, code, name FROM priorities WHERE code = ?', $defaultCode);
            if ($priority === null) {
                throw new RuntimeException('The L3 default priority code could not be resolved.');
            }
        }
        $statusCode = $assigneeId !== null ? self::STATUS_WITH_ASSIGNEE : self::STATUS_WITHOUT_ASSIGNEE;
        $status = self::lookupByCode($pdo, 'SELECT id, code, name FROM statuses WHERE code = ?', $statusCode);
        if ($status === null) {
            throw new RuntimeException('The initial status code could not be resolved.');
        }

        // Write: the work order and its first status history entry, atomically, one UTC timestamp.
        $pdo->beginTransaction();
        try {
            $now = $pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
            if (!is_string($now) || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $now) !== 1) {
                throw new RuntimeException('Could not read the database UTC clock.');
            }

            $insertOrder = $pdo->prepare(
                'INSERT INTO work_orders (created_at, creator_user_id, assignee_user_id, status_id,'
                . ' location_id, level3_typology_id, priority_id, description)'
                . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $insertOrder->bindValue(1, $now, PDO::PARAM_STR);
            $insertOrder->bindValue(2, $creator->id, PDO::PARAM_INT);
            $insertOrder->bindValue(3, $assigneeId, $assigneeId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insertOrder->bindValue(4, $status['id'], PDO::PARAM_INT);
            $insertOrder->bindValue(5, $locationId, PDO::PARAM_INT);
            $insertOrder->bindValue(6, $level3TypologyId, PDO::PARAM_INT);
            $insertOrder->bindValue(7, $priority['id'], PDO::PARAM_INT);
            $insertOrder->bindValue(8, $description, PDO::PARAM_STR);
            $insertOrder->execute();
            $workOrderId = (int) $pdo->lastInsertId();
            if ($workOrderId < 1) {
                throw new RuntimeException('Could not read the new work order id.');
            }

            $insertHistory = $pdo->prepare(
                'INSERT INTO work_order_status_history (work_order_id, status_id, changed_at, changed_by_user_id)'
                . ' VALUES (?, ?, ?, ?)'
            );
            $insertHistory->bindValue(1, $workOrderId, PDO::PARAM_INT);
            $insertHistory->bindValue(2, $status['id'], PDO::PARAM_INT);
            $insertHistory->bindValue(3, $now, PDO::PARAM_STR);
            $insertHistory->bindValue(4, $creator->id, PDO::PARAM_INT);
            $insertHistory->execute();

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return [
            'work_order' => [
                'id' => $workOrderId,
                'created_at' => str_replace(' ', 'T', $now) . 'Z',
                'status' => ['code' => $status['code'], 'name' => $status['name']],
                'priority' => ['code' => $priority['code'], 'name' => $priority['name']],
            ],
        ];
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
