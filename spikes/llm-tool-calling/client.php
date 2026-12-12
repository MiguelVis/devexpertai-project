<?php
// Spike (spike-llm-tool-calling): helpers for one Anthropic Messages tool-calling round-trip.
// Functions only: requiring this file has no side effects. The only live code path is
// spike_llm_curl_transport(); everything else is pure and tested with a stub transport
// (tests/spikes/llm_tool_calling_test.php).
// Secrets: the API key goes only into the request headers. Headers are never printed or
// stored; every string that leaves this file through a report passes spike_llm_redact().
// The single tool (list_locations) is read-only and returns static data (ADR 0002).
// Throwaway spike code: never served, never used by app code.

declare(strict_types=1);

const SPIKE_LLM_PLACEHOLDER = 'CHANGE_ME';
const SPIKE_LLM_ANTHROPIC_VERSION = '2023-06-01';
const SPIKE_LLM_MAX_TOKENS = 512;
const SPIKE_LLM_SYSTEM = 'Eres el asistente de mantenimiento de un hotel. Usa las herramientas para identificar la localización y responde con su id y nombre.';
const SPIKE_LLM_USER_MESSAGE = 'Gotea el grifo del baño de la habitación 214.';
const SPIKE_LLM_EXCERPT_CHARS = 500;

/**
 * Provider settings from config llm.providers.<name>; values are returned as found (may be
 * missing or of any type) so spike_llm_not_run_reason() can judge them.
 *
 * @param array<string, mixed> $config
 * @return array{base_url: mixed, api_key: mixed, model: mixed}
 */
function spike_llm_provider(array $config, string $name): array
{
    $provider = $config['llm']['providers'][$name] ?? null;
    if (!is_array($provider)) {
        $provider = [];
    }
    return [
        'base_url' => $provider['base_url'] ?? null,
        'api_key' => $provider['api_key'] ?? null,
        'model' => $provider['model'] ?? null,
    ];
}

/**
 * Why the round-trip cannot run for this provider, or null when it can. Names the config key,
 * never its value.
 *
 * @param array<string, mixed> $provider
 */
function spike_llm_not_run_reason(array $provider, string $name): ?string
{
    foreach (['api_key', 'model', 'base_url'] as $key) {
        $value = $provider[$key] ?? null;
        $problem = null;
        if (!is_string($value)) {
            $problem = 'is missing or not a string';
        } elseif (trim($value) === '') {
            $problem = 'is empty';
        } elseif (trim($value) === SPIKE_LLM_PLACEHOLDER) {
            $problem = 'is the ' . SPIKE_LLM_PLACEHOLDER . ' placeholder';
        }
        if ($problem !== null) {
            return "NOT RUN {$name}: llm.providers.{$name}.{$key} {$problem} in config/config.php;"
                . ' add a real key and model, then re-run this command.';
        }
    }
    return null;
}

/**
 * HTTP headers for a Messages request. DevExpert uses a bearer key, Anthropic x-api-key.
 *
 * @return list<string>
 */
function spike_llm_headers(string $name, string $apiKey): array
{
    $auth = match ($name) {
        'devexpert' => 'Authorization: Bearer ' . $apiKey,
        'anthropic' => 'x-api-key: ' . $apiKey,
        default => throw new InvalidArgumentException("Unknown provider '{$name}' (use devexpert or anthropic)"),
    };
    return [
        'content-type: application/json',
        'anthropic-version: ' . SPIKE_LLM_ANTHROPIC_VERSION,
        $auth,
    ];
}

/**
 * Header names only (safe to print).
 *
 * @param list<string> $headers
 * @return list<string>
 */
function spike_llm_header_names(array $headers): array
{
    return array_map(static fn (string $h): string => strtolower(trim(explode(':', $h, 2)[0])), $headers);
}

/**
 * The single read-only tool offered to the model (matches ADR 0002's list_locations).
 *
 * @return list<array<string, mixed>>
 */
function spike_llm_tools(): array
{
    return [[
        'name' => 'list_locations',
        'description' => 'Lista las localizaciones del hotel (id, nombre, tipo de localización). '
            . 'Lists the hotel locations (id, name, location type). Read-only.',
        'input_schema' => ['type' => 'object', 'properties' => new stdClass()],
    ]];
}

/**
 * Runs a spike tool and returns its result as a JSON string. Static data only: no database,
 * no files, no writes.
 *
 * @param array<string, mixed> $input
 */
function spike_llm_run_tool(string $name, array $input): string
{
    if ($name !== 'list_locations') {
        throw new RuntimeException("Unknown tool '{$name}'");
    }
    $locations = [
        ['id' => 12, 'name' => 'Piscina', 'location_type' => 'Zona común'],
        ['id' => 37, 'name' => '214', 'location_type' => 'Habitación'],
        ['id' => 38, 'name' => '215', 'location_type' => 'Habitación'],
    ];
    return json_encode($locations, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

/**
 * Request body for one Messages call.
 *
 * @param list<array<string, mixed>> $messages
 */
function spike_llm_request_body(string $model, array $messages): string
{
    return json_encode([
        'model' => $model,
        'max_tokens' => SPIKE_LLM_MAX_TOKENS,
        'system' => SPIKE_LLM_SYSTEM,
        'tools' => spike_llm_tools(),
        'messages' => $messages,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

/**
 * Replaces every non-empty secret in $text with [REDACTED].
 *
 * @param list<mixed> $secrets
 */
function spike_llm_redact(string $text, array $secrets): string
{
    foreach ($secrets as $secret) {
        if (is_string($secret) && $secret !== '') {
            $text = str_replace($secret, '[REDACTED]', $text);
        }
    }
    return $text;
}

function spike_llm_excerpt(string $text): string
{
    $text = str_replace(["\r", "\n"], ' ', $text);
    return strlen($text) > SPIKE_LLM_EXCERPT_CHARS ? substr($text, 0, SPIKE_LLM_EXCERPT_CHARS) . '...' : $text;
}

/**
 * One tool-calling round-trip: request 1 offers the tool; while the response stops with
 * tool_use, the assistant content is echoed unchanged and one tool_result per tool_use block
 * is sent, up to $maxRequests requests in total. Never retries.
 *
 * $transport(string $url, list<string> $headers, string $body): array{status:int, body:string, ms:float}
 *
 * @param array<string, mixed> $provider base_url, api_key, model (strings)
 * @return array<string, mixed> report (all strings redacted)
 */
function spike_llm_round_trip(array $provider, string $name, callable $transport, int $maxRequests = 3): array
{
    $apiKey = (string) $provider['api_key'];
    $secrets = [$apiKey];
    $model = (string) $provider['model'];
    $url = rtrim((string) $provider['base_url'], '/') . '/v1/messages';
    $headers = spike_llm_headers($name, $apiKey);

    $report = [
        'provider' => $name,
        'url' => spike_llm_redact($url, $secrets),
        'model_requested' => spike_llm_redact($model, $secrets),
        'header_names' => spike_llm_header_names($headers),
        'requests' => [],
        'requests_sent' => 0,
        'tool_use_received' => false,
        'tool_result_accepted' => false,
        'final_text_returned' => false,
        'final_text' => '',
        'final_text_mentions_tool_data' => false,
        'error' => null,
    ];

    $messages = [['role' => 'user', 'content' => SPIKE_LLM_USER_MESSAGE]];
    $toolResultSent = false;

    for ($n = 1; $n <= $maxRequests; $n++) {
        $body = spike_llm_request_body($model, $messages);
        $entry = ['n' => $n, 'request_body' => spike_llm_redact($body, $secrets)];
        $report['requests_sent']++;
        try {
            $response = $transport($url, $headers, $body);
        } catch (Throwable $e) {
            $report['requests'][] = $entry;
            $report['error'] = spike_llm_redact("request {$n}: transport error: " . $e->getMessage(), $secrets);
            break;
        }
        $status = (int) ($response['status'] ?? 0);
        $raw = (string) ($response['body'] ?? '');
        $entry['status'] = $status;
        $entry['ms'] = (float) ($response['ms'] ?? 0.0);
        $entry['response_body'] = spike_llm_redact($raw, $secrets);
        $report['requests'][] = &$entry;

        if ($status !== 200) {
            $report['error'] = spike_llm_redact("request {$n}: HTTP {$status}: " . spike_llm_excerpt($raw), $secrets);
            unset($entry);
            break;
        }
        $data = json_decode($raw, true);
        // Decoded a second time as objects so the echoed assistant content keeps {} as {}:
        // an associative decode turns an empty tool input {} into [] when re-encoded.
        $object = json_decode($raw, false);
        if (!is_array($data) || !is_object($object)) {
            $report['error'] = spike_llm_redact("request {$n}: invalid JSON response: " . spike_llm_excerpt($raw), $secrets);
            unset($entry);
            break;
        }
        if (!isset($data['content']) || !is_array($data['content']) || !is_array($object->content ?? null)) {
            $report['error'] = spike_llm_redact("request {$n}: response has no content array: " . spike_llm_excerpt($raw), $secrets);
            unset($entry);
            break;
        }
        if ($toolResultSent) {
            $report['tool_result_accepted'] = true;
        }

        $stopReason = is_string($data['stop_reason'] ?? null) ? $data['stop_reason'] : '';
        $toolUses = [];
        $text = '';
        $types = [];
        foreach ($data['content'] as $block) {
            $type = is_array($block) && is_string($block['type'] ?? null) ? $block['type'] : '?';
            $types[] = $type;
            if ($type === 'text') {
                $text .= is_string($block['text'] ?? null) ? $block['text'] : '';
            } elseif ($type === 'tool_use') {
                $toolUses[] = [
                    'id' => is_string($block['id'] ?? null) ? $block['id'] : '',
                    'name' => is_string($block['name'] ?? null) ? $block['name'] : '',
                    'input' => is_array($block['input'] ?? null) ? $block['input'] : [],
                ];
            }
        }
        $entry['model'] = spike_llm_redact(is_string($data['model'] ?? null) ? $data['model'] : '', $secrets);
        $entry['stop_reason'] = spike_llm_redact($stopReason, $secrets);
        $entry['block_types'] = $types;
        $entry['text'] = spike_llm_redact($text, $secrets);
        $entry['tool_uses'] = array_map(static fn (array $t): array => [
            'id' => spike_llm_redact($t['id'], $secrets),
            'name' => spike_llm_redact($t['name'], $secrets),
            'input' => spike_llm_redact(json_encode($t['input'] === [] ? new stdClass() : $t['input'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '?', $secrets),
        ], $toolUses);
        $entry['usage'] = spike_llm_redact(json_encode($data['usage'] ?? null, JSON_UNESCAPED_SLASHES) ?: 'null', $secrets);
        if ($toolUses !== []) {
            $report['tool_use_received'] = true;
        }

        if ($stopReason === 'tool_use' && $toolUses !== []) {
            if ($n === $maxRequests) {
                $report['error'] = "request {$n}: stop_reason tool_use again; request cap {$maxRequests} reached, no further request sent";
                unset($entry);
                break;
            }
            $results = [];
            foreach ($toolUses as $toolUse) {
                try {
                    $results[] = [
                        'type' => 'tool_result',
                        'tool_use_id' => $toolUse['id'],
                        'content' => spike_llm_run_tool($toolUse['name'], $toolUse['input']),
                    ];
                } catch (RuntimeException $e) {
                    $results[] = [
                        'type' => 'tool_result',
                        'tool_use_id' => $toolUse['id'],
                        'content' => $e->getMessage(),
                        'is_error' => true,
                    ];
                }
            }
            $entry['tool_results_sent'] = spike_llm_redact(
                json_encode($results, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                $secrets
            );
            $messages[] = ['role' => 'assistant', 'content' => $object->content];
            $messages[] = ['role' => 'user', 'content' => $results];
            $toolResultSent = true;
            unset($entry);
            continue;
        }

        $report['final_text'] = $entry['text'];
        if ($toolResultSent && trim($text) !== '' && in_array($stopReason, ['end_turn', 'stop_sequence'], true)) {
            $report['final_text_returned'] = true;
        }
        unset($entry);
        break;
    }

    $report['final_text_mentions_tool_data'] = str_contains($report['final_text'], '37');
    return $report;
}

/**
 * @param array<string, mixed> $report
 */
function spike_llm_passed(array $report): bool
{
    return $report['tool_use_received'] === true
        && $report['tool_result_accepted'] === true
        && $report['final_text_returned'] === true;
}

/**
 * Human-readable summary of a report (no headers values, no keys).
 *
 * @param array<string, mixed> $report
 * @return list<string>
 */
function spike_llm_report_lines(array $report): array
{
    $yes = static fn (bool $b): string => $b ? 'yes' : 'no';
    $lines = [
        "provider: {$report['provider']}",
        "url: {$report['url']}",
        "model requested: {$report['model_requested']}",
        'header names: ' . implode(', ', $report['header_names']),
    ];
    foreach ($report['requests'] as $r) {
        if (!isset($r['status'])) {
            $lines[] = "-- request {$r['n']}: no response";
            continue;
        }
        $line = sprintf('-- request %d: HTTP %d, %.0f ms', $r['n'], $r['status'], $r['ms']);
        if (isset($r['stop_reason'])) {
            $line .= ", model {$r['model']}, stop_reason {$r['stop_reason']}, blocks [" . implode(', ', $r['block_types']) . ']';
        }
        $lines[] = $line;
        if (($r['text'] ?? '') !== '') {
            $lines[] = '   text: ' . str_replace(["\r", "\n"], ' ', $r['text']);
        }
        foreach ($r['tool_uses'] ?? [] as $t) {
            $lines[] = "   tool_use: id {$t['id']}, name {$t['name']}, input {$t['input']}";
        }
        if (isset($r['usage'])) {
            $lines[] = "   usage: {$r['usage']}";
        }
        if (isset($r['tool_results_sent'])) {
            $lines[] = "   tool_result sent: {$r['tool_results_sent']}";
        }
    }
    if ($report['error'] !== null) {
        $lines[] = "error: {$report['error']}";
    }
    $lines[] = 'final text: ' . str_replace(["\r", "\n"], ' ', $report['final_text']);
    $lines[] = 'tool_use received: ' . $yes($report['tool_use_received']);
    $lines[] = 'tool_result accepted: ' . $yes($report['tool_result_accepted']);
    $lines[] = 'final text returned: ' . $yes($report['final_text_returned']);
    $lines[] = 'final text uses tool data: ' . $yes($report['final_text_mentions_tool_data']);
    $lines[] = "requests sent: {$report['requests_sent']}";
    $lines[] = 'RESULT: ' . (spike_llm_passed($report) ? 'PASS' : 'FAIL');
    return $lines;
}

/**
 * The only live code path: one HTTPS POST with PHP cURL. TLS verification stays on (default,
 * XAMPP CA bundle); verbose mode and header capture are never enabled.
 *
 * @param list<string> $headers
 * @return array{status: int, body: string, ms: float}
 */
function spike_llm_curl_transport(string $url, array $headers, string $body): array
{
    $ch = curl_init($url);
    if ($ch === false) {
        throw new RuntimeException('cURL error: curl_init failed');
    }
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 60,
    ]);
    $t0 = microtime(true);
    $result = curl_exec($ch);
    $ms = (microtime(true) - $t0) * 1000;
    if ($result === false) {
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        curl_close($ch);
        throw new RuntimeException("cURL error {$errno}: {$error}");
    }
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ['status' => $status, 'body' => (string) $result, 'ms' => $ms];
}
