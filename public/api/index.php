<?php
// API front controller. All logic lives in App\Api\Router; endpoints are registered in src/Api/routes.php.

declare(strict_types=1);

require_once __DIR__ . '/../../src/bootstrap.php';

use App\Api\ApiError;
use App\Api\Response;
use App\Api\Router;

try {
    $router = new Router(require APP_ROOT . '/src/Api/routes.php');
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
