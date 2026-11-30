<?php
// Immutable view of one API request, passed to handlers.

declare(strict_types=1);

namespace App\Api;

final class Request
{
    /**
     * @param array<string, mixed>  $body    decoded JSON object (empty body = [])
     * @param array<string, string> $headers lower-case header name => value
     */
    public function __construct(
        public readonly string $method,
        public readonly string $endpoint,
        public readonly array $body,
        public readonly array $headers
    ) {
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /**
     * Builds the lower-case header map from a $_SERVER-like array (HTTP_*, CONTENT_TYPE, CONTENT_LENGTH).
     *
     * @param array<string, mixed> $server
     * @return array<string, string>
     */
    public static function headersFromServer(array $server): array
    {
        $headers = [];
        foreach ($server as $key => $value) {
            if (!is_string($key) || !is_scalar($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $name = substr($key, 5);
            } elseif ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                $name = $key;
            } else {
                continue;
            }
            $headers[strtolower(str_replace('_', '-', $name))] = (string) $value;
        }
        return $headers;
    }
}
