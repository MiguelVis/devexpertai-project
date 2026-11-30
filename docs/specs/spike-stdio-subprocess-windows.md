# Feature Implementation Spec: Spike: PHP drives a stdio child process on XAMPP Windows

## Source Feature

- `id`: spike-stdio-subprocess-windows
- `area`: mcp
- `depends_on`: bootstrap-project-skeleton (accepted)
- `status`: not_started (at planning time)
- `source`: `feature_list.json`

## Goal

Prove, on this machine's XAMPP PHP (8.2.0 ZTS x64, CLI), that a PHP parent can start a PHP child with the array form of `proc_open`, exchange newline-delimited JSON (NDJSON) messages over the child's stdin/stdout with a per-read timeout, and stop it with no orphan `php.exe`, both on a clean shutdown and when the child hangs or dies. Record the findings (what works, what does not, the recommended transport and read strategy) in `docs/risks-and-open-questions.md`, so `mcp-server-handshake` and `ai-agent-loop` can build the real MCP client without rediscovering Windows pipe behavior.

This is a spike: the scripts are throwaway evidence, kept in `spikes/` with a test that keeps the finding reproducible from `./init.sh`.

## Non-Goals

- No MCP protocol: no JSON-RPC `initialize`, `tools/list`, `tools/call`, no `mcp/server.php`, no API key check (`mcp-server-handshake`).
- No production client class in `src/` and no AI connector code (`ai-agent-loop` writes the real client, using these findings).
- No API calls, database access, LLM calls, UI or Apache changes. No web-served file (nothing under `public/`).
- No new dependencies, no changes to `init.sh`, `tests/run.php`, `tests/lib/*`.
- No running under Apache mod_php (see Open Questions); the spike runs on the XAMPP PHP CLI.

## Job Story

When I build the MCP client that the AI connector uses on XAMPP Windows,
I want proven code patterns and measured facts about `proc_open` pipes, blocking reads, timeouts and process cleanup,
so I can write the client once without hangs or orphaned `php.exe` processes.

## Users And Permissions

- Developer/agent only: runs `php spikes/stdio-subprocess/run.php` and `php tests/run.php stdio`. No end users, roles or tokens.

## Acceptance Scenarios

### Scenario 1: Three request/response pairs and a clean exit (both transports)
Given the XAMPP PHP CLI
When `php spikes/stdio-subprocess/run.php --transport=pipe` runs (and again with `--transport=socket`)
Then it prints the child PID, three request lines and three matching response lines (`id` 1, 2, 3 echoed back, Spanish text such as `"ñandú en la 214"` round-tripped byte-identical, no `\r` in any response), closes the child's stdin, the child exits by itself with exit code 0, a final line reports `child <pid> gone: yes` (checked with `tasklist`), and the script exits 0.

### Scenario 2: A hung child is timed out and killed
Given a child that receives a `sleep` request and stops answering
When the parent waits for that response with a 1 s read timeout
Then the read fails with a timeout error after about 1 s (not blocking forever), the parent terminates the child, and its PID is no longer listed by `tasklist`.

### Scenario 3: A child that dies is detected
Given a child that receives an `exit` request and exits with code 3 without answering
When the parent waits for the response
Then the parent reports EOF / child exited (not a hang, not a timeout beyond the limit), `proc_close` returns 3, and the PID is gone.

### Scenario 4: Large messages do not deadlock
Given a request of at least 256 KiB and a response of at least 256 KiB (larger than any Windows pipe buffer)
When they are exchanged
Then the full response line arrives intact (length and content checked) within the timeout.

### Scenario 5: The parent passes an environment variable to the child
Given `proc_open` is called with the parent environment plus `SPIKE_TOKEN=spike-dummy` (dummy value, not a secret)
When the child is asked for it (`env` request)
Then the child reports that the variable is present and equal; this is how `mcp-server-handshake` will pass the MCP API key.

### Scenario 6: Gate coverage
Given the repo
When `./init.sh` runs
Then the new syntax-checked files pass and `tests/spikes/stdio_subprocess_test.php` runs scenarios 1-5 for both transports, all PASS, and no `php.exe` started by the tests is left running.

## Repository Research

### Files Inspected

- `AGENTS.md`, `CONSTRAINTS.md` (array-form `proc_open` rule), `ARCHITECTURE.md` (layout, `mcp/` reserved, verification), `PROGRESS.md`, `feature_list.json`.
- `docs/technical-discovery.md` (MCP server: stdio JSON-RPC, key via environment variable), `docs/adr/0001-php-backend-runs-agent-loop.md`, `docs/risks-and-open-questions.md` (Risks: stdio subprocess on Windows; Research Task 2).
- `init.sh` (lints every `*.php` outside `.git/.agents/.claude`, then `php tests/run.php`), `tests/run.php` (requires every `tests/lib/*.php`; files `tests/**/*_test.php` return `array<string, callable>`; filter by path or name), `tests/lib/assert.php`, `tests/lib/dev_server.php` (existing array-form `proc_open` + `proc_terminate`/`proc_close` pattern), `tests/bootstrap/serving_test.php`.
- `config/config.php` exists in this worktree with `db.name = hm_spike_stdio_subprocess_windows`; that database exists (checked read-only with `SHOW DATABASES`). The spike does not need it, but `./init.sh` runs the live DB tests against it.

### Environment Probes (planner, scratch scripts outside the repo, 2026-11-30)

Parent and child were both `PHP_BINARY` (`C:\xampp\php\php.exe`), array-form `proc_open`, stderr to `NUL`:

- **Pipes (`['pipe','r'|'w']`)**: 3 NDJSON round-trips worked (~30 ms each); a 200 KB request line was written and answered fine. `stream_select` on the stdout pipe returned **1 (readable) before anything was written** and returned 1 immediately for a hung child: it cannot be used for readiness or timeouts. `stream_set_blocking($pipe, false)` **returned false** and a following `fgets` **blocked ~60 s** until the outer `timeout` killed the run. `fstat($pipe)['size']` returned the number of bytes waiting (0 before the response, 33 after it, 0 after reading), so it works as a poll for available bytes.
- **Socket descriptors (`['socket']`, PHP >= 8.0)**: the child read `STDIN` / wrote `STDOUT` unchanged; `stream_select` returned 0 before writing, 1 when the response arrived and 0 after a 1.0 s timeout on a hung child; `stream_set_blocking(false)` returned true.
- `proc_terminate` on a sleeping child returned true and `tasklist /FI "PID eq <pid>"` no longer listed it; `proc_close` then returned 255. When the parent itself was killed, the child (blocked on `fgets(STDIN)`) got EOF and exited: no orphan.
- `tasklist` output is localized (Spanish "INFORMACIÓN: no hay tareas..."), so tests must not match its message text.

These are planner observations; the implementer must re-measure them in the spike and record the spike's own results.

### Existing Patterns To Follow

- Array-form `proc_open([PHP_BINARY, ...])` and always terminate in `finally` (`CONSTRAINTS.md`, `tests/lib/dev_server.php`).
- Plain PHP tests with `tests/lib/assert.php` helpers, never `assert()`.
- `declare(strict_types=1);`, English code and docs.

### Current Gaps

- No `spikes/` directory and no stdio client code exist. `mcp/` is reserved and stays empty.

## Technical Approach

Files in `spikes/stdio-subprocess/` (new top-level folder for throwaway spikes, outside `public/`):

1. **`child.php`** (echo server): reads `STDIN` line by line with `fgets`; for each line decodes JSON `{"id":..,"method":..,"params":..}` and answers one line to `STDOUT` with `fwrite` + `fflush`. Methods: `echo` (returns `params`), `big` (returns a string of `params.bytes` bytes), `env` (returns whether `getenv(params.name)` is set and its value), `sleep` (sleeps `params.seconds`, then answers), `exit` (exits with `params.code` without answering). Unknown method or invalid JSON: answer `{"id":..,"error":"..."}`. On stdin EOF it exits 0. Writes nothing else to stdout; diagnostics, if any, go to `STDERR`.
2. **`client.php`** (functions only, no side effects when required), namespaced-free functions prefixed `spike_stdio_`:
   - `spike_stdio_start(string $transport, array $extraEnv = []): array` with `$transport` `pipe` or `socket`. Array-form `proc_open([PHP_BINARY, __DIR__ . '/child.php'], ...)`; stdin/stdout as `['pipe','r']`/`['pipe','w']` or `['socket']`/`['socket']`; **stderr to a temporary file** (never an unread pipe, which can fill and deadlock); env = `getenv()` merged with `$extraEnv` (never a bare `$extraEnv`: on Windows a replaced environment loses `SystemRoot` and friends). Returns process, pipes, pid (from `proc_get_status` right away), transport, stderr path, and a read buffer.
   - `spike_stdio_request(array &$child, array $message, float $timeoutSeconds): array` writes one JSON line (`JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR`, loop until all bytes are written) and reads one response line with a deadline:
     - `socket`: `stream_set_blocking(false)`, `stream_select` with the remaining time, `fread` into the buffer until it holds `"\n"`.
     - `pipe`: never `fgets` on an empty pipe; poll `fstat($stdout)['size']` every ~10 ms and `fread` exactly that many bytes into the buffer until it holds `"\n"`; also check `proc_get_status()['running']` while polling so a dead child is reported as EOF, not a timeout.
     - Throws `RuntimeException` with a clear message on timeout (`timeout after N s`) or EOF/child exit (`child exited`). Keeps bytes after the first `"\n"` in the buffer.
   - `spike_stdio_stop(array &$child, float $graceSeconds = 2.0): int` closes stdin, waits up to the grace period for `running === false`, otherwise `proc_terminate`; closes remaining handles; `proc_close`; removes the stderr temp file; returns the exit code (use the `exitcode` captured from the first `proc_get_status` that reports not running, because `proc_close` may return -1 after it was already read). Safe to call twice.
   - `spike_stdio_pid_running(int $pid): bool` runs `tasklist /FI "PID eq <pid>" /FO CSV /NH` (via array-form `proc_open` or `exec`) and returns true only if a CSV row contains `"<pid>"`; independent of the localized message.
3. **`run.php`** (CLI demo, the "throwaway script" of the feature): parses `--transport=pipe|socket` (default `pipe`), starts the child, prints the PID, sends three `echo` requests (one with Spanish text), prints each request and response with its elapsed ms, stops the child, prints exit code and `child <pid> gone: yes|no`, and exits 0 only if all three responses matched and the PID is gone. Wrap everything in `try/finally` so the child is always stopped.

**Test** `tests/spikes/stdio_subprocess_test.php`: `require_once APP_ROOT . '/spikes/stdio-subprocess/client.php'` and, for each transport, one test per scenario 1-5 (each in `try/finally` with `spike_stdio_stop`). Timeouts: 1 s for the hung child (child sleeps 30 s), 5 s otherwise; after every stop assert `spike_stdio_pid_running($pid) === false`. Also one test that runs `run.php` itself as a subprocess (array-form `proc_open`, both transports) and checks exit 0 and the `gone: yes` line. Keep the whole file under ~10 s.

**Findings to record** in `docs/risks-and-open-questions.md` (new "Spike findings: stdio subprocess on Windows" subsection under Resolved, plus the Risks bullet reworded): PHP version; measured `stream_select` and `stream_set_blocking` behavior on pipes; `fstat` size polling; socket descriptors; timings (spawn to first response, per round-trip); large message result; env passing; graceful vs forced stop exit codes; no-orphan evidence; the **recommended transport and read strategy** for the MCP client (planner expectation: socket descriptors, since `stream_select` and timeouts work natively; the spike decides); and that the MCP handshake part of Research Task 2 moves to `mcp-server-handshake`. Also record the mod_php caveat below as an open risk for `ai-agent-loop`.

**Mod_php caveat (record, do not solve):** the connector will run inside Apache mod_php, where `PHP_BINARY` is not `php.exe`. The real client will need a configured CLI path (e.g. a future `mcp.php_binary` config key). The spike only runs on the CLI.

## Expected File Changes

- `spikes/stdio-subprocess/child.php` — create; NDJSON echo child.
- `spikes/stdio-subprocess/client.php` — create; start/request/stop/pid helpers for both transports.
- `spikes/stdio-subprocess/run.php` — create; CLI demo of 3 round-trips.
- `tests/spikes/stdio_subprocess_test.php` — create; automated scenarios 1-6.
- `docs/risks-and-open-questions.md` — modify; findings, recommendation, mod_php risk, Research Task 2 status.
- `ARCHITECTURE.md` — modify; layout gets `spikes/` ("throwaway spike scripts, linted by init.sh, never served or used by app code").
- `CONSTRAINTS.md` — modify; extend the `proc_open` rule with the measured Windows facts (e.g. never block on `fgets`/`stream_select` over a `proc_open` pipe on Windows; read child output with a deadline using the recommended strategy; never leave stderr as an unread pipe; pass `getenv()` merged, not a replaced environment). Word it from the spike's actual results.
- `feature_list.json` — modify only this feature's `status`, `evidence`, `notes`.
- `PROGRESS.md` — append only a `spike-stdio-subprocess-windows` section.

## Visual Design Impact

- UI involved: no. Design source: not applicable. New design artifact: no.

## Durable Documentation Impact

- `ARCHITECTURE.md`: update — new top-level `spikes/` folder in the layout.
- `CONSTRAINTS.md`: update — subprocess I/O rule derived from the measured behavior.
- `AGENTS.md`: not needed — startup path and workflow unchanged.
- `docs/risks-and-open-questions.md`: update — required by the feature notes.
- `docs/technical-discovery.md`: update one sentence in Constraints ("`proc_open` ... has to work on Windows") to point at the spike findings; nothing else.
- `docs/adr/`: not needed — the AI loop design does not change.

## Implementation Plan

1. Write `child.php` and `client.php`; try them by hand with `run.php` on both transports.
2. Add `tests/spikes/stdio_subprocess_test.php`; run `php tests/run.php stdio` until green, then check failure paths (see Verification).
3. Measure and note the findings (timings, select/blocking behavior, exit codes) from the spike output.
4. Update the docs listed above, then `feature_list.json` and `PROGRESS.md`.

## Implementation Tasks

- [ ] `spikes/stdio-subprocess/child.php` with `echo`, `big`, `env`, `sleep`, `exit`.
- [ ] `spikes/stdio-subprocess/client.php` with `spike_stdio_start/request/stop/pid_running`, both transports, deadline reads.
- [ ] `spikes/stdio-subprocess/run.php` CLI demo.
- [ ] `tests/spikes/stdio_subprocess_test.php` covering scenarios 1-5 per transport plus `run.php`.
- [ ] Findings and recommendation in `docs/risks-and-open-questions.md`; `ARCHITECTURE.md`, `CONSTRAINTS.md`, one line in `docs/technical-discovery.md`.
- [ ] Evidence in `feature_list.json` (this entry only) and an appended `PROGRESS.md` section.

## Verification Plan

Environment for this worktree: database `hm_spike_stdio_subprocess_windows` (already exists; only used by the existing live DB tests in the gate; the spike itself needs no database; never use another worktree's database or `hotel_maintenance`). No server is needed; if one is ever started, use port 8114. Base branch `poc-mvp`. No commits, no push.

Automated (Git Bash, repo root):

- `php spikes/stdio-subprocess/run.php --transport=pipe` and `--transport=socket`: 3 matching request/response lines, `child <pid> gone: yes`, exit 0.
- `php tests/run.php stdio`: all new tests PASS, `0 failures`.
- `./init.sh`: syntax check includes the 4 new files with 0 errors; all tests (existing + new) 0 failures; `== Gate passed ==`; exit 0.
- After each run: `tasklist //FI "IMAGENAME eq php.exe" //NH` shows no `php.exe` left by the spike (note any unrelated `php.exe` that was running before).
- Failure paths (temporary edits, reverted, recorded): make `child.php` never answer `echo` -> the round-trip test FAILs with a timeout message within the timeout, the runner exits 1, and no `php.exe` is left; make `spike_stdio_stop` skip `proc_terminate` -> the hung-child test FAILs on `spike_stdio_pid_running` (then kill the leftover with `taskkill //PID <pid> //F`).

Manual (the feature's Task Manager check):

- Open Task Manager (Details tab, sort by name), run `php spikes/stdio-subprocess/run.php --transport=pipe`, then `--transport=socket`, then `php tests/run.php stdio`; confirm a second `php.exe` appears only while each runs and none remains afterwards. If no interactive desktop is available to the implementer, record "Task Manager not checked; tasklist used" and leave the visual check to the validator or user.

E2E: not applicable (no user-facing or API flow).

## Evidence To Capture

- PHP version; `run.php` output for both transports (PIDs, 3 pairs, elapsed ms, exit code, `gone: yes`).
- `php tests/run.php stdio` and `./init.sh` summary lines and exit codes.
- Measured findings (select/blocking/fstat behavior, timeout accuracy, large-message size and time, env result, exit codes for graceful vs forced stop).
- `tasklist` result after the runs; failure-path outputs; Task Manager result or why it was not done.

## Validator Checklist

- [ ] Only the files listed above changed; nothing under `public/`, `src/`, `mcp/`, `init.sh`, `tests/run.php`, `tests/lib/`.
- [ ] Every `proc_open` is array-form and every child is stopped in `finally`; stderr is never an unread pipe.
- [ ] Scenarios 1-6 pass on both transports; re-run `./init.sh` (exit 0) and `run.php` both ways.
- [ ] A hung child times out near 1 s, a dead child is reported as EOF, and no `php.exe` is left (tasklist, and Task Manager if possible).
- [ ] `docs/risks-and-open-questions.md` records measured findings, a clear transport/read-strategy recommendation, the mod_php `PHP_BINARY` caveat, and where Research Task 2's handshake part went.
- [ ] `CONSTRAINTS.md` rule matches the measured behavior; `ARCHITECTURE.md` lists `spikes/`.
- [ ] `feature_list.json` (this entry only) and `PROGRESS.md` (appended section) updated; no secrets; no commit.

## Open Questions

- Should the spike also prove `proc_open` from inside XAMPP Apache (mod_php), the context where the AI connector really runs? It needs a temporary web-reachable PHP file and the CLI path, so it is out of scope by default and recorded as a risk for `ai-agent-loop`. If the user wants it now, add it as a separate manual step with explicit approval.
