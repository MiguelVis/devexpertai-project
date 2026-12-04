<?php
// ai-messages-adapter: AnthropicMessagesProvider with a stub transport (Scenarios 1, 2, 3, 6),
// key-leak checks and the src/Llm source scan. Zero network requests. The response fixture has
// the shape recorded by spike-llm-tool-calling (DevExpert: thinking, tool_use, text; 133-char
// call_ id; input {}; stop_details null; cache_read_input_tokens) rewritten with fake ids and
// text. Fake keys only; secret checks use assert_true with a label.

declare(strict_types=1);

use App\Llm\AnthropicMessagesProvider;
use App\Llm\LlmException;
use App\Llm\LlmHttpResponse;
use App\Llm\LlmMessage;
use App\Llm\LlmProvider;
use App\Llm\LlmProviderFactory;
use App\Llm\LlmResponse;
use App\Llm\LlmToolDefinition;
use App\Llm\LlmToolResult;
use App\Llm\LlmTransport;
use App\Tools\Tool;

/**
 * Stub transport: records every call and replays queued responses (a Throwable is thrown).
 */
final class LlmProviderTestTransport implements LlmTransport
{
    /** @var list<array{url: string, headers: list<string>, body: string, timeout: int}> */
    public array $calls = [];

    /**
     * @param list<LlmHttpResponse|Throwable> $queue
     */
    public function __construct(private array $queue)
    {
    }

    public function post(string $url, array $headers, string $body, int $timeoutSeconds): LlmHttpResponse
    {
        $this->calls[] = ['url' => $url, 'headers' => $headers, 'body' => $body, 'timeout' => $timeoutSeconds];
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

const LLMAD_JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

function llmad_fake_key(): string
{
    return 'test-key-' . bin2hex(random_bytes(8));
}

/**
 * 133-char opaque id like the DevExpert ones: "call_" + 128 chars incl. '-' and '_'.
 */
function llmad_fake_call_id(): string
{
    $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789-_';
    $id = 'call_';
    for ($i = 0; $i < 128; $i++) {
        $id .= $chars[random_int(0, strlen($chars) - 1)];
    }
    return $id;
}

/**
 * @return array<string, mixed>
 */
function llmad_config(string $key, string $auth = 'bearer', string $baseUrl = 'https://llm.example.test/'): array
{
    return ['llm' => [
        'default_provider' => 'stubprov',
        'providers' => ['stubprov' => [
            'base_url' => $baseUrl,
            'api_key' => $key,
            'model' => 'stub-model',
            'auth' => $auth,
            'max_tokens' => 777,
            'timeout_seconds' => 42,
        ]],
    ]];
}

/**
 * @param list<LlmHttpResponse|Throwable> $queue
 * @return array{0: LlmProvider, 1: LlmProviderTestTransport}
 */
function llmad_provider(string $key, array $queue, string $auth = 'bearer'): array
{
    $transport = new LlmProviderTestTransport($queue);
    return [LlmProviderFactory::fromConfig(llmad_config($key, $auth), null, $transport), $transport];
}

/**
 * Raw JSON body in the DevExpert shape: [thinking, tool_use, text, <unknown>], unknown fields.
 */
function llmad_tool_use_body(string $callId): string
{
    return '{"id":"resp_fakeQUJDREVGRw==","type":"message","role":"assistant","model":"chat","stop_sequence":null,'
        . '"usage":{"input_tokens":351,"output_tokens":69,"cache_read_input_tokens":256,"cache_creation":{"ephemeral_5m_input_tokens":0},"service_tier":"standard"},'
        . '"content":['
        . '{"type":"thinking","thinking":"Fake reasoning: list the locations first.","signature":"litellm_encrypted_reasoning:fake1.eJw9jMEJ/gDAQBFvZ+CgK==.3gAB8Ht4X_ZS"},'
        . '{"type":"tool_use","id":"' . $callId . '","name":"list_locations","input":{},"caller":{"kind":"direct"}},'
        . '{"type":"text","text":"Consulto las localizaciones de la habitación 214.\n\n"},'
        . '{"type":"server_widget_zz","meta":{"a":{}},"list":[],"n":1.5}'
        . '],"stop_reason":"tool_use","stop_details":null,"future_field":{"x":[1,2]}}';
}

function llmad_final_body(string $text = 'La localización es la 214 (id 37).'): string
{
    return json_encode([
        'type' => 'message',
        'model' => 'chat',
        'content' => [['type' => 'text', 'text' => $text]],
        'stop_reason' => 'end_turn',
        'usage' => ['input_tokens' => 226, 'output_tokens' => 70],
    ], LLMAD_JSON_FLAGS);
}

function llmad_ok(string $body): LlmHttpResponse
{
    return new LlmHttpResponse(200, $body, 12.5);
}

function llmad_tool(): LlmToolDefinition
{
    return new LlmToolDefinition(
        'list_locations',
        'Lists the hotel locations (id, name, location type).',
        ['type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false],
    );
}

/**
 * Message and trace of an exception, concatenated (for leak checks).
 */
function llmad_exception_text(Throwable $e): string
{
    $text = $e->getMessage() . "\n" . $e->getTraceAsString() . "\n" . (string) $e;
    for ($p = $e->getPrevious(); $p !== null; $p = $p->getPrevious()) {
        $text .= "\n" . $p->getMessage() . "\n" . $p->getTraceAsString();
    }
    return $text;
}

return [
    'Scenario 1: one POST with the exact URL, headers, body key order and timeout (bearer)' => function (): void {
        $key = llmad_fake_key();
        [$provider, $transport] = llmad_provider($key, [llmad_ok(llmad_final_body())]);
        $response = $provider->send('Eres el asistente.', [LlmMessage::userText('Gotea el grifo del baño de la habitación 214.')], [llmad_tool()]);
        assert_true($response instanceof LlmResponse, 'LlmResponse returned:');
        assert_same(1, count($transport->calls), 'one POST:');
        $call = $transport->calls[0];
        assert_same('https://llm.example.test/v1/messages', $call['url']);
        assert_true($call['headers'] === [
            'content-type: application/json',
            'anthropic-version: 2023-06-01',
            'authorization: Bearer ' . $key,
            'expect:',
        ], 'bearer headers exactly as specified:');
        assert_same(42, $call['timeout']);
        assert_same(
            '{"model":"stub-model","max_tokens":777,"system":"Eres el asistente.",'
            . '"tools":[{"name":"list_locations","description":"Lists the hotel locations (id, name, location type).",'
            . '"input_schema":{"type":"object","properties":{},"additionalProperties":false}}],'
            . '"messages":[{"role":"user","content":"Gotea el grifo del baño de la habitación 214."}]}',
            $call['body']
        );
    },
    'Scenario 1: x-api-key auth, empty system and tools omitted, URL without double slash' => function (): void {
        $key = llmad_fake_key();
        $transport = new LlmProviderTestTransport([llmad_ok(llmad_final_body())]);
        $provider = LlmProviderFactory::fromConfig(llmad_config($key, 'x-api-key', 'https://h.example.test/proxy///'), null, $transport);
        $provider->send('', [LlmMessage::userText('hola')], []);
        $call = $transport->calls[0];
        assert_same('https://h.example.test/proxy/v1/messages', $call['url']);
        assert_true($call['headers'] === [
            'content-type: application/json',
            'anthropic-version: 2023-06-01',
            'x-api-key: ' . $key,
            'expect:',
        ], 'x-api-key headers exactly as specified:');
        assert_same('{"model":"stub-model","max_tokens":777,"messages":[{"role":"user","content":"hola"}]}', $call['body']);
    },
    'Scenario 1: tool definitions from App\Tools\Tool and empty schemas encode as {}' => function (): void {
        $tool = new Tool('list_assignable_users', 'Lists users.', ['type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false], true, static fn (array $a): array => []);
        $fromTool = LlmToolDefinition::fromTool($tool);
        assert_same('{"name":"list_assignable_users","description":"Lists users.","input_schema":{"type":"object","properties":{},"additionalProperties":false}}', json_encode($fromTool->toArray(), LLMAD_JSON_FLAGS));
        $emptySchema = new LlmToolDefinition('t', 'd', []);
        assert_same('{"name":"t","description":"d","input_schema":{}}', json_encode($emptySchema->toArray(), LLMAD_JSON_FLAGS));
        $emptyProps = new LlmToolDefinition('t', 'd', ['type' => 'object', 'properties' => []]);
        assert_same('{"name":"t","description":"d","input_schema":{"type":"object","properties":{}}}', json_encode($emptyProps->toArray(), LLMAD_JSON_FLAGS));
        $nested = new LlmToolDefinition('t', 'd', ['type' => 'object', 'properties' => ['level' => ['type' => 'integer', 'minimum' => 1]], 'required' => ['level']]);
        assert_same('{"name":"t","description":"d","input_schema":{"type":"object","properties":{"level":{"type":"integer","minimum":1}},"required":["level"]}}', json_encode($nested->toArray(), LLMAD_JSON_FLAGS));
    },
    'Scenario 2: every block parsed; opaque 133-char id; input {} as []; unknown fields ignored' => function (): void {
        $callId = llmad_fake_call_id();
        assert_same(133, strlen($callId));
        [$provider] = llmad_provider(llmad_fake_key(), [llmad_ok(llmad_tool_use_body($callId))]);
        $r = $provider->send('', [LlmMessage::userText('Gotea el grifo.')], [llmad_tool()]);
        assert_same('tool_use', $r->stopReason);
        assert_same(['thinking', 'tool_use', 'text', 'server_widget_zz'], $r->blockTypes);
        assert_same(1, count($r->toolUses));
        assert_true($r->toolUses[0]->id === $callId, 'tool_use id byte-identical:');
        assert_same('list_locations', $r->toolUses[0]->name);
        assert_same([], $r->toolUses[0]->input);
        assert_same("Consulto las localizaciones de la habitación 214.\n\n", $r->text);
        assert_same('chat', $r->model);
        assert_same(['input_tokens' => 351, 'output_tokens' => 69, 'cache_read_input_tokens' => 256], $r->usage);
        assert_same(4, count($r->rawContent));
        foreach ($r->rawContent as $block) {
            assert_true($block instanceof stdClass, 'raw block is an object:');
        }
        assert_same(12.5, $r->latencyMs);
    },
    'Scenario 2: two tool_use blocks in order, text blocks concatenated, absent stop_reason is empty' => function (): void {
        $body = json_encode(['model' => 'm', 'content' => [
            ['type' => 'text', 'text' => 'Uno. '],
            ['type' => 'tool_use', 'id' => 'toolu_01', 'name' => 'list_locations', 'input' => new stdClass()],
            ['type' => 'tool_use', 'id' => ' toolu 02 ', 'name' => 'list_typologies', 'input' => ['level' => 3, 'parent_id' => 7, 'opts' => ['a' => new stdClass()]]],
            ['type' => 'text', 'text' => 'Dos.'],
        ]], LLMAD_JSON_FLAGS);
        [$provider] = llmad_provider(llmad_fake_key(), [llmad_ok($body)]);
        $r = $provider->send('', [LlmMessage::userText('x')], []);
        assert_same('', $r->stopReason);
        assert_same('Uno. Dos.', $r->text);
        assert_same(2, count($r->toolUses));
        assert_same('toolu_01', $r->toolUses[0]->id);
        assert_same(' toolu 02 ', $r->toolUses[1]->id);
        assert_same('list_typologies', $r->toolUses[1]->name);
        assert_same(['level' => 3, 'parent_id' => 7, 'opts' => ['a' => []]], $r->toolUses[1]->input);
        assert_same(['text', 'tool_use', 'tool_use', 'text'], $r->blockTypes);
        assert_same([], $r->usage);
    },
    'Scenario 3: the assistant turn is echoed unchanged (thinking, signature, {} and nested {})' => function (): void {
        $callId = llmad_fake_call_id();
        $raw1 = llmad_tool_use_body($callId);
        [$provider, $transport] = llmad_provider(llmad_fake_key(), [llmad_ok($raw1), llmad_ok(llmad_final_body())]);
        $user = LlmMessage::userText('Gotea el grifo del baño de la habitación 214.');
        $r1 = $provider->send('S', [$user], [llmad_tool()]);
        $r2 = $provider->send('S', [
            $user,
            LlmMessage::assistant($r1),
            LlmMessage::toolResults([
                new LlmToolResult($r1->toolUses[0]->id, '{"locations":[{"id":37,"name":"214"}]}'),
                new LlmToolResult('toolu_err', 'This tool takes no arguments.', true),
            ]),
        ], [llmad_tool()]);
        assert_same('end_turn', $r2->stopReason);
        assert_same(2, count($transport->calls));

        $sent = json_decode($transport->calls[1]['body'], false, 512, JSON_THROW_ON_ERROR);
        assert_same('assistant', $sent->messages[1]->role);
        $expected = json_encode(json_decode($raw1, false, 512, JSON_THROW_ON_ERROR)->content, LLMAD_JSON_FLAGS);
        $actual = json_encode($sent->messages[1]->content, LLMAD_JSON_FLAGS);
        assert_true($actual === $expected, 'echoed assistant content equals the received content:');
        $body2 = $transport->calls[1]['body'];
        assert_contains($expected, $body2, 'request 2 holds the received content verbatim:');
        assert_contains('"type":"thinking"', $body2);
        assert_contains('"signature":"litellm_encrypted_reasoning:fake1.eJw9jMEJ/gDAQBFvZ+CgK==.3gAB8Ht4X_ZS"', $body2);
        assert_contains('"input":{}', $body2);
        assert_contains('"meta":{"a":{}}', $body2);
        assert_true(!str_contains($body2, '"input":[]'), 'no {} turned into []:');

        assert_same('user', $sent->messages[2]->role);
        $results = json_encode($sent->messages[2]->content, LLMAD_JSON_FLAGS);
        assert_true($results === '[{"type":"tool_result","tool_use_id":"' . $callId . '","content":"{\"locations\":[{\"id\":37,\"name\":\"214\"}]}"},'
            . '{"type":"tool_result","tool_use_id":"toolu_err","content":"This tool takes no arguments.","is_error":true}]', 'tool_result blocks exact:');
    },
    'Scenario 6: HTTP errors are kind http with the status; body and key never in the message' => function (): void {
        $key = llmad_fake_key();
        $cases = [
            [401, '{"type":"error","error":{"type":"authentication_error","message":"invalid x-api-key ' . $key . '"}}', ' (error type: authentication_error)'],
            [500, '<html>Internal error for ' . $key . '</html>', ''],
            [429, '{"error":{"type":"Rate Limit ' . $key . '","message":"slow down"}}', ''],
            [302, '', ''],
            [201, '{"content":[]}', ''],
        ];
        foreach ($cases as [$status, $body, $suffix]) {
            [$provider, $transport] = llmad_provider($key, [new LlmHttpResponse($status, $body, 5.0)]);
            $e = assert_throws(fn () => $provider->send('', [LlmMessage::userText('x')], []), LlmException::class, "[{$status}]");
            assert_same(LlmException::HTTP, $e->kind, "[{$status}] kind:");
            assert_same($status, $e->httpStatus, "[{$status}] status:");
            assert_true($e->getMessage() === "LLM provider 'stubprov' returned HTTP {$status}{$suffix}.", "[{$status}] exact message:");
            assert_true(!str_contains(llmad_exception_text($e), $key), "[{$status}] no key:");
            assert_same(1, count($transport->calls), "[{$status}] no retry:");
        }
    },
    'Scenario 6: malformed 200 responses are kind response with fixed messages' => function (): void {
        $key = llmad_fake_key();
        $cases = [
            'invalid JSON' => ['{"content":[' . $key, 'LLM response is not valid JSON.'],
            'JSON list' => ['[1,2]', 'LLM response is not a JSON object.'],
            'no content' => ['{"model":"m","stop_reason":"end_turn"}', 'LLM response has no content list.'],
            'content not a list' => ['{"content":{"type":"text","text":"' . $key . '"}}', 'LLM response has no content list.'],
            'content string' => ['{"content":"hola"}', 'LLM response has no content list.'],
            'block not an object' => ['{"content":["text"]}', 'LLM response content block is not an object.'],
            'tool_use without id' => ['{"content":[{"type":"tool_use","name":"n","input":{}}]}', 'LLM response tool_use block has no string id or name.'],
            'tool_use numeric id' => ['{"content":[{"type":"tool_use","id":12,"name":"n","input":{}}]}', 'LLM response tool_use block has no string id or name.'],
            'tool_use without name' => ['{"content":[{"type":"tool_use","id":"t1","input":{}}]}', 'LLM response tool_use block has no string id or name.'],
            'tool_use list input' => ['{"content":[{"type":"tool_use","id":"t1","name":"n","input":[]}]}', 'LLM response tool_use input is not an object.'],
            'tool_use string input' => ['{"content":[{"type":"tool_use","id":"t1","name":"n","input":"' . $key . '"}]}', 'LLM response tool_use input is not an object.'],
            'tool_use no input' => ['{"content":[{"type":"tool_use","id":"t1","name":"n"}]}', 'LLM response tool_use input is not an object.'],
        ];
        foreach ($cases as $label => [$body, $message]) {
            [$provider, $transport] = llmad_provider($key, [llmad_ok($body)]);
            $e = assert_throws(fn () => $provider->send('', [LlmMessage::userText('x')], []), LlmException::class, "[{$label}]");
            assert_same(LlmException::RESPONSE, $e->kind, "[{$label}] kind:");
            assert_same(null, $e->httpStatus, "[{$label}] status:");
            assert_true($e->getMessage() === $message, "[{$label}] exact message:");
            assert_true(!str_contains(llmad_exception_text($e), $key), "[{$label}] no key:");
            assert_same(1, count($transport->calls), "[{$label}] no retry:");
        }
    },
    'Scenario 6: transport failures are kind transport, redacted, not chained, not retried' => function (): void {
        $key = llmad_fake_key();
        $cases = [
            'runtime with key' => [new RuntimeException('connect failed with header x-api-key: ' . $key), 'LLM transport failed (RuntimeException).'],
            'curl-like LlmException with key' => [new LlmException(LlmException::TRANSPORT, 'LLM transport failed: cURL error 28: timeout for ' . $key), 'LLM transport failed: cURL error 28: timeout for [REDACTED]'],
            'LlmException of another kind' => [new LlmException(LlmException::HTTP, 'odd ' . $key, 500), 'LLM transport failed.'],
            'error' => [new Error('boom ' . $key), 'LLM transport failed (Error).'],
        ];
        foreach ($cases as $label => [$throwable, $message]) {
            [$provider, $transport] = llmad_provider($key, [$throwable]);
            $e = assert_throws(fn () => $provider->send('', [LlmMessage::userText('x')], []), LlmException::class, "[{$label}]");
            assert_same(LlmException::TRANSPORT, $e->kind, "[{$label}] kind:");
            assert_true($e->getMessage() === $message, "[{$label}] exact message:");
            assert_true($e->getPrevious() === null, "[{$label}] not chained:");
            assert_true(!str_contains(llmad_exception_text($e), $key), "[{$label}] no key:");
            assert_same(1, count($transport->calls), "[{$label}] no retry:");
        }
    },
    'Scenario 6: unencodable or invalid requests are kind request and never reach the transport' => function (): void {
        $key = llmad_fake_key();
        $cases = [
            'invalid UTF-8 user text' => ['', [LlmMessage::userText("bad \xB1\x31 text")], [], 'LLM request could not be encoded as JSON.'],
            'invalid UTF-8 system' => ["sys \xC3\x28", [LlmMessage::userText('x')], [], 'LLM request could not be encoded as JSON.'],
            'invalid UTF-8 tool description' => ['', [LlmMessage::userText('x')], [new LlmToolDefinition('t', "d \xFF", [])], 'LLM request could not be encoded as JSON.'],
            'no messages' => ['', [], [], 'LLM request needs at least one message.'],
            'message not an LlmMessage' => ['', [['role' => 'user', 'content' => 'x']], [], 'LLM request messages must be LlmMessage items.'],
            'tool not an LlmToolDefinition' => ['', [LlmMessage::userText('x')], [['name' => 't']], 'LLM request tools must be LlmToolDefinition items.'],
        ];
        foreach ($cases as $label => [$system, $messages, $tools, $message]) {
            [$provider, $transport] = llmad_provider($key, []);
            $e = assert_throws(fn () => $provider->send($system, $messages, $tools), LlmException::class, "[{$label}]");
            assert_same(LlmException::REQUEST, $e->kind, "[{$label}] kind:");
            assert_true($e->getMessage() === $message, "[{$label}] exact message:");
            assert_same(0, count($transport->calls), "[{$label}] transport not called:");
        }
    },
    'LlmException redacts the secret from every message' => function (): void {
        $key = llmad_fake_key();
        $e = new LlmException(LlmException::HTTP, "a {$key} b {$key}", 401, $key);
        assert_true($e->getMessage() === 'a [REDACTED] b [REDACTED]', 'both occurrences redacted:');
        assert_same(401, $e->httpStatus);
        assert_same('no secret', (new LlmException(LlmException::CONFIG, 'no secret'))->getMessage());
        assert_same(LlmException::RESPONSE, (new LlmException('bogus', 'x'))->kind);
        assert_true(!str_contains($e->getTraceAsString(), $key), 'constructor secret hidden from the trace:');
    },
    'LlmMessage::toolResults rejects an empty list or foreign items' => function (): void {
        assert_throws(fn () => LlmMessage::toolResults([]), InvalidArgumentException::class);
        assert_throws(fn () => LlmMessage::toolResults([['tool_use_id' => 'x']]), InvalidArgumentException::class);
        assert_same(['role' => 'user', 'content' => 'hola'], LlmMessage::userText('hola')->toArray());
    },
    'source scan: src/Llm has no I/O, no verbose/header capture/TLS options, curl_ only in CurlTransport' => function (): void {
        $dir = APP_ROOT . '/src/Llm';
        $files = glob($dir . '/*.php') ?: [];
        assert_true(count($files) >= 13, 'src/Llm has the adapter files:');
        $forbidden = [
            '/CURLOPT_VERBOSE/', '/CURLOPT_STDERR/', '/CURLINFO_HEADER_OUT/', '/SSL_VERIFY/i', '/FOLLOWLOCATION\s*=>\s*true/i',
            '/CURLOPT_HEADERFUNCTION/', '/CURLOPT_HEADER\b/',
            '/\becho\b/', '/\bprint\b/', '/\bprintf\b/', '/\bvar_dump\b/', '/\bprint_r\b/', '/\bvar_export\b/', '/\berror_log\b/',
            '/\bfile_put_contents\b/', '/\bfopen\b/', '/\bfwrite\b/', '/\bSTDERR\b/', '/\bSTDOUT\b/', '/php:\/\//', '/\bsyslog\b/',
            '/\bheader\s*\(/', '/\bexit\b/', '/\bdie\b/',
        ];
        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            $base = basename($file);
            foreach ($forbidden as $pattern) {
                assert_true(preg_match($pattern, $source) !== 1, "{$base} matches forbidden {$pattern}:");
            }
            if ($base !== 'CurlTransport.php') {
                assert_true(preg_match('/\bcurl_/i', $source) !== 1, "{$base} uses curl_ outside CurlTransport.php:");
            }
        }
        $curl = (string) file_get_contents($dir . '/CurlTransport.php');
        assert_contains('CURLOPT_FOLLOWLOCATION => false', $curl);
        assert_contains('CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS', $curl);
        assert_contains('CURLOPT_TIMEOUT => $timeoutSeconds', $curl);
    },
    'source scan: no curl_ in src/ outside src/Llm/CurlTransport.php and no spikes/ reference in src/' => function (): void {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APP_ROOT . '/src', FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file->isFile() || !str_ends_with($file->getFilename(), '.php')) {
                continue;
            }
            $path = str_replace('\\', '/', $file->getPathname());
            $source = (string) file_get_contents($path);
            assert_true(!str_contains($source, 'spikes/') && !str_contains($source, 'spike_llm_'), "{$path} references the spike:");
            if (!str_ends_with($path, '/src/Llm/CurlTransport.php')) {
                assert_true(preg_match('/\bcurl_/i', $source) !== 1, "{$path} uses curl_:");
            }
        }
    },
    'key-leak scan: no fake or configured-looking key in new committed files' => function (): void {
        // The adapter files and their tests contain only fake keys built at runtime.
        $paths = array_merge(
            glob(APP_ROOT . '/src/Llm/*.php') ?: [],
            glob(APP_ROOT . '/tests/llm/*.php') ?: [],
            [APP_ROOT . '/tests/fixtures/llm-transport-docroot/index.php', APP_ROOT . '/config/config.example.php'],
        );
        foreach ($paths as $path) {
            $source = (string) file_get_contents($path);
            assert_true(preg_match('/sk-ant-[A-Za-z0-9_-]{8,}/', $source) !== 1, basename($path) . ' holds an Anthropic-looking key:');
            assert_true(preg_match('/test-key-[0-9a-f]{16}/', $source) !== 1, basename($path) . ' holds a literal test key:');
        }
    },
];
