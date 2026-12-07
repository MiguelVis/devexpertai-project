<?php

declare(strict_types=1);

namespace App\Evaluation;

use App\Prefill\PrefillAnswer;

/**
 * Pure scoring of AI Prefill evaluation runs (feature ai-evaluation-set,
 * docs/specs/ai-evaluation-set.md, "Scoring Definitions"). No I/O.
 *
 * Six fields per sample. Result per field:
 * expected value + same value = correct; + other non-null value = wrong; + null = missing;
 * expected null + null = correct (stays empty); expected null + non-null = wrong (invented);
 * a sample that errored (no prefill) = error on all six. No partial credit, no cascade
 * correction. The denominator is always six times the samples selected.
 */
final class Scorer
{
    public const MIN_ACCURACY = 0.80;
    public const MAX_WALL_MS = 15000;

    public const CORRECT = 'correct';
    public const WRONG = 'wrong';
    public const MISSING = 'missing';
    public const ERROR = 'error';

    /**
     * The values of a returned prefill (the endpoint's response shape): ids, priority code or null.
     *
     * @param array<string, mixed> $prefill
     * @return array<string, int|string|null>
     */
    public static function actualValues(array $prefill): array
    {
        $idOf = static fn (mixed $entity): ?int => is_array($entity) && is_int($entity['id'] ?? null) ? $entity['id'] : null;
        $priority = $prefill['priority'] ?? null;
        return [
            'location' => $idOf($prefill['location'] ?? null),
            'level1' => $idOf($prefill['level1_typology'] ?? null),
            'level2' => $idOf($prefill['level2_typology'] ?? null),
            'level3' => $idOf($prefill['level3_typology'] ?? null),
            'priority' => is_array($priority) && is_string($priority['code'] ?? null) ? $priority['code'] : null,
            'assignee' => $idOf($prefill['assignee'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed>|null $prefill the returned prefill, null when the sample errored
     * @return array<string, array{expected: int|string|null, actual: int|string|null, result: string}>
     */
    public static function scoreFields(ResolvedSample $sample, ?array $prefill): array
    {
        $actual = $prefill === null ? array_fill_keys(EvaluationSet::FIELDS, null) : self::actualValues($prefill);
        $fields = [];
        foreach (EvaluationSet::FIELDS as $field) {
            $expected = $sample->expected[$field];
            if ($prefill === null) {
                $result = self::ERROR;
            } elseif ($expected === null) {
                $result = $actual[$field] === null ? self::CORRECT : self::WRONG;
            } elseif ($actual[$field] === null) {
                $result = self::MISSING;
            } else {
                $result = $actual[$field] === $expected ? self::CORRECT : self::WRONG;
            }
            $fields[$field] = ['expected' => $expected, 'actual' => $actual[$field], 'result' => $result];
        }
        return $fields;
    }

    /**
     * Number of the five model id fields that were non-null in the model's answer but null in the
     * returned prefill (any reason, hierarchy cascade included). null when the raw output is not
     * usable, so the count is unknown, never 0.
     *
     * @param array<string, mixed> $prefill the returned prefill
     */
    public static function proposedInvalid(?string $rawOutput, array $prefill): ?int
    {
        if ($rawOutput === null) {
            return null;
        }
        $answer = PrefillAnswer::fromModelText($rawOutput);
        if ($answer === null) {
            return null;
        }
        $returned = self::actualValues($prefill);
        $proposed = [
            'location' => $answer->locationId,
            'level1' => $answer->level1TypologyId,
            'level2' => $answer->level2TypologyId,
            'level3' => $answer->level3TypologyId,
            'assignee' => $answer->assigneeUserId,
        ];
        $count = 0;
        foreach ($proposed as $field => $id) {
            if ($id !== null && $returned[$field] === null) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Median of integers (mean of the two middle values when even, rounded); null when empty.
     *
     * @param list<int> $values
     */
    public static function median(array $values): ?int
    {
        $count = count($values);
        if ($count === 0) {
            return null;
        }
        sort($values);
        $middle = intdiv($count, 2);
        if ($count % 2 === 1) {
            return $values[$middle];
        }
        return (int) round(($values[$middle - 1] + $values[$middle]) / 2);
    }

    /**
     * @param list<array<string, mixed>> $samples sample records (see EvaluationRunner)
     * @param int $totalSelected samples selected; the denominator is six times this
     * @return array<string, mixed>
     */
    public static function summarize(array $samples, int $totalSelected): array
    {
        $fields = [];
        foreach (EvaluationSet::FIELDS as $field) {
            $fields[$field] = [self::CORRECT => 0, self::WRONG => 0, self::MISSING => 0, self::ERROR => 0];
        }
        $ok = 0;
        $errored = 0;
        $notRun = 0;
        $proposed = 0;
        $proposedUnknown = 0;
        $returned = 0;
        $wall = [];
        $toolCalls = 0;
        $inputTokens = null;
        $outputTokens = null;
        foreach ($samples as $sample) {
            $status = $sample['status'] ?? '';
            if ($status === 'not_run') {
                $notRun++;
                continue;
            }
            foreach (EvaluationSet::FIELDS as $field) {
                $result = $sample['fields'][$field]['result'] ?? '';
                if (isset($fields[$field][$result])) {
                    $fields[$field][$result]++;
                }
            }
            $toolCalls += is_int($sample['tool_calls'] ?? null) ? $sample['tool_calls'] : 0;
            if (is_int($sample['input_tokens'] ?? null)) {
                $inputTokens = ($inputTokens ?? 0) + $sample['input_tokens'];
            }
            if (is_int($sample['output_tokens'] ?? null)) {
                $outputTokens = ($outputTokens ?? 0) + $sample['output_tokens'];
            }
            if ($status === 'error') {
                $errored++;
                continue;
            }
            $ok++;
            if (is_int($sample['wall_ms'] ?? null)) {
                $wall[] = $sample['wall_ms'];
            }
            if (is_int($sample['invalid_ids_proposed'] ?? null)) {
                $proposed += $sample['invalid_ids_proposed'];
            } else {
                $proposedUnknown++;
            }
            $returned += is_int($sample['invalid_ids_returned'] ?? null) ? $sample['invalid_ids_returned'] : 0;
        }

        $perField = [];
        $correct = 0;
        $wrong = 0;
        $missing = 0;
        $error = 0;
        foreach ($fields as $field => $counts) {
            $perField[$field] = $counts + ['accuracy' => self::ratio($counts[self::CORRECT], $totalSelected)];
            $correct += $counts[self::CORRECT];
            $wrong += $counts[self::WRONG];
            $missing += $counts[self::MISSING];
            $error += $counts[self::ERROR];
        }

        return [
            'samples_selected' => $totalSelected,
            'samples_ok' => $ok,
            'samples_error' => $errored,
            'samples_not_run' => $notRun,
            'fields' => $perField,
            'overall' => [
                'correct' => $correct,
                'total' => count(EvaluationSet::FIELDS) * $totalSelected,
                'accuracy' => self::ratio($correct, count(EvaluationSet::FIELDS) * $totalSelected),
            ],
            'counts' => [self::WRONG => $wrong, self::MISSING => $missing, self::ERROR => $error],
            'invalid_ids' => [
                'proposed' => $proposed,
                'proposed_unknown_samples' => $proposedUnknown,
                'returned' => $returned,
            ],
            'latency' => [
                'samples' => count($wall),
                'min_ms' => $wall === [] ? null : min($wall),
                'median_ms' => self::median($wall),
                'max_ms' => $wall === [] ? null : max($wall),
                'over_limit' => count(array_filter($wall, static fn (int $ms): bool => $ms > self::MAX_WALL_MS)),
            ],
            'tools' => ['tool_calls' => $toolCalls, 'input_tokens' => $inputTokens, 'output_tokens' => $outputTokens],
        ];
    }

    /**
     * The three success criteria. Evaluated only for a complete run; a subset reports n/a.
     *
     * accuracy: overall >= MIN_ACCURACY. invalid_ids: no id the model proposed was rejected by the
     * backend (and no sample with an unknown count, and none returned invalid). latency: the
     * maximum wall time <= MAX_WALL_MS (n/a without a successful sample).
     *
     * @param array<string, mixed> $summary
     * @return array{evaluated: bool, accuracy: array<string, mixed>, invalid_ids: array<string, mixed>, latency: array<string, mixed>, pass: ?bool}
     */
    public static function targets(array $summary, bool $complete): array
    {
        $accuracy = $summary['overall']['accuracy'];
        $invalid = $summary['invalid_ids'];
        $max = $summary['latency']['max_ms'];

        $accuracyStatus = $accuracy >= self::MIN_ACCURACY ? 'PASS' : 'FAIL';
        $invalidStatus = ($invalid['proposed'] === 0 && $invalid['proposed_unknown_samples'] === 0 && $invalid['returned'] === 0)
            ? 'PASS' : 'FAIL';
        $latencyStatus = $max === null ? 'n/a' : ($max <= self::MAX_WALL_MS ? 'PASS' : 'FAIL');
        if (!$complete) {
            $accuracyStatus = $invalidStatus = $latencyStatus = 'n/a';
        }
        $statuses = [$accuracyStatus, $invalidStatus, $latencyStatus];

        return [
            'evaluated' => $complete,
            'accuracy' => ['target' => '>= ' . (int) round(self::MIN_ACCURACY * 100) . '%', 'value' => $accuracy, 'status' => $accuracyStatus],
            'invalid_ids' => ['target' => '0 proposed ids rejected, 0 returned', 'value' => $invalid['proposed'], 'status' => $invalidStatus],
            'latency' => ['target' => '<= ' . self::MAX_WALL_MS . ' ms (max)', 'value' => $max, 'status' => $latencyStatus],
            'pass' => $complete ? !in_array('FAIL', $statuses, true) : null,
        ];
    }

    private static function ratio(int $part, int $whole): float
    {
        return $whole === 0 ? 0.0 : round($part / $whole, 4);
    }
}
