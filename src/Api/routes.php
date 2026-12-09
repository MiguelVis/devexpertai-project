<?php
// API route table: endpoint name => handler. The only place endpoints are registered.
//
// Register an endpoint (name must match ^[a-z0-9]+(-[a-z0-9]+)*$). Every endpoint except 'login'
// MUST be wrapped in App\Auth\ProtectedEndpoint (api-token-guard; enforced by
// tests/api/token_guard_test.php), as the catalog endpoints below are.
//
// The wrapper answers 401 UNAUTHENTICATED without a live `Authorization: Bearer <token>` and
// otherwise calls the handler with the token's technician: take the acting user only from
// $request->requireUser(), never from the body.
// Handlers return an associative array (sent as a JSON object; lists go under a named key) and
// signal expected failures by throwing App\Api\ApiError. They never echo, send headers or exit.
// Catalog and work-order read queries live in read-only classes under src/Catalog/ (ADR 0002), shared with the read tools.
// Work-order writes live only in src/WorkOrder/, never in src/Catalog/, src/Tools/ or src/Mcp/.
// Requiring this file must not load config or connect: handlers load config lazily when called.
// Test-only endpoints live in tests/fixtures/, never here.

declare(strict_types=1);

use App\AiPrefill\WorkOrderInferenceHandler;
use App\Api\ApiError;
use App\Api\BodyField;
use App\Api\Request;
use App\Auth\LoginHandler;
use App\Auth\LogoutHandler;
use App\Auth\ProtectedEndpoint;
use App\Catalog\LocationCatalog;
use App\Catalog\PriorityCatalog;
use App\Catalog\TypologyCatalog;
use App\Catalog\UserCatalog;
use App\Catalog\WorkOrderCatalog;
use App\Config;
use App\WorkOrder\CreateWorkOrderHandler;
use App\WorkOrder\UpdateWorkOrderHandler;
use App\WorkOrder\WorkOrderEditHints;

return [
    // POST api/login: username + password -> token (docs/specs/api-login.md). No token required.
    'login' => static fn (Request $request): array => LoginHandler::fromConfig(Config::loadDefault())($request),

    // POST api/get-location-types: every location type, by id (docs/specs/api-location-catalog.md). Body ignored.
    'get-location-types' => ProtectedEndpoint::fromDefaultConfig(
        static fn (Request $request): array => ['location_types' => LocationCatalog::fromConfig(Config::loadDefault())->locationTypes()]
    ),

    // POST api/get-locations: every location with its type, by id (docs/specs/api-location-catalog.md). Body ignored.
    'get-locations' => ProtectedEndpoint::fromDefaultConfig(
        static fn (Request $request): array => ['locations' => LocationCatalog::fromConfig(Config::loadDefault())->locations()]
    ),

    // POST api/get-level-1-typologies: every L1 typology, by id (docs/specs/api-typology-catalog.md). Body ignored.
    'get-level-1-typologies' => ProtectedEndpoint::fromDefaultConfig(
        static fn (Request $request): array => ['level1_typologies' => TypologyCatalog::fromConfig(Config::loadDefault())->level1Typologies()]
    ),

    // POST api/get-level-2-typologies: L2 children of {"level1_typology_id": <int >= 1>}, by id.
    // A malformed id is a 422 before config is loaded; an unknown parent gives [].
    'get-level-2-typologies' => ProtectedEndpoint::fromDefaultConfig(
        static function (Request $request): array {
            $id = BodyField::positiveId($request->body, 'level1_typology_id', 'Indica una tipología 1 válida.');
            return ['level2_typologies' => TypologyCatalog::fromConfig(Config::loadDefault())->level2Typologies($id)];
        }
    ),

    // POST api/get-level-3-typologies: L3 children of {"level2_typology_id": <int >= 1>} with their
    // default priority {code, name}, by id. Same id rule as get-level-2-typologies.
    'get-level-3-typologies' => ProtectedEndpoint::fromDefaultConfig(
        static function (Request $request): array {
            $id = BodyField::positiveId($request->body, 'level2_typology_id', 'Indica una tipología 2 válida.');
            return ['level3_typologies' => TypologyCatalog::fromConfig(Config::loadDefault())->level3Typologies($id)];
        }
    ),

    // POST api/get-users: every user as a possible assignee {id, first_name, last_names}, by id (docs/specs/api-get-users.md). Body ignored.
    'get-users' => ProtectedEndpoint::fromDefaultConfig(
        static fn (Request $request): array => ['users' => UserCatalog::fromConfig(Config::loadDefault())->assignableUsers()]
    ),

    // POST api/create-work-order: saves a work order (creator = token user) and its first status history
    // entry in one transaction (docs/specs/api-create-work-order.md). Shape 422s come before the handler connects.
    'create-work-order' => ProtectedEndpoint::fromDefaultConfig(
        static fn (Request $request): array => CreateWorkOrderHandler::fromConfig(Config::loadDefault())($request)
    ),

    // POST api/get-work-orders: every work order, newest first (docs/specs/api-get-work-orders.md). Body ignored.
    // Each status also carries is_closed (WorkOrderEditHints, docs/specs/ui-edit-work-order.md); the catalog
    // and the read tools do not.
    'get-work-orders' => ProtectedEndpoint::fromDefaultConfig(
        static function (Request $request): array {
            $config = Config::loadDefault();
            return ['work_orders' => WorkOrderEditHints::fromConfig($config)->forList(WorkOrderCatalog::fromConfig($config)->workOrders())];
        }
    ),

    // POST api/get-work-order-inference: AI Prefill for {"description"} -> validated {"prefill"} (creator = token user);
    // one AI Prefill log row per run, prefill notes only in the log (docs/specs/api-work-order-inference.md).
    'get-work-order-inference' => ProtectedEndpoint::fromDefaultConfig(
        static fn (Request $request): array => WorkOrderInferenceHandler::fromConfig(Config::loadDefault())($request)
    ),
    // POST api/get-work-order: {"id": <int >= 1>} -> that work order with its status history, oldest
    // first (docs/specs/api-get-work-order.md). Malformed id: 422 VALIDATION_ERROR before config is
    // loaded. Unknown id: 404 WORK_ORDER_NOT_FOUND. The status also carries is_closed and the order a final
    // lifecycle key (null when closed) from WorkOrderEditHints (docs/specs/ui-edit-work-order.md).
    'get-work-order' => ProtectedEndpoint::fromDefaultConfig(
        static function (Request $request): array {
            $id = BodyField::positiveId($request->body, 'id', 'Indica un parte de trabajo válido.');
            $config = Config::loadDefault();
            $workOrder = WorkOrderCatalog::fromConfig($config)->workOrder($id);
            if ($workOrder === null) {
                throw new ApiError(404, 'WORK_ORDER_NOT_FOUND', 'Parte de trabajo no encontrado.');
            }
            return ['work_order' => WorkOrderEditHints::fromConfig($config)->forDetail($workOrder)];
        }
    ),

    // POST api/get-work-orders-summary: work orders per status (all five) and open work orders per
    // priority (HIGH, MEDIUM, LOW), zeros included (docs/specs/api-get-work-orders-summary.md). Body ignored.
    'get-work-orders-summary' => ProtectedEndpoint::fromDefaultConfig(
        static fn (Request $request): array => WorkOrderCatalog::fromConfig(Config::loadDefault())->summary()
    ),

    // POST api/update-work-order: PATCH-style change of location, L3, priority, assignee and status (code)
    // following the guided lifecycle; closed orders are rejected, each status change writes a history entry
    // in the same transaction (docs/specs/api-update-work-order.md). Shape 422s come before the handler connects.
    'update-work-order' => ProtectedEndpoint::fromDefaultConfig(
        static fn (Request $request): array => UpdateWorkOrderHandler::fromConfig(Config::loadDefault())($request)
    ),

    // POST api/get-priorities: every priority {code, name}, most urgent first (docs/specs/api-get-priorities.md). Body ignored.
    'get-priorities' => ProtectedEndpoint::fromDefaultConfig(
        static fn (Request $request): array => ['priorities' => PriorityCatalog::fromConfig(Config::loadDefault())->priorities()]
    ),

    // POST api/logout: revokes (deletes) the token of this request; body ignored; the same token then gets 401
    // (docs/specs/api-logout.md).
    'logout' => ProtectedEndpoint::fromDefaultConfig(
        static fn (Request $request): array => LogoutHandler::fromConfig(Config::loadDefault())($request)
    ),
];
