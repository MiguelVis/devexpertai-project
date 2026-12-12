<?php

declare(strict_types=1);

namespace App\Prefill;

/**
 * Read-only snapshot of one AI Prefill run, for the AI Prefill log written by the caller.
 *
 * Holds plain values only: never the provider, its config, the registry or the messages.
 *
 * - provider, model: the provider config key and the model requested;
 * - requests: number of LLM requests sent (a request that failed with an LLM error counts);
 * - stopReasons: stop_reason of every response received, in order;
 * - toolCalls: every tool call run, in order: name and input as requested by the model,
 *   is_error, and message (the error text sent back to the model, '' on success);
 * - rawOutput: text of the last response received ('' if none);
 * - usage: integer usage fields summed across responses;
 * - latencyMs: wall-clock duration of the run.
 */
final readonly class PrefillTrace
{
    /**
     * @param list<string> $stopReasons
     * @param list<array{name: string, input: array<array-key, mixed>, is_error: bool, message: string}> $toolCalls
     * @param array<string, int> $usage
     */
    public function __construct(
        public string $provider,
        public string $model,
        public int $requests,
        public array $stopReasons,
        public array $toolCalls,
        public string $rawOutput,
        public array $usage,
        public int $latencyMs,
    ) {
    }

    /**
     * @return array{provider: string, model: string, requests: int, stop_reasons: list<string>,
     *               tool_calls: list<array<string, mixed>>, raw_output: string,
     *               usage: array<string, int>, latency_ms: int}
     */
    public function toArray(): array
    {
        return [
            'provider' => $this->provider,
            'model' => $this->model,
            'requests' => $this->requests,
            'stop_reasons' => $this->stopReasons,
            'tool_calls' => $this->toolCalls,
            'raw_output' => $this->rawOutput,
            'usage' => $this->usage,
            'latency_ms' => $this->latencyMs,
        ];
    }
}
