<?php

declare(strict_types=1);

namespace App\Llm;

/**
 * Raw HTTP answer from an LlmTransport: status code, body and elapsed milliseconds.
 */
final readonly class LlmHttpResponse
{
    public function __construct(
        public int $status,
        public string $body,
        public float $ms,
    ) {
    }
}
