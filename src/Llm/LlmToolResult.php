<?php

declare(strict_types=1);

namespace App\Llm;

/**
 * Result of one tool call, sent back in a user turn as a tool_result block. toolUseId is the
 * opaque id of the tool_use block, used exactly as received.
 */
final readonly class LlmToolResult
{
    public function __construct(
        public string $toolUseId,
        public string $content,
        public bool $isError = false,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $block = ['type' => 'tool_result', 'tool_use_id' => $this->toolUseId, 'content' => $this->content];
        if ($this->isError) {
            $block['is_error'] = true;
        }
        return $block;
    }
}
