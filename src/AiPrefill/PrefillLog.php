<?php

declare(strict_types=1);

namespace App\AiPrefill;

use App\Prefill\PrefillTrace;
use Closure;
use PDO;

/**
 * Writes the AI Prefill log (feature api-work-order-inference, docs/specs/api-work-order-inference.md,
 * "Log row mapping"). The only writer of ai_prefill_log: one prepared INSERT per AI Prefill run,
 * successful or a controlled failure.
 *
 * created_at comes from the database UTC clock in the statement itself (never the column default
 * or the session-local clock). JSON columns use the project JSON flags; each tool call input is
 * written as a JSON object ({} when empty). No I/O, no logging, no other statement.
 */
final class PrefillLog
{
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    /**
     * @param Closure(): PDO $connect the caller passes a closure returning one shared connection
     */
    public function __construct(private readonly Closure $connect)
    {
    }

    /**
     * @param array<string, int|string|null>|null $validatedResult ValidatedPrefill::toLogResult(), null on failure
     * @param list<string>|null                   $notes           prefill notes, null on failure
     * @param string|null                         $error           "<kind>: <message>" on failure, else null
     */
    public function write(
        int $userId,
        string $description,
        PrefillTrace $trace,
        ?array $validatedResult,
        ?array $notes,
        ?string $error,
    ): void {
        $toolCalls = [];
        foreach ($trace->toArray()['tool_calls'] as $call) {
            $call['input'] = (object) $call['input'];
            $toolCalls[] = $call;
        }
        $inputTokens = $trace->usage['input_tokens'] ?? null;
        $outputTokens = $trace->usage['output_tokens'] ?? null;

        $pdo = ($this->connect)();
        $insert = $pdo->prepare(
            'INSERT INTO ai_prefill_log (created_at, user_id, provider, model, description, tool_calls, raw_output,'
            . ' validated_result, prefill_notes, error, latency_ms, input_tokens, output_tokens)'
            . ' VALUES (UTC_TIMESTAMP(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $insert->bindValue(1, $userId, PDO::PARAM_INT);
        $insert->bindValue(2, $trace->provider, PDO::PARAM_STR);
        $insert->bindValue(3, $trace->model, PDO::PARAM_STR);
        $insert->bindValue(4, $description, PDO::PARAM_STR);
        $insert->bindValue(5, json_encode($toolCalls, self::JSON_FLAGS), PDO::PARAM_STR);
        $insert->bindValue(6, $trace->rawOutput, PDO::PARAM_STR);
        self::bindNullable($insert, 7, $validatedResult === null ? null : json_encode($validatedResult, self::JSON_FLAGS));
        self::bindNullable($insert, 8, $notes === null ? null : json_encode($notes, self::JSON_FLAGS));
        self::bindNullable($insert, 9, $error);
        $insert->bindValue(10, $trace->latencyMs, PDO::PARAM_INT);
        self::bindNullable($insert, 11, $inputTokens);
        self::bindNullable($insert, 12, $outputTokens);
        $insert->execute();
    }

    private static function bindNullable(\PDOStatement $statement, int $position, int|string|null $value): void
    {
        if ($value === null) {
            $statement->bindValue($position, null, PDO::PARAM_NULL);
        } elseif (is_int($value)) {
            $statement->bindValue($position, $value, PDO::PARAM_INT);
        } else {
            $statement->bindValue($position, $value, PDO::PARAM_STR);
        }
    }
}
