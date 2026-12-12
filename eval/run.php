<?php
// AI Prefill evaluation CLI (feature ai-evaluation-set, docs/specs/ai-evaluation-set.md; see
// ARCHITECTURE.md, "Evaluation"). Runs eval/samples.json through the real
// WorkOrderInferenceHandler in-process for one provider and scores the validated prefill.
// All output and report file writing lives here; src/Evaluation/ is pure.
//
// Usage: php eval/run.php --provider=<anthropic|devexpert> [--ids=e01,e05] [--out=<base>]
//        [--max-consecutive-errors=N] [--check] [--no-report]
//        php eval/run.php --merge=<a.json>,<b.json> [--out=<base>]
//        php eval/run.php --help
// Exit codes: 0 ok, 1 errors or a missed target, 2 usage error, 3 preflight failure.

declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

use App\Catalog\LocationCatalog;
use App\Catalog\TypologyCatalog;
use App\Catalog\UserCatalog;
use App\Config;
use App\Db\Connection;
use App\Evaluation\EntityResolver;
use App\Evaluation\EvaluationException;
use App\Evaluation\EvaluationOptions;
use App\Evaluation\EvaluationRunner;
use App\Evaluation\EvaluationSet;
use App\Evaluation\ReportFormatter;
use App\Evaluation\ReportMerger;
use App\Llm\LlmException;
use App\Llm\LlmProviderFactory;
use App\Prefill\PrefillAgent;

function eval_usage(): string
{
    return <<<'TXT'
Usage:
  php eval/run.php --provider=<anthropic|devexpert> [--ids=e01,e05] [--out=<base path>]
                   [--max-consecutive-errors=N] [--check] [--no-report]
  php eval/run.php --merge=<a.json>,<b.json> [--out=<base path>]
  php eval/run.php --help

Runs the evaluation set (eval/samples.json) through AI Prefill for one provider and scores the
validated prefill (fields, invalid ids, latency). Needs a seeded database (see ARCHITECTURE.md, Evaluation).
Reports are written to docs/evaluation/ (--out is a base path without extension there; existing
files are never overwritten). --check only validates the setup (no LLM call, no report).
Exit codes: 0 ok, 1 errors or a missed target, 2 usage error, 3 preflight failure.

TXT;
}

function eval_fail(int $code, string $message, bool $withUsage = false): int
{
    fwrite(STDERR, 'ERROR: ' . $message . "\n" . ($withUsage ? "\n" . eval_usage() : ''));
    return $code;
}

/**
 * Creates <base>.json and <base>.md exclusively (never overwrites); adds -2, -3... when either exists.
 *
 * @return list<string> the paths written
 */
function eval_write_reports(string $base, string $json, string $markdown): array
{
    $dir = dirname($base);
    if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
        throw new RuntimeException('Could not create the report directory.');
    }
    for ($n = 1; $n <= 999; $n++) {
        $candidate = $n === 1 ? $base : $base . '-' . $n;
        if (file_exists($candidate . '.json') || file_exists($candidate . '.md')) {
            continue;
        }
        $written = [];
        foreach (['.json' => $json, '.md' => $markdown] as $extension => $content) {
            $handle = @fopen($candidate . $extension, 'x');
            if ($handle === false) {
                throw new RuntimeException('Could not create a new report file.');
            }
            fwrite($handle, $content);
            fclose($handle);
            $written[] = $candidate . $extension;
        }
        return $written;
    }
    throw new RuntimeException('Too many reports with the same name.');
}

function eval_default_base(string $provider): string
{
    return APP_ROOT . '/' . EvaluationOptions::REPORT_DIR . '/' . gmdate('Y-m-d') . '-' . $provider;
}

function eval_relative(string $path): string
{
    $root = str_replace('\\', '/', APP_ROOT) . '/';
    return str_starts_with($path, $root) ? substr($path, strlen($root)) : $path;
}

/**
 * The configured API keys (every provider), only to redact error texts.
 *
 * @param array<string, mixed> $config
 * @return list<string>
 */
function eval_secrets(array $config): array
{
    $secrets = [];
    $llm = $config['llm'] ?? null;
    $providers = is_array($llm) && is_array($llm['providers'] ?? null) ? $llm['providers'] : [];
    foreach ($providers as $provider) {
        if (is_array($provider) && is_string($provider['api_key'] ?? null) && $provider['api_key'] !== '') {
            $secrets[] = $provider['api_key'];
        }
    }
    return $secrets;
}

function eval_merge(EvaluationOptions $options): int
{
    try {
        $set = EvaluationSet::load(APP_ROOT . '/eval/samples.json');
        $reports = [];
        foreach ($options->mergeFiles as $file) {
            $json = is_file($file) ? file_get_contents($file) : false;
            $decoded = is_string($json) ? json_decode($json, true) : null;
            if (!is_array($decoded)) {
                throw new EvaluationException('Report file is missing or not valid JSON.');
            }
            $reports[] = $decoded;
        }
        $report = ReportMerger::merge($reports, $set->ids(), $set->version, gmdate('Y-m-d\TH:i:s\Z'));
    } catch (EvaluationException $e) {
        return eval_fail(2, $e->getMessage());
    }

    $base = $options->out ?? eval_default_base((string) $report['provider']);
    $paths = array_map('eval_relative', eval_write_reports($base, ReportFormatter::json($report), ReportFormatter::markdown($report)));
    echo ReportFormatter::text($report);
    foreach ($paths as $path) {
        echo 'Report: ' . $path . "\n";
    }
    if (eval_has_errors($report)) {
        return 1;
    }
    return $report['complete'] && $report['targets']['pass'] !== true ? 1 : 0;
}

/**
 * @param array<string, mixed> $report
 */
function eval_has_errors(array $report): bool
{
    return $report['summary']['samples_error'] > 0 || $report['summary']['samples_not_run'] > 0;
}

function eval_run(EvaluationOptions $options): int
{
    $provider = (string) $options->provider;

    // 1. The set and the selection: file only, no config, no database.
    try {
        $set = EvaluationSet::load(APP_ROOT . '/eval/samples.json');
    } catch (EvaluationException $e) {
        return eval_fail(3, $e->getMessage());
    }
    try {
        $selected = $set->select($options->ids);
    } catch (EvaluationException $e) {
        return eval_fail(2, $e->getMessage(), true);
    }

    // 2. Preflight: config, database, provider config, references.
    $secrets = [];
    try {
        $config = Config::loadDefault();
        $secrets = eval_secrets($config);
        $db = is_array($config['db'] ?? null) ? $config['db'] : [];
        $pdo = Connection::fromConfig($db);
        LlmProviderFactory::fromConfig($config, $provider);
        $resolver = EntityResolver::fromCatalogs(
            new LocationCatalog(static fn (): PDO => $pdo),
            new TypologyCatalog(static fn (): PDO => $pdo),
            new UserCatalog(static fn (): PDO => $pdo),
        );
        $problems = $resolver->problems($selected);
        if ($problems !== []) {
            return eval_fail(3, "references do not resolve (is the database seeded?):\n  " . implode("\n  ", $problems));
        }
        $resolved = array_map(static fn (array $sample) => $resolver->resolve($sample), $selected);
    } catch (LlmException $e) {
        return eval_fail(3, 'provider config: ' . $e->getMessage());
    } catch (PDOException $e) {
        return eval_fail(3, 'database error (' . (string) $e->getCode() . '); check db settings and that the schema is applied and seeded.');
    } catch (Throwable $e) {
        return eval_fail(3, 'preflight failed: ' . ReportFormatter::redact($e->getMessage(), $secrets));
    }

    if ($options->check) {
        echo 'Preflight OK: provider ' . $provider . ', database ' . (string) ($db['name'] ?? '?')
            . ', set version ' . $set->version . ', ' . count($resolved) . " samples resolve.\n";
        return 0;
    }

    // 3. Run.
    $runner = new EvaluationRunner(
        $pdo,
        static fn (): PrefillAgent => PrefillAgent::fromDefaultConfig($provider),
        $resolver,
        $secrets,
    );
    echo ReportFormatter::header([
        'provider' => $provider,
        'model' => null,
        'set_version' => $set->version,
        'database' => (string) ($db['name'] ?? '?'),
        'selected' => count($resolved),
    ]);
    $started = hrtime(true);
    $records = $runner->run(
        $resolved,
        $options->maxConsecutiveErrors,
        static function (array $record): void {
            echo ReportFormatter::sampleLine($record) . "\n";
        },
    );
    $seconds = (hrtime(true) - $started) / 1e9;

    $report = ReportMerger::build($provider, $runner->model(), $set->version, $set->ids(), $records, gmdate('Y-m-d\TH:i:s\Z'));
    $paths = [];
    if (!$options->noReport) {
        try {
            $paths = array_map('eval_relative', eval_write_reports(
                $options->out ?? eval_default_base($provider),
                ReportFormatter::json($report),
                ReportFormatter::markdown($report),
            ));
        } catch (RuntimeException $e) {
            fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
        }
    }
    echo 'Model: ' . ($report['model'] ?? 'unknown') . "\n";
    echo ReportFormatter::summary($report, $seconds, $paths);

    if (eval_has_errors($report)) {
        return 1;
    }
    return $report['complete'] && $report['targets']['pass'] !== true ? 1 : 0;
}

function eval_main(array $argv): int
{
    try {
        $options = EvaluationOptions::parse($argv);
    } catch (EvaluationException $e) {
        return eval_fail(2, $e->getMessage(), true);
    }
    if ($options->mode === EvaluationOptions::MODE_HELP) {
        echo eval_usage();
        return 0;
    }
    if ($options->mode === EvaluationOptions::MODE_MERGE) {
        return eval_merge($options);
    }
    return eval_run($options);
}

exit(eval_main($argv));
