<?php

declare(strict_types=1);

use App\Api\ApiError;
use App\Api\Request;
use App\Api\Response;
use App\Api\Router;

/**
 * @return array<string, string>
 */
function router_server(string $endpoint, array $extra = []): array
{
    return ['REQUEST_URI' => "/api/{$endpoint}", 'SCRIPT_NAME' => '/api/index.php'] + $extra;
}

/**
 * @return array<string, mixed>
 */
function router_decode(Response $response): array
{
    $decoded = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($decoded)) {
        throw new TestFailure('Body is not a JSON object: ' . $response->body);
    }
    return $decoded;
}

function router_assert_error(Response $response, int $status, string $code, string $message): void
{
    assert_same($status, $response->status, 'status:');
    assert_same(['error' => ['code' => $code, 'message' => $message]], router_decode($response));
    router_assert_base_headers($response);
}

function router_assert_base_headers(Response $response): void
{
    assert_same('application/json; charset=utf-8', $response->headers['Content-Type'] ?? null);
    assert_same('no-store', $response->headers['Cache-Control'] ?? null);
    assert_same('nosniff', $response->headers['X-Content-Type-Options'] ?? null);
}

/**
 * Router with an echo handler and a call counter.
 *
 * @return array{router: Router, calls: ArrayObject, log: ArrayObject}
 */
function router_fixture(array $routes = []): array
{
    $calls = new ArrayObject();
    $log = new ArrayObject();
    $routes += [
        'echo-test' => static function (Request $request) use ($calls): array {
            $calls[] = $request;
            return $request->body;
        },
    ];
    $router = new Router($routes, static function (string $line) use ($log): void {
        $log[] = $line;
    });
    return ['router' => $router, 'calls' => $calls, 'log' => $log];
}

const ROUTER_405 = 'Método no permitido. Usa POST.';
const ROUTER_404 = 'Endpoint no encontrado.';
const ROUTER_400 = 'El cuerpo de la petición debe ser un objeto JSON.';
const ROUTER_500 = 'Error interno del servidor.';

return [
    'non-POST methods get 405 with Allow: POST, before endpoint checks' => function (): void {
        $f = router_fixture();
        foreach (['GET', 'HEAD', 'PUT', 'DELETE', 'OPTIONS', 'PATCH', 'post', ''] as $method) {
            foreach (['echo-test', 'no-such-endpoint'] as $endpoint) {
                $response = $f['router']->dispatch($method, router_server($endpoint), '{bad');
                router_assert_error($response, 405, 'METHOD_NOT_ALLOWED', ROUTER_405);
                assert_same('POST', $response->headers['Allow'] ?? null, "{$method} Allow:");
            }
        }
        assert_same(0, count($f['calls']));
    },

    'unknown, base-only and malformed endpoints get 404 before the body check' => function (): void {
        $f = router_fixture();
        $uris = ['/api/no-such-endpoint', '/api/', '/api', '/api/Login', '/api/a/b', '/api/index.php/no-such-endpoint',
            '/api/echo-test/', '/api/Echo-test', '/other/echo-test'];
        foreach ($uris as $uri) {
            $server = ['REQUEST_URI' => $uri, 'SCRIPT_NAME' => '/api/index.php'];
            router_assert_error($f['router']->dispatch('POST', $server, '{bad'), 404, 'NOT_FOUND', ROUTER_404);
            router_assert_error($f['router']->dispatch('POST', $server, '{}'), 404, 'NOT_FOUND', ROUTER_404);
        }
        $response = $f['router']->dispatch('POST', router_server('no-such'), '{}');
        assert_same(null, $response->headers['Allow'] ?? null, 'no Allow header on 404:');
        assert_same(0, count($f['calls']));
    },

    'body that is not a JSON object gets 400 and the handler is not called' => function (): void {
        $f = router_fixture();
        foreach (['{bad', '[]', '[1]', '"x"', '1', 'null', 'true', '{"a":1', '{"a":1}x', "\xff"] as $body) {
            $response = $f['router']->dispatch('POST', router_server('echo-test'), $body);
            router_assert_error($response, 400, 'INVALID_JSON', ROUTER_400);
        }
        assert_same(0, count($f['calls']));
    },

    'registered endpoint is dispatched with endpoint, body and headers' => function (): void {
        $f = router_fixture();
        $server = router_server('echo-test?x=1', [
            'HTTP_AUTHORIZATION' => 'Bearer abc',
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'REQUEST_METHOD' => 'POST',
        ]);
        $response = $f['router']->dispatch('POST', $server, '{"a":"En resolución","p":"x/y"}');
        assert_same(200, $response->status);
        assert_same('{"a":"En resolución","p":"x/y"}', $response->body);
        router_assert_base_headers($response);

        assert_same(1, count($f['calls']));
        $request = $f['calls'][0];
        assert_true($request instanceof Request);
        assert_same('POST', $request->method);
        assert_same('echo-test', $request->endpoint);
        assert_same(['a' => 'En resolución', 'p' => 'x/y'], $request->body);
        assert_same('Bearer abc', $request->header('Authorization'));
        assert_same('application/x-www-form-urlencoded', $request->header('content-type'));
        assert_same(null, $request->header('X-Missing'));
    },

    'empty or whitespace body reaches the handler as [] and [] is sent as {}' => function (): void {
        $f = router_fixture();
        foreach (['', "  \r\n\t", '{}', ' {} '] as $body) {
            $response = $f['router']->dispatch('POST', router_server('echo-test'), $body);
            assert_same(200, $response->status);
            assert_same('{}', $response->body);
        }
        assert_same(4, count($f['calls']));
        assert_same([], $f['calls'][0]->body);
    },

    'ApiError from a handler yields its status, code, message and fields' => function (): void {
        $f = router_fixture([
            'validate' => static function (): array {
                throw new ApiError(422, 'VALIDATION_ERROR', 'Campo obligatorio.', ['location_id' => 'Campo obligatorio.']);
            },
            'missing' => static function (): array {
                throw new ApiError(404, 'WORK_ORDER_NOT_FOUND', 'Parte no encontrado.');
            },
        ]);
        $response = $f['router']->dispatch('POST', router_server('validate'), '{}');
        assert_same(422, $response->status);
        assert_same(
            ['error' => ['code' => 'VALIDATION_ERROR', 'message' => 'Campo obligatorio.', 'fields' => ['location_id' => 'Campo obligatorio.']]],
            router_decode($response)
        );
        router_assert_base_headers($response);

        router_assert_error($f['router']->dispatch('POST', router_server('missing'), '{}'), 404, 'WORK_ORDER_NOT_FOUND', 'Parte no encontrado.');
        assert_true(!str_contains($f['router']->dispatch('POST', router_server('missing'), '{}')->body, 'fields'), 'no fields key when empty');
        assert_same(0, count($f['log']), 'ApiError is not logged:');
    },

    'unexpected exceptions and list returns yield 500 without leaking and log one line' => function (): void {
        $f = router_fixture([
            'boom' => static function (): array {
                throw new RuntimeException('secret detail');
            },
            'list' => static fn (): array => [1, 2],
            'bad-utf8' => static fn (): array => ['x' => "\xff"],
        ]);
        $cases = ['boom' => 'RuntimeException', 'list' => 'UnexpectedValueException', 'bad-utf8' => 'JsonException'];
        foreach ($cases as $endpoint => $class) {
            $before = count($f['log']);
            $response = $f['router']->dispatch('POST', router_server($endpoint), '{"password":"hunter2"}');
            router_assert_error($response, 500, 'INTERNAL_ERROR', ROUTER_500);
            assert_true(!str_contains($response->body, 'secret detail'), 'detail leaked');
            assert_same($before + 1, count($f['log']), "{$endpoint} log lines:");
            $line = $f['log'][$before];
            assert_contains("API {$endpoint}: {$class}", $line);
            assert_true(!str_contains($line, 'hunter2'), 'body logged');
            assert_true(!str_contains($line, "\n"), 'multi-line log');
        }
        assert_contains('secret detail', $f['log'][0], 'message logged for the developer:');
    },

    'invalid route keys and handlers are rejected at construction' => function (): void {
        $ok = static fn (): array => [];
        foreach (['Login', 'a/b', '', 'a--b', 'x.json', '-a', 0] as $name) {
            assert_throws(static fn () => new Router([$name => $ok]), InvalidArgumentException::class, var_export($name, true));
        }
        assert_throws(static fn () => new Router(['login' => 'no_such_function_xyz']), InvalidArgumentException::class);
        new Router(['login' => $ok, 'get-level-1-typologies' => $ok]);
    },

    'route table ships exactly login, the location and the typology catalog routes, get-users, create-work-order, get-work-orders, get-work-order-inference and get-work-order, and every name is valid' => function (): void {
        $routes = require APP_ROOT . '/src/Api/routes.php';
        assert_same(['login', 'get-location-types', 'get-locations', 'get-level-1-typologies', 'get-level-2-typologies', 'get-level-3-typologies', 'get-users', 'create-work-order', 'get-work-orders', 'get-work-order-inference', 'get-work-order', 'get-work-orders-summary', 'update-work-order', 'get-priorities', 'logout'], array_keys($routes));
        foreach ($routes as $name => $handler) {
            assert_true(is_callable($handler), "{$name} handler is callable:");
        }
        new Router($routes);
    },

    'Request: withUser is immutable, requireUser throws without a user, REDIRECT_HTTP_AUTHORIZATION fallback' => function (): void {
        $request = new Request('POST', 'echo-test', ['a' => 1], ['x-test' => 'y']);
        assert_same(null, $request->user, 'default user:');
        assert_throws(static fn () => $request->requireUser(), LogicException::class, 'requireUser without user:');

        $user = new App\Auth\AuthenticatedUser(4, 'Sebastián', 'Rodríguez');
        $withUser = $request->withUser($user);
        assert_true($withUser !== $request, 'withUser returns a new instance:');
        assert_same(null, $request->user, 'original unchanged:');
        assert_true($withUser->requireUser() === $user, 'requireUser returns the user:');
        assert_same(['POST', 'echo-test', ['a' => 1], ['x-test' => 'y']], [$withUser->method, $withUser->endpoint, $withUser->body, $withUser->headers], 'other fields kept:');
        assert_same(['id' => 4, 'first_name' => 'Sebastián', 'last_names' => 'Rodríguez'], $user->toArray(), 'toArray:');

        assert_same(['authorization' => 'Bearer r'], Request::headersFromServer(['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer r']), 'redirect only:');
        assert_same(
            ['authorization' => 'Bearer h'],
            Request::headersFromServer(['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer r', 'HTTP_AUTHORIZATION' => 'Bearer h']),
            'HTTP_AUTHORIZATION wins:'
        );
        assert_same(
            ['authorization' => 'Bearer h'],
            Request::headersFromServer(['HTTP_AUTHORIZATION' => 'Bearer h', 'REDIRECT_HTTP_AUTHORIZATION' => 'Bearer r']),
            'HTTP_AUTHORIZATION wins regardless of order:'
        );
        assert_same([], Request::headersFromServer(['REDIRECT_OTHER' => 'x']), 'other REDIRECT_ keys ignored:');
    },

    'Response::error omits fields when empty and adds extra headers' => function (): void {
        $response = Response::error(ApiError::methodNotAllowed(), ['Allow' => 'POST']);
        assert_same('{"error":{"code":"METHOD_NOT_ALLOWED","message":"Método no permitido. Usa POST."}}', $response->body);
        assert_same('POST', $response->headers['Allow']);
    },
];
