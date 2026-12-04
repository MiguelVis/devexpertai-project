<?php

declare(strict_types=1);

namespace App\Llm;

use RuntimeException;

/**
 * Controlled failure of the LLM provider layer. Messages are fixed English texts that name
 * config key paths, HTTP statuses or cURL error codes, never a response body or an API key.
 * Every message passes through redact() as defense in depth. No previous exception is chained,
 * so nothing secret can be reached through getPrevious().
 *
 * kind:
 * - config:    invalid or placeholder provider config (thrown before any request);
 * - request:   the request could not be built or encoded (the transport is not called);
 * - transport: the HTTP request did not complete (connection, timeout, TLS...);
 * - http:      the provider answered with a status other than 200 (httpStatus is set);
 * - response:  a 200 answer that is not a valid Messages response.
 */
final class LlmException extends RuntimeException
{
    public const CONFIG = 'config';
    public const REQUEST = 'request';
    public const TRANSPORT = 'transport';
    public const HTTP = 'http';
    public const RESPONSE = 'response';

    private const KINDS = [self::CONFIG, self::REQUEST, self::TRANSPORT, self::HTTP, self::RESPONSE];

    public readonly string $kind;
    public readonly ?int $httpStatus;

    /**
     * @param string $secret value removed from the message (e.g. the API key); '' = none
     */
    public function __construct(
        string $kind,
        string $message,
        ?int $httpStatus = null,
        #[\SensitiveParameter] string $secret = '',
    ) {
        if (!in_array($kind, self::KINDS, true)) {
            $kind = self::RESPONSE;
        }
        $this->kind = $kind;
        $this->httpStatus = $httpStatus;
        parent::__construct(self::redact($message, $secret));
    }

    /**
     * Replaces every occurrence of a non-empty secret with [REDACTED].
     */
    public static function redact(string $text, #[\SensitiveParameter] string $secret): string
    {
        return $secret === '' ? $text : str_replace($secret, '[REDACTED]', $text);
    }
}
