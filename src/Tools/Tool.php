<?php

declare(strict_types=1);

namespace App\Tools;

use Closure;

/**
 * One read-only tool (ADR 0002 section 2), protocol-neutral: the MCP server and, later, the
 * AI Prefill agent loop map it to their own wire format.
 *
 * - inputSchema: JSON Schema of the arguments; empty objects are stdClass so that
 *   "properties" encodes as {} and not [].
 * - forPrefill: whether AI Prefill offers this tool to the LLM.
 * - handler: fn (array $arguments): array returns the payload object; it throws
 *   ToolArgumentException with a safe message for bad arguments.
 */
final readonly class Tool
{
    /**
     * @param array<string, mixed> $inputSchema
     * @param Closure(array<array-key, mixed>): array<string, mixed> $handler
     */
    public function __construct(
        public string $name,
        public string $description,
        public array $inputSchema,
        public bool $forPrefill,
        public Closure $handler,
    ) {
    }
}
