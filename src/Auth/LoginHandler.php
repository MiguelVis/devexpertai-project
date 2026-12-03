<?php

declare(strict_types=1);

namespace App\Auth;

use App\Api\ApiError;
use App\Api\Request;
use App\Db\Connection;
use Closure;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * POST api/login (feature api-login, docs/specs/api-login.md).
 *
 * Validates {"username","password"}, checks the password against users.password_hash and
 * issues a random token valid for $ttlHours. Only Token::hash() of the token is stored, with
 * created_at / expires_at written in UTC by the database clock in one statement.
 * Every bad-credentials case gets the same 401. No I/O and no logging: the password, the token
 * and its hash never leave this class except the token in the success response.
 */
final class LoginHandler
{
    public const DEFAULT_TTL_HOURS = 8;

    private static ?string $dummyHash = null;

    /**
     * @param Closure(): PDO $connect called lazily, only after the request is valid
     */
    public function __construct(private readonly Closure $connect, private readonly int $ttlHours = self::DEFAULT_TTL_HOURS)
    {
        if ($ttlHours < 1) {
            throw new InvalidArgumentException('Token lifetime must be at least 1 hour.');
        }
    }

    /**
     * @param array<string, mixed> $config full config array (keys db, auth)
     * @throws RuntimeException when auth.token_ttl_hours is present but not an int >= 1
     */
    public static function fromConfig(array $config): self
    {
        $auth = $config['auth'] ?? [];
        $ttl = self::DEFAULT_TTL_HOURS;
        if (is_array($auth) && array_key_exists('token_ttl_hours', $auth)) {
            $ttl = $auth['token_ttl_hours'];
            if (!is_int($ttl) || $ttl < 1) {
                throw new RuntimeException('Config auth.token_ttl_hours must be an integer >= 1.');
            }
        }
        $db = is_array($config['db'] ?? null) ? $config['db'] : [];
        return new self(static fn (): PDO => Connection::fromConfig($db), $ttl);
    }

    /**
     * @return array{token: string, expires_at: string, user: array{id: int, first_name: string, last_names: string}}
     */
    public function __invoke(Request $request): array
    {
        $username = $request->body['username'] ?? null;
        $password = $request->body['password'] ?? null;

        $fields = [];
        if (!is_string($username) || trim($username) === '') {
            $fields['username'] = 'El usuario es obligatorio.';
        }
        if (!is_string($password) || $password === '') {
            $fields['password'] = 'La contraseña es obligatoria.';
        }
        if ($fields !== []) {
            throw new ApiError(422, 'VALIDATION_ERROR', 'Revisa los campos marcados.', $fields);
        }
        /** @var string $username */
        /** @var string $password */

        $pdo = ($this->connect)();

        $select = $pdo->prepare(
            'SELECT id, password_hash, first_name, last_names FROM users WHERE username = ?'
        );
        $select->execute([trim($username)]);
        $user = $select->fetch(PDO::FETCH_ASSOC);
        $select->closeCursor();

        if (!is_array($user)) {
            // Unknown user: spend about the same time as a real check.
            password_verify($password, self::dummyHash());
            throw self::invalidCredentials();
        }
        $hash = (string) $user['password_hash'];
        if (password_get_info($hash)['algo'] === null) {
            // Placeholder hash ('!'): can never log in.
            password_verify($password, self::dummyHash());
            throw self::invalidCredentials();
        }
        if (!password_verify($password, $hash)) {
            throw self::invalidCredentials();
        }

        $token = Token::generate();
        $insert = $pdo->prepare(
            'INSERT INTO auth_tokens (user_id, token_hash, created_at, expires_at)'
            . ' VALUES (?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL ? HOUR)'
        );
        $insert->bindValue(1, (int) $user['id'], PDO::PARAM_INT);
        $insert->bindValue(2, Token::hash($token), PDO::PARAM_STR);
        $insert->bindValue(3, $this->ttlHours, PDO::PARAM_INT);
        $insert->execute();

        $expiresAt = $pdo->query('SELECT expires_at FROM auth_tokens WHERE id = LAST_INSERT_ID()')->fetchColumn();
        if (!is_string($expiresAt) || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $expiresAt) !== 1) {
            throw new RuntimeException('Could not read back the new token expiry.');
        }

        return [
            'token' => $token,
            'expires_at' => str_replace(' ', 'T', $expiresAt) . 'Z',
            'user' => [
                'id' => (int) $user['id'],
                'first_name' => (string) $user['first_name'],
                'last_names' => (string) $user['last_names'],
            ],
        ];
    }

    private static function invalidCredentials(): ApiError
    {
        return new ApiError(401, 'INVALID_CREDENTIALS', 'Usuario o contraseña incorrectos.');
    }

    /** A valid hash of a random secret, generated once per process (never a committed hash). */
    private static function dummyHash(): string
    {
        return self::$dummyHash ??= password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
    }
}
