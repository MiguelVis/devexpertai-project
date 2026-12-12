<?php

declare(strict_types=1);

namespace App\Llm;

/**
 * An LLM provider able to run one tool-calling request. AnthropicMessagesProvider is the only
 * implementation today; an OpenAI-compatible adapter could be added behind the same interface.
 */
interface LlmProvider
{
    /** Config key of the provider (llm.providers.<name>). */
    public function name(): string;

    /** Model requested from the provider. */
    public function model(): string;

    /**
     * Sends one request (no retries) and returns the parsed response.
     *
     * @param list<LlmMessage> $messages
     * @param list<LlmToolDefinition> $tools
     * @throws LlmException kinds request, transport, http or response
     */
    public function send(string $system, array $messages, array $tools): LlmResponse;
}
