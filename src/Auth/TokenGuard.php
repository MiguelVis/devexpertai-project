<?php

declare(strict_types=1);

namespace App\Auth;

use App\Api\ApiError;
use App\Api\Request;
use App\Db\Connection;
use Closure;
use PDO;

/**
 * Token check for protected endpoints (feature api-token-guard, docs/specs/api-token-guard.md).
 *
 * Transport: only the `Authorization: Bearer <token>` header; the token must be 64 lowercase hex
 * chars, as issued by login. Lookup: by Token::hash() only, valid while
 * expires_at > UTC_TIMESTAMP() (database clock, UTC). No writes, no I/O, no logging.
 */
final class TokenGuard
{
    private const TOKEN_PATTERN = '/^[0-9a-f]{64}$/D';

    /**
     * @param Closure(): PDO $connect called lazily, only for a well-formed token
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
     * The well-formed bearer token of $request, or null (missing, wrong scheme, malformed).
     */
    public static function bearerToken(Request $request): ?string
    {
        // Request::$headers keys are lower-case (Request::headersFromServer).
        $value = $request->headers['authorization'] ?? null;
        if (!is_string($value)) {
            return null;
        }
        $parts = preg_split('/ +/', trim($value), -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($parts) || count($parts) !== 2) {
            return null;
        }
        [$scheme, $token] = $parts;
        if (strcasecmp($scheme, 'Bearer') !== 0 || preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            return null;
        }
        return $token;
    }

    /**
     * The technician owning the live token $token, or null when it is unknown or expired.
     */
    public function userForToken(string $token): ?AuthenticatedUser
    {
        $pdo = ($this->connect)();
        $select = $pdo->prepare(
            'SELECT u.id, u.first_name, u.last_names FROM auth_tokens t JOIN users u ON u.id = t.user_id'
            . ' WHERE t.token_hash = ? AND t.expires_at > UTC_TIMESTAMP()'
        );
        $select->execute([Token::hash($token)]);
        $row = $select->fetch(PDO::FETCH_ASSOC);
        $select->closeCursor();
        if (!is_array($row)) {
            return null;
        }
        return new AuthenticatedUser((int) $row['id'], (string) $row['first_name'], (string) $row['last_names']);
    }

    /** The single 401 for every token failure (missing, malformed, unknown, expired). */
    public static function unauthenticated(): ApiError
    {
        return new ApiError(401, 'UNAUTHENTICATED', 'Tu sesión no es válida o ha caducado. Vuelve a iniciar sesión.');
    }
}
