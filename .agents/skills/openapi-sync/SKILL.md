---
name: openapi-sync
description: Update docs/openapi.json from the authoritative endpoint specs in docs/specs/api-*.md after an API change, or audit the whole description against them. Use when an endpoint is added, renamed or removed in src/Api/routes.php, when an api-*.md spec changes (request body, response, status or error codes), when the user asks to update, regenerate, sync or check the OpenAPI description, or when a feature's diff touches the API. Specs first, then the description; mismatches between a spec and the code are recorded, never resolved silently.
---

# OpenAPI Sync

Keep `docs/openapi.json` (OpenAPI 3.1, JSON, documentation only, not served) in step with the endpoint specs. `CONSTRAINTS.md` requires it in the same change as any API change, but `tests/api/openapi_test.php` only enforces the path set and the structure, so this skill covers the contents.

## Source Of Truth

- **Authoritative:** the endpoint specs `docs/specs/api-*.md` (their "Contract" section plus any dated amendment or change section, which supersedes the text above it). `docs/specs/api-post-json-router.md` defines the shared error envelope and router errors; `docs/specs/api-token-guard.md` the Bearer token and 401.
- **Derived:** `docs/openapi.json`. Never edit it to say something its spec does not say.
- **Spec first.** If the code changed and its spec did not, stop and report it: the spec must be updated first (by the feature that changed the code, or with the user's decision). Do not document behaviour that exists only in code.
- **Mismatch between a spec and the code or its tests:** describe what the spec says, and record the mismatch in `docs/risks-and-open-questions.md` (endpoint, what the spec says, what the code does, `file:line`) for the user to decide.

## Modes

- **Update** (default): after a change. Find what changed with `git diff` against the base branch (`git diff <base>... -- docs/specs/api-*.md src/Api/routes.php`) and the uncommitted diff; update only the affected operations and components.
- **Audit:** when asked to check the whole description. Compare every `docs/specs/api-*.md` with its operation (request body, success response and example, every documented status and error code) and report each difference; fix the description where the spec is clear.

## Steps

1. Confirm the route list: `php -r 'require "src/bootstrap.php"; echo implode("\n", array_keys(require "src/Api/routes.php")), "\n";'` (requiring `routes.php` loads no config and opens no connection).
2. For each affected endpoint, read its spec and update the operation in `docs/openapi.json`:
   - path `/<route-key>`, one `post` operation, `operationId` = route key, a tag from the existing set (`auth`, `catalogs`, `work-orders`, `ai-prefill`);
   - request body exactly as the spec defines it (required keys, types, limits, enums as codes); omit `requestBody` when the spec says the body is ignored, and say so in the description;
   - `200` schema and an example taken from the spec;
   - every error the spec documents, each referencing `#/components/schemas/Error`; reuse the shared responses (`BadRequest`, `MethodNotAllowed`, `Unauthenticated`, `InternalError`, `WorkOrderNotFound`) where they apply;
   - `security: [{"bearerAuth": []}]` and a `401` on every operation except `/login`, which has `security: []`.
3. Reuse or extend components instead of inlining repeated shapes. Extend with `allOf` (as `WorkOrderListItem` and `WorkOrderView` do) rather than changing a schema other operations rely on.
4. Rules for every edit:
   - nullable values use JSON Schema type arrays or `oneOf` with `{"type": "null"}`, never `nullable`;
   - descriptions in English; Spanish only where the API returns Spanish text (messages, names), exactly as the spec shows it;
   - examples use obvious placeholders for tokens and never contain real tokens, passwords or keys;
   - keep `openapi` 3.1.x, the two absolute `servers` and the `info` block unless the change is about them.
5. Keep the file format: 2-space indentation, LF, a final newline. For small edits use the Edit tool. For structural edits, decode, change and re-encode with `scripts/openapi_format.php` (in this skill folder), which writes the canonical format: `php .agents/skills/openapi-sync/scripts/openapi_format.php docs/openapi.json` re-encodes in place and must leave an unchanged file byte-identical.
6. If a route was added, renamed or removed, update the path set; the sync test fails until it matches.
7. Verify: `php tests/run.php openapi` (connection-free), then `./init.sh`. In a feature worktree (`db.name` is an `hm_*` database) the live DB tests re-apply the schema and wipe that database: re-seed it afterwards if someone is using it in the browser. In the base checkout (`hotel_maintenance`) they skip.
8. Report: the operations and components changed, the spec sections they came from, any mismatch recorded, and anything the spec leaves unclear (ask, do not guess).

## Do Not

- Serve the file, add a viewer or add any dependency (no YAML, no Composer or npm packages, no external linter in the gate).
- Change specs, handlers or tests to make them agree with the description.
- Rewrite unrelated operations or reorder the file.
