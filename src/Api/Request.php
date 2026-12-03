<?php
// Immutable view of one API request, passed to handlers.

declare(strict_types=1);

namespace App\Api;

use App\Auth\AuthenticatedUser;
use LogicException;

final class Request
{
    /**
     * @param array<string, mixed>  $body    decoded JSON object (empty body = [])
     * @param array<string, string> $headers lower-case header name => value
     * @param AuthenticatedUser|null $user   the token's technician, set by App\Auth\ProtectedEndpoint
     */
    public function __construct(
        public readonly string $method,
        public readonly string $endpoint,
        public readonly array $body,
        public readonly array $headers,
        public readonly ?AuthenticatedUser $user = null
    ) {
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /** A copy of this request carrying $user (the original is unchanged). */
    public function withUser(AuthenticatedUser $user): self
    {
        return new self($this->method, $this->endpoint, $this->body, $this->headers, $user);
    }

    /**
     * The authenticated technician. Protected handlers take the acting user only from here.
     *
     * @throws LogicException when the handler was not wrapped in App\Auth\ProtectedEndpoint (500)
     */
    public function requireUser(): AuthenticatedUser
    {
        if ($this->user === null) {
            throw new LogicException('Request has no authenticated user; wrap the handler in ProtectedEndpoint.');
        }
        return $this->user;
    }

    /**
     * Builds the lower-case header map from a $_SERVER-like array (HTTP_*, CONTENT_TYPE, CONTENT_LENGTH).
     * Apache may expose Authorization only as REDIRECT_HTTP_AUTHORIZATION after a rewrite
     * (public/api/.htaccess); it is used when HTTP_AUTHORIZATION is absent.
     *
     * @param array<string, mixed> $server
     * @return array<string, string>
     */
    public static function headersFromServer(array $server): array
    {
        $headers = [];
        foreach ($server as $key => $value) {
            if (!is_string($key) || !is_scalar($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $name = substr($key, 5);
            } elseif ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                $name = $key;
            } else {
                continue;
            }
            $headers[strtolower(str_replace('_', '-', $name))] = (string) $value;
        }
        $redirected = $server['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
        if (!isset($headers['authorization']) && is_scalar($redirected)) {
            $headers['authorization'] = (string) $redirected;
        }
        return $headers;
    }
}
