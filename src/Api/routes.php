<?php
// API route table: endpoint name => handler. The only place endpoints are registered.
//
// Register an endpoint (name must match ^[a-z0-9]+(-[a-z0-9]+)*$):
//
//     'get-locations' => static fn (App\Api\Request $request): array => ['locations' => [...]],
//
// Handlers return an associative array (sent as a JSON object; lists go under a named key) and
// signal expected failures by throwing App\Api\ApiError. They never echo, send headers or exit.
// Requiring this file must not load config or connect: handlers load config lazily when called.
// Every endpoint except 'login' must require a valid token (api-token-guard).

declare(strict_types=1);

use App\Api\Request;
use App\Auth\LoginHandler;
use App\Config;

return [
    // POST api/login: username + password -> token (docs/specs/api-login.md). No token required.
    'login' => static fn (Request $request): array => LoginHandler::fromConfig(Config::loadDefault())($request),
];
