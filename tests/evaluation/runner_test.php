<?php
// Tests for App\Evaluation\EvaluationRunner (feature ai-evaluation-set,
// docs/specs/ai-evaluation-set.md). Zero LLM calls: every agent uses a scripted LlmProvider or a
// stub LlmTransport. Live: runs only against the disposable hm_* database named in
// config/config.php (otherwise one SKIP line); each test seeds a fresh schema with Seeder::run
// (random passwords, never the configured ones) and the last one re-applies db/schema.sql.

declare(strict_types=1);

use App\Evaluation\EvaluationRunner;
use App\Evaluation\EvaluationSet;
use App\Evaluation\ReportFormatter;
use App\Evaluation\ReportMerger;
use App\Evaluation\ResolvedSample;
use App\Llm\LlmException;
use App\Llm\LlmHttpResponse;
use App\Llm\LlmProviderFactory;
use App\Prefill\PrefillAgent;
use App\Tools\ToolRegistry;

$tests = [];

$skipReason = test_db_skip_reason();
if ($skipReason !== null) {
    echo "SKIP tests/evaluation/runner_test.php (live tests): {$skipReason}\n";
    return $tests;
}

/**
 * Seeds a fresh database and resolves the given sample ids.
 *
 * @param list<string> $ids
 * @return array{0: PDO, 1: \App\Evaluation\EntityResolver, 2: list<ResolvedSample>}
 */
$setup = static function (array $ids): array {
    $pdo = eval_test_seeded_pdo();
    $resolver = eval_test_resolver($pdo);
    $samples = array_map(
        static fn (array $sample): ResolvedSample => $resolver->resolve($sample),
        EvaluationSet::load(APP_ROOT . '/eval/samples.json')->select($ids)
    );
    return [$pdo, $resolver, $samples];
};

$logCount = static fn (PDO $pdo): int => (int) $pdo->query('SELECT COUNT(*) FROM ai_prefill_log')->fetchColumn();

$tests['scripted run: tool use then perfect answer gives the expected record and one log row'] = function () use ($setup, $logCount): void {
    [$pdo, $resolver, $samples] = $setup(['e01']);
    try {
        $provider = new EvalTestProvider([eval_test_tool('list_locations'), eval_test_final(eval_test_perfect_answer($samples[0]), ['input_tokens' => 11, 'output_tokens' => 4])]);
        $runner = new EvaluationRunner($pdo, eval_test_agent_factory($provider, $pdo), $resolver);
        $record = $runner->runSample($samples[0]);

        assert_same('e01', $record['id']);
        assert_same('ok', $record['status']);
        assert_same(null, $record['error']);
        assert_same(6, $record['correct_fields']);
        assert_same(['location' => ['expected' => '214', 'actual' => '214', 'result' => 'correct'],
            'level1' => ['expected' => 'Avería', 'actual' => 'Avería', 'result' => 'correct'],
            'level2' => ['expected' => 'Climatización', 'actual' => 'Climatización', 'result' => 'correct'],
            'level3' => ['expected' => 'AC no enfría', 'actual' => 'AC no enfría', 'result' => 'correct'],
            'priority' => ['expected' => 'HIGH', 'actual' => 'HIGH', 'result' => 'correct'],
            'assignee' => ['expected' => null, 'actual' => null, 'result' => 'correct']], $record['fields']);
        assert_same(0, $record['invalid_ids_proposed']);
        assert_same(0, $record['invalid_ids_returned']);
        assert_same(1, $record['tool_calls']);
        assert_same(['list_locations'], $record['tool_call_names']);
        assert_same(31, $record['input_tokens']);
        assert_same(12, $record['output_tokens']);
        assert_true(is_int($record['wall_ms']) && $record['wall_ms'] >= 0, 'wall_ms.');
        assert_true(is_int($record['trace_latency_ms']), 'trace latency from the log row.');
        assert_same(1, $logCount($pdo), 'one log row per sample.');
        assert_same((int) $pdo->query('SELECT MAX(id) FROM ai_prefill_log')->fetchColumn(), $record['log_row_id']);
        assert_same('stub-model', $runner->model());
        assert_same(2, $provider->calls);
    } finally {
        eval_test_reset_schema($pdo);
    }
};

$tests['a wrong and a missing field are scored, the self-assignment is read from the answer'] = function () use ($setup): void {
    [$pdo, $resolver, $samples] = $setup(['e02']);
    try {
        $expected = $samples[0]->expected;
        $answer = eval_test_answer([
            'location_id' => $expected['location'] + 1,
            'level1_typology_id' => $expected['level1'],
            'level2_typology_id' => $expected['level2'],
            'level3_typology_id' => $expected['level3'],
            'assignee_user_id' => null,
        ]);
        $runner = new EvaluationRunner($pdo, eval_test_agent_factory(new EvalTestProvider([eval_test_final($answer)]), $pdo), $resolver);
        $record = $runner->runSample($samples[0]);
        assert_same('wrong', $record['fields']['location']['result']);
        assert_same('missing', $record['fields']['assignee']['result']);
        assert_same('Juan García Solo', $record['fields']['assignee']['expected']);
        assert_same(4, $record['correct_fields']);
    } finally {
        eval_test_reset_schema($pdo);
    }
};

$tests['a proposed location 999 is blanked: proposed 1, returned 0'] = function () use ($setup): void {
    [$pdo, $resolver, $samples] = $setup(['e01']);
    try {
        $answer = eval_test_answer([
            'location_id' => 999,
            'level1_typology_id' => $samples[0]->expected['level1'],
            'level2_typology_id' => $samples[0]->expected['level2'],
            'level3_typology_id' => $samples[0]->expected['level3'],
        ]);
        $runner = new EvaluationRunner($pdo, eval_test_agent_factory(new EvalTestProvider([eval_test_final($answer)]), $pdo), $resolver);
        $record = $runner->runSample($samples[0]);
        assert_same('ok', $record['status']);
        assert_same(1, $record['invalid_ids_proposed']);
        assert_same(0, $record['invalid_ids_returned']);
        assert_same('missing', $record['fields']['location']['result']);
        assert_same(5, $record['correct_fields']);
    } finally {
        eval_test_reset_schema($pdo);
    }
};

$tests['a valid L2 under another L1 cascades: the L2 and the L3 below it count as proposed invalid'] = function () use ($setup): void {
    [$pdo, $resolver, $samples] = $setup(['e01', 'e12']);
    try {
        // e12's L2 (Preventivo > Piscina) under e01's L1 (Avería): valid ids, wrong chain.
        $answer = eval_test_answer([
            'location_id' => $samples[0]->expected['location'],
            'level1_typology_id' => $samples[0]->expected['level1'],
            'level2_typology_id' => $samples[1]->expected['level2'],
            'level3_typology_id' => $samples[1]->expected['level3'],
        ]);
        $runner = new EvaluationRunner($pdo, eval_test_agent_factory(new EvalTestProvider([eval_test_final($answer)]), $pdo), $resolver);
        $record = $runner->runSample($samples[0]);
        assert_same(2, $record['invalid_ids_proposed']);
        assert_same(0, $record['invalid_ids_returned']);
        assert_same('missing', $record['fields']['level2']['result']);
        assert_same('missing', $record['fields']['level3']['result']);
        assert_same('missing', $record['fields']['priority']['result']);
    } finally {
        eval_test_reset_schema($pdo);
    }
};

$tests['an LlmException 429 is a sample error (503, six error fields) and the run continues'] = function () use ($setup, $logCount): void {
    [$pdo, $resolver, $samples] = $setup(['e01', 'e02']);
    try {
        $provider = new EvalTestProvider([
            new LlmException(LlmException::HTTP, 'LLM provider answered with HTTP 429.', 429),
            eval_test_final(eval_test_perfect_answer($samples[1])),
        ]);
        $runner = new EvaluationRunner($pdo, eval_test_agent_factory($provider, $pdo), $resolver);
        $seen = [];
        $records = $runner->run($samples, 3, static function (array $record) use (&$seen): void {
            $seen[] = $record['id'];
        });
        assert_same(['e01', 'e02'], $seen, 'the callback is called per sample.');

        $failed = $records[0];
        assert_same('error', $failed['status']);
        assert_same(503, $failed['error']['http_status']);
        assert_same('AI_PREFILL_UNAVAILABLE', $failed['error']['code']);
        assert_true(is_string($failed['error']['detail']) && str_contains($failed['error']['detail'], 'HTTP 429'), 'detail from the log row error text.');
        assert_same(0, $failed['correct_fields']);
        foreach ($failed['fields'] as $field) {
            assert_same('error', $field['result']);
            assert_same(null, $field['actual']);
        }
        assert_same(null, $failed['invalid_ids_proposed']);
        assert_same(null, $failed['invalid_ids_returned']);
        assert_same('ok', $records[1]['status'], 'the next sample still runs.');
        assert_same(6, $records[1]['correct_fields']);
        assert_same(2, $logCount($pdo), 'controlled failures are logged too.');

        $report = ReportMerger::build('stubprov', $runner->model(), 1, ['e01', 'e02'], $records, 't');
        assert_same(true, $report['complete']);
        assert_same(1, $report['summary']['samples_error']);
        assert_same(false, $report['targets']['pass'], 'errors depress accuracy below 80%: 6 of 12 fields.');
    } finally {
        eval_test_reset_schema($pdo);
    }
};

$tests['an unexpected throwable is INTERNAL with the class name only, never its message'] = function () use ($setup, $logCount): void {
    [$pdo, $resolver, $samples] = $setup(['e01']);
    try {
        $factory = static function (): PrefillAgent {
            throw new RuntimeException('sk-FAKE-SECRET-MESSAGE');
        };
        $runner = new EvaluationRunner($pdo, $factory, $resolver, ['sk-FAKE-SECRET-MESSAGE']);
        $record = $runner->runSample($samples[0]);
        assert_same('error', $record['status']);
        assert_same(null, $record['error']['http_status']);
        assert_same('INTERNAL', $record['error']['code']);
        assert_same('RuntimeException', $record['error']['detail']);
        assert_same(null, $record['log_row_id']);
        assert_same(0, $logCount($pdo));
        $report = ReportMerger::build('stubprov', null, 1, ['e01'], [$record], 't');
        foreach ([ReportFormatter::text($report), ReportFormatter::json($report), ReportFormatter::markdown($report)] as $output) {
            assert_true(!str_contains($output, 'FAKE-SECRET'), 'the exception message is not in the output.');
        }
    } finally {
        eval_test_reset_schema($pdo);
    }
};

$tests['consecutive errors abort the run: the rest is not_run, the report incomplete, the provider not called again'] = function () use ($setup): void {
    [$pdo, $resolver, $samples] = $setup(['e01', 'e02', 'e03', 'e04']);
    try {
        $provider = new EvalTestProvider([
            new LlmException(LlmException::HTTP, 'x', 429),
            new LlmException(LlmException::HTTP, 'x', 429),
        ]);
        $runner = new EvaluationRunner($pdo, eval_test_agent_factory($provider, $pdo), $resolver);
        $records = $runner->run($samples, 2);
        assert_same(['error', 'error', 'not_run', 'not_run'], array_map(static fn (array $r): string => $r['status'], $records));
        assert_same(2, $provider->calls);
        assert_same('not_run', $records[2]['fields']['location']['result']);
        $report = ReportMerger::build('stubprov', null, 1, ['e01', 'e02', 'e03', 'e04'], $records, 't');
        assert_same(false, $report['complete']);
        assert_same(2, $report['summary']['samples_not_run']);
        assert_same('n/a', $report['targets']['accuracy']['status']);
        assert_contains('e03 NOT_RUN', ReportFormatter::sampleLine($records[2]));
    } finally {
        eval_test_reset_schema($pdo);
    }
};

$tests['a success between errors resets the consecutive-error count'] = function () use ($setup): void {
    [$pdo, $resolver, $samples] = $setup(['e01', 'e02', 'e03']);
    try {
        $provider = new EvalTestProvider([
            new LlmException(LlmException::HTTP, 'x', 429),
            eval_test_final(eval_test_perfect_answer($samples[1])),
            new LlmException(LlmException::HTTP, 'x', 429),
        ]);
        $runner = new EvaluationRunner($pdo, eval_test_agent_factory($provider, $pdo), $resolver);
        $records = $runner->run($samples, 2);
        assert_same(['error', 'ok', 'error'], array_map(static fn (array $r): string => $r['status'], $records));
    } finally {
        eval_test_reset_schema($pdo);
    }
};

$tests['a 401 whose body echoes the key leaves no key, Authorization, Bearer or password in any output'] = function () use ($setup): void {
    [$pdo, $resolver, $samples] = $setup(['e01']);
    try {
        $key = 'sk-FAKE-KEY-' . bin2hex(random_bytes(8));
        $transport = new EvalTestTransport([
            new LlmHttpResponse(401, '{"error":{"message":"invalid x-api-key ' . $key . ' Authorization: Bearer ' . $key . '"}}', 3.0),
        ]);
        $provider = LlmProviderFactory::fromConfig(eval_test_llm_config($key), 'stubprov', $transport);
        $runner = new EvaluationRunner($pdo, eval_test_agent_factory($provider, $pdo), $resolver, [$key]);
        $record = $runner->runSample($samples[0]);
        assert_same('error', $record['status']);
        assert_same('AI_PREFILL_UNAVAILABLE', $record['error']['code']);
        assert_same(1, $transport->calls);

        $report = ReportMerger::build('stubprov', $runner->model(), 1, ['e01'], [$record], 't');
        $merged = ReportMerger::merge([$report, ReportMerger::build('stubprov', 'stub-model', 1, ['e01', 'e02'], [], 't')], ['e01', 'e02'], 1, 't');
        $outputs = [
            'text' => ReportFormatter::text($report),
            'json' => ReportFormatter::json($report),
            'markdown' => ReportFormatter::markdown($report),
            'merged json' => ReportFormatter::json($merged),
            'record' => json_encode($record),
        ];
        foreach ($outputs as $label => $output) {
            assert_true(!str_contains($output, $key), "{$label}: no key.");
            assert_true(!str_contains($output, 'FAKE-KEY'), "{$label}: no key fragment.");
            assert_true(!str_contains(strtolower($output), 'authorization'), "{$label}: no Authorization.");
            assert_true(!str_contains(strtolower($output), 'bearer'), "{$label}: no Bearer.");
            assert_true(!str_contains(strtolower($output), 'password'), "{$label}: no password.");
        }
    } finally {
        eval_test_reset_schema($pdo);
    }
};

$tests['the runner source writes nothing: no INSERT/UPDATE/DELETE, SELECT only on ai_prefill_log'] = function (): void {
    $source = (string) file_get_contents(APP_ROOT . '/src/Evaluation/EvaluationRunner.php');
    foreach (['INSERT', 'UPDATE ', 'DELETE', 'REPLACE', 'CREATE ', 'DROP '] as $word) {
        assert_true(!str_contains($source, $word), "no {$word} in the runner.");
    }
    assert_same(2, preg_match_all("/'SELECT /", $source), 'exactly the two SELECT statement literals.');
    assert_same(2, preg_match_all('/FROM ai_prefill_log/', $source), 'both read ai_prefill_log.');
};

$tests['live: the database is left at the baseline schema after the runner tests'] = function (): void {
    $pdo = test_db_connect();
    eval_test_reset_schema($pdo);
    assert_same(0, (int) $pdo->query('SELECT COUNT(*) FROM ai_prefill_log')->fetchColumn());
    assert_same(0, (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn());
};

return $tests;
