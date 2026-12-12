<?php
// ai-messages-adapter: the real CurlTransport against a short-lived local php -S fixture
// (tests/fixtures/llm-transport-docroot), Scenario 7. No external host is contacted. The server
// is started on a free port and always stopped in finally. Fake keys only.

declare(strict_types=1);

use App\Llm\CurlTransport;
use App\Llm\LlmException;
use App\Llm\LlmHttpResponse;

$docroot = APP_ROOT . '/tests/fixtures/llm-transport-docroot';

$headersFor = static fn (string $key): array => [
    'content-type: application/json',
    'anthropic-version: 2023-06-01',
    'x-api-key: ' . $key,
    'expect:',
];

return [
    'Scenario 7: CurlTransport POSTs headers and body as sent, returns status and body, never follows redirects, times out' => function () use ($docroot, $headersFor): void {
        $server = start_dev_server($docroot);
        try {
            $transport = new CurlTransport();
            $key = 'test-key-' . bin2hex(random_bytes(8));
            // > 1024 bytes and non-ASCII: no Expect: 100-continue, body byte-identical.
            $body = json_encode(['model' => 'm', 'messages' => [['role' => 'user', 'content' => str_repeat('baño ', 400)]]], JSON_UNESCAPED_UNICODE);

            $r = $transport->post($server['base_url'] . '/index.php', $headersFor($key), $body, 5);
            assert_true($r instanceof LlmHttpResponse, 'LlmHttpResponse returned:');
            assert_same(200, $r->status);
            assert_true($r->ms > 0, 'latency measured:');
            $echo = json_decode($r->body, true);
            assert_true(is_array($echo), 'fixture answered JSON:');
            assert_same('POST', $echo['method']);
            assert_same('/index.php', $echo['path']);
            assert_same('application/json', $echo['content_type']);
            assert_same('2023-06-01', $echo['anthropic_version']);
            assert_true($echo['body'] === $body, 'body arrived byte-identical:');
            foreach (['content-type', 'anthropic-version', 'x-api-key'] as $name) {
                assert_true(in_array($name, $echo['header_names'], true), "header {$name} arrived:");
            }
            assert_true(!in_array('expect', $echo['header_names'], true), 'no Expect header sent:');
            assert_true(!str_contains($r->body, $key), 'fixture never echoes the key:');

            $r = $transport->post($server['base_url'] . '/index.php?status=500', $headersFor($key), '{}', 5);
            assert_same(500, $r->status);
            assert_same('{}', json_decode($r->body, true)['body']);

            $r = $transport->post($server['base_url'] . '/index.php?redirect=1', $headersFor($key), '{}', 5);
            assert_same(302, $r->status, 'redirect not followed:');
            assert_same('{"redirect":true}', $r->body);

            // Last: the single-threaded server stays busy while it sleeps.
            $t0 = microtime(true);
            $e = assert_throws(fn () => $transport->post($server['base_url'] . '/index.php?sleep=4', $headersFor($key), '{}', 1), LlmException::class);
            $elapsed = microtime(true) - $t0;
            assert_true(!str_contains($e->getMessage(), $key), 'no key in the transport error:');
            assert_same(LlmException::TRANSPORT, $e->kind);
            assert_contains('cURL error 28', $e->getMessage());
            assert_true($elapsed < 3.0, "timeout honoured within timeout + 2 s (took {$elapsed} s):");
        } finally {
            stop_dev_server($server);
        }
    },
    'Scenario 7: a closed port is an LlmException kind transport' => function () use ($headersFor): void {
        $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        assert_true($probe !== false, 'probe socket:');
        $name = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        $key = 'test-key-' . bin2hex(random_bytes(8));
        $t0 = microtime(true);
        $e = assert_throws(fn () => (new CurlTransport())->post("http://127.0.0.1:{$port}/v1/messages", $headersFor($key), '{}', 2), LlmException::class);
        assert_true(!str_contains($e->getMessage(), $key), 'no key in the transport error:');
        assert_same(LlmException::TRANSPORT, $e->kind);
        assert_contains('LLM transport failed: cURL error', $e->getMessage());
        assert_true(microtime(true) - $t0 < 4.5, 'closed port fails within timeout + 2 s:');
    },
];
