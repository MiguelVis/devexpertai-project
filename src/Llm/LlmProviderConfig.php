<?php

declare(strict_types=1);

namespace App\Llm;

/**
 * Validated settings of one LLM provider, read from config llm.providers.<name>:
 * base_url (https://), api_key, model, auth (x-api-key | bearer), max_tokens (1-32000,
 * default 1024), timeout_seconds (1-300, default 60).
 *
 * Errors are LlmException kind config naming only the key path, never its value. The API key is
 * private, hidden from stack traces (SensitiveParameter) and from debug dumps (__debugInfo).
 */
final class LlmProviderConfig
{
    public const PLACEHOLDER = 'CHANGE_ME';
    public const AUTH_X_API_KEY = 'x-api-key';
    public const AUTH_BEARER = 'bearer';
    public const DEFAULT_MAX_TOKENS = 1024;
    public const MAX_MAX_TOKENS = 32000;
    public const DEFAULT_TIMEOUT_SECONDS = 60;
    public const MAX_TIMEOUT_SECONDS = 300;

    private function __construct(
        public readonly string $name,
        public readonly string $baseUrl,
        #[\SensitiveParameter] private readonly string $apiKey,
        public readonly string $model,
        public readonly string $auth,
        public readonly int $maxTokens,
        public readonly int $timeoutSeconds,
    ) {
    }

    /**
     * @param array<string, mixed> $config the whole app config (keys llm.default_provider, llm.providers)
     * @param string|null $name provider key in llm.providers; null = llm.default_provider
     * @throws LlmException kind config
     */
    public static function fromConfig(#[\SensitiveParameter] array $config, ?string $name = null): self
    {
        $llm = $config['llm'] ?? null;
        $providers = is_array($llm) ? ($llm['providers'] ?? null) : null;
        if (!is_array($providers)) {
            throw self::error('llm.providers', 'is missing or not an array');
        }

        if ($name === null) {
            $default = $llm['default_provider'] ?? null;
            if (!is_string($default) || $default === '' || !array_key_exists($default, $providers)) {
                throw self::error('llm.default_provider', 'must name a provider configured in llm.providers');
            }
            $name = $default;
        } elseif (!array_key_exists($name, $providers)) {
            throw self::error(self::safeProviderPath($name), 'is not a configured provider');
        }

        $path = 'llm.providers.' . $name;
        $provider = $providers[$name];
        if (!is_array($provider)) {
            throw self::error($path, 'must be an array');
        }

        $apiKey = self::requiredString($provider, $path, 'api_key');
        if (preg_match('/[\x00-\x1F\x7F]/', $apiKey) === 1) {
            throw self::error("{$path}.api_key", 'must not contain control characters');
        }
        $model = self::requiredString($provider, $path, 'model');

        $baseUrl = self::requiredString($provider, $path, 'base_url');
        if (preg_match('#^https://[^\s/?\#@]+(/[^\s?\#]*)?$#i', $baseUrl) !== 1) {
            throw self::error("{$path}.base_url", 'must be an https:// URL without query, fragment or credentials');
        }
        if (str_contains($baseUrl, $apiKey)) {
            throw self::error("{$path}.base_url", 'must not contain the API key');
        }

        $auth = $provider['auth'] ?? null;
        if ($auth !== self::AUTH_X_API_KEY && $auth !== self::AUTH_BEARER) {
            throw self::error("{$path}.auth", 'must be "x-api-key" or "bearer"');
        }

        $maxTokens = self::optionalInt($provider, $path, 'max_tokens', self::DEFAULT_MAX_TOKENS, self::MAX_MAX_TOKENS);
        $timeout = self::optionalInt($provider, $path, 'timeout_seconds', self::DEFAULT_TIMEOUT_SECONDS, self::MAX_TIMEOUT_SECONDS);

        return new self($name, $baseUrl, $apiKey, $model, $auth, $maxTokens, $timeout);
    }

    public function apiKey(): string
    {
        return $this->apiKey;
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'name' => $this->name,
            'baseUrl' => $this->baseUrl,
            'apiKey' => '[REDACTED]',
            'model' => $this->model,
            'auth' => $this->auth,
            'maxTokens' => $this->maxTokens,
            'timeoutSeconds' => $this->timeoutSeconds,
        ];
    }

    /**
     * @param array<array-key, mixed> $provider
     */
    private static function requiredString(#[\SensitiveParameter] array $provider, string $path, string $key): string
    {
        $value = $provider[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw self::error("{$path}.{$key}", 'is missing or empty');
        }
        if (trim($value) === self::PLACEHOLDER) {
            throw self::error("{$path}.{$key}", 'is the ' . self::PLACEHOLDER . ' placeholder');
        }
        return $value;
    }

    /**
     * @param array<array-key, mixed> $provider
     */
    private static function optionalInt(#[\SensitiveParameter] array $provider, string $path, string $key, int $default, int $max): int
    {
        if (!array_key_exists($key, $provider)) {
            return $default;
        }
        $value = $provider[$key];
        if (!is_int($value) || $value < 1 || $value > $max) {
            throw self::error("{$path}.{$key}", "must be an integer from 1 to {$max}");
        }
        return $value;
    }

    private static function safeProviderPath(string $name): string
    {
        return preg_match('/^[a-z0-9_-]{1,40}$/', $name) === 1 ? "llm.providers.{$name}" : 'llm.providers.<name>';
    }

    private static function error(string $path, string $problem): LlmException
    {
        return new LlmException(LlmException::CONFIG, "Invalid LLM config: {$path} {$problem}.");
    }
}
