<?php
// TEST-ONLY API front controller (feature api-token-guard). Served only by `php -S -t
// tests/fixtures/token-guard-docroot` from tests and manual smokes; never under public/ and never
// served by Apache. Mirrors public/api/index.php: the real route table plus the protected
// `guard-probe` endpoint, which echoes the token's technician.

declare(strict_types=1);

require_once __DIR__ . '/../../../../src/bootstrap.php';

use App\Api\ApiError;
use App\Api\Request;
use App\Api\Response;
use App\Api\Router;
use App\Auth\ProtectedEndpoint;

try {
    $routes = require APP_ROOT . '/src/Api/routes.php';
    $routes['guard-probe'] = ProtectedEndpoint::fromDefaultConfig(
        static fn (Request $request): array => ['user' => $request->requireUser()->toArray()]
    );
    $router = new Router($routes);
    $response = $router->dispatch(
        (string) ($_SERVER['REQUEST_METHOD'] ?? ''),
        $_SERVER,
        (string) file_get_contents('php://input')
    );
} catch (Throwable $e) {
    error_log(sprintf(
        'API bootstrap: %s: %s at %s:%d',
        get_class($e),
        str_replace(["\r", "\n"], ' ', $e->getMessage()),
        $e->getFile(),
        $e->getLine()
    ));
    $response = Response::error(ApiError::internal());
}

$response->send();
