<?php

declare(strict_types=1);

namespace App\Llm;

use stdClass;

/**
 * Parsed Messages response.
 *
 * - stopReason: stop_reason ('' when absent or not a string);
 * - text: concatenation of every text block, in order;
 * - toolUses: every tool_use block, in order;
 * - blockTypes: the type of every content block, in order (unknown types included);
 * - rawContent: the content blocks exactly as decoded (objects), echoed unchanged by
 *   LlmMessage::assistant() so thinking blocks, signatures and {} survive;
 * - model: the model echoed by the provider; usage: its integer fields only.
 */
final readonly class LlmResponse
{
    /**
     * @param list<LlmToolUse> $toolUses
     * @param list<string> $blockTypes
     * @param list<stdClass> $rawContent
     * @param array<string, int> $usage
     */
    public function __construct(
        public string $stopReason,
        public string $text,
        public array $toolUses,
        public array $blockTypes,
        public array $rawContent,
        public string $model,
        public array $usage,
        public float $latencyMs,
    ) {
    }
}
