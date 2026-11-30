<?php
// Extracts the endpoint name from a $_SERVER-like array, independent of the serving mode:
// php -S (base /api) or the XAMPP Alias (base /devexpertai/api), with or without rewrites
// (clean /api/<endpoint> or PATH_INFO /api/index.php/<endpoint>).

declare(strict_types=1);

namespace App\Api;

final class EndpointResolver
{
    public const NAME_PATTERN = '/^[a-z0-9]+(-[a-z0-9]+)*$/D';

    /**
     * Returns the endpoint name, '' for the API base itself, or null when the path is not
     * a valid endpoint path.
     *
     * @param array<string, mixed> $server
     */
    public static function resolve(array $server): ?string
    {
        $uri = $server['REQUEST_URI'] ?? null;
        $script = $server['SCRIPT_NAME'] ?? null;
        if (!is_string($uri) || !is_string($script) || !str_ends_with($script, '/index.php')) {
            return null;
        }

        $queryAt = strpos($uri, '?');
        $path = $queryAt === false ? $uri : substr($uri, 0, $queryAt);
        $base = substr($script, 0, -strlen('/index.php'));

        if ($path === $base || $path === $base . '/' || $path === $base . '/index.php') {
            return '';
        }
        if (str_starts_with($path, $base . '/index.php/')) {
            $rest = substr($path, strlen($base . '/index.php/'));
        } elseif (str_starts_with($path, $base . '/')) {
            $rest = substr($path, strlen($base . '/'));
        } else {
            return null;
        }

        if ($rest === '') {
            return '';
        }
        return preg_match(self::NAME_PATTERN, $rest) === 1 ? $rest : null;
    }
}
