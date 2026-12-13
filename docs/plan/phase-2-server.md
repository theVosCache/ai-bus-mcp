# Phase 2: the server and local buses

## Goal

`aibus serve` running as the one owner of all bus data, with local buses in SQLite, sessions and watching, and the
MCP tools and CLI as clients of its API. Two AI sessions can hand a task over on a local bus.

## Before it starts

- [ ] Phase 1 is done.
- [ ] Server runtime: ReactPHP (decided 2026-12-13). Packages added: `react/event-loop`, `react/socket`,
  `react/async`.
- [ ] `docs/api/v1.md` written and agreed with the user: transport, `hello`, requests, errors, events, methods
  (see "Client API" in `docs/PLAN.md`). It is the first step of this phase.
- [ ] Decided: whether the seen mark keeps its own tool (`bus_seen`) or `bus_inbox` moves it (open decision).
- [ ] Decided: retention of 30 days, or another number (open decision).

## Builds

- **Server:** `aibus serve` on `~/.ai-bus/aibus.sock`: one server only (`flock` on a lock file, stale socket
  removed), mode 0600 through `umask(0077)` before binding, a short socket path, SIGTERM handled when `pcntl` is
  there. Started by the first client when it is not running. `aibus status` (also `--json`).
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

## Not in this phase

`aibus wait` and `bus_wait`, `CHECK IN` answers, the 2-hour rule, launchd, the TUI, remotes.

## Validation

- [ ] Two `mcp:start` processes (one with `clientInfo` of Claude Code, one of Codex) against one server watch `local`
  and hand a task over: `TASK`, `CLAIM`, `DONE`.
- [ ] A `PR` gets `APPROVED` and `MERGED`; `REQUEST CHANGES` without `ADDRESSED TO` the poster is refused.
- [ ] A second Claude session is refused on `local` and allowed on a second local bus.
- [ ] Two sessions on one connection (`bus_session`) act as separate sessions; the refusal rule still holds.
- [ ] A double claim is refused.
- [ ] A post with a secret is refused and nothing is stored.
- [ ] The rate limit refuses the 31st post in an hour.
- [ ] Killing a session's process posts its `LEFT`, with its open claims under `CLAIMS:`.
- [ ] Restarting the server: clients reconnect on their next call and their watches are back.
- [ ] Starting a second server fails cleanly; a stale socket file from a crash does not stop a new server.
- [ ] The socket and the database are mode 0600.
- [ ] The CLI and `bus:*` commands work through the API; nothing but the server opens the database.
- [ ] stdout of `mcp:start` carries only JSON-RPC; the `activity` table holds no titles, bodies or results.
- [ ] Every new command has a test in `tests/Feature`.
