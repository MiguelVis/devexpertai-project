<?php
// Helpers of tests/evaluation/ (feature ai-evaluation-set), auto-loaded by tests/run.php.
// Everything is offline: scripted LlmProvider / LlmTransport stubs, never a real provider.
// The live helpers need the disposable hm_* database (test_db_skip_reason() === null).

declare(strict_types=1);

use App\Db\Seeder;
use App\Evaluation\EntityResolver;
use App\Evaluation\ResolvedSample;
use App\Catalog\LocationCatalog;
use App\Catalog\TypologyCatalog;
use App\Catalog\UserCatalog;
use App\Llm\LlmException;
use App\Llm\LlmHttpResponse;
use App\Llm\LlmMessage;
use App\Llm\LlmProvider;
use App\Llm\LlmResponse;
use App\Llm\LlmToolUse;
use App\Llm\LlmTransport;
use App\Prefill\PrefillAgent;
use App\Tools\ToolRegistry;

/**
 * Scripted LLM: replays queued responses (a Throwable is thrown) and counts the calls.
 */
final class EvalTestProvider implements LlmProvider
{
    public int $calls = 0;

    /**
     * @param list<LlmResponse|Throwable> $queue
     */
    public function __construct(private array $queue)
    {
    }

    public function name(): string
    {
        return 'stubprov';
    }

    public function model(): string
    {
        return 'stub-model';
    }

    public function send(string $system, array $messages, array $tools): LlmResponse
    {
        $this->calls++;
        $next = array_shift($this->queue);
        if ($next === null) {
            throw new TestFailure('Stub provider called more often than expected.');
        }
        if ($next instanceof Throwable) {
            throw $next;
        }
        return $next;
    }
}

/**
 * Stub transport: replays queued HTTP answers (a Throwable is thrown) and records the calls.
 */
final class EvalTestTransport implements LlmTransport
{
    public int $calls = 0;

    /**
     * @param list<LlmHttpResponse|Throwable> $queue
     */
    public function __construct(private array $queue)
    {
    }

    public function post(string $url, array $headers, string $body, int $timeoutSeconds): LlmHttpResponse
    {
        $this->calls++;
        $next = array_shift($this->queue);
        if ($next === null) {
            throw new TestFailure('Stub transport called more often than expected.');
        }
        if ($next instanceof Throwable) {
            throw $next;
        }
        return $next;
    }
}

/**
 * @param array<string, int> $usage
 */
function eval_test_final(string $text, array $usage = ['input_tokens' => 10, 'output_tokens' => 5]): LlmResponse
{
    $raw = [(object) ['type' => 'text', 'text' => $text]];
    return new LlmResponse('end_turn', $text, [], ['text'], $raw, 'stub-model', $usage, 7.0);
}

/**
 * A response that asks for one tool call (no input).
 *
 * @param array<string, int> $usage
 */
function eval_test_tool(string $name, array $usage = ['input_tokens' => 20, 'output_tokens' => 8]): LlmResponse
{
    $raw = [(object) ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => $name, 'input' => new stdClass()]];
    return new LlmResponse('tool_use', '', [new LlmToolUse('toolu_1', $name, [])], ['tool_use'], $raw, 'stub-model', $usage, 7.0);
}

/**
 * The model's answer text for these ids (null allowed).
 *
 * @param array<string, int|null> $ids keys: location_id, level1_typology_id, ... assignee_user_id
 */
function eval_test_answer(array $ids): string
{
    $answer = ['location_id' => null, 'level1_typology_id' => null, 'level2_typology_id' => null,
        'level3_typology_id' => null, 'assignee_user_id' => null];
    foreach ($ids as $key => $value) {
        $answer[$key] = $value;
    }
    return json_encode($answer + ['notes' => []], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

/**
 * The answer a perfect model gives for a resolved sample.
 */
function eval_test_perfect_answer(ResolvedSample $sample): string
{
    return eval_test_answer([
        'location_id' => $sample->expected['location'],
        'level1_typology_id' => $sample->expected['level1'],
        'level2_typology_id' => $sample->expected['level2'],
        'level3_typology_id' => $sample->expected['level3'],
        'assignee_user_id' => $sample->expected['assignee'],
    ]);
}

/**
 * A fresh schema seeded with the sample hotel by Seeder::run and random per-run passwords
 * (never the configured ones, never printed).
 */
function eval_test_seeded_pdo(): PDO
{
    $passwords = [];
    foreach (['jgarcia', 'jmartin', 'pvazquez', 'srodriguez'] as $username) {
        $passwords[$username] = bin2hex(random_bytes(12));
    }
    $pdo = test_db_connect();
    test_db_apply_sql_file($pdo, APP_ROOT . '/db/schema.sql');
    Seeder::run($pdo, APP_ROOT . '/db/seed.sql', $passwords);
    return $pdo;
}

/**
 * Re-applies db/schema.sql: leaves the baseline schema.
 */
function eval_test_reset_schema(PDO $pdo): void
{
    test_db_apply_sql_file($pdo, APP_ROOT . '/db/schema.sql');
}

function eval_test_resolver(PDO $pdo): EntityResolver
{
    return EntityResolver::fromCatalogs(
        new LocationCatalog(static fn (): PDO => $pdo),
        new TypologyCatalog(static fn (): PDO => $pdo),
        new UserCatalog(static fn (): PDO => $pdo),
    );
}

/**
 * @return Closure(): PrefillAgent
 */
function eval_test_agent_factory(LlmProvider $provider, PDO $pdo): Closure
{
    return static fn (): PrefillAgent => new PrefillAgent($provider, ToolRegistry::catalog(static fn (): PDO => $pdo));
}

/**
 * Provider config with a fake key, for LlmProviderFactory::fromConfig().
 *
 * @return array<string, mixed>
 */
function eval_test_llm_config(string $key): array
{
    return ['llm' => [
        'default_provider' => 'stubprov',
        'providers' => ['stubprov' => [
            'base_url' => 'https://llm.example.test/',
            'api_key' => $key,
            'model' => 'stub-model',
            'auth' => 'bearer',
            'max_tokens' => 777,
            'timeout_seconds' => 42,
        ]],
    ]];
}

/**
 * A hand-built sample record (status ok) for report tests.
 *
 * @param array<string, string> $results field => result (default correct)
 * @return array<string, mixed>
 */
function eval_test_record(string $id, int $wallMs = 1000, array $results = [], int $proposed = 0, int $returned = 0): array
{
    $fields = [];
    $correct = 0;
    foreach (App\Evaluation\EvaluationSet::FIELDS as $field) {
        $result = $results[$field] ?? 'correct';
        $correct += $result === 'correct' ? 1 : 0;
        $fields[$field] = ['expected' => 'x', 'actual' => 'x', 'result' => $result];
    }
    return [
        'id' => $id, 'tags' => ['plain'], 'status' => 'ok', 'error' => null, 'fields' => $fields,
        'correct_fields' => $correct, 'invalid_ids_proposed' => $proposed, 'invalid_ids_returned' => $returned,
        'wall_ms' => $wallMs, 'trace_latency_ms' => $wallMs - 5, 'tool_calls' => 2, 'tool_call_names' => ['a', 'b'],
        'input_tokens' => 100, 'output_tokens' => 10, 'log_row_id' => 1,
    ];
}
