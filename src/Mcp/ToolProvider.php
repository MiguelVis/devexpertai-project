<?php
// Source of the tools the MCP server lists (ADR 0002). mcp-read-tools makes
// App\Tools\ToolRegistry implement it and may extend it for tools/call.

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
}
