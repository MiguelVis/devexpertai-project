<?php

declare(strict_types=1);

namespace App\Auth;

/**
 * API tokens: 32 random bytes as 64 lowercase hex chars. Only hash() of a token is stored
 * (auth_tokens.token_hash); the raw token is returned once, in the login response.
 */
final class Token
{
    public static function generate(): string
    {
        return bin2hex(random_bytes(32));
    }

    /** Lowercase hex SHA-256 (64 chars), the value stored in auth_tokens.token_hash. */
    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
