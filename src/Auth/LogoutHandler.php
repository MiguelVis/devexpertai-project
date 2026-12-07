<?php

declare(strict_types=1);

namespace App\Auth;

use App\Api\Request;
use App\Db\Connection;
use Closure;
use PDO;

/**
 * POST api/logout (feature api-logout, docs/specs/api-logout.md).
 *
 * Runs behind ProtectedEndpoint, so the request carries a live token. Revokes exactly that token
 * by deleting its auth_tokens row (looked up by Token::hash() of the bearer token); the body is
 * ignored, so nobody can revoke another session. The guard then answers 401 for the deleted
 * token. A concurrent double logout deletes 0 rows the second time and still succeeds.
 * No I/O and no logging: the token and its hash never leave this method.
 */
final class LogoutHandler
{
    /**
     * @param Closure(): PDO $connect called lazily, only once the token is known
     */
    public function __construct(private readonly Closure $connect)
    {
    }

    /**
     * @param array<string, mixed> $config full config array (key db)
     */
    public static function fromConfig(array $config): self
    {
        $db = is_array($config['db'] ?? null) ? $config['db'] : [];
        return new self(static fn (): PDO => Connection::fromConfig($db));
    }

    /**
     * @return array{logged_out: true}
     */
    public function __invoke(Request $request): array
    {
        $token = TokenGuard::bearerToken($request);
        if ($token === null) {
            throw TokenGuard::unauthenticated();
        }

        $pdo = ($this->connect)();
        $delete = $pdo->prepare('DELETE FROM auth_tokens WHERE token_hash = ?');
        $delete->execute([Token::hash($token)]);

        return ['logged_out' => true];
    }
}
