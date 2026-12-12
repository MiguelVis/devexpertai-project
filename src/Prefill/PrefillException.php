<?php

declare(strict_types=1);

namespace App\Prefill;

use InvalidArgumentException;
use RuntimeException;

/**
 * Controlled AI Prefill failure with the trace of the work done so far. Messages are fixed
 * English texts that never contain the model's text, a response body or a key. No previous
 * exception is chained.
 *
 * kind:
 * - iteration_limit: the LLM still requested tools after the last allowed request;
 * - tool_call_limit: a response asked for more tool calls than the cap leaves;
 * - unusable_output: the final text holds no JSON object (trace->rawOutput keeps the text);
 * - llm:             the provider failed (llmKind and httpStatus copied from the LlmException).
 */
final class PrefillException extends RuntimeException
{
    public const ITERATION_LIMIT = 'iteration_limit';
    public const TOOL_CALL_LIMIT = 'tool_call_limit';
    public const UNUSABLE_OUTPUT = 'unusable_output';
    public const LLM = 'llm';

    private const KINDS = [self::ITERATION_LIMIT, self::TOOL_CALL_LIMIT, self::UNUSABLE_OUTPUT, self::LLM];

    public function __construct(
        public readonly string $kind,
        string $message,
        public readonly PrefillTrace $trace,
        public readonly ?string $llmKind = null,
        public readonly ?int $httpStatus = null,
    ) {
        if (!in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException('Unknown PrefillException kind.');
        }
        parent::__construct($message);
    }
}
