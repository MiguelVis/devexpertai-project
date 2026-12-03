<?php

declare(strict_types=1);

namespace App\Auth;

use App\Api\Request;
use App\Config;
use Closure;

/**
 * Wraps an API handler so it runs only with a live token (feature api-token-guard).
 * Every endpoint except `login` is registered in src/Api/routes.php as
 * ProtectedEndpoint::fromDefaultConfig($handler). The handler receives the Request with its
 * `user` set and takes the acting technician only from Request::requireUser().
 *
 * A missing or malformed Authorization header gets the 401 before the guard factory runs,
 * so no config is loaded and no connection is opened.
 */
final class ProtectedEndpoint
{
    /** @var callable(Request): array<string, mixed> */
    private $handler;

    /**
     * @param Closure(): TokenGuard $guardFactory called only for a well-formed token
     * @param callable(Request): array<string, mixed> $handler
     */
    public function __construct(private readonly Closure $guardFactory, callable $handler)
    {
        $this->handler = $handler;
    }

    /**
     * @param callable(Request): array<string, mixed> $handler
     */
    public static function fromDefaultConfig(callable $handler): self
    {
        return new self(static fn (): TokenGuard => TokenGuard::fromConfig(Config::loadDefault()), $handler);
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(Request $request): array
    {
        $token = TokenGuard::bearerToken($request);
        if ($token === null) {
            throw TokenGuard::unauthenticated();
        }
        $user = ($this->guardFactory)()->userForToken($token);
        if ($user === null) {
            throw TokenGuard::unauthenticated();
        }
        return ($this->handler)($request->withUser($user));
    }
}
