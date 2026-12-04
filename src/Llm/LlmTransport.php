<?php

declare(strict_types=1);

namespace App\Llm;

/**
 * One HTTP POST, no retries and no redirects. CurlTransport is the real implementation; tests
 * inject a stub so no live LLM is ever called from ./init.sh.
 */
interface LlmTransport
{
    /**
     * @param list<string> $headers "name: value" lines (they carry the API key; never log them)
     * @throws LlmException kind transport when no HTTP response was received
     */
    public function post(string $url, array $headers, string $body, int $timeoutSeconds): LlmHttpResponse;
}
