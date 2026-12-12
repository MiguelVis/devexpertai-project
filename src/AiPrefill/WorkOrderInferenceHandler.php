<?php

declare(strict_types=1);

namespace App\AiPrefill;

use App\Api\ApiError;
use App\Api\Request;
use App\Db\Connection;
use App\Prefill\PrefillAgent;
use App\Prefill\PrefillException;
use Closure;
use PDO;

/**
 * POST api/get-work-order-inference (feature api-work-order-inference,
 * docs/specs/api-work-order-inference.md).
 *
 * Runs AI Prefill on the free-text description with the token's technician as creator
 * (Request::requireUser(), never a body key), validates every proposed id against the database
 * (PrefillValidator) and returns only the validated values. Every run writes exactly one
 * ai_prefill_log row (PrefillLog), controlled failures included; prefill notes go only there.
 *
 * Check order: requireUser() -> description shape (422, no agent, no connection) -> agent factory
 * -> run() -> validation -> log insert -> response. Only PrefillException is caught: it is logged,
 * then mapped to 503 AI_PREFILL_UNAVAILABLE (kind llm) or 502 AI_PREFILL_FAILED (the other kinds).
 * Everything else (LLM config error, tool infrastructure failure, a failing read or insert)
 * propagates to the Router as a 500 with no row. No I/O, no logging, no static state.
 */
final class WorkOrderInferenceHandler
{
    private const MAX_DESCRIPTION_BYTES = 65535;

    /**
     * @param Closure(): PDO          $connect      called once per run, after the agent finished
     * @param Closure(): PrefillAgent $agentFactory called only after the shape check passes
     */
    public function __construct(
        private readonly Closure $connect,
        private readonly Closure $agentFactory,
    ) {
    }

    /**
     * @param array<string, mixed> $config full config array (key db)
     */
    public static function fromConfig(array $config): self
    {
        $db = is_array($config['db'] ?? null) ? $config['db'] : [];
        return new self(
            static fn (): PDO => Connection::fromConfig($db),
            static fn (): PrefillAgent => PrefillAgent::fromDefaultConfig(),
        );
    }

    /**
     * @return array{prefill: array<string, array<string, mixed>|null>}
     */
    public function __invoke(Request $request): array
    {
        $creator = $request->requireUser();

        $description = $request->body['description'] ?? null;
        if (!is_string($description) || trim($description) === '') {
            throw self::validationError('La descripción es obligatoria.');
        }
        if (strlen($description) > self::MAX_DESCRIPTION_BYTES) {
            throw self::validationError('La descripción es demasiado larga.');
        }

        $agent = ($this->agentFactory)();
        try {
            $result = $agent->run($description, $creator);
        } catch (PrefillException $e) {
            $pdo = ($this->connect)();
            (new PrefillLog(static fn (): PDO => $pdo))
                ->write($creator->id, $description, $e->trace, null, null, $e->kind . ': ' . $e->getMessage());
            if ($e->kind === PrefillException::LLM) {
                throw new ApiError(
                    503,
                    'AI_PREFILL_UNAVAILABLE',
                    'El servicio de IA no está disponible. Inténtalo más tarde o rellena el parte a mano.'
                );
            }
            throw new ApiError(502, 'AI_PREFILL_FAILED', 'La IA no ha podido proponer los campos. Rellena el parte a mano.');
        }

        $pdo = ($this->connect)();
        $shared = static fn (): PDO => $pdo;
        $validated = (new PrefillValidator($shared))->validate($result->answer);
        (new PrefillLog($shared))->write(
            $creator->id,
            $description,
            $result->trace,
            $validated->toLogResult(),
            array_merge($result->answer->notes, $validated->notes),
            null,
        );

        return ['prefill' => $validated->toResponse()];
    }

    private static function validationError(string $message): ApiError
    {
        return new ApiError(422, 'VALIDATION_ERROR', 'Revisa los campos marcados.', ['description' => $message]);
    }
}
