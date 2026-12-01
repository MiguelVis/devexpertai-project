<?php
// MCP protocol (JSON-RPC 2.0), without I/O (ADR 0002 sections 1 and 7).
// One message in, one response (or none) out. Transports (mcp/server.php for stdio)
// do the reading and writing; diagnostics go only through the injected $log closure.
// Stateless: ping and tools/list are answered even before initialize.

declare(strict_types=1);

namespace App\Mcp;

use Closure;
use JsonException;
use stdClass;
use Throwable;
use UnexpectedValueException;

final class Server
{
    /** Supported MCP protocol versions, newest first. */
    public const PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    public const SERVER_NAME = 'hotel-maintenance';
    public const SERVER_VERSION = '0.1.0';

    public const PARSE_ERROR = -32700;
    public const INVALID_REQUEST = -32600;
    public const METHOD_NOT_FOUND = -32601;
    public const INVALID_PARAMS = -32602;
    public const INTERNAL_ERROR = -32603;

    private const MESSAGES = [
        self::PARSE_ERROR => 'Parse error',
        self::INVALID_REQUEST => 'Invalid Request',
        self::METHOD_NOT_FOUND => 'Method not found',
        self::INVALID_PARAMS => 'Invalid params',
        self::INTERNAL_ERROR => 'Internal error',
    ];

    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    public function __construct(
        private readonly ?ToolProvider $tools = null,
        private readonly ?Closure $log = null,
    ) {
    }

    /**
     * Decodes one JSON-RPC line, handles it and encodes the response.
     * Returns the response JSON without a trailing newline, or null when nothing must be sent.
     */
    public function handleLine(string $line): ?string
    {
        try {
            $message = json_decode($line, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->encode(self::error(null, self::PARSE_ERROR));
        }

        $response = $this->handle($message);
        if ($response === null) {
            return null;
        }

        try {
            return $this->encode($response);
        } catch (Throwable $e) {
            $this->logThrowable(self::methodOf($message), $e);
            return $this->encode(self::error($response['id'] ?? null, self::INTERNAL_ERROR));
        }
    }

    /**
     * Handles one decoded message (JSON objects as stdClass).
     *
     * @return array<string, mixed>|null the response, or null for notifications and client responses
     */
    public function handle(mixed $message): ?array
    {
        // Rule 2: only a single JSON object is a request (no batches).
        if (!$message instanceof stdClass) {
            return self::error(null, self::INVALID_REQUEST);
        }

        $hasMethod = property_exists($message, 'method');

        // Rule 3: a response sent by the client; nothing to answer.
        if (!$hasMethod && (property_exists($message, 'result') || property_exists($message, 'error'))) {
            return null;
        }

        // Rule 4: id must be a string or an integer when present.
        $hasId = property_exists($message, 'id');
        if ($hasId && !is_string($message->id) && !is_int($message->id)) {
            return self::error(null, self::INVALID_REQUEST);
        }
        $id = $hasId ? $message->id : null;

        // Rule 5: envelope.
        if (($message->jsonrpc ?? null) !== '2.0' || !$hasMethod || !is_string($message->method)) {
            return self::error($id, self::INVALID_REQUEST);
        }
        $method = $message->method;

        // Rule 6: notifications never get an answer.
        if (!$hasId) {
            return null;
        }

        try {
            return $this->dispatch($id, $method, $message);
        } catch (Throwable $e) {
            // Rule 9: no details in the response, one diagnostic line.
            $this->logThrowable($method, $e);
            return self::error($id, self::INTERNAL_ERROR);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function dispatch(string|int $id, string $method, stdClass $message): array
    {
        $handlers = [
            'initialize' => $this->initialize(...),
            'ping' => $this->ping(...),
            'tools/list' => $this->toolsList(...),
        ];

        // Rule 7 before rule 8: an unknown method is -32601 whatever its params.
        if (!isset($handlers[$method])) {
            return self::error($id, self::METHOD_NOT_FOUND);
        }

        $hasParams = property_exists($message, 'params');
        if ($hasParams && !$message->params instanceof stdClass) {
            return self::error($id, self::INVALID_PARAMS);
        }
        $params = $hasParams ? $message->params : null;

        $result = $handlers[$method]($params);
        if ($result === null) {
            return self::error($id, self::INVALID_PARAMS);
        }

        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /**
     * @return array<string, mixed>|null null when the params are invalid
     */
    private function initialize(?stdClass $params): ?array
    {
        $requested = $params?->protocolVersion ?? null;
        if (!is_string($requested) || $requested === '') {
            return null;
        }

        $version = in_array($requested, self::PROTOCOL_VERSIONS, true)
            ? $requested
            : self::PROTOCOL_VERSIONS[0];

        return [
            'protocolVersion' => $version,
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => ['name' => self::SERVER_NAME, 'version' => self::SERVER_VERSION],
        ];
    }

    private function ping(?stdClass $params): stdClass
    {
        return new stdClass();
    }

    /**
     * @return array<string, mixed>|null null when the params are invalid
     */
    private function toolsList(?stdClass $params): ?array
    {
        // The cursor is accepted and ignored: everything fits in one page.
        if ($params !== null && property_exists($params, 'cursor') && !is_string($params->cursor)) {
            return null;
        }

        $tools = $this->tools?->listTools() ?? [];
        if (!is_array($tools) || !array_is_list($tools)) {
            throw new UnexpectedValueException('ToolProvider::listTools() must return a list.');
        }

        return ['tools' => $tools];
    }

    /**
     * @param array<string, mixed> $response
     */
    private function encode(array $response): string
    {
        return json_encode($response, self::JSON_FLAGS);
    }

    /**
     * @return array<string, mixed>
     */
    private static function error(string|int|null $id, int $code): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => $code, 'message' => self::MESSAGES[$code]],
        ];
    }

    private static function methodOf(mixed $message): string
    {
        if ($message instanceof stdClass && isset($message->method) && is_string($message->method)) {
            return $message->method;
        }
        return '-';
    }

    private function logThrowable(string $method, Throwable $e): void
    {
        if ($this->log === null) {
            return;
        }
        ($this->log)(sprintf(
            'MCP %s: %s: %s at %s:%d',
            str_replace(["\r", "\n"], ' ', $method),
            get_class($e),
            str_replace(["\r", "\n"], ' ', $e->getMessage()),
            $e->getFile(),
            $e->getLine()
        ));
    }
}
