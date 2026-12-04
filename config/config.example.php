<?php
// Example configuration. Copy to config/config.php (git-ignored) and fill in real values.
// Never put real secrets in this file: it is committed.

declare(strict_types=1);

return [
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'hotel_maintenance',
        // Dedicated MariaDB user: ALL on hotel_maintenance and hm_% only (see ARCHITECTURE.md).
        'user' => 'hm_app',
        'password' => '', // fill in config/config.php only; never commit it
        'charset' => 'utf8mb4',
    ],
    'llm' => [
        // Provider used by AI Prefill; switching provider is a config change only (ARCHITECTURE.md, LLM Providers).
        'default_provider' => 'anthropic',
        'providers' => [
            // Each provider: base_url (https://), api_key, model, auth ('x-api-key' or 'bearer', required),
            // max_tokens (1-32000, default 1024), timeout_seconds (1-300, default 60).
            'anthropic' => [
                'base_url' => 'https://api.anthropic.com',
                'api_key' => 'CHANGE_ME',
                'model' => 'CHANGE_ME',
                'auth' => 'x-api-key',
                'max_tokens' => 1024,
                'timeout_seconds' => 60,
            ],
            'devexpert' => [
                'base_url' => 'https://inference.devexpert.io',
                'api_key' => 'CHANGE_ME',
                'model' => 'chat',
                'auth' => 'bearer',
                'max_tokens' => 1024,
                'timeout_seconds' => 60,
            ],
        ],
    ],
    'auth' => [
        'token_ttl_hours' => 8,
    ],
    'log' => [
        'dir' => 'logs',
    ],
    'seed' => [
        // Individual local password per seeded technician, used by php db/seed.php to store
        // password_hash() values. Fill in config/config.php only; the seed refuses CHANGE_ME.
        'technician_passwords' => [
            'jgarcia' => 'CHANGE_ME',
            'jmartin' => 'CHANGE_ME',
            'pvazquez' => 'CHANGE_ME',
            'srodriguez' => 'CHANGE_ME',
        ],
    ],
];
