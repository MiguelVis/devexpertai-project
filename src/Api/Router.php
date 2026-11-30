<?php
// API router. Check order: method -> endpoint -> body -> handler.
// Pure: takes method, server array and raw body, returns a Response (no globals, no output).

declare(strict_types=1);

namespace App\Api;

use InvalidArgumentException;
use JsonException;
use Throwable;

final class Router
{
    /** @var array<string, callable(Request): array<string, mixed>> */
    private array $routes;

    /** @var callable(string): mixed */
    private $logger;

    /**
     * @param array<string, callable(Request): array<string, mixed>> $routes
     * @param (callable(string): mixed)|null $logger receives one line per 500; defaults to error_log
     */
    public function __construct(array $routes, ?callable $logger = null)
    {
        foreach ($routes as $name => $handler) {
            if (!is_string($name) || preg_match(EndpointResolver::NAME_PATTERN, $name) !== 1) {
                throw new InvalidArgumentException('Invalid endpoint name: ' . var_export($name, true));
            }
            if (!is_callable($handler)) {
                throw new InvalidArgumentException("Handler for endpoint '{$name}' is not callable.");
            }
        }
        $this->routes = $routes;
        $this->logger = $logger ?? static fn (string $line): bool => error_log($line);
    }

    /**
     * @param array<string, mixed> $server
     */
    public function dispatch(string $method, array $server, string $rawBody): Response
    {
        $endpoint = '';
        try {
            if ($method !== 'POST') {
                return Response::error(ApiError::methodNotAllowed(), ['Allow' => 'POST']);
            }

            $resolved = EndpointResolver::resolve($server);
            if ($resolved === null || $resolved === '' || !isset($this->routes[$resolved])) {
                return Response::error(ApiError::notFound());
            }
            $endpoint = $resolved;

            $body = self::decodeBody($rawBody);
            if ($body === null) {
                return Response::error(ApiError::invalidJson());
            }

            $request = new Request($method, $endpoint, $body, Request::headersFromServer($server));
            $result = ($this->routes[$endpoint])($request);
            if (!is_array($result)) {
                throw new \UnexpectedValueException('API handlers must return an array.');
            }
            return Response::json($result);
        } catch (ApiError $error) {
            return Response::error($error);
        } catch (Throwable $e) {
            ($this->logger)(sprintf(
                'API %s: %s: %s at %s:%d',
                $endpoint === '' ? '-' : $endpoint,
                get_class($e),
                str_replace(["\r", "\n"], ' ', $e->getMessage()),
                $e->getFile(),
                $e->getLine()
            ));
            return Response::error(ApiError::internal());
        }
    }

    /**
     * Empty or whitespace-only body => []. Otherwise it must be a JSON object, else null.
     *
     * @return array<string, mixed>|null
     */
    private static function decodeBody(string $rawBody): ?array
    {
        $trimmed = trim($rawBody);
        if ($trimmed === '') {
            return [];
        }
        if ($trimmed[0] !== '{') {
            return null;
        }
        try {
            $decoded = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        return is_array($decoded) ? $decoded : null;
    }
}
