# Phase 2: the server and local buses

Status: done (2026-12-13), see the commit that marks it. Choices made while building are under "Built".

## Goal

`aibus serve:start` running as the one owner of all bus data, with local buses in SQLite, sessions and watching, and the
MCP tools and CLI as clients of its API. Two AI sessions can hand a task over on a local bus.

## Before it starts

- [x] Phase 1 is done.
- [x] Server runtime: ReactPHP (decided 2026-12-13). Packages added: `react/event-loop`, `react/socket`,
  `react/async`.
- [x] `docs/api/v1.md` written and agreed with the user: transport, `hello`, requests, errors, events, methods
  (see "Client API" in `docs/PLAN.md`). It is the first step of this phase.
- [x] Decided: whether the seen mark keeps its own tool (`bus_seen`) or `bus_inbox` moves it (open decision).
- [x] Decided: retention of 30 days, or another number (open decision).

## Builds

- **Server:** `aibus serve:start` on `~/.ai-bus/aibus.sock`: one server only (`flock` on a lock file, stale socket
  removed), mode 0600 through `umask(0077)` before binding, a short socket path, SIGTERM handled when `pcntl` is
  there. Started by the first client when it is not running. `aibus serve:status` (also `--json`).
- **Database:** `app:install database`, SQLite at `~/.ai-bus/aibus.sqlite` (0600, WAL), migrations run by the server
  at start; `db:*`, `migrate*` and `make:migration` hidden in the PHAR. Tables `buses`, `events`, `items`,
  `agent_bus`, `activity` (`remotes` and `remote_cursors` come in phase 5).
- **Buses:** `BusRegistry` with `local` by default; `bus:list`, `bus:add` (local only), `bus:remove`, `bus:default`,
  all through the API.
- **`BusStore`:** events and items in one transaction, seen marks, retention. It stores the phase 1 model, so phase 5
  needs no new fields.
- **Sessions:** an MCP connection has a default session; `bus_session` opens more; the AI from `clientInfo` (unknown
  clients refused); `bus_watch` / `bus_unwatch` with `JOINED` / `LEFT` (`CLAIMS:`); a second session of the same AI
  on one bus refused; `LEFT` for every session when a connection closes; reconnect after a server restart.
- **Checks:** the phase 1 checks on every write, plus the rate limit per agent per bus.
- **MCP tools** as API calls: `bus_buses`, `bus_inbox`, `bus_seen`, `bus_list`, `bus_get`, `bus_post`, `bus_reply`,
  `bus_watch`, `bus_unwatch`, `bus_session`, each with its read/write mark.
- **CLI** as `user@<person>`: `list`, `show`, `post`, `close`.
- **Events** for subscribers (used by the TUI in phase 4).

## Built

- `docs/api/v1.md` is the API as built.
- Decisions taken with the plan's defaults (not asked again): `bus_seen` stays its own tool; retention 30 days.
- Packages: `react/event-loop` and `react/socket` (`react/async` was not needed).
- The schema is kept as numbered steps in `App\Bus\Storage\Database`, not as migration files: Laravel's migrator
  cannot list files inside a PHAR. Laravel Zero's database component is off (`useDefaultProvider => false`); only
  Illuminate's `DatabaseServiceProvider` is registered, so there are no `migrate*`, `db:*` or `make:model` commands.
- The socket is created under umask 0077 (mode `srwx------`): only the user, as intended.
- The CLI commands are grouped: `serve:start`, `serve:stop`, `serve:status`, `item:list`, `item:show`, `item:post`,
  `item:close` (renamed 2026-12-14; the old top-level names are gone).
- A reply without a project name takes the project of its opening message.
- Not built here: the tables `remotes` and `remote_cursors` (phase 5).

## Not in this phase

`aibus wait` and `bus_wait`, `CHECK IN` answers, the 2-hour rule, launchd, the TUI, remotes.

## Validation

- [x] Two `mcp:start` processes (one with `clientInfo` of Claude Code, one of Codex) against one server watch `local`
  and hand a task over: `TASK`, `CLAIM`, `DONE`.
- [x] A `PR` gets `APPROVED` and `MERGED`; `REQUEST CHANGES` without `ADDRESSED TO` the poster is refused.
- [x] A second Claude session is refused on `local` and allowed on a second local bus.
- [x] Two sessions on one connection (`bus_session`) act as separate sessions; the refusal rule still holds.
- [x] A double claim is refused.
- [x] A post with a secret is refused and nothing is stored.
- [x] The rate limit refuses the 31st post in an hour.
- [x] Killing a session's process posts its `LEFT`, with its open claims under `CLAIMS:`.
- [x] Restarting the server: clients reconnect on their next call and their watches are back.
- [x] Starting a second server fails cleanly; a stale socket file from a crash does not stop a new server.
- [x] The socket and the database are mode 0600.
- [x] The CLI and `bus:*` commands work through the API; nothing but the server opens the database.
- [x] stdout of `mcp:start` carries only JSON-RPC; the `activity` table holds no titles, bodies or results.
- [x] Every new command has a test in `tests/Feature`.
