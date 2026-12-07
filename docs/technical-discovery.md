# Technical Discovery

## Product Surface

Mobile-first web app. Home after login is the dashboard (`get-work-orders-summary`: counts by status, open work orders by priority). Collapsible side menu: dashboard, work order list, new work order (manual), new work order with AI, logout. A floating AI button on the work order list screen (only there) opens AI Prefill.

## Candidate Stack

| Layer | Choice |
| --- | --- |
| Frontend | HTML5, CSS3, W3.CSS, plain JavaScript only where strictly needed. No other dependencies. |
| Backend | PHP 8, no frameworks or libraries. Four modules: API, read tools, AI connector, MCP server. |
| Data | MySQL / MariaDB (XAMPP) |
| Runtime | Local Windows + XAMPP (Apache + PHP + MariaDB) |

## Data and Storage

Tables for users, auth tokens, work orders, status history, typologies L1/L2/L3, locations, location types, the status and priority lookup tables (`statuses`, `priorities`; their fixed rows are inserted by `db/schema.sql`, not by the seed), plus an AI Prefill log (see Observability). They are defined in `db/schema.sql` (drop-and-create, see `ARCHITECTURE.md` Database); `auth_tokens` stores only the hex SHA-256 of each token, never the raw token, and logout deletes the row. Seed data: a realistic set of locations, the typology tree with default priorities, and the technicians (no service account, [ADR 0002](adr/0002-in-process-read-tools-shared-with-mcp.md)), loaded by `php db/seed.php`, which applies `db/seed.sql` and stores each technician's `password_hash()` from `config/config.php` `seed.technician_passwords`.

## Integrations

### AI Prefill flow

The PHP backend runs the agent loop; see [ADR 0001](adr/0001-php-backend-runs-agent-loop.md) and [ADR 0002](adr/0002-in-process-read-tools-shared-with-mcp.md).

1. `POST /get-work-order-inference` receives the description and the caller's token.
2. The AI connector takes the read tool definitions from `ToolRegistry` (`src/Tools/`).
3. It calls the LLM provider (Anthropic Messages format) with the description, the creator's identity (to resolve "asígnamelo"), the read tools, and an instruction to return a fixed JSON result.
4. It runs each tool call in-process with `ToolRegistry::call()` and sends the results back until the model returns its final answer, with a cap on iterations. No subprocess and no MCP client are involved.
   Steps 2-4 are implemented by `App\Prefill\PrefillAgent` (feature `ai-agent-loop`): only `ToolRegistry::prefillTools()` are offered, the fixed system prompt is `PrefillPrompt::SYSTEM`, caps are 6 requests and 12 tool calls (constructor arguments, not config), and every outcome (a `PrefillResult` or a `PrefillException` of kind `iteration_limit`, `tool_call_limit`, `unusable_output` or `llm`) carries a `PrefillTrace` for the AI Prefill log. Contract in `ARCHITECTURE.md`, "AI Prefill Agent Loop".
5. The backend validates every returned ID against the database, blanks invalid or inconsistent fields, records a prefill note for each one in the AI Prefill log, and returns only the valid fields to the frontend (the UI shows no notes).
   Step 5 is implemented by `App\AiPrefill` (feature `api-work-order-inference`): `WorkOrderInferenceHandler` (the endpoint), `PrefillValidator` (strict top-down L1 → L2 → L3 check, priority from the L3 default), `PrefillLog` (one `ai_prefill_log` row per run, failures included). Provider failures are 503 `AI_PREFILL_UNAVAILABLE`, cap and output failures 502 `AI_PREFILL_FAILED`. Contract in `ARCHITECTURE.md`, "Work order inference".

### LLM providers

- One provider interface with one implementation: the **Anthropic Messages adapter** (`App\Llm\LlmProvider`, `App\Llm\AnthropicMessagesProvider`, feature `ai-messages-adapter`). Each provider is configured in `llm.providers.<name>` with `base_url` (https), `api_key`, `model`, `auth` (`x-api-key` for Anthropic, `bearer` for DevExpert; required, no default), `max_tokens` (default 1024) and `timeout_seconds` (default 60); `llm.default_provider` selects one. Details in `ARCHITECTURE.md`, "LLM Providers".
- Priority configurations: the Anthropic API (Claude models), and DevExpert inference (`https://inference.devexpert.io/v1/messages`, model alias `chat`, bearer key). Tool calling on DevExpert was measured in `spike-llm-tool-calling` (works, with caveats such as unrequested `thinking` blocks and `call_...` tool ids): see "Spike findings: LLM tool calling" in `docs/risks-and-open-questions.md`.
- An OpenAI-compatible adapter can be added later behind the same interface.

### Read tools and MCP server

See [ADR 0002](adr/0002-in-process-read-tools-shared-with-mcp.md).

- **Read tools** (`src/Tools/`, `ToolRegistry`): `list_locations`, `list_typologies` (level, optional parent id; without it, every item of that level with its L1/L2 names) and `list_assignable_users`. They read the database through the same read-only query classes as the catalog endpoints and return an explicit list of fields (never password hashes, usernames or tokens). Every result passes through `ToolRegistry::call()`, the one place for a future anonymization filter.
- **Work-order read tools** (ADR 0002 amendment, 2026-12-03): `list_work_orders` (all filters optional and combined with AND: status, priority, open only, location, location type as the integer `location_type_id`, L1/L2/L3 typology, assignee, creator, created from/to; newest first; `limit`/`offset` with `total`/`has_more`) and `get_work_order` (one order with its status history), reusing the read-only work-order query class of `get-work-orders` / `get-work-order`; plus `list_location_types` (no input; id and name of every location type, the values for `location_type_id`; repair 2026-12-06), reusing the query of `get-location-types`. They return descriptions as is and are offered to **MCP clients only**, not to AI Prefill: each `ToolRegistry` tool declares whether prefill gets it.
- **Read-only:** no create, modify or delete tool (user decision 2026-12-01).
- **MCP server:** the protocol in `src/Mcp/Server.php` (no I/O) and the stdio transport `mcp/server.php` (newline-delimited JSON-RPC; STDOUT carries only JSON-RPC, logs go to STDERR). It answers `initialize` (protocol version negotiation), `notifications/initialized`, `ping`, `tools/list` and `tools/call`, serving the same `ToolRegistry`. It is for MCP clients such as Claude Code and Claude Desktop; the app does not use it.
- **No service account and no MCP key:** the server reads the database directly, and whoever can start it can read `config/config.php` anyway. An HTTP transport later is one more entry file plus real authentication.

## Authentication and Authorization

- `POST /login` checks the username and password (`password_hash` / `password_verify`) and returns a random token stored server-side with an expiry. Every other endpoint requires the token. All endpoints are POST.
- Implemented by `api-login` (`App\Auth\LoginHandler`): the token is 64 hex chars, stored only as its SHA-256 in `auth_tokens.token_hash`; it lives `auth.token_ttl_hours` (default 8) with no refresh; `created_at` / `expires_at` are UTC (`UTC_TIMESTAMP()`), and the response is `{"token","expires_at":"...Z","user":{"id","first_name","last_names"}}`. Bad credentials of any kind get one identical 401 `INVALID_CREDENTIALS`. Contract details in `ARCHITECTURE.md` API.
- Implemented by `api-token-guard` (`App\Auth\ProtectedEndpoint` + `App\Auth\TokenGuard`): every endpoint except `login` reads the token only from the `Authorization: Bearer <token>` header and accepts it while `expires_at > UTC_TIMESTAMP()`, looked up by its SHA-256. Missing, malformed, unknown and expired tokens all get one identical 401 `UNAUTHENTICATED` (`Tu sesión no es válida o ha caducado. Vuelve a iniciar sesión.`); the handler gets the token's technician via `Request::requireUser()`. Contract in `ARCHITECTURE.md` API (Token guard).
- `POST /logout` revokes the token. Expired tokens are rejected.
- Routing, the POST-only rule and the single JSON error shape `{"error":{"code","message"[,"fields"]}}` are implemented once in `App\Api\Router` (feature `api-post-json-router`); endpoints are URLs `api/<endpoint>` registered in `src/Api/routes.php`. See `ARCHITECTURE.md` API for codes, statuses and check order.
- There is one role: any valid user token can call every endpoint. Per-endpoint permissions are deferred.

## Deployment and Operations

Local only: Windows + XAMPP. LLM API keys, the DB credentials and the technicians' local passwords live in a configuration file kept out of git (`config/config.php`, copied from the committed `config/config.example.php`). The database is accessed through a dedicated MariaDB user `hm_app` limited to `hotel_maintenance` and `hm_%` databases, never `root`; its mysql client login lives in the git-ignored `config/mysql.cnf` (from `config/mysql.cnf.example`). Hosting, PWA and an HTTP MCP transport are deferred decisions.

Serving (decided in `bootstrap-project-skeleton`, see `ARCHITECTURE.md`): only `public/` is the web root. Dev and automated checks use `php -S 127.0.0.1:8080 -t public`; XAMPP Apache serves the same folder at `http://localhost/devexpertai/` through an `Alias` snippet (`config/apache.conf.example`, copied to the git-ignored `config/apache.conf` and included from `httpd-vhosts.conf`). The frontend uses relative URLs only.

## Testing and Verification

- Plain PHP test scripts for lifecycle rules, ID validation and auth, run by `php tests/run.php` (decided; PHPUnit not approved). Test files are `tests/**/*_test.php` returning `array<string, callable>` and use `tests/lib/assert.php`, not `assert()`. `./init.sh` runs a PHP syntax check plus the runner.
- An evaluation script (`eval/run.php`, feature `ai-evaluation-set`) that runs the 20 sample descriptions of `eval/samples.json` through the same inference path as the endpoint (in-process, one provider per run) and reports field accuracy, invalid IDs and latency; see ARCHITECTURE.md, Evaluation.
- A manual end-to-end check of the MVP slice on a mobile viewport.

## Observability

- **AI Prefill log:** each AI Prefill records the timestamp, user, provider/model, description, tool calls made, final raw output, validated result, latency and token usage if provided. Needed to debug wrong prefills and to run the evaluation.
- **Error log:** API errors go to the PHP error log with request context (never passwords or keys).

## Constraints

- No dependencies beyond W3.CSS and the vendored Material Symbols and Source Sans 3 fonts (approved 2026-11-27): the HTTP client (cURL extension), the JSON-RPC and MCP handling, and routing are all hand-written.
- The app never starts a subprocess ([ADR 0002](adr/0002-in-process-read-tools-shared-with-mcp.md)). Tests that start `mcp/server.php` follow the `proc_open` rules proven on the CLI by `spike-stdio-subprocess-windows` (socket descriptors, deadlines, terminate in `finally`); see "Spike findings: stdio subprocess on Windows" in `docs/risks-and-open-questions.md`.
- DevExpert keys expire and have a weekly quota, so evaluation runs consume that quota.
