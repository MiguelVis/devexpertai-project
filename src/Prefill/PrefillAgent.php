<?php

declare(strict_types=1);

namespace App\Prefill;

use App\Auth\AuthenticatedUser;
use App\Llm\LlmException;
use App\Llm\LlmMessage;
use App\Llm\LlmProvider;
use App\Llm\LlmProviderFactory;
use App\Llm\LlmResponse;
use App\Llm\LlmToolDefinition;
use App\Llm\LlmToolResult;
use App\Llm\LlmToolUse;
use App\Tools\ToolRegistry;
use InvalidArgumentException;
use stdClass;

/**
 * The AI Prefill agent loop, in-process (ADR 0001 as amended by ADR 0002).
 *
 * Offers the LLM only ToolRegistry::prefillTools() through LlmProvider, runs every requested
 * tool with ToolRegistry::call() and sends the results back, until the model answers with the
 * fixed JSON object or a cap is hit. No I/O, no SQL, no logging and no subprocess here: the
 * caller writes the trace to the AI Prefill log. The assistant content is sent back unchanged
 * (LlmMessage::assistant) and tool_use ids are used exactly as received.
 *
 * Failures:
 * - LlmException becomes PrefillException kind llm (trace kept, nothing chained);
 * - caps and an unusable final text are PrefillException kinds iteration_limit,
 *   tool_call_limit and unusable_output;
 * - any other throwable from a tool (config missing, PDO) propagates unchanged.
 */
final class PrefillAgent
{
    public const DEFAULT_MAX_REQUESTS = 6;
    public const DEFAULT_MAX_TOOL_CALLS = 12;
    private const CAP_MIN = 1;
    private const CAP_MAX = 50;

    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    private readonly LlmProvider $provider;
    private readonly ToolRegistry $registry;
    private readonly int $maxRequests;
    private readonly int $maxToolCalls;

    public function __construct(
        LlmProvider $provider,
        ToolRegistry $registry,
        int $maxRequests = self::DEFAULT_MAX_REQUESTS,
        int $maxToolCalls = self::DEFAULT_MAX_TOOL_CALLS,
    ) {
        if ($maxRequests < self::CAP_MIN || $maxRequests > self::CAP_MAX) {
            throw new InvalidArgumentException('maxRequests must be an integer from 1 to 50.');
        }
        if ($maxToolCalls < self::CAP_MIN || $maxToolCalls > self::CAP_MAX) {
            throw new InvalidArgumentException('maxToolCalls must be an integer from 1 to 50.');
        }
        $this->provider = $provider;
        $this->registry = $registry;
        $this->maxRequests = $maxRequests;
        $this->maxToolCalls = $maxToolCalls;
    }

    /**
     * The provider from config (llm.default_provider or $providerName) and the app's read tools.
     * Opens no database connection until a tool runs.
     *
     * @throws LlmException kind config
     */
    public static function fromDefaultConfig(?string $providerName = null): self
    {
        return new self(LlmProviderFactory::fromDefaultConfig($providerName), ToolRegistry::fromDefaultConfig());
    }

    /**
     * Runs one AI Prefill.
     *
     * @throws InvalidArgumentException for a blank description (no request is sent)
     * @throws PrefillException kinds iteration_limit, tool_call_limit, unusable_output, llm
     */
    public function run(string $description, AuthenticatedUser $creator): PrefillResult
    {
        if (trim($description) === '') {
            throw new InvalidArgumentException('The description must not be blank.');
        }

        $started = hrtime(true);
        $tools = [];
        $allowed = [];
        foreach ($this->registry->prefillTools() as $tool) {
            $tools[] = LlmToolDefinition::fromTool($tool);
            $allowed[] = $tool->name;
        }

        $messages = [LlmMessage::userText(PrefillPrompt::userMessage($description, $creator))];
        $state = [
            'requests' => 0,
            'stopReasons' => [],
            'toolCalls' => [],
            'rawOutput' => '',
            'usage' => [],
        ];

        while (true) {
            $state['requests']++;
            try {
                $response = $this->provider->send(PrefillPrompt::SYSTEM, $messages, $tools);
            } catch (LlmException $e) {
                $status = $e->httpStatus;
                throw new PrefillException(
                    PrefillException::LLM,
                    'AI Prefill failed: LLM request failed (' . $e->kind
                        . ($status !== null ? ', HTTP ' . $status : '') . ').',
                    $this->trace($state, $started),
                    $e->kind,
                    $status,
                );
            }
            $this->record($state, $response);

            if ($response->toolUses === []) {
                $answer = PrefillAnswer::fromModelText($response->text);
                if ($answer === null) {
                    throw new PrefillException(
                        PrefillException::UNUSABLE_OUTPUT,
                        'AI Prefill failed: the final answer is not a JSON object.',
                        $this->trace($state, $started),
                    );
                }
                return new PrefillResult($answer, $this->trace($state, $started));
            }

            if ($state['requests'] >= $this->maxRequests) {
                throw new PrefillException(
                    PrefillException::ITERATION_LIMIT,
                    'AI Prefill stopped: the LLM still requested tools after ' . $this->maxRequests . ' requests.',
                    $this->trace($state, $started),
                );
            }

            if (count($state['toolCalls']) + count($response->toolUses) > $this->maxToolCalls) {
                throw new PrefillException(
                    PrefillException::TOOL_CALL_LIMIT,
                    'AI Prefill stopped: more than ' . $this->maxToolCalls . ' tool calls.',
                    $this->trace($state, $started),
                );
            }

            $messages[] = LlmMessage::assistant($response);
            $results = [];
            foreach ($response->toolUses as $toolUse) {
                $result = $this->runTool($toolUse, $allowed);
                $state['toolCalls'][] = [
                    'name' => $toolUse->name,
                    'input' => $toolUse->input,
                    'is_error' => $result->isError,
                    'message' => $result->isError ? $result->content : '',
                ];
                $results[] = $result;
            }
            $messages[] = LlmMessage::toolResults($results);
        }
    }

    /**
     * Runs one tool use. A name outside the prefill tools is answered with an error result and
     * never reaches ToolRegistry::call().
     *
     * @param list<string> $allowed
     */
    private function runTool(LlmToolUse $toolUse, array $allowed): LlmToolResult
    {
        if (!in_array($toolUse->name, $allowed, true)) {
            return new LlmToolResult(
                $toolUse->id,
                'Unknown tool. Use one of: ' . implode(', ', $allowed) . '.',
                true,
            );
        }

        $result = $this->registry->call($toolUse->name, $toolUse->input);
        if ($result->isError) {
            return new LlmToolResult($toolUse->id, $result->message, true);
        }
        $payload = $result->data === [] ? new stdClass() : $result->data;
        return new LlmToolResult($toolUse->id, json_encode($payload, self::JSON_FLAGS));
    }

    /**
     * @param array{requests: int, stopReasons: list<string>, toolCalls: list<array<string, mixed>>,
     *              rawOutput: string, usage: array<string, int>} $state
     */
    private function record(array &$state, LlmResponse $response): void
    {
        $state['stopReasons'][] = $response->stopReason;
        $state['rawOutput'] = $response->text;
        foreach ($response->usage as $field => $value) {
            if (is_int($value)) {
                $state['usage'][$field] = ($state['usage'][$field] ?? 0) + $value;
            }
        }
    }

    /**
     * @param array{requests: int, stopReasons: list<string>, toolCalls: list<array<string, mixed>>,
     *              rawOutput: string, usage: array<string, int>} $state
     */
    private function trace(array $state, int|float $started): PrefillTrace
    {
        return new PrefillTrace(
            $this->provider->name(),
            $this->provider->model(),
            $state['requests'],
            $state['stopReasons'],
            $state['toolCalls'],
            $state['rawOutput'],
            $state['usage'],
            (int) round((hrtime(true) - $started) / 1e6),
        );
    }
}
