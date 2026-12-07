<?php
// Tests for eval/run.php and App\Evaluation\EvaluationOptions (feature ai-evaluation-set,
// docs/specs/ai-evaluation-set.md, "CLI contract"). Connection-free and offline: the subprocesses
// are short-lived, use array-form proc_open and exit before any config, database or LLM access
// (usage errors) or never reach them (--help, --merge). No test runs the real provider; --check is
// not run here (it needs the real config).

declare(strict_types=1);

use App\Evaluation\EvaluationException;
use App\Evaluation\EvaluationOptions;
use App\Evaluation\EvaluationSet;
use App\Evaluation\ReportMerger;

/**
 * Runs `php eval/run.php <args>` and returns exit code, stdout and stderr.
 *
 * @param list<string> $args
 * @return array{code: int, out: string, err: string}
 */
function eval_cli(array $args): array
{
    $process = proc_open(
        array_merge([PHP_BINARY, APP_ROOT . '/eval/run.php'], $args),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        APP_ROOT
    );
    if (!is_resource($process)) {
        throw new TestFailure('Could not start the CLI.');
    }
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return ['code' => proc_close($process), 'out' => $out, 'err' => $err];
}

/**
 * Removes the reports a test wrote under docs/evaluation/, and the directory when the test made it.
 *
 * @param list<string> $files
 */
function eval_cli_cleanup(array $files, bool $dirExisted): void
{
    foreach ($files as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    $dir = APP_ROOT . '/docs/evaluation';
    if (!$dirExisted && is_dir($dir) && (glob($dir . '/*') ?: []) === []) {
        rmdir($dir);
    }
}

return [
    'usage errors exit 2 with usage on stderr and nothing on stdout' => function (): void {
        $cases = [
            'no arguments' => [],
            'unknown provider' => ['--provider=foo'],
            'empty provider' => ['--provider='],
            'provider with a space' => ['--provider', 'devexpert'],
            'malformed ids' => ['--provider=devexpert', '--ids=zz'],
            'unknown id' => ['--provider=devexpert', '--ids=e99'],
            'duplicate ids' => ['--provider=devexpert', '--ids=e01,e01'],
            'unknown option' => ['--provider=devexpert', '--nope'],
            'out outside docs/evaluation' => ['--provider=devexpert', '--out=/tmp/x'],
            'out with ..' => ['--provider=devexpert', '--out=docs/evaluation/../x'],
            'merge with one file' => ['--merge=a.json'],
        ];
        foreach ($cases as $label => $args) {
            $result = eval_cli($args);
            assert_same(2, $result['code'], $label . ' exit code.');
            assert_same('', $result['out'], $label . ' stdout.');
            assert_contains('ERROR:', $result['err'], $label);
            assert_contains('Usage:', $result['err'], $label);
            foreach (['config.php', 'db.', 'password', 'Unknown database', 'SQLSTATE'] as $leak) {
                assert_true(!str_contains($result['err'], $leak), $label . ': no ' . $leak);
            }
        }
    },

    'usage errors are decided before config and database are read (source order)' => function (): void {
        $source = (string) file_get_contents(APP_ROOT . '/eval/run.php');
        $parse = strpos($source, 'EvaluationOptions::parse(');
        $select = strpos($source, '$set->select(');
        $config = strpos($source, 'Config::loadDefault()');
        $connect = strpos($source, 'Connection::fromConfig(');
        assert_true($parse !== false && $select !== false && $config !== false && $connect !== false, 'markers found.');
        assert_true($select < $config && $select < $connect, 'ids are checked before config and connection.');
        assert_true($parse < (int) strpos($source, 'return eval_run('), 'options are parsed before the run starts.');
        assert_same(1, substr_count($source, 'Config::loadDefault()'), 'config is read in one place only.');
    },

    '--help exits 0 and prints the usage' => function (): void {
        $result = eval_cli(['--help']);
        assert_same(0, $result['code']);
        assert_contains('--provider=<anthropic|devexpert>', $result['out']);
        assert_contains('--merge=', $result['out']);
        assert_contains('Exit codes', $result['out']);
        assert_same('', $result['err']);
    },

    'EvaluationOptions::parse: valid forms and defaults' => function (): void {
        $root = '/repo';
        $run = EvaluationOptions::parse(['run.php', '--provider=devexpert'], $root);
        assert_same(EvaluationOptions::MODE_RUN, $run->mode);
        assert_same('devexpert', $run->provider);
        assert_same(null, $run->ids);
        assert_same(null, $run->out);
        assert_same(3, $run->maxConsecutiveErrors);
        assert_same(false, $run->check);
        assert_same(false, $run->noReport);

        $full = EvaluationOptions::parse(['run.php', '--provider=anthropic', '--ids=e02,e01', '--out=docs/evaluation/my-run', '--max-consecutive-errors=5'], $root);
        assert_same(['e02', 'e01'], $full->ids);
        assert_same('/repo/docs/evaluation/my-run', $full->out);
        assert_same(5, $full->maxConsecutiveErrors);

        $check = EvaluationOptions::parse(['run.php', '--provider=devexpert', '--check'], $root);
        assert_same(true, $check->check);
        $noReport = EvaluationOptions::parse(['run.php', '--provider=devexpert', '--no-report'], $root);
        assert_same(true, $noReport->noReport);

        $merge = EvaluationOptions::parse(['run.php', '--merge=a.json,b.json', '--out=docs/evaluation/merged'], $root);
        assert_same(EvaluationOptions::MODE_MERGE, $merge->mode);
        assert_same(['a.json', 'b.json'], $merge->mergeFiles);

        assert_same(EvaluationOptions::MODE_HELP, EvaluationOptions::parse(['run.php', '--help'], $root)->mode);
    },

    'EvaluationOptions::parse: invalid forms throw EvaluationException' => function (): void {
        $root = '/repo';
        $cases = [
            'no provider' => ['--ids=e01'],
            'provider foo' => ['--provider=foo'],
            'provider uppercase' => ['--provider=DevExpert'],
            'provider repeated' => ['--provider=devexpert', '--provider=anthropic'],
            'ids lower bound' => ['--provider=devexpert', '--ids='],
            'ids duplicates' => ['--provider=devexpert', '--ids=e01,e02,e01'],
            'ids bad shape' => ['--provider=devexpert', '--ids=e1'],
            'max errors zero' => ['--provider=devexpert', '--max-consecutive-errors=0'],
            'max errors text' => ['--provider=devexpert', '--max-consecutive-errors=x'],
            'positional argument' => ['devexpert'],
            'flag with value' => ['--provider=devexpert', '--check=1'],
            'help with others' => ['--help', '--provider=devexpert'],
            'no-report with out' => ['--provider=devexpert', '--no-report', '--out=docs/evaluation/x'],
            'check with out' => ['--provider=devexpert', '--check', '--out=docs/evaluation/x'],
            'out absolute elsewhere' => ['--provider=devexpert', '--out=/etc/passwd'],
            'out windows drive elsewhere' => ['--provider=devexpert', '--out=C:\\Windows\\x'],
            'out dotdot' => ['--provider=devexpert', '--out=docs/evaluation/../../x'],
            'out in repo root' => ['--provider=devexpert', '--out=report'],
            'out is the directory' => ['--provider=devexpert', '--out=docs/evaluation/'],
            'out with extension json' => ['--provider=devexpert', '--out=docs/evaluation/x.json'],
            'out with extension md' => ['--provider=devexpert', '--out=docs/evaluation/x.md'],
            'out with odd characters' => ['--provider=devexpert', '--out=docs/evaluation/a b'],
            'out empty' => ['--provider=devexpert', '--out='],
            'merge one file' => ['--merge=a.json'],
            'merge same file twice' => ['--merge=a.json,a.json'],
            'merge empty name' => ['--merge=a.json,,b.json'],
            'merge with provider' => ['--merge=a.json,b.json', '--provider=devexpert'],
            'merge with ids' => ['--merge=a.json,b.json', '--ids=e01'],
            'merge with check' => ['--merge=a.json,b.json', '--check'],
        ];
        foreach ($cases as $label => $args) {
            try {
                EvaluationOptions::parse(array_merge(['run.php'], $args), $root);
            } catch (EvaluationException) {
                continue;
            }
            throw new TestFailure("Expected EvaluationException for: {$label}");
        }
    },

    'EvaluationOptions::resolveOut accepts only paths under docs/evaluation' => function (): void {
        assert_same('/repo/docs/evaluation/a', EvaluationOptions::resolveOut('docs/evaluation/a', '/repo'));
        assert_same('/repo/docs/evaluation/a', EvaluationOptions::resolveOut('/repo/docs/evaluation/a', '/repo'));
        assert_same('/repo/docs/evaluation/a', EvaluationOptions::resolveOut('docs\\evaluation\\a', '/repo/'));
        assert_same('C:/w/repo/docs/evaluation/2026-12-07-devexpert', EvaluationOptions::resolveOut('docs/evaluation/2026-12-07-devexpert', 'C:\\w\\repo'));
        assert_same('C:/w/repo/docs/evaluation/a', EvaluationOptions::resolveOut('C:\\w\\repo\\docs\\evaluation\\a', 'C:\\w\\repo'));
        assert_throws(static fn () => EvaluationOptions::resolveOut('/other/docs/evaluation/a', '/repo'), EvaluationException::class);
        assert_throws(static fn () => EvaluationOptions::resolveOut('docs/other/a', '/repo'), EvaluationException::class);
    },

    '--merge of two subset reports writes a complete report, never overwrites, and needs no config' => function (): void {
        $set = EvaluationSet::load(APP_ROOT . '/eval/samples.json');
        $ids = $set->ids();
        $half = intdiv(count($ids), 2);
        $a = ReportMerger::build('devexpert', 'm', 1, $ids, array_map(static fn (string $id): array => eval_test_record($id, 1500), array_slice($ids, 0, $half)), '2026-12-07T00:00:00Z');
        $b = ReportMerger::build('devexpert', 'm', 1, $ids, array_map(static fn (string $id): array => eval_test_record($id, 2500), array_slice($ids, $half)), '2026-12-07T00:00:00Z');
        assert_same(false, $a['complete']);
        assert_same(false, $b['complete']);

        $tmp = sys_get_temp_dir() . '/hm_eval_cli_' . bin2hex(random_bytes(6));
        mkdir($tmp);
        $fileA = $tmp . '/a.json';
        $fileB = $tmp . '/b.json';
        file_put_contents($fileA, json_encode($a));
        file_put_contents($fileB, json_encode($b));
        $name = 'zz-test-merge-' . bin2hex(random_bytes(4));
        $base = APP_ROOT . '/docs/evaluation/' . $name;
        $dirExisted = is_dir(APP_ROOT . '/docs/evaluation');
        $written = [$base . '.json', $base . '.md', $base . '-2.json', $base . '-2.md'];
        try {
            $first = eval_cli(['--merge=' . $fileA . ',' . $fileB, '--out=docs/evaluation/' . $name]);
            assert_same(0, $first['code'], 'complete merged run that meets the targets: ' . $first['err']);
            assert_contains('complete run', $first['out']);
            assert_contains('median', $first['out']);
            assert_true(is_file($base . '.json') && is_file($base . '.md'), 'both report files exist.');
            $report = json_decode((string) file_get_contents($base . '.json'), true);
            assert_same(true, $report['complete']);
            assert_same(20, count($report['samples']));
            assert_same($ids, $report['selected_ids']);
            assert_same('PASS', $report['targets']['latency']['status']);
            assert_same(2500, $report['summary']['latency']['max_ms']);

            $before = hash_file('sha256', $base . '.json');
            $second = eval_cli(['--merge=' . $fileA . ',' . $fileB, '--out=docs/evaluation/' . $name]);
            assert_same(0, $second['code']);
            assert_same($before, hash_file('sha256', $base . '.json'), 'the first report is not overwritten.');
            assert_true(is_file($base . '-2.json') && is_file($base . '-2.md'), 'a -2 suffix is used.');

            $overlap = eval_cli(['--merge=' . $fileA . ',' . $fileA]);
            assert_same(2, $overlap['code'], 'the same file twice is a usage error.');
            $partial = eval_cli(['--merge=' . $fileA . ',' . $fileB . ',' . $tmp . '/missing.json']);
            assert_same(2, $partial['code'], 'a missing report file is a usage error.');
        } finally {
            eval_cli_cleanup($written, $dirExisted);
            foreach ([$fileA, $fileB] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($tmp);
        }
    },

    'source scan: src/Evaluation and eval/run.php have no curl, subprocess, write SQL or key access' => function (): void {
        $files = glob(APP_ROOT . '/src/Evaluation/*.php') ?: [];
        $files[] = APP_ROOT . '/eval/run.php';
        assert_true(count($files) >= 10, 'the evaluation sources are found.');
        foreach ($files as $file) {
            $name = basename($file);
            $code = (string) file_get_contents($file);
            // Strip comments so the documentation can name what the code must not do.
            $stripped = '';
            foreach (token_get_all($code) as $token) {
                if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $stripped .= is_array($token) ? $token[1] : $token;
            }
            foreach (['curl_', 'CURLOPT', 'proc_open', 'shell_exec', 'exec(', 'system(', 'passthru'] as $word) {
                assert_true(!str_contains($stripped, $word), "{$name}: no {$word}");
            }
            assert_same(0, preg_match('/\b(INSERT|UPDATE|DELETE|REPLACE|TRUNCATE|DROP|ALTER|CREATE|GRANT)\b/', $stripped), "{$name}: no write SQL");
            assert_true(!preg_match('/getenv\(\s*[\'"][^\'"]*KEY/i', $stripped), "{$name}: no key from the environment");
            assert_true(!str_contains($stripped, '$_ENV') && !str_contains($stripped, '$_SERVER'), "{$name}: no environment access");
            if ($name !== 'run.php') {
                foreach (['echo ', 'print ', 'print(', 'exit(', 'exit;', 'die(', 'var_dump', 'error_log', 'fopen', 'file_put_contents', 'fwrite'] as $word) {
                    assert_true(!str_contains($stripped, $word), "{$name}: no {$word}");
                }
            }
        }
    },
];
