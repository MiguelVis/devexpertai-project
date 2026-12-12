<?php

declare(strict_types=1);

namespace App\Evaluation;

/**
 * Renders an evaluation report as text (stdout), JSON and Markdown (feature ai-evaluation-set,
 * docs/specs/ai-evaluation-set.md, "CLI contract"). Pure: no I/O. Reports carry whitelisted
 * scalar fields only (see ReportMerger::build()); sample descriptions are never repeated.
 */
final class ReportFormatter
{
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR;

    /**
     * Removes every non-empty secret from $text, then the words Authorization and Bearer
     * (defense in depth: error texts never carry them).
     *
     * @param list<string> $secrets
     */
    public static function redact(string $text, array $secrets): string
    {
        foreach ($secrets as $secret) {
            if ($secret !== '') {
                $text = str_replace($secret, '[REDACTED]', $text);
            }
        }
        return preg_replace('/authorization|bearer/i', '[REDACTED]', $text) ?? '[REDACTED]';
    }

    /**
     * @param array<string, mixed> $report
     */
    public static function json(array $report): string
    {
        return json_encode($report, self::JSON_FLAGS) . "\n";
    }

    /**
     * @param array{provider: string, model: ?string, set_version: int, database?: string, selected: int} $info
     */
    public static function header(array $info): string
    {
        $lines = [
            'AI Prefill evaluation',
            'Provider: ' . $info['provider'],
            'Model: ' . ($info['model'] ?? '(known after the first run)'),
            'Set version: ' . $info['set_version'],
        ];
        if (isset($info['database'])) {
            $lines[] = 'Database: ' . $info['database'];
        }
        $lines[] = 'Samples selected: ' . $info['selected'];
        return implode("\n", $lines) . "\n";
    }

    /**
     * One line per sample: "e02 OK 5/6 wall 3120 ms tools 3 tok 4100/230 invalid 0/0" plus the
     * wrong / missing fields with expected vs actual labels.
     *
     * @param array<string, mixed> $record
     */
    public static function sampleLine(array $record): string
    {
        $id = (string) $record['id'];
        if ($record['status'] === 'not_run') {
            return $id . ' NOT_RUN';
        }
        $wall = 'wall ' . self::value($record['wall_ms']) . ' ms';
        if ($record['status'] === 'error') {
            $error = is_array($record['error']) ? $record['error'] : [];
            return $id . ' ERROR ' . self::value($error['http_status'] ?? null) . ' ' . self::value($error['code'] ?? null)
                . ' 0/6 ' . $wall;
        }
        $line = $id . ' OK ' . $record['correct_fields'] . '/6 ' . $wall
            . ' tools ' . self::value($record['tool_calls'])
            . ' tok ' . self::value($record['input_tokens']) . '/' . self::value($record['output_tokens'])
            . ' invalid ' . self::value($record['invalid_ids_proposed']) . '/' . self::value($record['invalid_ids_returned']);
        foreach ($record['fields'] as $field => $score) {
            if ($score['result'] === Scorer::WRONG || $score['result'] === Scorer::MISSING) {
                $line .= ' | ' . $field . ' ' . $score['result'] . ' exp ' . self::label($score['expected'])
                    . ' got ' . self::label($score['actual']);
            }
        }
        return $line;
    }

    /**
     * The summary block: per-field table, overall, counts, invalid ids, latency, totals, targets.
     *
     * @param array<string, mixed> $report
     * @param list<string> $paths report files written
     */
    public static function summary(array $report, ?float $runSeconds = null, array $paths = []): string
    {
        $s = $report['summary'];
        $lines = ['', 'Summary (' . ($report['complete'] ? 'complete run' : 'subset or incomplete run, targets not evaluated') . ')'];
        $lines[] = sprintf('%-10s %7s %6s %7s %6s %9s', 'field', 'correct', 'wrong', 'missing', 'error', 'accuracy');
        foreach ($s['fields'] as $field => $f) {
            $lines[] = sprintf('%-10s %7d %6d %7d %6d %9s', $field, $f['correct'], $f['wrong'], $f['missing'], $f['error'], self::percent($f['accuracy']));
        }
        $lines[] = 'Overall: ' . $s['overall']['correct'] . '/' . $s['overall']['total'] . ' fields correct = ' . self::percent($s['overall']['accuracy']);
        $lines[] = 'Wrong: ' . $s['counts']['wrong'] . ', missing: ' . $s['counts']['missing'] . ', error: ' . $s['counts']['error']
            . ' (errored samples: ' . $s['samples_error'] . ', not run: ' . $s['samples_not_run'] . ')';
        $lines[] = 'Invalid ids: proposed by the model and rejected by the backend ' . $s['invalid_ids']['proposed']
            . ($s['invalid_ids']['proposed_unknown_samples'] > 0 ? ' (unknown for ' . $s['invalid_ids']['proposed_unknown_samples'] . ' samples)' : '')
            . '; returned to the frontend ' . $s['invalid_ids']['returned'];
        $l = $s['latency'];
        $lines[] = 'Latency wall (ms): min ' . self::value($l['min_ms']) . ', median ' . self::value($l['median_ms'])
            . ', max ' . self::value($l['max_ms']) . '; above ' . Scorer::MAX_WALL_MS . ' ms: ' . $l['over_limit'];
        $lines[] = 'Tool calls: ' . $s['tools']['tool_calls'] . ', input tokens: ' . self::value($s['tools']['input_tokens'])
            . ', output tokens: ' . self::value($s['tools']['output_tokens']);
        $t = $report['targets'];
        $lines[] = 'Target accuracy ' . $t['accuracy']['target'] . ': ' . $t['accuracy']['status'];
        $lines[] = 'Target invalid ids ' . $t['invalid_ids']['target'] . ': ' . $t['invalid_ids']['status'];
        $lines[] = 'Target latency ' . $t['latency']['target'] . ': ' . $t['latency']['status'];
        if ($runSeconds !== null) {
            $lines[] = sprintf('Run wall-clock: %.1f s', $runSeconds);
        }
        foreach ($paths as $path) {
            $lines[] = 'Report: ' . $path;
        }
        return implode("\n", $lines) . "\n";
    }

    /**
     * Header, one line per sample and the summary (what the CLI prints, in one string).
     *
     * @param array<string, mixed> $report
     */
    public static function text(array $report): string
    {
        $text = self::header([
            'provider' => $report['provider'],
            'model' => $report['model'],
            'set_version' => $report['set_version'],
            'selected' => count($report['samples']),
        ]);
        foreach ($report['samples'] as $record) {
            $text .= self::sampleLine($record) . "\n";
        }
        return $text . self::summary($report);
    }

    /**
     * @param array<string, mixed> $report
     */
    public static function markdown(array $report): string
    {
        $s = $report['summary'];
        $t = $report['targets'];
        $out = ['# AI Prefill evaluation: ' . $report['provider'], ''];
        $out[] = '- Generated: ' . $report['generated_at'];
        $out[] = '- Provider: `' . $report['provider'] . '`, model: `' . ($report['model'] ?? 'unknown') . '`';
        $out[] = '- Evaluation set version: ' . $report['set_version'];
        $out[] = '- Complete: ' . ($report['complete'] ? 'yes' : 'no (targets not evaluated)');
        $out[] = '- Samples: ' . implode(', ', $report['selected_ids']);
        $out[] = '';
        $out[] = '## Targets';
        $out[] = '';
        $out[] = '| Criterion | Target | Value | Result |';
        $out[] = '| --- | --- | --- | --- |';
        $out[] = '| Fields correct | ' . $t['accuracy']['target'] . ' | ' . self::percent($t['accuracy']['value']) . ' | ' . $t['accuracy']['status'] . ' |';
        $out[] = '| Invalid ids (proposed and rejected) | ' . $t['invalid_ids']['target'] . ' | ' . $t['invalid_ids']['value'] . ' | ' . $t['invalid_ids']['status'] . ' |';
        $out[] = '| Latency (max wall) | ' . $t['latency']['target'] . ' | ' . self::value($t['latency']['value']) . ' | ' . $t['latency']['status'] . ' |';
        $out[] = '';
        $out[] = '## Summary';
        $out[] = '';
        $out[] = '| Field | Correct | Wrong | Missing | Error | Accuracy |';
        $out[] = '| --- | --- | --- | --- | --- | --- |';
        foreach ($s['fields'] as $field => $f) {
            $out[] = '| ' . $field . ' | ' . $f['correct'] . ' | ' . $f['wrong'] . ' | ' . $f['missing'] . ' | ' . $f['error'] . ' | ' . self::percent($f['accuracy']) . ' |';
        }
        $out[] = '';
        $out[] = '- Overall: ' . $s['overall']['correct'] . '/' . $s['overall']['total'] . ' = ' . self::percent($s['overall']['accuracy']);
        $out[] = '- Samples: ' . $s['samples_ok'] . ' ok, ' . $s['samples_error'] . ' errored, ' . $s['samples_not_run'] . ' not run';
        $out[] = '- Invalid ids: proposed and rejected ' . $s['invalid_ids']['proposed']
            . ($s['invalid_ids']['proposed_unknown_samples'] > 0 ? ' (unknown for ' . $s['invalid_ids']['proposed_unknown_samples'] . ' samples)' : '')
            . ', returned to the frontend ' . $s['invalid_ids']['returned'];
        $l = $s['latency'];
        $out[] = '- Latency wall (ms): min ' . self::value($l['min_ms']) . ', median ' . self::value($l['median_ms'])
            . ', max ' . self::value($l['max_ms']) . ', above ' . Scorer::MAX_WALL_MS . ' ms: ' . $l['over_limit'];
        $out[] = '- Tool calls: ' . $s['tools']['tool_calls'] . ', input tokens: ' . self::value($s['tools']['input_tokens'])
            . ', output tokens: ' . self::value($s['tools']['output_tokens']);
        $out[] = '';
        $out[] = '## Samples';
        $out[] = '';
        $out[] = '| Id | Tags | Status | Correct | Wall ms | Agent ms | Tools | Tokens in/out | Invalid prop/ret | Notes |';
        $out[] = '| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |';
        foreach ($report['samples'] as $r) {
            $notes = [];
            if ($r['status'] === 'error') {
                $error = is_array($r['error']) ? $r['error'] : [];
                $notes[] = 'error ' . self::value($error['http_status'] ?? null) . ' ' . self::value($error['code'] ?? null)
                    . (isset($error['detail']) ? ' (' . $error['detail'] . ')' : '');
            }
            foreach ($r['fields'] as $field => $score) {
                if ($score['result'] === Scorer::WRONG || $score['result'] === Scorer::MISSING) {
                    $notes[] = $field . ' ' . $score['result'] . ': expected ' . self::label($score['expected']) . ', got ' . self::label($score['actual']);
                }
            }
            $out[] = '| ' . $r['id'] . ' | ' . implode(', ', $r['tags']) . ' | ' . $r['status'] . ' | ' . $r['correct_fields'] . '/6 | '
                . self::value($r['wall_ms']) . ' | ' . self::value($r['trace_latency_ms']) . ' | ' . self::value($r['tool_calls']) . ' | '
                . self::value($r['input_tokens']) . '/' . self::value($r['output_tokens']) . ' | '
                . self::value($r['invalid_ids_proposed']) . '/' . self::value($r['invalid_ids_returned']) . ' | '
                . str_replace('|', '/', implode('; ', $notes)) . ' |';
        }
        return implode("\n", $out) . "\n";
    }

    private static function percent(float|int $ratio): string
    {
        return number_format($ratio * 100, 1, '.', '') . '%';
    }

    private static function value(mixed $value): string
    {
        return $value === null ? '-' : (string) $value;
    }

    private static function label(mixed $value): string
    {
        return $value === null ? 'null' : '"' . $value . '"';
    }
}
