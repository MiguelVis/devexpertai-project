<?php
// JSON response: status, headers and the already-encoded body.

declare(strict_types=1);

namespace App\Api;

final class Response
{
    public const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    private const BASE_HEADERS = [
        'Content-Type' => 'application/json; charset=utf-8',
        'Cache-Control' => 'no-store',
        'X-Content-Type-Options' => 'nosniff',
    ];

    /**
     * @param array<string, string> $headers
     */
    private function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body
    ) {
    }

    /**
     * Success response. $data must be an associative array (a JSON object); [] is sent as {}.
     *
     * @param array<string, mixed> $data
     * @throws \JsonException|\UnexpectedValueException
     */
    public static function json(array $data, int $status = 200): self
    {
        if ($data !== [] && array_is_list($data)) {
            throw new \UnexpectedValueException('API handlers must return an associative array, not a list.');
        }
        $body = $data === [] ? '{}' : json_encode($data, self::JSON_FLAGS);
        return new self($status, self::BASE_HEADERS, $body);
    }

    /**
     * Error response in the single API error shape.
     *
     * @param array<string, string> $extraHeaders
     */
    public static function error(ApiError $error, array $extraHeaders = []): self
    {
        $payload = ['code' => $error->errorCode, 'message' => $error->getMessage()];
        if ($error->fields !== []) {
            $payload['fields'] = $error->fields;
        }
        $body = json_encode(['error' => $payload], self::JSON_FLAGS);
        return new self($error->status, self::BASE_HEADERS + $extraHeaders, $body);
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header("{$name}: {$value}");
        }
        echo $this->body;
    }
}
