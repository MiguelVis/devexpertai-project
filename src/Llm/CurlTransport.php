<?php

declare(strict_types=1);

namespace App\Llm;

/**
 * The only code that talks HTTP to an LLM provider (plain PHP cURL, no libraries).
 *
 * TLS verification keeps the cURL defaults (on; XAMPP's curl.cainfo bundle). Redirects are never
 * followed, only http/https are allowed, and neither request headers nor response headers are
 * captured. A failure is an LlmException kind transport with the cURL error code and text.
 */
final class CurlTransport implements LlmTransport
{
    private const MAX_CONNECT_TIMEOUT_SECONDS = 10;

    public function post(
        string $url,
        #[\SensitiveParameter] array $headers,
        string $body,
        int $timeoutSeconds,
    ): LlmHttpResponse {
        $timeoutSeconds = max(1, $timeoutSeconds);
        $ch = curl_init();
        if ($ch === false) {
            throw new LlmException(LlmException::TRANSPORT, 'LLM transport failed: curl_init returned false.');
        }
        try {
            $ok = curl_setopt_array($ch, [
                CURLOPT_URL => $url,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_CONNECTTIMEOUT => min(self::MAX_CONNECT_TIMEOUT_SECONDS, $timeoutSeconds),
                CURLOPT_TIMEOUT => $timeoutSeconds,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            ]);
            if ($ok !== true) {
                throw new LlmException(LlmException::TRANSPORT, 'LLM transport failed: invalid cURL options.');
            }
            $t0 = microtime(true);
            $result = curl_exec($ch);
            $ms = (microtime(true) - $t0) * 1000;
            if (!is_string($result)) {
                $errno = curl_errno($ch);
                $error = curl_error($ch);
                throw new LlmException(LlmException::TRANSPORT, "LLM transport failed: cURL error {$errno}: {$error}");
            }
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            return new LlmHttpResponse($status, $result, $ms);
        } finally {
            curl_close($ch);
        }
    }
}
