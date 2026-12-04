<?php

declare(strict_types=1);

namespace App\Llm;

/**
 * A tool_use block requested by the LLM. id is opaque (any length or format, never trimmed);
 * input is the decoded argument object as an associative array ({} becomes []).
 */
final readonly class LlmToolUse
{
    /**
     * @param array<array-key, mixed> $input
     */
    public function __construct(
        public string $id,
        public string $name,
        public array $input,
    ) {
    }
}
