<?php

declare(strict_types=1);

namespace App\Auth;

/**
 * The technician behind a valid API token (feature api-token-guard).
 * Holds only public profile fields: never the username, password hash, token or token hash.
 */
final class AuthenticatedUser
{
    public function __construct(
        public readonly int $id,
        public readonly string $firstName,
        public readonly string $lastNames
    ) {
    }

    /**
     * Same shape as the `user` object of the login response.
     *
     * @return array{id: int, first_name: string, last_names: string}
     */
    public function toArray(): array
    {
        return ['id' => $this->id, 'first_name' => $this->firstName, 'last_names' => $this->lastNames];
    }
}
