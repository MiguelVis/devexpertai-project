<?php

declare(strict_types=1);

namespace App\Tools;

/**
 * Outcome of ToolRegistry::call(): either the payload (isError false) or a safe, client-facing
 * argument error message (isError true). Runtime failures are not results: they propagate.
 */
final readonly class ToolResult
{
    /**
     * @param array<string, mixed> $data payload, [] on error
     */
    private function __construct(
        public bool $isError,
        public array $data,
        public string $message,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function ok(array $data): self
    {
        return new self(false, $data, '');
    }

    public static function error(string $message): self
    {
        return new self(true, [], $message);
    }
}
