<?php

declare(strict_types=1);

use App\Config;

return [
    'example config loads and has every required key path' => function (): void {
        $config = Config::load(APP_ROOT . '/config/config.example.php');
        $paths = [
            'db.host', 'db.port', 'db.name', 'db.user', 'db.password', 'db.charset',
            'llm.default_provider',
            'llm.providers.anthropic.base_url', 'llm.providers.anthropic.api_key', 'llm.providers.anthropic.model',
            'llm.providers.anthropic.auth', 'llm.providers.anthropic.max_tokens', 'llm.providers.anthropic.timeout_seconds',
            'llm.providers.devexpert.base_url', 'llm.providers.devexpert.api_key', 'llm.providers.devexpert.model',
            'llm.providers.devexpert.auth', 'llm.providers.devexpert.max_tokens', 'llm.providers.devexpert.timeout_seconds',
            'auth.token_ttl_hours',
            'log.dir',
        ];
        foreach ($paths as $path) {
            $node = $config;
            foreach (explode('.', $path) as $key) {
                assert_true(is_array($node) && array_key_exists($key, $node), "Missing config key {$path}.");
                $node = $node[$key];
            }
        }
        assert_same('anthropic', $config['llm']['default_provider']);
        assert_same('x-api-key', $config['llm']['providers']['anthropic']['auth']);
        assert_same('bearer', $config['llm']['providers']['devexpert']['auth']);
        foreach (['anthropic', 'devexpert'] as $provider) {
            assert_same(1024, $config['llm']['providers'][$provider]['max_tokens'], "{$provider} max_tokens:");
            assert_same(60, $config['llm']['providers'][$provider]['timeout_seconds'], "{$provider} timeout_seconds:");
        }
        assert_same(8, $config['auth']['token_ttl_hours']);
    },
    'example config holds placeholder secrets only' => function (): void {
        $config = Config::load(APP_ROOT . '/config/config.example.php');
        assert_same('CHANGE_ME', $config['llm']['providers']['anthropic']['api_key']);
        assert_same('CHANGE_ME', $config['llm']['providers']['devexpert']['api_key']);
    },
    'example config has the 4 seed technician passwords, all CHANGE_ME' => function (): void {
        $config = Config::load(APP_ROOT . '/config/config.example.php');
        $passwords = $config['seed']['technician_passwords'] ?? null;
        assert_true(is_array($passwords), 'seed.technician_passwords is an array:');
        assert_same(['jgarcia', 'jmartin', 'pvazquez', 'srodriguez'], array_keys($passwords));
        foreach ($passwords as $username => $password) {
            assert_same('CHANGE_ME', $password, "Example password of {$username}:");
        }
    },
    'example config has no MCP key and no service account (ADR 0002)' => function (): void {
        $config = Config::load(APP_ROOT . '/config/config.example.php');
        assert_true(!array_key_exists('mcp', $config), 'Unexpected config key mcp.');
        assert_true(!array_key_exists('service_account', $config), 'Unexpected config key service_account.');
    },
    'Config::load on a missing path throws RuntimeException naming the example' => function (): void {
        $missing = APP_ROOT . '/config/does-not-exist.php';
        $e = assert_throws(fn () => Config::load($missing), RuntimeException::class);
        assert_contains('config.example.php', $e->getMessage());
        assert_contains('does-not-exist.php', $e->getMessage());
    },
    '.gitignore ignores config/config.php' => function (): void {
        $lines = file(APP_ROOT . '/.gitignore', FILE_IGNORE_NEW_LINES) ?: [];
        $lines = array_map('trim', $lines);
        assert_true(in_array('/config/config.php', $lines, true), '.gitignore lacks /config/config.php.');
    },
];
