<?php

declare(strict_types=1);

namespace App\Evaluation;

/**
 * Builds and merges evaluation reports (feature ai-evaluation-set, docs/specs/ai-evaluation-set.md).
 * Scoring is pure, so a merged report recomputes its summary and targets from the merged
 * sample records. No I/O, no database, no config, no LLM.
 */
final class ReportMerger
{
    public const SCHEMA_VERSION = 1;

    /** The whitelisted keys of a sample record, in report order. */
    private const RECORD_KEYS = [
        'id', 'tags', 'status', 'error', 'fields', 'correct_fields', 'invalid_ids_proposed',
        'invalid_ids_returned', 'wall_ms', 'trace_latency_ms', 'tool_calls', 'tool_call_names',
        'input_tokens', 'output_tokens', 'log_row_id',
    ];

    /**
     * A report from sample records. complete is true only when every id of the set has a record
     * that ran (status ok or error).
     *
     * @param list<string> $allSetIds every sample id of the evaluation set
     * @param list<array<string, mixed>> $samples records in set order
     * @return array<string, mixed>
     */
    public static function build(
        string $provider,
        ?string $model,
        int $setVersion,
        array $allSetIds,
        array $samples,
        string $generatedAt,
    ): array {
        $ran = [];
        foreach ($samples as $record) {
            if ($record['status'] !== 'not_run') {
                $ran[] = $record['id'];
            }
        }
        $complete = array_diff($allSetIds, $ran) === [];
        $summary = Scorer::summarize($samples, count($samples));
        return [
            'schema_version' => self::SCHEMA_VERSION,
            'generated_at' => $generatedAt,
            'provider' => $provider,
            'model' => $model,
            'set_version' => $setVersion,
            'complete' => $complete,
            'selected_ids' => array_map(static fn (array $record): string => $record['id'], $samples),
            'samples' => $samples,
            'summary' => $summary,
            'targets' => Scorer::targets($summary, $complete),
        ];
    }

    /**
     * Combines two or more reports of one provider and set version with disjoint sample ids.
     * not_run records are dropped (the sample can come from another report).
     *
     * @param list<array<string, mixed>> $reports decoded report JSONs
     * @param list<string> $allSetIds
     * @return array<string, mixed>
     * @throws EvaluationException
     */
    public static function merge(array $reports, array $allSetIds, int $currentSetVersion, string $generatedAt): array
    {
        if (count($reports) < 2) {
            throw new EvaluationException('Merging needs at least two reports.');
        }
        $provider = null;
        $model = null;
        $samples = [];
        foreach ($reports as $index => $report) {
            $label = 'Report #' . ($index + 1);
            if (!is_array($report) || ($report['schema_version'] ?? null) !== self::SCHEMA_VERSION
                || !is_string($report['provider'] ?? null) || !is_int($report['set_version'] ?? null)
                || !is_array($report['samples'] ?? null) || !array_is_list($report['samples'])) {
                throw new EvaluationException($label . ' is not an evaluation report.');
            }
            if ($report['set_version'] !== $currentSetVersion) {
                throw new EvaluationException($label . ' was made with another evaluation set version.');
            }
            if ($provider !== null && $report['provider'] !== $provider) {
                throw new EvaluationException($label . ' is from another provider.');
            }
            $provider = $report['provider'];
            $reportModel = $report['model'] ?? null;
            if (is_string($reportModel) && $reportModel !== '') {
                if ($model !== null && $model !== $reportModel) {
                    throw new EvaluationException($label . ' used another model.');
                }
                $model = $reportModel;
            }
            foreach ($report['samples'] as $record) {
                if (!is_array($record) || !is_string($record['id'] ?? null) || !in_array($record['id'], $allSetIds, true)
                    || !is_string($record['status'] ?? null) || !is_array($record['fields'] ?? null)) {
                    throw new EvaluationException($label . ' holds an invalid sample record.');
                }
                if ($record['status'] === 'not_run') {
                    continue;
                }
                if (isset($samples[$record['id']])) {
                    throw new EvaluationException('Sample ' . $record['id'] . ' is in more than one report.');
                }
                $samples[$record['id']] = self::whitelist($record);
            }
        }

        $ordered = [];
        foreach ($allSetIds as $id) {
            if (isset($samples[$id])) {
                $ordered[] = $samples[$id];
            }
        }
        return self::build((string) $provider, $model, $currentSetVersion, $allSetIds, $ordered, $generatedAt);
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private static function whitelist(array $record): array
    {
        $copy = [];
        foreach (self::RECORD_KEYS as $key) {
            $copy[$key] = $record[$key] ?? null;
        }
        if (is_array($copy['error'])) {
            $copy['error'] = [
                'http_status' => $copy['error']['http_status'] ?? null,
                'code' => $copy['error']['code'] ?? null,
                'detail' => $copy['error']['detail'] ?? null,
            ];
        }
        if (!is_array($copy['tags'])) {
            $copy['tags'] = [];
        }
        if (!is_array($copy['tool_call_names'])) {
            $copy['tool_call_names'] = [];
        }
        return $copy;
    }
}
