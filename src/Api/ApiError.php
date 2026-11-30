<?php
// Expected API failure. Handlers throw it; the Router turns it into the single error shape:
// {"error":{"code":"<UPPER_SNAKE>","message":"<Spanish, UI-safe>"[,"fields":{...}]}}

declare(strict_types=1);

namespace App\Api;

use RuntimeException;

final class ApiError extends RuntimeException
{
    /**
     * @param array<string, string> $fields per-field Spanish messages (validation errors only)
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $fields = []
    ) {
        parent::__construct($message);
    }

    public static function methodNotAllowed(): self
    {
        return new self(405, 'METHOD_NOT_ALLOWED', 'Método no permitido. Usa POST.');
    }

    public static function notFound(): self
    {
        return new self(404, 'NOT_FOUND', 'Endpoint no encontrado.');
    }

    public static function invalidJson(): self
    {
        return new self(400, 'INVALID_JSON', 'El cuerpo de la petición debe ser un objeto JSON.');
    }

    public static function internal(): self
    {
        return new self(500, 'INTERNAL_ERROR', 'Error interno del servidor.');
    }
}
