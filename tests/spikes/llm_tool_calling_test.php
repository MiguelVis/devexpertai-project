<?php
// Keeps the spike-llm-tool-calling request/response handling reproducible from ./init.sh
// without network access: every round-trip here uses an injected stub transport (zero real
// HTTP requests). Fake keys only; anything secret-adjacent is checked with assert_true and a
// label, never assert_same/assert_contains (they print values).

declare(strict_types=1);

require_once APP_ROOT . '/spikes/llm-tool-calling/client.php';

function llm_test_fake_key(): string
{
    return 'test-key-' . bin2hex(random_bytes(8));
}

/**
 * @return array{base_url: string, api_key: string, model: string}
 */
function llm_test_provider(string $key): array
{
    return ['base_url' => 'https://llm.example.test/', 'api_key' => $key, 'model' => 'stub-model'];
}

/**
 * A stub transport that records every call and replays $responses in order. A Throwable in
 * $responses is thrown instead of returned.
 *
 * @param list<array{status:int, body:string}|Throwable> $responses
 * @param list<array{url:string, headers:list<string>, body:string}> $calls
 */
function llm_test_stub(array $responses, array &$calls): callable
{
    return static function (string $url, array $headers, string $body) use (&$responses, &$calls): array {
        $calls[] = ['url' => $url, 'headers' => $headers, 'body' => $body];
        $next = array_shift($responses);
        if ($next === null) {
            throw new TestFailure('Stub transport called more often than expected.');
        }
        if ($next instanceof Throwable) {
            throw $next;
        }
        return ['status' => $next['status'], 'body' => $next['body'], 'ms' => 12.5];
    };
}

/**
 * @param list<array<string, mixed>> $content
 */
function llm_test_message(array $content, string $stopReason): array
{
    return ['status' => 200, 'body' => json_encode([
        'id' => 'msg_stub',
        'type' => 'message',
        'role' => 'assistant',
        'model' => 'stub-backing-model',
        'content' => $content,
        'stop_reason' => $stopReason,
        'usage' => ['input_tokens' => 100, 'output_tokens' => 20],
    ], JSON_UNESCAPED_UNICODE)];
}

function llm_test_tool_use(string $id = 'toolu_A', string $name = 'list_locations'): array
{
    return ['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => new stdClass()];
}

function llm_test_final(string $text = 'La localización es 214 (id 37).'): array
{
    return llm_test_message([['type' => 'text', 'text' => $text]], 'end_turn');
}

/**
 * Asserts that $key occurs nowhere in the report (all string leaves) nor in its printed lines.
 *
 * @param array<string, mixed> $report
 */
function llm_test_assert_no_key(array $report, string $key, string $label): void
{
    $all = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"
        . implode("\n", spike_llm_report_lines($report));
    assert_true(!str_contains($all, $key), "{$label}: the fake API key leaked into the report or its output.");
}

/**
 * Runs run.php as a subprocess with a deadline; stdout and stderr go to a temp file.
 *
 * @param list<string> $args
 * @return array{exit: int, output: string}
 */
function llm_test_run_cli(array $args, float $timeoutSeconds = 15.0): array
{
    $outPath = tempnam(sys_get_temp_dir(), 'llm');
    if ($outPath === false) {
        throw new RuntimeException('Could not create a temporary file');
    }
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $process = proc_open(
        array_merge([PHP_BINARY, APP_ROOT . '/spikes/llm-tool-calling/run.php'], $args),
        [0 => ['file', $null, 'r'], 1 => ['file', $outPath, 'w'], 2 => ['file', $outPath, 'a']],
        $pipes
    );
    if (!is_resource($process)) {
        @unlink($outPath);
        throw new RuntimeException('Could not start run.php');
    }
    $exit = null;
    try {
        $deadline = microtime(true) + $timeoutSeconds;
        while (microtime(true) < $deadline) {
            $status = proc_get_status($process);
            if ($status['running'] === false) {
                $exit = (int) $status['exitcode'];
                break;
            }
            usleep(20_000);
        }
        if ($exit === null) {
            proc_terminate($process);
        }
    } finally {
        proc_close($process);
        $output = (string) file_get_contents($outPath);
        @unlink($outPath);
    }
    if ($exit === null) {
        throw new TestFailure("run.php did not finish within {$timeoutSeconds} s. Output: {$output}");
    }
    return ['exit' => $exit, 'output' => $output];
}

/**
 * Writes a temporary config whose providers are placeholders, so run.php can never send a
 * request. Returns its path; the caller deletes it.
 */
function llm_test_placeholder_config(): string
{
    $path = tempnam(sys_get_temp_dir(), 'llmcfg');
    if ($path === false) {
        throw new RuntimeException('Could not create a temporary config');
    }
    $config = ['llm' => ['default_provider' => 'anthropic', 'providers' => [
        'anthropic' => ['base_url' => 'https://api.anthropic.com', 'api_key' => 'CHANGE_ME', 'model' => 'CHANGE_ME'],
        'devexpert' => ['base_url' => 'https://inference.devexpert.io', 'api_key' => 'CHANGE_ME', 'model' => 'chat'],
    ]]];
    file_put_contents($path, '<?php return ' . var_export($config, true) . ";\n");
    return $path;
}

$tests = [];

// 1. Request shape per provider.
foreach (['devexpert', 'anthropic'] as $providerName) {
    $tests["{$providerName}: request URL, headers and body follow the Messages format with one read tool"] =
        function () use ($providerName): void {
            $key = llm_test_fake_key();
            $calls = [];
            $report = spike_llm_round_trip(
                llm_test_provider($key),
                $providerName,
                llm_test_stub([llm_test_message([['type' => 'text', 'text' => 'Hola.']], 'end_turn')], $calls)
            );
            assert_same(1, count($calls), 'Transport calls:');
            assert_same('https://llm.example.test/v1/messages', $calls[0]['url'], 'URL:');
            $headers = $calls[0]['headers'];
            assert_same(true, in_array('content-type: application/json', $headers, true), 'content-type header present:');
            assert_same(true, in_array('anthropic-version: 2023-06-01', $headers, true), 'anthropic-version header present:');
            if ($providerName === 'devexpert') {
                assert_true(in_array('Authorization: Bearer ' . $key, $headers, true), 'devexpert must send the key as Authorization: Bearer.');
                assert_same(['content-type', 'anthropic-version', 'authorization'], spike_llm_header_names($headers), 'Header names:');
            } else {
                assert_true(in_array('x-api-key: ' . $key, $headers, true), 'anthropic must send the key as x-api-key.');
                assert_same(['content-type', 'anthropic-version', 'x-api-key'], spike_llm_header_names($headers), 'Header names:');
            }
            assert_same(3, count($headers), 'Header count:');
            assert_true(!str_contains($calls[0]['body'], $key), 'The request body must not contain the key.');

            $body = json_decode($calls[0]['body'], true);
            assert_same('stub-model', $body['model'] ?? null, 'model:');
            assert_same(512, $body['max_tokens'] ?? null, 'max_tokens:');
            assert_true(is_string($body['system'] ?? null) && $body['system'] !== '', 'system must be a non-empty string.');
            assert_same([['role' => 'user', 'content' => 'Gotea el grifo del baño de la habitación 214.']], $body['messages'] ?? null, 'messages:');
            assert_same(['list_locations'], array_column($body['tools'] ?? [], 'name'), 'Tool names:');
            assert_same('object', $body['tools'][0]['input_schema']['type'] ?? null, 'input_schema type:');
            assert_contains('"input_schema":{"type":"object","properties":{}}', $calls[0]['body'], 'properties must encode as a JSON object.');
            assert_same(['content-type', 'anthropic-version', $providerName === 'devexpert' ? 'authorization' : 'x-api-key'], $report['header_names'], 'Report header names:');
            llm_test_assert_no_key($report, $key, $providerName);
        };
}

$tests['the static list_locations tool returns id, name and location type; unknown tools throw'] = function (): void {
    $result = json_decode(spike_llm_run_tool('list_locations', []), true);
    assert_same(['id', 'name', 'location_type'], array_keys($result[0]), 'Fields:');
    assert_same(['id' => 37, 'name' => '214', 'location_type' => 'Habitación'], $result[1], 'Room 214:');
    assert_throws(fn () => spike_llm_run_tool('create_work_order', []), RuntimeException::class);
};

// 2. Happy path.
$tests['happy path: tool_use, then tool_result with the same id, then final text (2 requests)'] = function (): void {
    $key = llm_test_fake_key();
    $calls = [];
    $first = llm_test_message([['type' => 'text', 'text' => 'Busco la localización.'], llm_test_tool_use('toolu_01AbC')], 'tool_use');
    $report = spike_llm_round_trip(llm_test_provider($key), 'devexpert', llm_test_stub([$first, llm_test_final()], $calls));

    assert_same(2, count($calls), 'Transport calls:');
    assert_same(2, $report['requests_sent'], 'requests_sent:');
    assert_same(true, $report['tool_use_received'], 'tool_use_received:');
    assert_same(true, $report['tool_result_accepted'], 'tool_result_accepted:');
    assert_same(true, $report['final_text_returned'], 'final_text_returned:');
    assert_same(true, $report['final_text_mentions_tool_data'], 'final_text_mentions_tool_data:');
    assert_same('La localización es 214 (id 37).', $report['final_text'], 'final_text:');
    assert_same(true, spike_llm_passed($report), 'passed:');

    $second = json_decode($calls[1]['body'], true);
    $firstContent = json_decode($first['body'], true)['content'];
    assert_same(3, count($second['messages']), 'Messages in request 2:');
    assert_same('assistant', $second['messages'][1]['role'], 'Echoed role:');
    assert_same($firstContent, $second['messages'][1]['content'], 'Assistant content must be echoed unchanged:');
    assert_contains('"input":{}', $calls[1]['body'], 'The echoed empty tool input must stay a JSON object.');
    assert_same('user', $second['messages'][2]['role'], 'tool_result role:');
    assert_same([[
        'type' => 'tool_result',
        'tool_use_id' => 'toolu_01AbC',
        'content' => spike_llm_run_tool('list_locations', []),
    ]], $second['messages'][2]['content'], 'tool_result block:');
    assert_same($calls[0]['headers'], $calls[1]['headers'], 'Same headers on both requests:');

    $lines = implode("\n", spike_llm_report_lines($report));
    foreach (['tool_use received: yes', 'tool_result accepted: yes', 'final text returned: yes', 'requests sent: 2', 'RESULT: PASS', 'tool_use: id toolu_01AbC, name list_locations, input {}', 'model stub-backing-model, stop_reason tool_use'] as $expected) {
        assert_contains($expected, $lines);
    }
    llm_test_assert_no_key($report, $key, 'happy path');
};

// 3. Parallel tool_use blocks.
$tests['two parallel tool_use blocks get two tool_result blocks in one user message'] = function (): void {
    $calls = [];
    $first = llm_test_message([llm_test_tool_use('toolu_A'), llm_test_tool_use('toolu_B', 'delete_everything')], 'tool_use');
    $report = spike_llm_round_trip(llm_test_provider(llm_test_fake_key()), 'anthropic', llm_test_stub([$first, llm_test_final()], $calls));
    assert_same(2, count($calls), 'Transport calls:');
    $results = json_decode($calls[1]['body'], true)['messages'][2]['content'];
    assert_same(2, count($results), 'tool_result blocks:');
    assert_same(['toolu_A', 'toolu_B'], array_column($results, 'tool_use_id'), 'tool_use_ids:');
    assert_same(spike_llm_run_tool('list_locations', []), $results[0]['content'], 'First result:');
    assert_same(true, $results[1]['is_error'] ?? null, 'Unknown tool is answered with is_error:');
    assert_same(true, spike_llm_passed($report), 'passed:');
};

// 4. No tool use; endless tool use.
$tests['a plain text first answer means tool_use received: no, after 1 request'] = function (): void {
    $calls = [];
    $report = spike_llm_round_trip(llm_test_provider(llm_test_fake_key()), 'devexpert', llm_test_stub([llm_test_final()], $calls));
    assert_same(1, count($calls), 'Transport calls:');
    assert_same(false, $report['tool_use_received'], 'tool_use_received:');
    assert_same(false, $report['final_text_returned'], 'final_text_returned (no tool_result was sent):');
    assert_same(false, spike_llm_passed($report), 'passed:');
    $lines = implode("\n", spike_llm_report_lines($report));
    assert_contains('tool_use received: no', $lines);
    assert_contains('RESULT: FAIL', $lines);
};

$tests['endless tool_use stops at the request cap without a further request'] = function (): void {
    $calls = [];
    $toolUse = llm_test_message([llm_test_tool_use()], 'tool_use');
    $report = spike_llm_round_trip(llm_test_provider(llm_test_fake_key()), 'devexpert', llm_test_stub([$toolUse, $toolUse, $toolUse], $calls), 3);
    assert_same(3, count($calls), 'Transport calls:');
    assert_same(true, $report['tool_use_received'], 'tool_use_received:');
    assert_same(false, $report['final_text_returned'], 'final_text_returned:');
    assert_contains('request cap 3 reached', (string) $report['error']);
    assert_contains('RESULT: FAIL', implode("\n", spike_llm_report_lines($report)));
};

// 5. Provider and transport errors; the stub echoes the fake key to prove redaction.
$tests['HTTP 401 on request 1 is reported, redacted, with no further request'] = function (): void {
    $key = llm_test_fake_key();
    $calls = [];
    $report = spike_llm_round_trip(llm_test_provider($key), 'devexpert', llm_test_stub([
        ['status' => 401, 'body' => '{"type":"error","error":{"type":"authentication_error","message":"invalid key ' . $key . '"}}'],
    ], $calls));
    assert_same(1, count($calls), 'Transport calls:');
    assert_contains('request 1: HTTP 401', (string) $report['error']);
    assert_contains('[REDACTED]', (string) $report['error']);
    assert_contains('error: request 1: HTTP 401', implode("\n", spike_llm_report_lines($report)));
    llm_test_assert_no_key($report, $key, '401');
};

$tests['HTTP 500 on the tool_result request means tool_result accepted: no'] = function (): void {
    $key = llm_test_fake_key();
    $calls = [];
    $report = spike_llm_round_trip(llm_test_provider($key), 'anthropic', llm_test_stub([
        llm_test_message([llm_test_tool_use()], 'tool_use'),
        ['status' => 500, 'body' => 'upstream failure for ' . $key],
    ], $calls));
    assert_same(2, count($calls), 'Transport calls:');
    assert_same(true, $report['tool_use_received'], 'tool_use_received:');
    assert_same(false, $report['tool_result_accepted'], 'tool_result_accepted:');
    assert_contains('request 2: HTTP 500', (string) $report['error']);
    llm_test_assert_no_key($report, $key, '500');
};

$tests['invalid JSON and a missing content array are reported, redacted'] = function (): void {
    $key = llm_test_fake_key();
    $calls = [];
    $report = spike_llm_round_trip(llm_test_provider($key), 'devexpert', llm_test_stub([['status' => 200, 'body' => '<html>' . $key]], $calls));
    assert_same(1, count($calls), 'Transport calls:');
    assert_contains('invalid JSON response', (string) $report['error']);
    llm_test_assert_no_key($report, $key, 'invalid JSON');

    $calls = [];
    $report = spike_llm_round_trip(llm_test_provider($key), 'devexpert', llm_test_stub([['status' => 200, 'body' => '{"type":"message","note":"' . $key . '"}']], $calls));
    assert_same(1, count($calls), 'Transport calls:');
    assert_contains('no content array', (string) $report['error']);
    llm_test_assert_no_key($report, $key, 'no content');
};

$tests['a throwing transport is reported, redacted, with no further request'] = function (): void {
    $key = llm_test_fake_key();
    $calls = [];
    $report = spike_llm_round_trip(llm_test_provider($key), 'devexpert', llm_test_stub([
        new RuntimeException('cURL error 7: could not connect with ' . $key),
    ], $calls));
    assert_same(1, count($calls), 'Transport calls:');
    assert_same(1, $report['requests_sent'], 'requests_sent:');
    assert_contains('request 1: transport error: cURL error 7', (string) $report['error']);
    assert_contains('-- request 1: no response', implode("\n", spike_llm_report_lines($report)));
    llm_test_assert_no_key($report, $key, 'transport error');
};

$tests['spike_llm_redact replaces every non-empty secret'] = function (): void {
    $key = llm_test_fake_key();
    $out = spike_llm_redact("a {$key} b {$key}", [$key, '', null]);
    assert_true(!str_contains($out, $key), 'redact must remove the key.');
    assert_same(2, substr_count($out, '[REDACTED]'), '[REDACTED] count:');
    assert_same('unchanged', spike_llm_redact('unchanged', ['']), 'Empty secret:');
};

// 6. Not-run detection.
$tests['spike_llm_not_run_reason names the config key for placeholder, empty, missing or non-string values'] = function (): void {
    $key = llm_test_fake_key();
    $cases = [
        'CHANGE_ME key' => [['base_url' => 'https://a.test', 'api_key' => 'CHANGE_ME', 'model' => 'm'], 'api_key', 'CHANGE_ME placeholder'],
        'empty key' => [['base_url' => 'https://a.test', 'api_key' => '', 'model' => 'm'], 'api_key', 'is empty'],
        'blank key' => [['base_url' => 'https://a.test', 'api_key' => '  ', 'model' => 'm'], 'api_key', 'is empty'],
        'missing key' => [['base_url' => 'https://a.test', 'model' => 'm'], 'api_key', 'missing or not a string'],
        'non-string key' => [['base_url' => 'https://a.test', 'api_key' => 123, 'model' => 'm'], 'api_key', 'missing or not a string'],
        'CHANGE_ME model' => [['base_url' => 'https://a.test', 'api_key' => $key, 'model' => 'CHANGE_ME'], 'model', 'CHANGE_ME placeholder'],
        'empty model' => [['base_url' => 'https://a.test', 'api_key' => $key, 'model' => ''], 'model', 'is empty'],
        'missing model' => [['base_url' => 'https://a.test', 'api_key' => $key], 'model', 'missing or not a string'],
        'non-string model' => [['base_url' => 'https://a.test', 'api_key' => $key, 'model' => ['x']], 'model', 'missing or not a string'],
    ];
    foreach ($cases as $label => [$provider, $configKey, $problem]) {
        $reason = spike_llm_not_run_reason($provider, 'anthropic');
        assert_true(is_string($reason), "{$label}: a reason was expected.");
        assert_contains("NOT RUN anthropic: llm.providers.anthropic.{$configKey} ", $reason, "{$label}:");
        assert_contains($problem, $reason, "{$label}:");
        assert_true(!str_contains($reason, $key), "{$label}: the reason must not contain the key.");
    }
    assert_same(null, spike_llm_not_run_reason(['base_url' => 'https://a.test', 'api_key' => $key, 'model' => 'chat'], 'devexpert'), 'Real-looking values:');
    $fromConfig = spike_llm_provider(['llm' => ['providers' => ['anthropic' => ['api_key' => 'CHANGE_ME']]]], 'anthropic');
    assert_same(['base_url' => null, 'api_key' => 'CHANGE_ME', 'model' => null], $fromConfig, 'spike_llm_provider:');
    assert_same(['base_url' => null, 'api_key' => null, 'model' => null], spike_llm_provider([], 'devexpert'), 'No llm config:');
};

// 7. CLI exit codes (no request is possible: placeholder config only).
$tests['run.php: placeholder provider prints NOT RUN and exits 3; bad arguments exit 2'] = function (): void {
    $config = llm_test_placeholder_config();
    try {
        $result = llm_test_run_cli(['--provider=anthropic', '--config=' . $config, '--save']);
        assert_same(3, $result['exit'], 'anthropic exit code. Output: ' . $result['output']);
        assert_contains('NOT RUN anthropic: llm.providers.anthropic.api_key is the CHANGE_ME placeholder in config/config.php', $result['output']);
        assert_true(!str_contains($result['output'], 'evidence saved'), 'NOT RUN must not save evidence.');

        $result = llm_test_run_cli(['--provider=devexpert', '--config=' . $config]);
        assert_same(3, $result['exit'], 'devexpert placeholder exit code. Output: ' . $result['output']);
        assert_contains('NOT RUN devexpert: llm.providers.devexpert.api_key', $result['output']);
    } finally {
        @unlink($config);
    }
    foreach ([[], ['--provider=openai'], ['--provider=devexpert', '--verbose'], ['--provider=devexpert', '--config=' . sys_get_temp_dir() . '/no-such-config-' . bin2hex(random_bytes(4)) . '.php']] as $args) {
        $result = llm_test_run_cli($args);
        assert_same(2, $result['exit'], 'Exit code for [' . implode(' ', $args) . ']. Output: ' . $result['output']);
        assert_contains('Usage: php spikes/llm-tool-calling/run.php', $result['output']);
    }
};

// 8. Source scans.
$tests['spike sources: static read-only tool, no DB or file writes in client.php, no verbose or TLS-off cURL options'] = function (): void {
    $client = (string) file_get_contents(APP_ROOT . '/spikes/llm-tool-calling/client.php');
    assert_same(0, preg_match('/\b(PDO|mysqli|INSERT|UPDATE|DELETE|REPLACE)\b/', $client), 'client.php must not touch a database:');
    assert_same(0, preg_match('/\b(file_put_contents|fopen|fwrite|fputs|mkdir|unlink|rename|touch|tempnam|copy)\s*\(/', $client), 'client.php must not write files:');
    $files = glob(APP_ROOT . '/spikes/llm-tool-calling/*.php') ?: [];
    assert_same(2, count($files), 'Spike PHP files:');
    foreach ($files as $file) {
        $source = (string) file_get_contents($file);
        foreach (['CURLOPT_VERBOSE', 'CURLOPT_STDERR', 'CURLINFO_HEADER_OUT', 'CURLOPT_SSL_VERIFYPEER', 'CURLOPT_SSL_VERIFYHOST', 'error_log', 'var_dump', 'print_r'] as $forbidden) {
            assert_true(!str_contains($source, $forbidden), basename($file) . " must not contain {$forbidden}.");
        }
    }
    $self = (string) file_get_contents(__FILE__);
    assert_same(0, substr_count($self, 'spike_llm_' . 'curl_transport'), 'This test file must never reference the live transport:');
};

// 9. Key-leak scan of the spike folder (incl. evidence) and the docs this feature writes.
$tests['no configured LLM key or key-like token appears in spike files, evidence or docs'] = function (): void {
    $keys = [];
    $configPath = APP_ROOT . '/config/config.php';
    if (is_file($configPath)) {
        $config = App\Config::load($configPath);
        foreach ((array) ($config['llm']['providers'] ?? []) as $provider) {
            $value = is_array($provider) ? ($provider['api_key'] ?? null) : null;
            if (is_string($value) && strlen($value) >= 8 && $value !== 'CHANGE_ME') {
                $keys[] = $value;
            }
        }
    }
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APP_ROOT . '/spikes/llm-tool-calling', FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->isFile()) {
            $files[] = $file->getPathname();
        }
    }
    foreach (['docs/risks-and-open-questions.md', 'docs/specs/spike-llm-tool-calling.md', 'PROGRESS.md', 'feature_list.json'] as $relative) {
        $files[] = APP_ROOT . '/' . $relative;
    }
    foreach ($files as $file) {
        $label = str_replace('\\', '/', substr($file, strlen(APP_ROOT) + 1));
        $content = (string) file_get_contents($file);
        foreach ($keys as $i => $key) {
            assert_true(!str_contains($content, $key), "{$label} contains configured LLM key #{$i}.");
        }
        assert_same(0, preg_match('/Bearer\s+[A-Za-z0-9._~+\/=-]{16,}/', $content), "{$label} contains a Bearer token:");
        assert_same(0, preg_match('/sk-ant-[A-Za-z0-9_-]{8,}/', $content), "{$label} contains an Anthropic-style key:");
    }
};

return $tests;
