<?php
// Tests for POST api/get-work-order-inference and src/AiPrefill/ (feature api-work-order-inference,
// docs/specs/api-work-order-inference.md). Zero live LLM calls: every PrefillAgent here uses a
// scripted LlmProvider stub.
// Connection-free tests always run. The live tests run only against the disposable hm_* database
// named in config/config.php (db.name); otherwise this file prints one SKIP line for them. They
// use the tests/lib/tool_fixture.php catalog (never the seed), tokens stored as Token::hash(), the
// real Router + ProtectedEndpoint (token guard on the configured database) and the handler with a
// stub-provider PrefillAgent over ToolRegistry::catalog(). The handler's connection runs with a
// +05:00 session time zone so a created_at taken from the session clock would be caught.
// Each live test re-applies the fixture; the last one re-applies db/schema.sql.

declare(strict_types=1);

use App\AiPrefill\WorkOrderInferenceHandler;
use App\Api\Request;
use App\Api\Router;
use App\Auth\AuthenticatedUser;
use App\Auth\ProtectedEndpoint;
use App\Auth\Token;
use App\Llm\LlmException;
use App\Llm\LlmMessage;
use App\Llm\LlmProvider;
use App\Llm\LlmResponse;
use App\Llm\LlmToolDefinition;
use App\Llm\LlmToolUse;
use App\Prefill\PrefillAgent;
use App\Prefill\PrefillAnswer;
use App\Prefill\PrefillPrompt;
use App\Tools\ToolRegistry;

/**
 * Scripted LLM: records every send() and replays queued responses (a Throwable is thrown).
 */
final class WorkOrderInferenceTestProvider implements LlmProvider
{
    /** @var list<array{system: string, messages: list<LlmMessage>, tools: list<LlmToolDefinition>}> */
    public array $calls = [];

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
        $this->calls[] = ['system' => $system, 'messages' => $messages, 'tools' => $tools];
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

const WOI_JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

/**
 * An LlmResponse built like the adapter builds it from a raw content JSON list.
 *
 * @param array<string, int> $usage
 */
function woi_response(string $contentJson, string $stopReason, array $usage = ['input_tokens' => 10, 'output_tokens' => 5]): LlmResponse
{
    $raw = json_decode($contentJson, false, 512, JSON_THROW_ON_ERROR);
    $text = '';
    $toolUses = [];
    $types = [];
    foreach ($raw as $block) {
        $types[] = $block->type;
        if ($block->type === 'text') {
            $text .= $block->text;
        } elseif ($block->type === 'tool_use') {
            $toolUses[] = new LlmToolUse($block->id, $block->name, json_decode(json_encode($block->input, WOI_JSON_FLAGS), true, 512, JSON_THROW_ON_ERROR));
        }
    }
    return new LlmResponse($stopReason, $text, $toolUses, $types, $raw, 'stub-model', $usage, 7.0);
}

function woi_final(string $text): LlmResponse
{
    return woi_response(json_encode([['type' => 'text', 'text' => $text]], WOI_JSON_FLAGS), 'end_turn');
}

function woi_tool_use(string $id, string $name, string $inputJson = '{}'): LlmResponse
{
    return woi_response('[{"type":"tool_use","id":' . json_encode($id) . ',"name":' . json_encode($name) . ',"input":' . $inputJson . '}]', 'tool_use');
}

/**
 * The model's answer text: the five ids (null allowed), optional raw overrides and notes.
 *
 * @param array<string, mixed> $ids
 * @param list<string> $notes
 */
function woi_answer(array $ids, array $notes = [], array $extra = []): string
{
    $answer = ['location_id' => 4, 'level1_typology_id' => 2, 'level2_typology_id' => 4, 'level3_typology_id' => 30, 'assignee_user_id' => 3];
    foreach ($ids as $key => $value) {
        $answer[$key] = $value;
    }
    return json_encode($answer + ['notes' => $notes] + $extra, WOI_JSON_FLAGS);
}

$unauthenticated = ['error' => ['code' => 'UNAUTHENTICATED', 'message' => 'Tu sesión no es válida o ha caducado. Vuelve a iniciar sesión.']];
$internal = ['error' => ['code' => 'INTERNAL_ERROR', 'message' => 'Error interno del servidor.']];
$unavailable = ['error' => ['code' => 'AI_PREFILL_UNAVAILABLE', 'message' => 'El servicio de IA no está disponible. Inténtalo más tarde o rellena el parte a mano.']];
$failed = ['error' => ['code' => 'AI_PREFILL_FAILED', 'message' => 'La IA no ha podido proponer los campos. Rellena el parte a mano.']];
$required = ['error' => ['code' => 'VALIDATION_ERROR', 'message' => 'Revisa los campos marcados.', 'fields' => ['description' => 'La descripción es obligatoria.']]];
$tooLong = ['error' => ['code' => 'VALIDATION_ERROR', 'message' => 'Revisa los campos marcados.', 'fields' => ['description' => 'La descripción es demasiado larga.']]];

/** Fixture values (tests/lib/tool_fixture.php) as they appear in the prefill. */
$fx = [
    'location4' => ['id' => 4, 'name' => 'Almacén Ñ', 'location_type' => ['id' => 2, 'name' => 'Tipo A']],
    'l1_2' => ['id' => 2, 'name' => 'Alfa'],
    'l1_7' => ['id' => 7, 'name' => 'Zeta'],
    'l2_4' => ['id' => 4, 'name' => 'Fontanería'],
    'l3_30' => ['id' => 30, 'name' => 'Fuga'],
    'high' => ['code' => 'HIGH', 'name' => 'Alta'],
    'user3' => ['id' => 3, 'first_name' => 'Íñigo', 'last_names' => 'Pérez Ruiz'],
    'user8' => ['id' => 8, 'first_name' => 'Zoe', 'last_names' => ''],
];

/** The six-key prefill with $overrides. */
$prefill = static function (array $overrides = []) use ($fx): array {
    $base = ['location' => $fx['location4'], 'level1_typology' => $fx['l1_2'], 'level2_typology' => $fx['l2_4'],
        'level3_typology' => $fx['l3_30'], 'priority' => $fx['high'], 'assignee' => $fx['user3']];
    foreach ($overrides as $key => $value) {
        $base[$key] = $value;
    }
    return $base;
};

/** The validated_result object with $overrides. */
$logResult = static function (array $overrides = []): array {
    $base = ['location_id' => 4, 'level1_typology_id' => 2, 'level2_typology_id' => 4, 'level3_typology_id' => 30, 'assignee_user_id' => 3, 'priority' => 'HIGH'];
    foreach ($overrides as $key => $value) {
        $base[$key] = $value;
    }
    return $base;
};

/**
 * Dispatches POST api/$endpoint with an optional Authorization header.
 *
 * @return array{status: int, body: array<string, mixed>, raw: string, headers: array<string, string>}
 */
$call = static function (Router $router, string $endpoint, ?string $authorization, string $rawBody = '{}', string $method = 'POST'): array {
    $server = ['REQUEST_URI' => "/api/{$endpoint}", 'SCRIPT_NAME' => '/api/index.php'];
    if ($authorization !== null) {
        $server['HTTP_AUTHORIZATION'] = $authorization;
    }
    $response = $router->dispatch($method, $server, $rawBody);
    $decoded = json_decode($response->body, true);
    return ['status' => $response->status, 'body' => is_array($decoded) ? $decoded : [], 'raw' => $response->body, 'headers' => $response->headers];
};

$json = static fn (array $body): string => json_encode($body, WOI_JSON_FLAGS);

/**
 * A handler whose connect and agent factory count their calls and throw, in a probe Router that
 * sets the user without a token check (or none when $userId is null).
 *
 * @return array{router: Router, log: ArrayObject, counters: ArrayObject}
 */
$countingProbe = static function (?int $userId = 1): array {
    $counters = new ArrayObject(['connect' => 0, 'agent' => 0]);
    $handler = new WorkOrderInferenceHandler(
        static function () use ($counters): PDO {
            $counters['connect']++;
            throw new RuntimeException('connect must not be called');
        },
        static function () use ($counters): PrefillAgent {
            $counters['agent']++;
            throw new RuntimeException('agent factory must not be called');
        },
    );
    $log = new ArrayObject();
    $user = $userId === null ? null : new AuthenticatedUser($userId, 'Probe', 'User');
    $router = new Router(
        ['inference-probe' => static fn (Request $request): array => $handler($user === null ? $request : $request->withUser($user))],
        static function (string $line) use ($log): void {
            $log[] = $line;
        }
    );
    return ['router' => $router, 'log' => $log, 'counters' => $counters];
};

/** Runs PHP code in a fresh process; returns its STDOUT. */
$runPhp = static function (string $code): string {
    $outPath = tempnam(sys_get_temp_dir(), 'woi');
    if ($outPath === false) {
        throw new RuntimeException('Could not create a temporary file');
    }
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $process = proc_open([PHP_BINARY, '-r', $code], [0 => ['file', $null, 'r'], 1 => ['file', $outPath, 'w'], 2 => ['file', $null, 'w']], $pipes);
    if (!is_resource($process)) {
        @unlink($outPath);
        throw new RuntimeException('Could not start php');
    }
    try {
        $deadline = microtime(true) + 10.0;
        while (microtime(true) < $deadline && proc_get_status($process)['running']) {
            usleep(20_000);
        }
        if (proc_get_status($process)['running']) {
            proc_terminate($process);
        }
    } finally {
        proc_close($process);
        $output = (string) file_get_contents($outPath);
        @unlink($outPath);
    }
    return $output;
};

$tests = [
    'routes are exactly the fourteen, all but login protected; requiring routes.php loads no config, DB, guard, handler, PrefillAgent or LlmProviderFactory' => function () use ($runPhp): void {
        $code = 'require ' . var_export(APP_ROOT . '/src/bootstrap.php', true) . ';'
            . '$r = require APP_ROOT . "/src/Api/routes.php";'
            . '$p = []; foreach ($r as $k => $h) { $p[$k] = $h instanceof App\\Auth\\ProtectedEndpoint; }'
            . '$inc = array_map(static fn ($f) => strtolower(str_replace("\\\\", "/", $f)), get_included_files());'
            . '$cfg = strtolower(str_replace("\\\\", "/", APP_ROOT . "/config/config.php"));'
            . '$loaded = []; foreach (["App\\\\Config", "App\\\\Db\\\\Connection", "App\\\\Auth\\\\TokenGuard", "App\\\\AiPrefill\\\\WorkOrderInferenceHandler",'
            . ' "App\\\\AiPrefill\\\\PrefillValidator", "App\\\\AiPrefill\\\\PrefillLog", "App\\\\Prefill\\\\PrefillAgent", "App\\\\Llm\\\\LlmProviderFactory", "App\\\\Tools\\\\ToolRegistry"] as $c) { if (class_exists($c, false)) { $loaded[] = $c; } }'
            . 'echo json_encode(["protected" => $p, "config_file" => in_array($cfg, $inc, true), "loaded" => $loaded]);';
        $result = json_decode($runPhp($code), true);
        assert_true(is_array($result), 'subprocess returned a result:');
        assert_same(
            [
                'protected' => [
                    'login' => false, 'get-location-types' => true, 'get-locations' => true,
                    'get-level-1-typologies' => true, 'get-level-2-typologies' => true, 'get-level-3-typologies' => true,
                    'get-users' => true, 'create-work-order' => true, 'get-work-orders' => true, 'get-work-order-inference' => true, 'get-work-order' => true, 'get-work-orders-summary' => true, 'update-work-order' => true, 'get-priorities' => true, 'logout' => true,
                ],
                'config_file' => false,
                'loaded' => [],
            ],
            $result,
            'routes and loaded classes:'
        );
    },

    'Scenario 8: missing or malformed Authorization gets the identical 401 even with an invalid body; nothing logged' => function () use ($call, $unauthenticated): void {
        $log = new ArrayObject();
        $router = new Router(require APP_ROOT . '/src/Api/routes.php', static function (string $line) use ($log): void {
            $log[] = $line;
        });
        $hex = bin2hex(random_bytes(32));
        $raws = [];
        $headers = ['no header' => null, 'empty' => '', 'Basic' => "Basic {$hex}", 'token alone' => $hex,
            '63 hex' => 'Bearer ' . substr($hex, 0, 63), 'uppercase' => 'Bearer ' . strtoupper(str_repeat('ab', 32))];
        foreach ($headers as $label => $authorization) {
            foreach (['{}', '{"description":""}', '{"description":5}', '{"description":"El aire de la 214 no enfría"}'] as $i => $body) {
                $result = $call($router, 'get-work-order-inference', $authorization, $body);
                assert_same(401, $result['status'], "{$label} #{$i} status:");
                assert_same($unauthenticated, $result['body'], "{$label} #{$i} body:");
                $raws[$result['raw']] = true;
            }
        }
        assert_same(1, count($raws), 'identical raw bodies:');
        assert_same(0, count($log), 'nothing logged:');
    },

    'Router errors are unchanged for get-work-order-inference: GET 405 + Allow, bad JSON 400, near-miss names 404' => function () use ($call): void {
        $router = new Router(require APP_ROOT . '/src/Api/routes.php', static function (string $line): void {
        });
        $hex = bin2hex(random_bytes(32));
        $get = $call($router, 'get-work-order-inference', "Bearer {$hex}", '', 'GET');
        assert_same(405, $get['status'], 'GET status:');
        assert_same('POST', $get['headers']['Allow'] ?? null, 'GET Allow:');
        foreach (['[1]', '"x"', '{bad'] as $raw) {
            assert_same(400, $call($router, 'get-work-order-inference', "Bearer {$hex}", $raw)['status'], "{$raw} status:");
        }
        foreach (['get-work-order-inferences', 'work-order-inference', 'get-work-order-inference-', 'Get-work-order-inference'] as $name) {
            assert_same(404, $call($router, $name, "Bearer {$hex}")['status'], "near-miss {$name} 404:");
        }
    },

    'Scenario 7: a missing, non-string, blank or too long description is a 422 before the agent factory or any connection' => function () use ($countingProbe, $call, $json, $required, $tooLong): void {
        $f = $countingProbe();
        $cases = [
            'empty body' => ['{}', $required],
            'empty raw body' => ['', $required],
            'null' => ['{"description":null}', $required],
            'int' => ['{"description":5}', $required],
            'true' => ['{"description":true}', $required],
            'array' => ['{"description":["x"]}', $required],
            'object' => ['{"description":{"text":"x"}}', $required],
            'empty string' => ['{"description":""}', $required],
            'spaces' => ['{"description":"   "}', $required],
            'whitespace' => ['{"description":" \t\r\n"}', $required],
            'NUL only' => ['{"description":"\u0000"}', $required],
            'other key only' => ['{"text":"El aire de la 214 no enfría"}', $required],
            '65536 bytes' => [$json(['description' => str_repeat('a', 65536)]), $tooLong],
            '32768 x ñ' => [$json(['description' => str_repeat('ñ', 32768)]), $tooLong],
            '65536 spaces' => [$json(['description' => str_repeat(' ', 65536)]), $required],
        ];
        foreach ($cases as $label => [$raw, $expected]) {
            $result = $call($f['router'], 'inference-probe', null, $raw);
            assert_same(422, $result['status'], "{$label} status:");
            assert_same($expected, $result['body'], "{$label} body:");
        }
        assert_same(0, $f['counters']['agent'], 'agent factory never called:');
        assert_same(0, $f['counters']['connect'], 'connect never called:');
        assert_same(0, count($f['log']), 'nothing logged:');

        // Well-formed descriptions reach the agent factory (500 from the throwing factory), never connect.
        foreach (['plain' => 'x', 'padded' => '  x  ', '65535 bytes' => str_repeat('a', 65533) . 'ñ'] as $label => $description) {
            $before = $f['counters']['agent'];
            $result = $call($f['router'], 'inference-probe', null, $json(['description' => $description]));
            assert_same(500, $result['status'], "{$label} reaches the agent factory:");
            assert_same($before + 1, $f['counters']['agent'], "{$label} factory called once:");
        }
        assert_same(0, $f['counters']['connect'], 'still no connection:');
    },

    'the handler takes the creator from requireUser(): unwrapped it is a 500 before validating, building the agent or connecting' => function () use ($countingProbe, $call, $internal): void {
        $f = $countingProbe(null);
        foreach (['{"description":"x","creator_user_id":1,"user_id":1}', '{}'] as $raw) {
            $result = $call($f['router'], 'inference-probe', null, $raw);
            assert_same(500, $result['status'], 'status:');
            assert_same($internal, $result['body'], 'body:');
        }
        assert_same(2, count($f['log']), 'one Router log line per request:');
        assert_contains('LogicException', $f['log'][0]);
        assert_same(0, $f['counters']['agent'], 'no agent:');
        assert_same(0, $f['counters']['connect'], 'no connect:');
    },

    'source scan: src/AiPrefill has no I/O, its only write is INSERT INTO ai_prefill_log with UTC_TIMESTAMP(), no other SQL, no priority names' => function (): void {
        $files = glob(APP_ROOT . '/src/AiPrefill/*.php') ?: [];
        sort($files);
        assert_same(['PrefillLog.php', 'PrefillValidator.php', 'ValidatedPrefill.php', 'WorkOrderInferenceHandler.php'], array_map('basename', $files), 'src/AiPrefill files:');
        $forbidden = [
            '/\becho\b/', '/\bprint\b/', '/\bprintf\b/', '/\bprint_r\b/', '/\bvar_dump\b/', '/\bvar_export\b/', '/\bserialize\s*\(/',
            '/\berror_log\b/', '/\bsyslog\b/', '/\bfopen\b/', '/\bfwrite\b/', '/\bfile_get_contents\b/', '/\bfile_put_contents\b/', '/\breadfile\b/',
            '/\bSTDOUT\b/', '/\bSTDERR\b/', '/\bSTDIN\b/', '/php:\/\//', '/\bheader\s*\(/', '/\bexit\b/', '/\bdie\b/',
            '/\bcurl_/i', '/\bproc_open\b/', '/\bshell_exec\b/', '/\bpopen\b/', '/App\\\\Mcp/', '/\bstatic\s+\$/',
            '/\bUPDATE\b/i', '/\bDELETE\b/i', '/\bREPLACE\b/i', '/\bCURRENT_TIMESTAMP\b/i', '/\bNOW\s*\(/i', '/\bSELECT\b/i',
            '/->query\s*\(/', '/->exec\s*\(/', '/\bnew\s+\\\\?PDO\b/',
            '/\bBaja\b/u', '/\bMedia\b/u', '/\bAlta\b/u', "/body\\[\\s*'(creator|creator_user_id|user_id|priority|status)'/",
        ];
        $all = '';
        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            $all .= $source;
            foreach ($forbidden as $pattern) {
                assert_true(preg_match($pattern, $source) !== 1, basename($file) . " matches forbidden {$pattern}:");
            }
        }
        assert_same(1, preg_match_all('/INSERT\s+INTO/i', $all), 'exactly one INSERT INTO:');
        assert_same(1, substr_count($all, '->prepare('), 'exactly one prepare():');
        $log = (string) file_get_contents(APP_ROOT . '/src/AiPrefill/PrefillLog.php');
        assert_contains("'INSERT INTO ai_prefill_log (created_at, user_id,", $log, 'the insert names created_at first:');
        assert_contains("' VALUES (UTC_TIMESTAMP(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'", $log, 'created_at from UTC_TIMESTAMP():');
        $handler = (string) file_get_contents(APP_ROOT . '/src/AiPrefill/WorkOrderInferenceHandler.php');
        assert_contains('$request->requireUser()', $handler);
        assert_same(1, substr_count($handler, 'catch ('), 'one catch:');
        assert_contains('catch (PrefillException $e)', $handler, 'catches only PrefillException:');
        $validator = (string) file_get_contents(APP_ROOT . '/src/AiPrefill/PrefillValidator.php');
        foreach (['->locations()', '->level1Typologies()', '->allLevel2Typologies()', '->level3Typology(', '->assignableUsers()', "['default_priority']"] as $needle) {
            assert_contains($needle, $validator, "validator uses {$needle}:");
        }
        assert_true(!str_contains($validator, 'priority_id') && !preg_match('/answer->[a-z]*[pP]riority/', $validator), 'no priority from the answer:');
    },
];

$skipReason = test_db_skip_reason();
if ($skipReason !== null) {
    echo "SKIP tests/api/work_order_inference_test.php (live tests): {$skipReason}\n";
    return $tests;
}

/** Inserts a token for $userId expiring $seconds after UTC_TIMESTAMP(); returns the raw token. */
$insertToken = static function (PDO $pdo, int $userId, int $seconds): string {
    $token = Token::generate();
    $insert = $pdo->prepare(
        'INSERT INTO auth_tokens (user_id, token_hash, created_at, expires_at)'
        . ' VALUES (?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL ? SECOND)'
    );
    $insert->bindValue(1, $userId, PDO::PARAM_INT);
    $insert->bindValue(2, Token::hash($token), PDO::PARAM_STR);
    $insert->bindValue(3, $seconds, PDO::PARAM_INT);
    $insert->execute();
    return $token;
};

/** Fresh fixture plus a 1-hour token for fixture user 3. @return array{0: PDO, 1: string} */
$freshFixture = static function () use ($insertToken): array {
    $pdo = test_db_connect();
    tool_fixture_apply($pdo);
    return [$pdo, $insertToken($pdo, 3, 3600)];
};

/** The handler's connection: the configured database with a +05:00 session time zone. */
$offsetConnect = static function (): PDO {
    $pdo = test_db_connect();
    $pdo->exec("SET time_zone = '+05:00'");
    return $pdo;
};

/**
 * The endpoint over Router + the real ProtectedEndpoint, with a stub-provider PrefillAgent.
 *
 * @param list<LlmResponse|Throwable> $queue
 * @param (Closure(): PDO)|null $connect handler connection (default: $offsetConnect)
 * @param (Closure(): PDO)|null $toolConnect registry connection (default: test_db_connect)
 * @param (Closure(): PrefillAgent)|null $agentFactory replaces the stub agent
 * @return array{router: Router, log: ArrayObject, provider: WorkOrderInferenceTestProvider, counters: ArrayObject}
 */
$liveEndpoint = static function (array $queue, int $maxRequests = 6, int $maxToolCalls = 12, ?Closure $connect = null, ?Closure $toolConnect = null, ?Closure $agentFactory = null) use ($offsetConnect): array {
    $provider = new WorkOrderInferenceTestProvider($queue);
    $counters = new ArrayObject(['connect' => 0, 'agent' => 0]);
    $connect ??= $offsetConnect;
    $toolConnect ??= static fn (): PDO => test_db_connect();
    $agentFactory ??= static fn (): PrefillAgent => new PrefillAgent($provider, ToolRegistry::catalog($toolConnect), $maxRequests, $maxToolCalls);
    $handler = new WorkOrderInferenceHandler(
        static function () use ($counters, $connect): PDO {
            $counters['connect']++;
            return $connect();
        },
        static function () use ($counters, $agentFactory): PrefillAgent {
            $counters['agent']++;
            return $agentFactory();
        },
    );
    $log = new ArrayObject();
    $router = new Router(
        ['get-work-order-inference' => ProtectedEndpoint::fromDefaultConfig($handler)],
        static function (string $line) use ($log): void {
            $log[] = $line;
        }
    );
    return ['router' => $router, 'log' => $log, 'provider' => $provider, 'counters' => $counters];
};

/** @return list<array<string, mixed>> every ai_prefill_log row, by id, with its age in seconds behind UTC_TIMESTAMP() */
$logRows = static function (PDO $pdo): array {
    return $pdo->query(
        'SELECT id, user_id, provider, model, description, LENGTH(description) AS description_bytes, tool_calls, raw_output,'
        . ' validated_result, prefill_notes, error, latency_ms, input_tokens, output_tokens,'
        . ' TIMESTAMPDIFF(SECOND, created_at, UTC_TIMESTAMP()) AS age FROM ai_prefill_log ORDER BY id'
    )->fetchAll(PDO::FETCH_ASSOC);
};

/** @return array<string, int> table => row count */
$rowCounts = static function (PDO $pdo): array {
    $counts = [];
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $counts[(string) $table] = (int) $pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn();
    }
    ksort($counts);
    return $counts;
};

/**
 * Checks one log row against the mapping. $expected keys: user_id, description, tool_calls (JSON),
 * raw_output, validated_result (array|null), prefill_notes (list|null), error (string|null),
 * input_tokens, output_tokens (int|null).
 */
$assertRow = static function (array $row, array $expected, string $label): void {
    assert_same($expected['user_id'], (int) $row['user_id'], "{$label} user_id:");
    assert_same('stubprov', $row['provider'], "{$label} provider:");
    assert_same('stub-model', $row['model'], "{$label} model:");
    assert_true($row['description'] === $expected['description'], "{$label} description byte-identical:");
    assert_same(strlen($expected['description']), (int) $row['description_bytes'], "{$label} description bytes:");
    assert_same($expected['tool_calls'], $row['tool_calls'], "{$label} tool_calls:");
    assert_true($row['raw_output'] === $expected['raw_output'], "{$label} raw_output as is:");
    if ($expected['validated_result'] === null) {
        assert_same(null, $row['validated_result'], "{$label} validated_result NULL:");
    } else {
        assert_same(json_encode($expected['validated_result'], WOI_JSON_FLAGS), $row['validated_result'], "{$label} validated_result:");
    }
    if ($expected['prefill_notes'] === null) {
        assert_same(null, $row['prefill_notes'], "{$label} prefill_notes NULL:");
    } else {
        assert_same(json_encode($expected['prefill_notes'], WOI_JSON_FLAGS), $row['prefill_notes'], "{$label} prefill_notes:");
    }
    assert_same($expected['error'], $row['error'], "{$label} error:");
    assert_true($row['latency_ms'] !== null && (int) $row['latency_ms'] >= 0, "{$label} latency_ms set:");
    assert_same($expected['input_tokens'], $row['input_tokens'] === null ? null : (int) $row['input_tokens'], "{$label} input_tokens:");
    assert_same($expected['output_tokens'], $row['output_tokens'] === null ? null : (int) $row['output_tokens'], "{$label} output_tokens:");
    assert_true((int) $row['age'] >= 0 && (int) $row['age'] <= 60, "{$label} created_at is UTC within 60 s of UTC_TIMESTAMP() (age " . (int) $row['age'] . '):');
};

$tests += [
    'Scenario 1: happy path over the fixture: exact prefill (priority from L3 30, not the model), one row matching the mapping, tool input {}' => function () use ($freshFixture, $liveEndpoint, $call, $json, $prefill, $logResult, $logRows, $rowCounts, $assertRow): void {
        [$pdo, $token] = $freshFixture();
        $answer = woi_answer([], ['Asignado al creador'], ['priority' => 'LOW', 'status' => 'PENDING']);
        $f = $liveEndpoint([woi_tool_use('toolu_1', 'list_locations'), woi_final($answer)]);
        $before = $rowCounts($pdo);
        $description = 'Gotea el grifo del almacén, asígnamelo';
        $result = $call($f['router'], 'get-work-order-inference', "Bearer {$token}", $json(['description' => $description]));

        assert_same(200, $result['status'], 'status:');
        assert_same(['prefill' => $prefill()], $result['body'], 'exact body:');
        assert_same(['location', 'level1_typology', 'level2_typology', 'level3_typology', 'priority', 'assignee'], array_keys($result['body']['prefill']), 'key order:');
        assert_contains('"priority":{"code":"HIGH","name":"Alta"}', $result['raw'], 'priority from the L3, unescaped:');
        foreach (['notes', 'Asignado al creador', 'LOW', 'PENDING', 'stubprov', 'stub-model', 'list_locations', 'tokens', 'raw_output', 'status'] as $needle) {
            assert_true(!str_contains($result['raw'], $needle), "response has no {$needle}:");
        }
        assert_same(2, count($f['provider']->calls), 'two LLM requests:');
        assert_same(1, $f['counters']['agent'], 'agent built once:');
        assert_same(1, $f['counters']['connect'], 'one handler connection for validation and log:');

        $rows = $logRows($pdo);
        assert_same(1, count($rows), 'one log row:');
        $assertRow($rows[0], [
            'user_id' => 3, 'description' => $description,
            'tool_calls' => '[{"name":"list_locations","input":{},"is_error":false,"message":""}]',
            'raw_output' => $answer, 'validated_result' => $logResult(), 'prefill_notes' => ['Asignado al creador'],
            'error' => null, 'input_tokens' => 20, 'output_tokens' => 10,
        ], 'row');
        $after = $rowCounts($pdo);
        $before['ai_prefill_log']++;
        assert_same($before, $after, 'only ai_prefill_log changed:');
        assert_same(0, count($f['log']), 'nothing logged:');
    },

    'Scenario 2 (feature verification 1): bad location and an L3 not under its L2 are blanked; notes only in the log, never in the response' => function () use ($freshFixture, $liveEndpoint, $call, $json, $prefill, $logResult, $logRows, $assertRow): void {
        [$pdo, $token] = $freshFixture();
        $answer = woi_answer(['location_id' => 999, 'level3_typology_id' => 12]);
        $f = $liveEndpoint([woi_final($answer)]);
        $result = $call($f['router'], 'get-work-order-inference', "Bearer {$token}", $json(['description' => 'Algo en la 999']));
        assert_same(200, $result['status'], 'status:');
        assert_same(['prefill' => $prefill(['location' => null, 'level3_typology' => null, 'priority' => null])], $result['body'], 'body:');
        $notes = ['Localización 999 no encontrada.', 'Tipología 3 12 descartada: no pertenece a la tipología 2 4.'];
        foreach ([...$notes, 'notes', '999', 'Localización', 'descartada', 'Tipología'] as $needle) {
            assert_true(!str_contains($result['raw'], $needle), "response has no {$needle}:");
        }
        $rows = $logRows($pdo);
        assert_same(1, count($rows), 'one log row:');
        $assertRow($rows[0], [
            'user_id' => 3, 'description' => 'Algo en la 999', 'tool_calls' => '[]', 'raw_output' => $answer,
            'validated_result' => $logResult(['location_id' => null, 'level3_typology_id' => null, 'priority' => null]),
            'prefill_notes' => $notes, 'error' => null, 'input_tokens' => 10, 'output_tokens' => 5,
        ], 'row');
    },

    'Scenario 3: cascade table: each case gives the exact prefill, the exact ordered notes and exactly one new row' => function () use ($freshFixture, $liveEndpoint, $call, $json, $prefill, $logResult, $logRows, $fx): void {
        [$pdo, $token] = $freshFixture();
        $cases = [
            'unknown L1' => [
                ['level1_typology_id' => 99], [],
                ['level1_typology' => null, 'level2_typology' => null, 'level3_typology' => null, 'priority' => null],
                ['Tipología 1 99 no encontrada.', 'Tipología 2 4 descartada: la tipología 1 está vacía.', 'Tipología 3 30 descartada: la tipología 2 está vacía.'],
            ],
            'L2 under another L1' => [
                ['level1_typology_id' => 7], [],
                ['level1_typology' => $fx['l1_7'], 'level2_typology' => null, 'level3_typology' => null, 'priority' => null],
                ['Tipología 2 4 descartada: no pertenece a la tipología 1 7.', 'Tipología 3 30 descartada: la tipología 2 está vacía.'],
            ],
            'unknown L2' => [
                ['level2_typology_id' => 99], [],
                ['level2_typology' => null, 'level3_typology' => null, 'priority' => null],
                ['Tipología 2 99 no encontrada.', 'Tipología 3 30 descartada: la tipología 2 está vacía.'],
            ],
            'null L1 with valid L2/L3' => [
                ['level1_typology_id' => null], [],
                ['level1_typology' => null, 'level2_typology' => null, 'level3_typology' => null, 'priority' => null],
                ['Tipología 2 4 descartada: la tipología 1 está vacía.', 'Tipología 3 30 descartada: la tipología 2 está vacía.'],
            ],
            'unknown L3' => [
                ['level3_typology_id' => 99], [],
                ['level3_typology' => null, 'priority' => null],
                ['Tipología 3 99 no encontrada.'],
            ],
            'valid L3 with null L2' => [
                ['level2_typology_id' => null], [],
                ['level2_typology' => null, 'level3_typology' => null, 'priority' => null],
                ['Tipología 3 30 descartada: la tipología 2 está vacía.'],
            ],
            'unknown assignee' => [
                ['assignee_user_id' => 99], ['nota del modelo'],
                ['assignee' => null],
                ['nota del modelo', 'Técnico 99 no encontrado.'],
            ],
            'parser-rejected "37" location' => [
                ['location_id' => '37'], [],
                ['location' => null],
                [PrefillAnswer::fieldNote('location_id')],
            ],
            'other assignee with empty last names' => [
                ['assignee_user_id' => 8], [],
                ['assignee' => $fx['user8']],
                [],
            ],
            'everything unknown' => [
                ['location_id' => 5, 'level1_typology_id' => 3, 'level2_typology_id' => 5, 'level3_typology_id' => 31, 'assignee_user_id' => 4], ['m'],
                ['location' => null, 'level1_typology' => null, 'level2_typology' => null, 'level3_typology' => null, 'priority' => null, 'assignee' => null],
                ['m', 'Localización 5 no encontrada.', 'Tipología 1 3 no encontrada.', 'Tipología 2 5 no encontrada.', 'Tipología 3 31 no encontrada.', 'Técnico 4 no encontrado.'],
            ],
        ];
        foreach ($cases as $label => [$ids, $modelNotes, $overrides, $notes]) {
            $before = count($logRows($pdo));
            $answer = woi_answer($ids, $modelNotes);
            $f = $liveEndpoint([woi_final($answer)]);
            $result = $call($f['router'], 'get-work-order-inference', "Bearer {$token}", $json(['description' => "caso {$label}"]));
            assert_same(200, $result['status'], "[{$label}] status:");
            $expected = $prefill($overrides);
            assert_same(['prefill' => $expected], $result['body'], "[{$label}] body:");
            foreach ($notes as $note) {
                assert_true(!str_contains($result['raw'], $note), "[{$label}] note not in response:");
            }
            $rows = $logRows($pdo);
            assert_same($before + 1, count($rows), "[{$label}] exactly one new row:");
            $row = end($rows);
            assert_same(json_encode($notes, WOI_JSON_FLAGS), $row['prefill_notes'], "[{$label}] notes:");
            $resultOverrides = [];
            foreach (['location' => 'location_id', 'level1_typology' => 'level1_typology_id', 'level2_typology' => 'level2_typology_id',
                'level3_typology' => 'level3_typology_id', 'assignee' => 'assignee_user_id'] as $key => $column) {
                $resultOverrides[$column] = $expected[$key]['id'] ?? null;
            }
            $resultOverrides['priority'] = $expected['priority']['code'] ?? null;
            assert_same(json_encode($logResult($resultOverrides), WOI_JSON_FLAGS), $row['validated_result'], "[{$label}] validated_result:");
            assert_same(null, $row['error'], "[{$label}] error NULL:");
            assert_true($row['raw_output'] === $answer, "[{$label}] raw_output:");
        }
    },

    'Scenario 4: an answer with every id null gives six nulls and a row' => function () use ($freshFixture, $liveEndpoint, $call, $json, $logResult, $logRows, $assertRow): void {
        [$pdo, $token] = $freshFixture();
        $answer = '{"location_id":null,"level1_typology_id":null,"level2_typology_id":null,"level3_typology_id":null,"assignee_user_id":null,"notes":["Sin datos suficientes"]}';
        $f = $liveEndpoint([woi_final($answer)]);
        $result = $call($f['router'], 'get-work-order-inference', "Bearer {$token}", $json(['description' => 'Algo raro']));
        assert_same(200, $result['status'], 'status:');
        assert_same('{"prefill":{"location":null,"level1_typology":null,"level2_typology":null,"level3_typology":null,"priority":null,"assignee":null}}', $result['raw'], 'raw body:');
        $rows = $logRows($pdo);
        assert_same(1, count($rows), 'one row:');
        $nulls = $logResult(['location_id' => null, 'level1_typology_id' => null, 'level2_typology_id' => null, 'level3_typology_id' => null, 'assignee_user_id' => null, 'priority' => null]);
        $assertRow($rows[0], [
            'user_id' => 3, 'description' => 'Algo raro', 'tool_calls' => '[]', 'raw_output' => $answer,
            'validated_result' => $nulls, 'prefill_notes' => ['Sin datos suficientes'], 'error' => null, 'input_tokens' => 10, 'output_tokens' => 5,
        ], 'row');
    },

    'Scenario 5: controlled failures: llm -> 503, iteration/tool-call caps and unusable output -> 502; one row each with the error, NULL result and notes' => function () use ($freshFixture, $liveEndpoint, $call, $json, $unavailable, $failed, $logRows, $assertRow): void {
        [$pdo, $token] = $freshFixture();
        $endless = [];
        for ($i = 1; $i <= 5; $i++) {
            $endless[] = woi_tool_use('toolu_' . $i, 'list_locations');
        }
        $twoTools = woi_response('[{"type":"tool_use","id":"a","name":"list_locations","input":{}},{"type":"tool_use","id":"b","name":"list_typologies","input":{"level":1}}]', 'tool_use');
        $callJson = '{"name":"list_locations","input":{},"is_error":false,"message":""}';
        $cases = [
            'llm http 429' => [[new LlmException(LlmException::HTTP, "LLM provider 'stubprov' returned HTTP 429.", 429)], 6, 12, 503, $unavailable,
                'llm: AI Prefill failed: LLM request failed (http, HTTP 429).', '[]', '', null, null],
            'llm transport after a tool call' => [[woi_tool_use('t1', 'list_locations'), new LlmException(LlmException::TRANSPORT, 'LLM transport failed: cURL error 28: timeout')], 6, 12, 503, $unavailable,
                'llm: AI Prefill failed: LLM request failed (transport).', '[' . $callJson . ']', '', 10, 5],
            'iteration_limit' => [$endless, 2, 12, 502, $failed,
                'iteration_limit: AI Prefill stopped: the LLM still requested tools after 2 requests.', '[' . $callJson . ']', '', 20, 10],
            'tool_call_limit' => [[$twoTools], 6, 1, 502, $failed,
                'tool_call_limit: AI Prefill stopped: more than 1 tool calls.', '[]', '', 10, 5],
            'unusable_output' => [[woi_final('no sé')], 6, 12, 502, $failed,
                'unusable_output: AI Prefill failed: the final answer is not a JSON object.', '[]', 'no sé', 10, 5],
            'array-wrapped answer' => [[woi_final('[' . woi_answer([]) . ']')], 6, 12, 502, $failed,
                'unusable_output: AI Prefill failed: the final answer is not a JSON object.', '[]', '[' . woi_answer([]) . ']', 10, 5],
            'answer inside a list' => [[woi_final('["Respuesta", ' . woi_answer([]) . ', "fin"]')], 6, 12, 502, $failed,
                'unusable_output: AI Prefill failed: the final answer is not a JSON object.', '[]', '["Respuesta", ' . woi_answer([]) . ', "fin"]', 10, 5],
        ];
        foreach ($cases as $label => [$queue, $maxRequests, $maxToolCalls, $status, $body, $error, $toolCalls, $raw, $in, $out]) {
            $before = count($logRows($pdo));
            $f = $liveEndpoint($queue, $maxRequests, $maxToolCalls);
            $description = "fallo {$label}";
            $result = $call($f['router'], 'get-work-order-inference', "Bearer {$token}", $json(['description' => $description]));
            assert_same($status, $result['status'], "[{$label}] status:");
            assert_same($body, $result['body'], "[{$label}] body:");
            foreach (['429', 'llm', 'http', 'iteration', 'limit', 'unusable', 'AI Prefill', 'no sé', 'stubprov', 'prefill', 'location'] as $needle) {
                assert_true(!str_contains($result['raw'], $needle), "[{$label}] response has no {$needle}:");
            }
            assert_same(0, count($f['log']), "[{$label}] nothing logged by the Router:");
            $rows = $logRows($pdo);
            assert_same($before + 1, count($rows), "[{$label}] exactly one new row:");
            $assertRow(end($rows), [
                'user_id' => 3, 'description' => $description, 'tool_calls' => $toolCalls, 'raw_output' => $raw,
                'validated_result' => null, 'prefill_notes' => null, 'error' => $error, 'input_tokens' => $in, 'output_tokens' => $out,
            ], "[{$label}]");
        }
    },

    'Scenario 6: agent config error, a tool infrastructure failure or a failing log insert is a Router 500 with no prefill; the first two add no row' => function () use ($freshFixture, $liveEndpoint, $call, $json, $internal, $logRows, $rowCounts): void {
        [$pdo, $token] = $freshFixture();
        $before = $rowCounts($pdo);

        $config = $liveEndpoint([], 6, 12, null, null, static function (): PrefillAgent {
            throw new LlmException(LlmException::CONFIG, 'Invalid LLM config: llm.providers.x.api_key is the CHANGE_ME placeholder.');
        });
        $result = $call($config['router'], 'get-work-order-inference', "Bearer {$token}", $json(['description' => 'x']));
        assert_same(500, $result['status'], 'config status:');
        assert_same($internal, $result['body'], 'config body:');
        assert_same(1, count($config['log']), 'config one Router log line:');
        assert_same(0, $config['counters']['connect'], 'config no handler connection:');

        $tool = $liveEndpoint([woi_tool_use('t1', 'list_locations'), woi_final(woi_answer([]))], 6, 12, null, static function (): PDO {
            throw new RuntimeException('tool connect failed SECRET-DETAIL');
        });
        $result = $call($tool['router'], 'get-work-order-inference', "Bearer {$token}", $json(['description' => 'x']));
        assert_same(500, $result['status'], 'tool status:');
        assert_same($internal, $result['body'], 'tool body:');
        assert_true(!str_contains($result['raw'], 'SECRET-DETAIL'), 'tool no detail:');
        assert_same(1, count($tool['provider']->calls), 'tool no further request:');
        assert_same(0, $tool['counters']['connect'], 'tool no handler connection:');
        assert_same($before, $rowCounts($pdo), 'no row for the first two:');

        $db = App\Config::loadDefault()['db'];
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', (string) ($db['host'] ?? '127.0.0.1'), (int) ($db['port'] ?? 3306), (string) $db['name']);
        $failing = new class ($dsn, (string) ($db['user'] ?? ''), (string) ($db['password'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]) extends PDO {
            public int $logInserts = 0;

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                if (str_contains($query, 'INSERT INTO ai_prefill_log')) {
                    $this->logInserts++;
                    throw new RuntimeException('forced log insert failure SECRET-DETAIL');
                }
                return parent::prepare($query, $options);
            }
        };
        foreach (['success' => [woi_final(woi_answer([]))], 'unusable_output' => [woi_final('no sé')], 'llm' => [new LlmException(LlmException::HTTP, 'x', 500)]] as $label => $queue) {
            $insert = $liveEndpoint($queue, 6, 12, static fn (): PDO => $failing);
            $result = $call($insert['router'], 'get-work-order-inference', "Bearer {$token}", $json(['description' => 'x']));
            assert_same(500, $result['status'], "insert {$label} status:");
            assert_same($internal, $result['body'], "insert {$label} body:");
            assert_true(!str_contains($result['raw'], 'prefill') && !str_contains($result['raw'], 'SECRET-DETAIL'), "insert {$label} no prefill or detail:");
            assert_same(1, count($insert['log']), "insert {$label} one Router log line:");
        }
        assert_same(3, $failing->logInserts, 'each run reached the log insert:');
        assert_same(0, count($logRows($pdo)), 'no row at all:');
    },

    'Scenario 7 (live): padded non-ASCII and 65535-byte descriptions reach the LLM and the log verbatim; 65536 bytes or blank add no row; body creator keys are ignored' => function () use ($freshFixture, $liveEndpoint, $call, $json, $required, $tooLong, $logRows): void {
        [$pdo, $token] = $freshFixture();
        $creator = new AuthenticatedUser(3, 'Íñigo', 'Pérez Ruiz');
        $max = str_repeat('a', 65533) . 'ñ';
        assert_same(65535, strlen($max), 'fixture is 65535 bytes:');
        $descriptions = ['padded non-ASCII' => "  Grifo de la piscina, señal rota \n ", '65535 bytes' => $max];
        foreach ($descriptions as $label => $description) {
            $f = $liveEndpoint([woi_final(woi_answer([]))]);
            $result = $call($f['router'], 'get-work-order-inference', "Bearer {$token}",
                $json(['description' => $description, 'creator_user_id' => 8, 'user_id' => 8, 'creator' => ['id' => 8], 'priority' => 'LOW', 'status' => 'SOLVED']));
            assert_same(200, $result['status'], "[{$label}] status:");
            $first = $f['provider']->calls[0]['messages'][0]->content;
            assert_true($first === PrefillPrompt::userMessage($description, $creator), "[{$label}] first user message has the verbatim description and the token user:");
            $rows = $logRows($pdo);
            $row = end($rows);
            assert_true($row['description'] === $description, "[{$label}] stored byte-identical:");
            assert_same(strlen($description), (int) $row['description_bytes'], "[{$label}] stored length:");
            assert_same(3, (int) $row['user_id'], "[{$label}] user_id is the token user:");
        }
        assert_same(2, count($logRows($pdo)), 'two rows:');

        foreach (['65536 bytes' => [str_repeat('a', 65536), $tooLong], 'blank' => [" \n ", $required]] as $label => [$description, $expected]) {
            $f = $liveEndpoint([woi_final(woi_answer([]))]);
            $result = $call($f['router'], 'get-work-order-inference', "Bearer {$token}", $json(['description' => $description]));
            assert_same(422, $result['status'], "[{$label}] status:");
            assert_same($expected, $result['body'], "[{$label}] body:");
            assert_same(0, $f['counters']['agent'], "[{$label}] agent factory 0:");
            assert_same(0, $f['counters']['connect'], "[{$label}] connect 0:");
            assert_same(0, count($f['provider']->calls), "[{$label}] no LLM request:");
        }
        assert_same(2, count($logRows($pdo)), 'still two rows:');
    },

    'Scenario 8 (live): unknown, stored-hash and expired tokens get the identical 401; no agent, no row' => function () use ($freshFixture, $liveEndpoint, $insertToken, $call, $json, $unauthenticated, $logRows): void {
        [$pdo, $token] = $freshFixture();
        $cases = [
            'no header' => null,
            'never issued' => 'Bearer ' . bin2hex(random_bytes(32)),
            'stored hash as token' => 'Bearer ' . Token::hash($token),
            'expired 1 second ago' => 'Bearer ' . $insertToken($pdo, 3, -1),
            'expired 1 day ago' => 'Bearer ' . $insertToken($pdo, 8, -86400),
        ];
        foreach ($cases as $label => $authorization) {
            $f = $liveEndpoint([woi_final(woi_answer([]))]);
            $result = $call($f['router'], 'get-work-order-inference', $authorization, $json(['description' => 'El aire no enfría']));
            assert_same(401, $result['status'], "{$label} status:");
            assert_same($unauthenticated, $result['body'], "{$label} body:");
            assert_same(0, $f['counters']['agent'], "{$label} agent factory 0:");
            assert_same(0, count($f['provider']->calls), "{$label} no LLM request:");
        }
        assert_same(0, count($logRows($pdo)), 'no row:');
    },

    'HTTP over php -S -t public: the real route answers 401 without a token and 422 for a blank description; no LLM, no row (leaves the baseline schema)' => function () use ($freshFixture, $unauthenticated, $required, $logRows): void {
        [$pdo, $token] = $freshFixture();
        try {
            $server = start_dev_server(APP_ROOT . '/public');
            try {
                $base = $server['base_url'];
                $none = http_request('POST', "{$base}/api/get-work-order-inference", '{"description":"El aire de la 214 no enfría"}');
                assert_same(401, $none['status'], 'no token status:');
                assert_same($unauthenticated, json_decode($none['body'], true), 'no token body:');
                assert_same('application/json; charset=utf-8', http_header($none['headers'], 'Content-Type'), 'Content-Type:');

                $blank = http_request('POST', "{$base}/api/get-work-order-inference", '{"description":"   "}', ['Authorization' => "Bearer {$token}"]);
                assert_same(422, $blank['status'], 'blank status:');
                assert_same($required, json_decode($blank['body'], true), 'blank body:');

                $get = http_request('GET', "{$base}/api/get-work-order-inference", null, ['Authorization' => "Bearer {$token}"]);
                assert_same(405, $get['status'], 'GET status:');
            } finally {
                stop_dev_server($server);
            }
            assert_same(0, count($logRows($pdo)), 'no row:');
        } finally {
            test_db_apply_sql_file(test_db_connect(), APP_ROOT . '/db/schema.sql');
        }
        assert_same(0, (int) test_db_connect()->query('SELECT COUNT(*) FROM locations')->fetchColumn(), 'schema re-applied:');
    },
];

return $tests;
