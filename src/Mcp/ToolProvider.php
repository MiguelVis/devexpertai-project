<?php
// Source of the tools the MCP server lists and runs (ADR 0002).
// App\Tools\ToolRegistry implements it (feature mcp-read-tools).

declare(strict_types=1);

namespace App\Mcp;

interface ToolProvider
{
    /**
     * MCP tool definitions, returned unchanged by tools/list.
     * Each one: name, description, inputSchema and optional annotations.
     *
     * @return list<array<string, mixed>>
     */
    public function listTools(): array;

    /**
     * Runs one tool for tools/call.
     *
     * Returns null for an unknown tool name, ['isError' => false, 'data' => <payload object>]
     * on success, or ['isError' => true, 'message' => <safe text>] for a tool error such as bad
     * arguments. Unexpected failures are thrown; the server answers them without details.
     *
     * @param array<array-key, mixed> $arguments the tools/call arguments object, converted shallowly
     * @return array<string, mixed>|null
     */
    public function callTool(string $name, array $arguments): ?array;
}
