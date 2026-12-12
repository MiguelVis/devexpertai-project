<?php
// Tests for docs/openapi.json (feature api-openapi-spec, docs/specs/api-openapi-spec.md).
// Connection-free: no config, no database, no HTTP. The document is a hand-derived description of the
// JSON API; this file only keeps its path set equal to the route keys of src/Api/routes.php and checks
// its structure (one POST per path, security, the shared Error schema, resolvable $refs). It does not
// compare request or response contents with live handlers.

declare(strict_types=1);

const OPENAPI_FILE = APP_ROOT . '/docs/openapi.json';

/** @return array<string, mixed> */
function openapi_load(): array
{
    $raw = file_get_contents(OPENAPI_FILE);
    if ($raw === false) {
        throw new TestFailure('Cannot read docs/openapi.json.');
    }
    $doc = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($doc)) {
        throw new TestFailure('docs/openapi.json must decode to an object.');
    }
    return $doc;
}

/** @return list<string> */
function openapi_route_keys(): array
{
    $routes = (static fn (): array => require APP_ROOT . '/src/Api/routes.php')();
    return array_map('strval', array_keys($routes));
}

/**
 * Compares the document paths with the route keys as sets.
 *
 * @param list<string>         $routeKeys
 * @param array<string, mixed> $doc
 * @return list<string> problems (empty when in sync)
 */
function openapi_sync(array $routeKeys, array $doc): array
{
    $pathKeys = array_map(static fn ($p): string => ltrim((string) $p, '/'), array_keys($doc['paths'] ?? []));
    $problems = [];
    $missing = array_values(array_diff($routeKeys, $pathKeys));
    $extra = array_values(array_diff($pathKeys, $routeKeys));
    if ($missing !== []) {
        $problems[] = 'missing from docs/openapi.json: ' . implode(', ', $missing);
    }
    if ($extra !== []) {
        $problems[] = 'not in src/Api/routes.php: ' . implode(', ', $extra);
    }
    return $problems;
}

/**
 * Resolves a local "#/a/b" pointer; returns [found, value].
 *
 * @param array<string, mixed> $doc
 * @return array{0: bool, 1: mixed}
 */
function openapi_resolve(array $doc, string $ref): array
{
    if (!str_starts_with($ref, '#/')) {
        return [false, null];
    }
    $node = $doc;
    foreach (explode('/', substr($ref, 2)) as $segment) {
        $segment = str_replace(['~1', '~0'], ['/', '~'], $segment);
        if (!is_array($node) || !array_key_exists($segment, $node)) {
            return [false, null];
        }
        $node = $node[$segment];
    }
    return [true, $node];
}

/**
 * Every $ref in the tree must be a local pointer that resolves.
 *
 * @param array<string, mixed> $doc
 * @return list<string> problems
 */
function openapi_refs(array $doc): array
{
    $problems = [];
    $walk = static function (mixed $node, string $path) use (&$walk, &$problems, $doc): void {
        if (!is_array($node)) {
            return;
        }
        foreach ($node as $key => $value) {
            $here = $path . '/' . $key;
            if ($key === '$ref' && is_string($value)) {
                if (!str_starts_with($value, '#/')) {
                    $problems[] = 'non-local $ref ' . $value . ' at ' . $here;
                } elseif (!openapi_resolve($doc, $value)[0]) {
                    $problems[] = 'unresolved $ref ' . $value . ' at ' . $here;
                }
                continue;
            }
            $walk($value, $here);
        }
    };
    $walk($doc, '#');
    return $problems;
}

/**
 * Structural rules per operation.
 *
 * @param array<string, mixed> $doc
 * @return list<string> problems
 */
function openapi_shape(array $doc): array
{
    $problems = [];
    $errorRef = ['$ref' => '#/components/schemas/Error'];
    $scheme = $doc['components']['securitySchemes']['bearerAuth'] ?? null;
    if (!is_array($scheme) || ($scheme['type'] ?? null) !== 'http' || ($scheme['scheme'] ?? null) !== 'bearer') {
        $problems[] = 'components.securitySchemes.bearerAuth must be http/bearer';
    }
    $seen = [];
    foreach (($doc['paths'] ?? []) as $path => $item) {
        $key = ltrim((string) $path, '/');
        $methods = array_keys((array) $item);
        if ($methods !== ['post']) {
            $problems[] = $path . ': exactly one operation, post (found: ' . implode(', ', $methods) . ')';
            continue;
        }
        $op = $item['post'];
        $opId = $op['operationId'] ?? null;
        if ($opId !== $key) {
            $problems[] = $path . ': operationId must equal the route key';
        }
        if (isset($seen[$opId])) {
            $problems[] = $path . ': duplicate operationId ' . (string) $opId;
        }
        $seen[(string) $opId] = true;

        $security = $op['security'] ?? null;
        if ($key === 'login') {
            if ($security !== []) {
                $problems[] = $path . ': security must be []';
            }
        } elseif (!is_array($security) || !isset($security[0]['bearerAuth'])) {
            $problems[] = $path . ': security must list bearerAuth';
        }

        $responses = (array) ($op['responses'] ?? []);
        if (!isset($responses['401'])) {
            $problems[] = $path . ': 401 response missing';
        }
        foreach ($responses as $status => $response) {
            $status = (string) $status;
            if ($status === '' || ($status[0] !== '4' && $status[0] !== '5')) {
                continue;
            }
            if (is_array($response) && isset($response['$ref'])) {
                [$found, $response] = openapi_resolve($doc, (string) $response['$ref']);
                if (!$found) {
                    $problems[] = $path . ' ' . $status . ': response $ref does not resolve';
                    continue;
                }
            }
            $schema = $response['content']['application/json']['schema'] ?? null;
            if ($schema !== $errorRef) {
                $problems[] = $path . ' ' . $status . ': schema must be {"$ref":"#/components/schemas/Error"}';
            }
            if ($status === '401') {
                $want = $key === 'login' ? 'INVALID_CREDENTIALS' : 'UNAUTHENTICATED';
                $codes = [];
                foreach ((array) ($response['content']['application/json']['examples'] ?? []) as $example) {
                    $codes[] = $example['value']['error']['code'] ?? null;
                }
                if (!in_array($want, $codes, true)) {
                    $problems[] = $path . ' 401: an example must have code ' . $want;
                }
            }
        }
    }
    return $problems;
}

/** @param array<string, mixed> $doc */
function openapi_has_key(array $doc, string $needle): bool
{
    foreach ($doc as $key => $value) {
        if ($key === $needle || (is_array($value) && openapi_has_key($value, $needle))) {
            return true;
        }
    }
    return false;
}

/** @param list<string> $problems */
function openapi_assert_clean(array $problems): void
{
    assert_same([], $problems, 'Problems:');
}

return [
    'openapi.json is valid JSON and declares OpenAPI 3.1.x' => function (): void {
        $doc = openapi_load();
        assert_true(is_string($doc['openapi'] ?? null) && preg_match('/^3\.1\.\d+$/', $doc['openapi']) === 1, 'openapi version.');
    },

    'servers are the two serving modes, as absolute URLs' => function (): void {
        // Absolute so tools that open the file from disk can send requests (a relative server URL
        // resolves against the document's own location, and the document is not served).
        $urls = array_map(static fn ($s): string => (string) ($s['url'] ?? ''), openapi_load()['servers'] ?? []);
        assert_same(['http://127.0.0.1:8080/api', 'http://localhost/devexpertai/api'], $urls, 'servers.');
    },

    'openapi.json uses type arrays, never nullable' => function (): void {
        assert_true(!openapi_has_key(openapi_load(), 'nullable'), 'The key "nullable" must not appear.');
    },

    'route keys are well formed' => function (): void {
        $keys = openapi_route_keys();
        assert_true($keys !== [], 'No route keys.');
        foreach ($keys as $key) {
            assert_true(preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $key) === 1, 'Bad route key ' . $key);
        }
    },

    'paths equal the route keys of src/Api/routes.php' => function (): void {
        openapi_assert_clean(openapi_sync(openapi_route_keys(), openapi_load()));
    },

    'sync check names a route missing from the document' => function (): void {
        $problems = openapi_sync([...openapi_route_keys(), 'zz-new-route'], openapi_load());
        assert_same(['missing from docs/openapi.json: zz-new-route'], $problems);
    },

    'sync check names a path missing from the routes' => function (): void {
        $doc = openapi_load();
        unset($doc['paths']['/get-users']);
        assert_same(['missing from docs/openapi.json: get-users'], openapi_sync(openapi_route_keys(), $doc));
        $keys = array_values(array_diff(openapi_route_keys(), ['get-users']));
        assert_same(['not in src/Api/routes.php: get-users'], openapi_sync($keys, openapi_load()));
    },

    'every operation is one POST with security, a 401 and the shared Error schema' => function (): void {
        openapi_assert_clean(openapi_shape(openapi_load()));
    },

    'every $ref resolves inside the document' => function (): void {
        openapi_assert_clean(openapi_refs(openapi_load()));
    },

    'shape check catches a GET, missing security and an inline error schema' => function (): void {
        $doc = openapi_load();
        $doc['paths']['/get-users']['get'] = $doc['paths']['/get-users']['post'];
        $problems = openapi_shape($doc);
        assert_true(str_contains(implode("\n", $problems), '/get-users: exactly one operation, post'), 'GET not caught.');

        $doc = openapi_load();
        $doc['paths']['/get-priorities']['post']['security'] = [];
        assert_true(str_contains(implode("\n", openapi_shape($doc)), '/get-priorities: security must list bearerAuth'), 'Security not caught.');

        $doc = openapi_load();
        $doc['paths']['/get-locations']['post']['responses']['500'] = [
            'description' => 'inline',
            'content' => ['application/json' => ['schema' => ['type' => 'object']]],
        ];
        assert_true(str_contains(implode("\n", openapi_shape($doc)), '/get-locations 500: schema must be'), 'Inline schema not caught.');

        $doc = openapi_load();
        $doc['paths']['/login']['post']['security'] = [['bearerAuth' => []]];
        assert_true(str_contains(implode("\n", openapi_shape($doc)), '/login: security must be []'), 'Login security not caught.');
    },

    'refs check names a broken $ref and its location' => function (): void {
        $doc = openapi_load();
        $doc['paths']['/get-users']['post']['responses']['200']['content']['application/json']['schema'] = ['$ref' => '#/components/schemas/Missing'];
        $problems = openapi_refs($doc);
        assert_same(1, count($problems));
        assert_contains('#/components/schemas/Missing', $problems[0]);
        assert_contains('/paths//get-users/post/responses/200', $problems[0]);

        $doc = openapi_load();
        $doc['components']['schemas']['Id'] = ['$ref' => 'https://example.com/x.json'];
        assert_contains('non-local', implode("\n", openapi_refs($doc)));
    },
];
