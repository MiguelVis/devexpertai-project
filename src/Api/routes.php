<?php
// API route table: endpoint name => handler. The only place endpoints are registered.
//
// Register an endpoint (name must match ^[a-z0-9]+(-[a-z0-9]+)*$). Every endpoint except 'login'
// MUST be wrapped in App\Auth\ProtectedEndpoint (api-token-guard; enforced by
// tests/api/token_guard_test.php):
//
//     'get-locations' => ProtectedEndpoint::fromDefaultConfig(
//         static fn (Request $request): array => ['locations' => [...]]
//     ),
//
// The wrapper answers 401 UNAUTHENTICATED without a live `Authorization: Bearer <token>` and
// otherwise calls the handler with the token's technician: take the acting user only from
// $request->requireUser(), never from the body.
// Handlers return an associative array (sent as a JSON object; lists go under a named key) and
// signal expected failures by throwing App\Api\ApiError. They never echo, send headers or exit.
// Requiring this file must not load config or connect: handlers load config lazily when called.
// Test-only endpoints live in tests/fixtures/, never here.

declare(strict_types=1);

use App\Api\Request;
use App\Auth\LoginHandler;
use App\Auth\ProtectedEndpoint;
use App\Config;

return [
    // POST api/login: username + password -> token (docs/specs/api-login.md). No token required.
    'login' => static fn (Request $request): array => LoginHandler::fromConfig(Config::loadDefault())($request),
];
