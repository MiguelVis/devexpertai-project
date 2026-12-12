<?php
// API router over the PHP built-in server (Scenarios 1 and 2 of docs/specs/api-post-json-router.md).

declare(strict_types=1);

/**
 * @param array{status: int, headers: array<int, string>, body: string} $response
 */
function http_assert_api_error(array $response, int $status, string $code, string $message, string $label): void
{
    assert_same($status, $response['status'], "{$label} status:");
    assert_same('application/json; charset=utf-8', http_header($response['headers'], 'Content-Type'), "{$label} Content-Type:");
    assert_same('no-store', http_header($response['headers'], 'Cache-Control'), "{$label} Cache-Control:");
    assert_same('nosniff', http_header($response['headers'], 'X-Content-Type-Options'), "{$label} nosniff:");
    assert_same(
        ['error' => ['code' => $code, 'message' => $message]],
        json_decode($response['body'], true),
        "{$label} body:"
    );
}

return [
    'php -S: non-POST gets 405 JSON with Allow: POST' => function (): void {
        $server = start_dev_server(APP_ROOT . '/public');
        try {
            $base = $server['base_url'];
            foreach (['GET', 'PUT', 'DELETE', 'OPTIONS'] as $method) {
                $response = http_request($method, "{$base}/api/login");
                http_assert_api_error($response, 405, 'METHOD_NOT_ALLOWED', 'Método no permitido. Usa POST.', "{$method} /api/login");
                assert_same('POST', http_header($response['headers'], 'Allow'), "{$method} Allow:");
            }
            $response = http_request('GET', "{$base}/api/no-such-endpoint");
            assert_same(405, $response['status'], 'GET unknown endpoint is 405 (method first):');
        } finally {
            stop_dev_server($server);
        }
    },

    'php -S: unknown endpoints get 404 JSON, before the body check' => function (): void {
        $server = start_dev_server(APP_ROOT . '/public');
        try {
            $base = $server['base_url'];
            $paths = ['/api/no-such-endpoint', '/api/', '/api/Login', '/api/a/b', '/api/index.php/no-such-endpoint', '/api/no-such-endpoint?x=1'];
            foreach ($paths as $path) {
                http_assert_api_error(http_request('POST', $base . $path, '{}'), 404, 'NOT_FOUND', 'Endpoint no encontrado.', "POST {$path}");
            }
            http_assert_api_error(http_request('POST', "{$base}/api/no-such-endpoint", '{bad'), 404, 'NOT_FOUND', 'Endpoint no encontrado.', 'POST {bad');
            http_assert_api_error(http_request('POST', "{$base}/api/no-such-endpoint"), 404, 'NOT_FOUND', 'Endpoint no encontrado.', 'POST no body');

            $page = http_request('GET', "{$base}/");
            assert_same(200, $page['status'], 'GET / still served:');
        } finally {
            stop_dev_server($server);
        }
    },
];
