<?php

declare(strict_types=1);

namespace App\Llm;

use JsonException;
use stdClass;
use Throwable;

/**
 * Anthropic Messages adapter (POST <base_url>/v1/messages), used for every configured provider
 * (Anthropic with x-api-key, DevExpert inference with a bearer key). Findings applied from
 * spike-llm-tool-calling (docs/risks-and-open-questions.md):
 *
 * - every content block is iterated (text may follow tool_use; thinking blocks may appear);
 * - content is decoded as objects and kept as rawContent, so LlmMessage::assistant() echoes it
 *   unchanged (thinking + signature, {} stays {});
 * - tool_use ids are opaque strings (never trimmed or length-checked);
 * - unknown fields and block types are ignored.
 *
 * One request per send(), no retries, no logging (the caller logs). Errors are LlmException
 * with fixed English messages; the API key is redacted from every message.
 */
final class AnthropicMessagesProvider implements LlmProvider
{
    public const API_VERSION = '2023-06-01';
    public const PATH = '/v1/messages';
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    public function __construct(
        private readonly LlmProviderConfig $config,
        private readonly LlmTransport $transport,
    ) {
    }

    public function name(): string
    {
        return $this->config->name;
    }

    public function model(): string
    {
        return $this->config->model;
    }

    public function send(string $system, array $messages, array $tools): LlmResponse
    {
        $body = $this->requestBody($system, $messages, $tools);

        try {
            $http = $this->transport->post($this->url(), $this->headers(), $body, $this->config->timeoutSeconds);
        } catch (LlmException $e) {
            throw $this->fail(LlmException::TRANSPORT, $e->kind === LlmException::TRANSPORT
                ? $e->getMessage()
                : 'LLM transport failed.');
        } catch (Throwable $e) {
            throw $this->fail(LlmException::TRANSPORT, 'LLM transport failed (' . get_class($e) . ').');
        }

        if ($http->status !== 200) {
            throw $this->fail(
                LlmException::HTTP,
                "LLM provider '{$this->config->name}' returned HTTP {$http->status}" . $this->errorType($http->body) . '.',
                $http->status,
            );
        }

        return $this->parse($http);
    }

    public function url(): string
    {
        return rtrim($this->config->baseUrl, '/') . self::PATH;
    }

    /**
     * @param list<LlmMessage> $messages
     * @param list<LlmToolDefinition> $tools
     */
    private function requestBody(string $system, array $messages, array $tools): string
    {
        if ($messages === []) {
            throw $this->fail(LlmException::REQUEST, 'LLM request needs at least one message.');
        }
        $payload = ['model' => $this->config->model, 'max_tokens' => $this->config->maxTokens];
        if ($system !== '') {
            $payload['system'] = $system;
        }
        if ($tools !== []) {
            $payload['tools'] = [];
            foreach ($tools as $tool) {
                if (!$tool instanceof LlmToolDefinition) {
                    throw $this->fail(LlmException::REQUEST, 'LLM request tools must be LlmToolDefinition items.');
                }
                $payload['tools'][] = $tool->toArray();
            }
        }
        $payload['messages'] = [];
        foreach ($messages as $message) {
            if (!$message instanceof LlmMessage) {
                throw $this->fail(LlmException::REQUEST, 'LLM request messages must be LlmMessage items.');
            }
            $payload['messages'][] = $message->toArray();
        }

        try {
            return json_encode($payload, self::JSON_FLAGS);
        } catch (JsonException) {
            throw $this->fail(LlmException::REQUEST, 'LLM request could not be encoded as JSON.');
        }
    }

    /**
     * @return list<string>
     */
    private function headers(): array
    {
        $key = $this->config->apiKey();
        $auth = $this->config->auth === LlmProviderConfig::AUTH_BEARER
            ? 'authorization: Bearer ' . $key
            : 'x-api-key: ' . $key;
        return [
            'content-type: application/json',
            'anthropic-version: ' . self::API_VERSION,
            $auth,
            // Empty value: cURL sends no "Expect: 100-continue" for large bodies.
            'expect:',
        ];
    }

    private function parse(LlmHttpResponse $http): LlmResponse
    {
        try {
            $data = json_decode($http->body, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw $this->fail(LlmException::RESPONSE, 'LLM response is not valid JSON.');
        }
        if (!$data instanceof stdClass) {
            throw $this->fail(LlmException::RESPONSE, 'LLM response is not a JSON object.');
        }
        $content = $data->content ?? null;
        if (!is_array($content)) {
            throw $this->fail(LlmException::RESPONSE, 'LLM response has no content list.');
        }

        $text = '';
        $toolUses = [];
        $blockTypes = [];
        foreach ($content as $block) {
            if (!$block instanceof stdClass) {
                throw $this->fail(LlmException::RESPONSE, 'LLM response content block is not an object.');
            }
            $type = is_string($block->type ?? null) ? $block->type : '';
            $blockTypes[] = $type;
            if ($type === 'text') {
                $text .= is_string($block->text ?? null) ? $block->text : '';
            } elseif ($type === 'tool_use') {
                $toolUses[] = $this->toolUse($block);
            }
        }

        $usage = [];
        if (($data->usage ?? null) instanceof stdClass) {
            foreach (get_object_vars($data->usage) as $field => $value) {
                if (is_int($value)) {
                    $usage[(string) $field] = $value;
                }
            }
        }

        return new LlmResponse(
            stopReason: is_string($data->stop_reason ?? null) ? $data->stop_reason : '',
            text: $text,
            toolUses: $toolUses,
            blockTypes: $blockTypes,
            rawContent: $content,
            model: is_string($data->model ?? null) ? $data->model : '',
            usage: $usage,
            latencyMs: $http->ms,
        );
    }

    private function toolUse(stdClass $block): LlmToolUse
    {
        $id = $block->id ?? null;
        $name = $block->name ?? null;
        $input = $block->input ?? null;
        if (!is_string($id) || $id === '' || !is_string($name) || $name === '') {
            throw $this->fail(LlmException::RESPONSE, 'LLM response tool_use block has no string id or name.');
        }
        if (!$input instanceof stdClass) {
            throw $this->fail(LlmException::RESPONSE, 'LLM response tool_use input is not an object.');
        }
        try {
            $arguments = json_decode(json_encode($input, self::JSON_FLAGS), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw $this->fail(LlmException::RESPONSE, 'LLM response tool_use input could not be decoded.');
        }
        return new LlmToolUse($id, $name, is_array($arguments) ? $arguments : []);
    }

    /**
     * " (error type: <type>)" when the body is a JSON error with a short [a-z_]+ type, else ''.
     */
    private function errorType(string $body): string
    {
        $data = json_decode($body, false);
        $type = $data instanceof stdClass && ($data->error ?? null) instanceof stdClass ? ($data->error->type ?? null) : null;
        return is_string($type) && preg_match('/^[a-z_]{1,64}$/', $type) === 1 ? " (error type: {$type})" : '';
    }

    private function fail(string $kind, string $message, ?int $httpStatus = null): LlmException
    {
        return new LlmException($kind, $message, $httpStatus, $this->config->apiKey());
    }
}
