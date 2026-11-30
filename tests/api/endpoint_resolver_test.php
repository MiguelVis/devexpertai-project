<?php

declare(strict_types=1);

use App\Api\EndpointResolver;

/**
 * @return array<string, string>
 */
function resolver_server(string $uri, string $script = '/api/index.php'): array
{
    return ['REQUEST_URI' => $uri, 'SCRIPT_NAME' => $script];
}

return [
    'resolver maps php -S and Apache Alias paths to the endpoint name' => function (): void {
        assert_same('login', EndpointResolver::resolve(resolver_server('/api/login')));
        assert_same('login', EndpointResolver::resolve(resolver_server('/devexpertai/api/login', '/devexpertai/api/index.php')));
        assert_same('get-level-1-typologies', EndpointResolver::resolve(resolver_server('/api/get-level-1-typologies')));
        assert_same('login', EndpointResolver::resolve(resolver_server('/api/login?x=1&y=/a/b')));
    },

    'resolver supports the PATH_INFO form without rewrites' => function (): void {
        assert_same('login', EndpointResolver::resolve(resolver_server('/api/index.php/login')));
        assert_same('login', EndpointResolver::resolve(resolver_server('/devexpertai/api/index.php/login', '/devexpertai/api/index.php')));
        assert_same(null, EndpointResolver::resolve(resolver_server('/api/index.php/a/b')));
    },

    'resolver returns empty string for the API base' => function (): void {
        foreach (['/api/', '/api', '/api/index.php', '/api/index.php/', '/api/?x=1'] as $uri) {
            assert_same('', EndpointResolver::resolve(resolver_server($uri)), "{$uri}:");
        }
        assert_same('', EndpointResolver::resolve(resolver_server('/devexpertai/api/', '/devexpertai/api/index.php')));
    },

    'resolver rejects invalid endpoint paths' => function (): void {
        $invalid = [
            '/api/Login', '/api/login/', '/api/a/b', '/api/x.json', '/api/%2e%2e', '/api/-a', '/api/a-',
            '/api/a--b', '/api/a_b', '/api/a%20b', '/api/..', '/other/login', '/apix/login', '/devexpertai/api/login',
        ];
        foreach ($invalid as $uri) {
            assert_same(null, EndpointResolver::resolve(resolver_server($uri)), "{$uri}:");
        }
    },

    'resolver returns null without usable server variables' => function (): void {
        assert_same(null, EndpointResolver::resolve(['REQUEST_URI' => '/api/login']));
        assert_same(null, EndpointResolver::resolve(['SCRIPT_NAME' => '/api/index.php']));
        assert_same(null, EndpointResolver::resolve(resolver_server('/api/login', '/api/other.php')));
        assert_same(null, EndpointResolver::resolve([]));
    },
];
