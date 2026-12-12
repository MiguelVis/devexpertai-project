<?php

declare(strict_types=1);

namespace App\Llm;

use InvalidArgumentException;
use stdClass;

/**
 * One conversation turn: role (user | assistant) and content (a string or a list of blocks).
 */
final readonly class LlmMessage
{
    /**
     * @param string|list<stdClass|array<string, mixed>> $content
     */
    private function __construct(
        public string $role,
        public string|array $content,
    ) {
    }

    public static function userText(string $text): self
    {
        return new self('user', $text);
    }

    /**
     * The assistant turn echoed back unchanged: the received content blocks, thinking blocks
     * included, as decoded objects (so {} stays {}).
     */
    public static function assistant(LlmResponse $response): self
    {
        return new self('assistant', $response->rawContent);
    }

    /**
     * A user turn with one tool_result block per result, in order.
     *
     * @param list<LlmToolResult> $results
     */
    public static function toolResults(array $results): self
    {
        if ($results === []) {
            throw new InvalidArgumentException('toolResults() needs at least one LlmToolResult.');
        }
        $blocks = [];
        foreach ($results as $result) {
            if (!$result instanceof LlmToolResult) {
                throw new InvalidArgumentException('toolResults() accepts only LlmToolResult items.');
            }
            $blocks[] = $result->toArray();
        }
        return new self('user', $blocks);
    }

    /**
     * @return array{role: string, content: string|list<stdClass|array<string, mixed>>}
     */
    public function toArray(): array
    {
        return ['role' => $this->role, 'content' => $this->content];
    }
}
