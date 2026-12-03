<?php
// Small, pure readers for request body fields (feature api-typology-catalog). No I/O.

declare(strict_types=1);

namespace App\Api;

final class BodyField
{
    /**
     * Returns $body[$field] when it is a JSON integer >= 1. Anything else (missing, null, string,
     * float, bool, array, 0, negative) throws the 422 VALIDATION_ERROR with only that field.
     *
     * @param array<string, mixed> $body decoded JSON body
     * @throws ApiError
     */
    public static function positiveId(array $body, string $field, string $message): int
    {
        $value = $body[$field] ?? null;
        if (is_int($value) && $value >= 1) {
            return $value;
        }
        throw new ApiError(422, 'VALIDATION_ERROR', 'Revisa los campos marcados.', [$field => $message]);
    }
}
