<?php

declare(strict_types=1);

namespace App\Llm;

use App\Config;

/**
 * Builds the LLM provider selected by config (llm.default_provider or an explicit name).
 * Switching provider is a config change only. Every provider speaks the Anthropic Messages
 * format today, so the factory always builds AnthropicMessagesProvider.
 */
final class LlmProviderFactory
{
    /**
     * @param array<string, mixed> $config
     * @throws LlmException kind config
     */
    public static function fromConfig(
        #[\SensitiveParameter] array $config,
        ?string $name = null,
        ?LlmTransport $transport = null,
    ): LlmProvider {
        return new AnthropicMessagesProvider(
            LlmProviderConfig::fromConfig($config, $name),
            $transport ?? new CurlTransport(),
        );
    }

    /**
     * Loads config/config.php only when called.
     *
     * @throws LlmException kind config
     */
    public static function fromDefaultConfig(?string $name = null): LlmProvider
    {
        return self::fromConfig(Config::loadDefault(), $name);
    }
}
