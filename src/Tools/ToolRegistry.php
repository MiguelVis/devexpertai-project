<?php

declare(strict_types=1);

namespace App\Tools;

use App\Catalog\LocationCatalog;
use App\Catalog\TypologyCatalog;
use App\Catalog\UserCatalog;
use App\Catalog\WorkOrderCatalog;
use App\Config;
use App\Db\Connection;
use App\Mcp\ToolProvider;
use Closure;
use LogicException;
use PDO;

/**
 * The read-only tools shared by AI Prefill (in-process) and the MCP server (ADR 0002).
 *
 * The tool list is fixed by the factories (private constructor): catalog() gives the three
 * catalog tools, all offered to AI Prefill; all() (used by fromDefaultConfig(), so by the MCP
 * server and the AI Prefill agent) gives six tools: those three plus list_location_types and the
 * two work-order tools, which are for MCP clients only (prefillTools() leaves them out). Building the registry or listing its tools loads no config
 * and opens no connection; the connect closure runs only when a tool runs. No I/O, no queries,
 * no static state.
 */
final class ToolRegistry implements ToolProvider
{
    /** @var array<string, Tool> name => tool, in registration order */
    private readonly array $tools;

    private function __construct(Tool ...$tools)
    {
        $byName = [];
        foreach ($tools as $tool) {
            if (isset($byName[$tool->name])) {
                throw new LogicException('Duplicate tool name.');
            }
            $byName[$tool->name] = $tool;
        }
        $this->tools = $byName;
    }

    /**
     * The catalog tools list_locations, list_typologies and list_assignable_users, in this order.
     *
     * @param Closure(): PDO $connect called only when a tool runs
     */
    public static function catalog(Closure $connect): self
    {
        return new self(...CatalogTools::tools(
            new LocationCatalog($connect),
            new TypologyCatalog($connect),
            new UserCatalog($connect),
        ));
    }

    /**
     * Every read tool (six), in this order: the catalog tools list_locations, list_typologies and
     * list_assignable_users (offered to AI Prefill), then list_location_types and the work-order
     * tools list_work_orders and get_work_order (MCP clients only), all sharing one connect closure.
     *
     * @param Closure(): PDO $connect called only when a tool runs
     */
    public static function all(Closure $connect): self
    {
        $locations = new LocationCatalog($connect);
        return new self(
            ...CatalogTools::tools(
                $locations,
                new TypologyCatalog($connect),
                new UserCatalog($connect),
            ),
            ...CatalogTools::mcpOnlyTools($locations),
            ...WorkOrderTools::tools(new WorkOrderCatalog($connect)),
        );
    }

    /**
     * all() with the app's config/config.php database, loaded lazily when a tool runs.
     */
    public static function fromDefaultConfig(): self
    {
        return self::all(static function (): PDO {
            $config = Config::loadDefault();
            return Connection::fromConfig(is_array($config['db'] ?? null) ? $config['db'] : []);
        });
    }

    /**
     * @return list<Tool>
     */
    public function tools(): array
    {
        return array_values($this->tools);
    }

    /**
     * The tools AI Prefill may offer to the LLM.
     *
     * @return list<Tool>
     */
    public function prefillTools(): array
    {
        return array_values(array_filter($this->tools, static fn (Tool $tool): bool => $tool->forPrefill));
    }

    /**
     * Runs one tool. Argument errors become ToolResult::error(); any other throwable (config
     * missing, PDO) propagates unchanged.
     *
     * @param array<array-key, mixed> $arguments
     * @throws UnknownToolException for a name that is not registered
     */
    public function call(string $name, array $arguments): ToolResult
    {
        $tool = $this->tools[$name] ?? null;
        if ($tool === null) {
            throw new UnknownToolException('Unknown tool.');
        }

        try {
            $data = ($tool->handler)($arguments);
        } catch (ToolArgumentException $e) {
            return ToolResult::error($e->getMessage());
        }

        // Every tool result passes through here: the single place for a future anonymization filter.
        return ToolResult::ok($data);
    }

    /**
     * MCP tool definitions for tools/list.
     *
     * @return list<array<string, mixed>>
     */
    public function listTools(): array
    {
        $definitions = [];
        foreach ($this->tools as $tool) {
            $definitions[] = [
                'name' => $tool->name,
                'description' => $tool->description,
                'inputSchema' => $tool->inputSchema,
                'annotations' => ['readOnlyHint' => true],
            ];
        }
        return $definitions;
    }

    /**
     * MCP adapter of call() for tools/call.
     *
     * @param array<array-key, mixed> $arguments
     * @return array{isError: false, data: array<string, mixed>}|array{isError: true, message: string}|null
     *         null for an unknown tool name
     */
    public function callTool(string $name, array $arguments): ?array
    {
        if (!isset($this->tools[$name])) {
            return null;
        }
        $result = $this->call($name, $arguments);
        return $result->isError
            ? ['isError' => true, 'message' => $result->message]
            : ['isError' => false, 'data' => $result->data];
    }
}
