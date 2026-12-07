<?php

declare(strict_types=1);

namespace App\Evaluation;

use App\AiPrefill\WorkOrderInferenceHandler;
use App\Api\ApiError;
use App\Api\Request;
use App\Prefill\PrefillAgent;
use Closure;
use PDO;
use Throwable;

/**
 * Runs evaluation samples through the real WorkOrderInferenceHandler in-process (feature
 * ai-evaluation-set, docs/specs/ai-evaluation-set.md, "In-process, not HTTP"): the same agent loop,
 * validator and log writer as POST api/get-work-order-inference. The measured result is the
 * handler's returned prefill. Per-sample extras (model, tokens, tool calls, the model's raw
 * proposed ids) come from the one ai_prefill_log row the run created (SELECT only).
 *
 * Sequential, no retries. ApiError and any other Throwable are recorded per sample (an unexpected
 * throwable by class short name only, never its message) and the run continues. Records hold
 * whitelisted scalar fields only: never headers, raw output, prefill notes or config.
 */
final class EvaluationRunner
{
    private ?string $model = null;

    /**
     * @param Closure(): PrefillAgent $agentFactory
     * @param list<string> $secrets values removed from every recorded error text (API keys)
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly Closure $agentFactory,
        private readonly EntityResolver $resolver,
        private readonly array $secrets = [],
    ) {
    }

    /** The model of the first log row read, or null when none was. */
    public function model(): ?string
    {
        return $this->model;
    }

    /**
     * Runs the samples in order. After $maxConsecutiveErrors errored samples in a row the rest
     * are recorded as not_run.
     *
     * @param list<ResolvedSample> $samples
     * @param (Closure(array<string, mixed>): void)|null $onSample called with each finished record
     * @return list<array<string, mixed>>
     */
    public function run(array $samples, int $maxConsecutiveErrors, ?Closure $onSample = null): array
    {
        $records = [];
        $streak = 0;
        foreach ($samples as $sample) {
            if ($streak >= $maxConsecutiveErrors) {
                $record = $this->notRunRecord($sample);
            } else {
                $record = $this->runSample($sample);
                $streak = $record['status'] === 'error' ? $streak + 1 : 0;
            }
            $records[] = $record;
            if ($onSample !== null) {
                $onSample($record);
            }
        }
        return $records;
    }

    /**
     * @return array<string, mixed> the sample record
     */
    public function runSample(ResolvedSample $sample): array
    {
        $before = $this->maxLogId();
        $handler = new WorkOrderInferenceHandler(
            fn (): PDO => $this->pdo,
            $this->agentFactory,
        );
        $request = new Request('POST', 'get-work-order-inference', ['description' => $sample->description], [], $sample->creator);

        $prefill = null;
        $error = null;
        $started = hrtime(true);
        try {
            $response = $handler($request);
            $prefill = $response['prefill'];
        } catch (ApiError $e) {
            $error = ['http_status' => $e->status, 'code' => $e->errorCode, 'detail' => null];
        } catch (Throwable $e) {
            $error = ['http_status' => null, 'code' => 'INTERNAL', 'detail' => (new \ReflectionClass($e))->getShortName()];
        }
        $wallMs = (int) round((hrtime(true) - $started) / 1e6);

        $row = $this->logRow($before, $sample->creator->id);
        if ($row !== null && $this->model === null && $row['model'] !== '') {
            $this->model = $row['model'];
        }
        if ($error !== null && $error['detail'] === null && $row !== null && is_string($row['error']) && $row['error'] !== '') {
            $error['detail'] = ReportFormatter::redact($row['error'], $this->secrets);
        }

        $names = [];
        foreach (self::decodeList($row['tool_calls'] ?? null) as $call) {
            if (is_array($call) && is_string($call['name'] ?? null)) {
                $names[] = $call['name'];
            }
        }

        $scored = Scorer::scoreFields($sample, $prefill);
        $correct = 0;
        $fields = [];
        foreach ($scored as $field => $score) {
            $correct += $score['result'] === Scorer::CORRECT ? 1 : 0;
            $fields[$field] = [
                'expected' => $this->resolver->label($field, $score['expected']),
                'actual' => $this->resolver->label($field, $score['actual']),
                'result' => $score['result'],
            ];
        }

        return [
            'id' => $sample->id,
            'tags' => $sample->tags,
            'status' => $error === null ? 'ok' : 'error',
            'error' => $error,
            'fields' => $fields,
            'correct_fields' => $correct,
            'invalid_ids_proposed' => $prefill === null || $row === null ? null : Scorer::proposedInvalid($row['raw_output'], $prefill),
            'invalid_ids_returned' => $prefill === null ? null : $this->resolver->returnedInvalidIds($prefill),
            'wall_ms' => $wallMs,
            'trace_latency_ms' => $row['latency_ms'] ?? null,
            'tool_calls' => $row === null ? null : count($names),
            'tool_call_names' => $names,
            'input_tokens' => $row['input_tokens'] ?? null,
            'output_tokens' => $row['output_tokens'] ?? null,
            'log_row_id' => $row['id'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function notRunRecord(ResolvedSample $sample): array
    {
        $fields = [];
        foreach (EvaluationSet::FIELDS as $field) {
            $fields[$field] = [
                'expected' => $this->resolver->label($field, $sample->expected[$field]),
                'actual' => null,
                'result' => 'not_run',
            ];
        }
        return [
            'id' => $sample->id,
            'tags' => $sample->tags,
            'status' => 'not_run',
            'error' => null,
            'fields' => $fields,
            'correct_fields' => 0,
            'invalid_ids_proposed' => null,
            'invalid_ids_returned' => null,
            'wall_ms' => null,
            'trace_latency_ms' => null,
            'tool_calls' => null,
            'tool_call_names' => [],
            'input_tokens' => null,
            'output_tokens' => null,
            'log_row_id' => null,
        ];
    }

    private function maxLogId(): int
    {
        $row = $this->pdo->query('SELECT COALESCE(MAX(id), 0) AS max_id FROM ai_prefill_log')->fetch();
        return (int) ($row['max_id'] ?? 0);
    }

    /**
     * The log row the run just wrote (sequential runs, so the first row after $before for the creator).
     *
     * @return array{id: int, model: string, tool_calls: ?string, raw_output: ?string, error: ?string, latency_ms: ?int, input_tokens: ?int, output_tokens: ?int}|null
     */
    private function logRow(int $before, int $userId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, model, tool_calls, raw_output, error, latency_ms, input_tokens, output_tokens'
            . ' FROM ai_prefill_log WHERE id > ? AND user_id = ? ORDER BY id LIMIT 1'
        );
        $statement->bindValue(1, $before, PDO::PARAM_INT);
        $statement->bindValue(2, $userId, PDO::PARAM_INT);
        $statement->execute();
        $row = $statement->fetch();
        if (!is_array($row)) {
            return null;
        }
        $int = static fn (mixed $value): ?int => $value === null ? null : (int) $value;
        return [
            'id' => (int) $row['id'],
            'model' => (string) $row['model'],
            'tool_calls' => is_string($row['tool_calls']) ? $row['tool_calls'] : null,
            'raw_output' => is_string($row['raw_output']) ? $row['raw_output'] : null,
            'error' => is_string($row['error']) ? $row['error'] : null,
            'latency_ms' => $int($row['latency_ms']),
            'input_tokens' => $int($row['input_tokens']),
            'output_tokens' => $int($row['output_tokens']),
        ];
    }

    /**
     * @return list<mixed>
     */
    private static function decodeList(?string $json): array
    {
        if ($json === null) {
            return [];
        }
        $decoded = json_decode($json, true);
        return is_array($decoded) && array_is_list($decoded) ? $decoded : [];
    }
}
