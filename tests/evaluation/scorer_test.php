<?php
// Tests for App\Evaluation\Scorer, ReportMerger::build/merge and ReportFormatter (feature
// ai-evaluation-set, docs/specs/ai-evaluation-set.md, "Scoring Definitions"). Connection-free,
// zero LLM calls.

declare(strict_types=1);

use App\Auth\AuthenticatedUser;
use App\Evaluation\EvaluationException;
use App\Evaluation\ReportFormatter;
use App\Evaluation\ReportMerger;
use App\Evaluation\ResolvedSample;
use App\Evaluation\Scorer;

/**
 * @param array<string, int|string|null> $expected
 */
function eval_scorer_sample(array $expected = []): ResolvedSample
{
    $base = ['location' => 1, 'level1' => 1, 'level2' => 10, 'level3' => 100, 'priority' => 'HIGH', 'assignee' => null];
    return new ResolvedSample('e01', ['plain'], 'descripcion', new AuthenticatedUser(7, 'Pablo', 'Vázquez'), array_replace($base, $expected));
}

/**
 * The endpoint's six-key prefill shape.
 *
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function eval_scorer_prefill(array $overrides = []): array
{
    $base = [
        'location' => ['id' => 1, 'name' => '214'], 'level1_typology' => ['id' => 1, 'name' => 'Avería'],
        'level2_typology' => ['id' => 10, 'name' => 'Climatización'], 'level3_typology' => ['id' => 100, 'name' => 'AC no enfría'],
        'priority' => ['code' => 'HIGH', 'name' => 'Alta'], 'assignee' => null,
    ];
    return array_replace($base, $overrides);
}

/**
 * @return array<string, string> field => result
 */
function eval_scorer_results(array $fields): array
{
    return array_map(static fn (array $f): string => $f['result'], $fields);
}

/**
 * @param list<int> $wall
 * @return list<array<string, mixed>>
 */
function eval_scorer_records(array $wall): array
{
    $records = [];
    foreach ($wall as $i => $ms) {
        $records[] = eval_test_record(sprintf('e%02d', $i + 1), $ms);
    }
    return $records;
}

return [
    'scoring table: correct, wrong, missing, expected-null correct, expected-null wrong' => function (): void {
        $correct = Scorer::scoreFields(eval_scorer_sample(), eval_scorer_prefill());
        assert_same(['location' => 'correct', 'level1' => 'correct', 'level2' => 'correct', 'level3' => 'correct', 'priority' => 'correct', 'assignee' => 'correct'], eval_scorer_results($correct));
        assert_same(['expected' => 10, 'actual' => 10, 'result' => 'correct'], $correct['level2']);

        $wrong = Scorer::scoreFields(eval_scorer_sample(), eval_scorer_prefill(['location' => ['id' => 2, 'name' => 'x']]));
        assert_same('wrong', $wrong['location']['result']);
        assert_same(2, $wrong['location']['actual']);

        $missing = Scorer::scoreFields(eval_scorer_sample(), eval_scorer_prefill(['location' => null]));
        assert_same('missing', $missing['location']['result']);
        assert_same(null, $missing['location']['actual']);

        $nullOk = Scorer::scoreFields(eval_scorer_sample(['assignee' => null]), eval_scorer_prefill(['assignee' => null]));
        assert_same('correct', $nullOk['assignee']['result']);

        $invented = Scorer::scoreFields(eval_scorer_sample(['assignee' => null]), eval_scorer_prefill(['assignee' => ['id' => 9, 'first_name' => 'a', 'last_names' => 'b']]));
        assert_same('wrong', $invented['assignee']['result'], 'a non-null value where null is expected is wrong.');
        assert_same(9, $invented['assignee']['actual']);

        $overfilled = Scorer::scoreFields(
            eval_scorer_sample(['level3' => null, 'priority' => null]),
            eval_scorer_prefill()
        );
        assert_same('wrong', $overfilled['level3']['result']);
        assert_same('wrong', $overfilled['priority']['result']);
    },

    'a wrong L3 also fails the priority only through the priority value (no cascade correction)' => function (): void {
        $fields = Scorer::scoreFields(
            eval_scorer_sample(),
            eval_scorer_prefill(['level3_typology' => ['id' => 101, 'name' => 'Otro'], 'priority' => ['code' => 'LOW', 'name' => 'Baja']])
        );
        assert_same('wrong', $fields['level3']['result']);
        assert_same('wrong', $fields['priority']['result']);
        assert_same('correct', $fields['level2']['result'], 'no partial credit shifts to the other fields.');
    },

    'an errored sample (no prefill) scores six error fields' => function (): void {
        $fields = Scorer::scoreFields(eval_scorer_sample(), null);
        assert_same(6, count($fields));
        foreach ($fields as $field) {
            assert_same('error', $field['result']);
            assert_same(null, $field['actual']);
        }
    },

    'summary: per-field and overall accuracy on a hand-built set, errors stay in the denominator' => function (): void {
        $a = eval_test_record('e01', 1000, ['level3' => 'wrong', 'priority' => 'wrong']);
        $b = eval_test_record('e02', 2000, ['assignee' => 'missing']);
        $error = eval_test_record('e03', 50);
        $error['status'] = 'error';
        $error['correct_fields'] = 0;
        foreach ($error['fields'] as $field => $f) {
            $error['fields'][$field]['result'] = 'error';
        }
        $error['invalid_ids_proposed'] = null;
        $error['invalid_ids_returned'] = null;

        $summary = Scorer::summarize([$a, $b, $error], 3);
        assert_same(3, $summary['samples_selected']);
        assert_same(2, $summary['samples_ok']);
        assert_same(1, $summary['samples_error']);
        assert_same(18, $summary['overall']['total']);
        assert_same(9, $summary['overall']['correct'], 'a: 4, b: 5, errored: 0.');
        assert_same(0.5, $summary['overall']['accuracy']);
        assert_same(['correct' => 1, 'wrong' => 1, 'missing' => 0, 'error' => 1, 'accuracy' => 0.3333], $summary['fields']['level3']);
        assert_same(['wrong' => 2, 'missing' => 1, 'error' => 6], $summary['counts']);
        assert_same(0, $summary['invalid_ids']['proposed']);
        assert_same(0, $summary['invalid_ids']['proposed_unknown_samples'], 'an errored sample is not an unknown count.');
        assert_same(6, $summary['tools']['tool_calls'], 'tool calls are totalled over every sample that ran (2 each).');
        assert_same(300, $summary['tools']['input_tokens']);
    },

    'median: odd, even (rounded mean of the middle two), one value, empty' => function (): void {
        assert_same(3, Scorer::median([5, 1, 3]));
        assert_same(3, Scorer::median([1, 2, 4, 9]), 'mean of 2 and 4.');
        assert_same(3, Scorer::median([2, 3]), '(2+3)/2 = 2.5 rounds to 3.');
        assert_same(7, Scorer::median([7]));
        assert_same(null, Scorer::median([]));
    },

    'latency summary: min, median, max and the count above 15 s, errors excluded' => function (): void {
        $records = eval_scorer_records([1000, 16000, 3000, 15000]);
        $error = eval_test_record('e05', 99999);
        $error['status'] = 'error';
        $records[] = $error;
        $latency = Scorer::summarize($records, 5)['latency'];
        assert_same(4, $latency['samples']);
        assert_same(1000, $latency['min_ms']);
        assert_same(9000, $latency['median_ms'], 'mean of 3000 and 15000.');
        assert_same(16000, $latency['max_ms']);
        assert_same(1, $latency['over_limit'], '15000 is not above the limit.');
    },

    'targets: pass, each failing criterion, and n/a for a subset' => function (): void {
        $pass = Scorer::summarize(eval_scorer_records([1000, 2000]), 2);
        $targets = Scorer::targets($pass, true);
        assert_same(true, $targets['pass']);
        assert_same('PASS', $targets['accuracy']['status']);

        $slow = Scorer::targets(Scorer::summarize(eval_scorer_records([1000, 15001]), 2), true);
        assert_same('FAIL', $slow['latency']['status']);
        assert_same(false, $slow['pass']);

        $edge = Scorer::targets(Scorer::summarize(eval_scorer_records([15000]), 1), true);
        assert_same('PASS', $edge['latency']['status'], '15000 ms is within the target.');

        $inaccurate = Scorer::targets(Scorer::summarize([
            eval_test_record('e01', 100, ['level1' => 'wrong', 'level2' => 'wrong', 'level3' => 'wrong', 'priority' => 'wrong', 'assignee' => 'wrong']),
        ], 1), true);
        assert_same('FAIL', $inaccurate['accuracy']['status']);

        $exact = Scorer::targets(Scorer::summarize([eval_test_record('e01', 100, ['assignee' => 'wrong'])], 1), true);
        assert_same('PASS', $exact['accuracy']['status'], '5/6 is above 80%.');
        $edgeAcc = Scorer::summarize([
            eval_test_record('e01', 100), eval_test_record('e02', 100), eval_test_record('e03', 100), eval_test_record('e04', 100),
            eval_test_record('e05', 100, ['level1' => 'wrong', 'level2' => 'wrong', 'level3' => 'wrong', 'priority' => 'wrong', 'assignee' => 'wrong', 'location' => 'wrong']),
        ], 5);
        assert_same(0.8, $edgeAcc['overall']['accuracy']);
        assert_same('PASS', Scorer::targets($edgeAcc, true)['accuracy']['status'], 'exactly 80% passes.');

        $proposed = Scorer::targets(Scorer::summarize([eval_test_record('e01', 100, [], 1, 0)], 1), true);
        assert_same('FAIL', $proposed['invalid_ids']['status'], 'a rejected model id fails the target.');
        $returned = Scorer::targets(Scorer::summarize([eval_test_record('e01', 100, [], 0, 1)], 1), true);
        assert_same('FAIL', $returned['invalid_ids']['status']);

        $subset = Scorer::targets($pass, false);
        assert_same(false, $subset['evaluated']);
        assert_same('n/a', $subset['accuracy']['status']);
        assert_same('n/a', $subset['invalid_ids']['status']);
        assert_same('n/a', $subset['latency']['status']);
        assert_same(null, $subset['pass']);
    },

    'proposedInvalid: blanked id, cascade, parser-rejected value, unusable output' => function (): void {
        $full = ['location' => ['id' => 1], 'level1_typology' => ['id' => 1], 'level2_typology' => ['id' => 10],
            'level3_typology' => ['id' => 100], 'priority' => ['code' => 'HIGH'], 'assignee' => null];
        $raw = eval_test_answer(['location_id' => 1, 'level1_typology_id' => 1, 'level2_typology_id' => 10, 'level3_typology_id' => 100]);
        assert_same(0, Scorer::proposedInvalid($raw, $full));

        $blankedLocation = eval_test_answer(['location_id' => 999, 'level1_typology_id' => 1]);
        assert_same(1, Scorer::proposedInvalid($blankedLocation, ['location' => null, 'level1_typology' => ['id' => 1]] + $full));

        $cascade = eval_test_answer(['location_id' => 1, 'level1_typology_id' => 1, 'level2_typology_id' => 55, 'level3_typology_id' => 100]);
        assert_same(2, Scorer::proposedInvalid($cascade, ['level2_typology' => null, 'level3_typology' => null, 'priority' => null] + $full), 'L2 and the L3 below it.');

        $parserRejected = '{"location_id": "4", "level1_typology_id": 0, "level2_typology_id": 1.5, "level3_typology_id": null, "assignee_user_id": null, "notes": []}';
        assert_same(0, Scorer::proposedInvalid($parserRejected, array_fill_keys(['location', 'level1_typology', 'level2_typology', 'level3_typology', 'priority', 'assignee'], null)), 'strings, 0 and floats are not ids.');

        assert_same(null, Scorer::proposedInvalid('no json here', $full));
        assert_same(null, Scorer::proposedInvalid(null, $full));
        assert_same(null, Scorer::proposedInvalid('', $full));
    },

    'ReportMerger::build marks complete only when every id of the set ran' => function (): void {
        $ids = ['e01', 'e02'];
        $both = ReportMerger::build('devexpert', 'm', 1, $ids, [eval_test_record('e01'), eval_test_record('e02')], '2026-12-07T00:00:00Z');
        assert_same(true, $both['complete']);
        assert_same(['e01', 'e02'], $both['selected_ids']);
        assert_same(1, $both['schema_version']);
        assert_same(true, $both['targets']['evaluated']);

        $one = ReportMerger::build('devexpert', 'm', 1, $ids, [eval_test_record('e01')], '2026-12-07T00:00:00Z');
        assert_same(false, $one['complete']);
        assert_same('n/a', $one['targets']['accuracy']['status']);

        $notRun = eval_test_record('e02');
        $notRun['status'] = 'not_run';
        $aborted = ReportMerger::build('devexpert', 'm', 1, $ids, [eval_test_record('e01'), $notRun], '2026-12-07T00:00:00Z');
        assert_same(false, $aborted['complete']);
        assert_same(1, $aborted['summary']['samples_not_run']);
    },

    'ReportMerger::merge combines disjoint subset reports and refuses the rest' => function (): void {
        $ids = ['e01', 'e02', 'e03'];
        $a = ReportMerger::build('devexpert', 'm', 1, $ids, [eval_test_record('e01'), eval_test_record('e02')], 't');
        $b = ReportMerger::build('devexpert', 'm', 1, $ids, [eval_test_record('e03', 2500)], 't');
        $merged = ReportMerger::merge([$b, $a], $ids, 1, '2026-12-07T01:00:00Z');
        assert_same(true, $merged['complete']);
        assert_same(['e01', 'e02', 'e03'], $merged['selected_ids']);
        assert_same(3, $merged['summary']['samples_ok']);
        assert_same(2500, $merged['summary']['latency']['max_ms']);
        assert_same('2026-12-07T01:00:00Z', $merged['generated_at']);

        assert_throws(static fn () => ReportMerger::merge([$a], $ids, 1, 't'), EvaluationException::class, 'one report.');
        assert_throws(static fn () => ReportMerger::merge([$a, $a], $ids, 1, 't'), EvaluationException::class, 'overlapping ids.');
        $other = ReportMerger::build('anthropic', 'm', 1, $ids, [eval_test_record('e03')], 't');
        assert_throws(static fn () => ReportMerger::merge([$a, $other], $ids, 1, 't'), EvaluationException::class, 'other provider.');
        $otherVersion = ReportMerger::build('devexpert', 'm', 2, $ids, [eval_test_record('e03')], 't');
        assert_throws(static fn () => ReportMerger::merge([$a, $otherVersion], $ids, 1, 't'), EvaluationException::class, 'other set version.');
        $otherModel = ReportMerger::build('devexpert', 'n', 1, $ids, [eval_test_record('e03')], 't');
        assert_throws(static fn () => ReportMerger::merge([$a, $otherModel], $ids, 1, 't'), EvaluationException::class, 'other model.');
        assert_throws(static fn () => ReportMerger::merge([$a, ['schema_version' => 1]], $ids, 1, 't'), EvaluationException::class, 'not a report.');

        $partial = ReportMerger::merge([$a, ReportMerger::build('devexpert', 'm', 1, $ids, [], 't')], $ids, 1, 't');
        assert_same(false, $partial['complete'], 'a merge that lacks e03 is not complete.');
    },

    'formatter: text, JSON and Markdown agree, show the median and carry no extra data' => function (): void {
        $ids = ['e01', 'e02'];
        $records = [eval_test_record('e01', 1000, ['level3' => 'wrong']), eval_test_record('e02', 3000)];
        $report = ReportMerger::build('devexpert', 'model-x', 1, $ids, $records, '2026-12-07T00:00:00Z');
        $text = ReportFormatter::text($report);
        assert_contains('e01 OK 5/6 wall 1000 ms tools 2 tok 100/10 invalid 0/0 | level3 wrong exp "x" got "x"', $text);
        assert_contains('median 2000', $text);
        assert_contains('PASS', $text);
        $markdown = ReportFormatter::markdown($report);
        assert_contains('| e01 | plain | ok | 5/6 |', $markdown);
        assert_contains('median 2000', $markdown);
        $json = json_decode(ReportFormatter::json($report), true);
        assert_same(array_keys($report), array_keys($json));
        assert_same(['id', 'tags', 'status', 'error', 'fields', 'correct_fields', 'invalid_ids_proposed', 'invalid_ids_returned', 'wall_ms', 'trace_latency_ms', 'tool_calls', 'tool_call_names', 'input_tokens', 'output_tokens', 'log_row_id'], array_keys($json['samples'][0]));
        foreach ([$text, $markdown, ReportFormatter::json($report)] as $output) {
            assert_true(!str_contains($output, 'descripcion'), 'descriptions are not repeated.');
        }
    },

    'redact removes secrets, Authorization and Bearer' => function (): void {
        $clean = ReportFormatter::redact('x sk-FAKE-123 y Authorization: Bearer sk-FAKE-123', ['sk-FAKE-123', '']);
        assert_true(!str_contains($clean, 'sk-FAKE-123'), 'key removed.');
        assert_true(!str_contains(strtolower($clean), 'authorization'), 'Authorization removed.');
        assert_true(!str_contains(strtolower($clean), 'bearer'), 'Bearer removed.');
        assert_same('plain text', ReportFormatter::redact('plain text', []));
    },
];
