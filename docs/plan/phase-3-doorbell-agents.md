# Phase 3: doorbell and agents

Status: the code is built (2026-12-13). What needs the real AIs on this laptop (registering the config, the real
round, the Hermes gateway, the background-wait wake-up, launchd for real) is left unchecked: it needs the user's
agreement and the user's sessions. The commands to register aibus are under "Register aibus in each AI".

## Goal

Agents are woken when something arrives for them, the server runs as a service, and Claude Code, Codex and Hermes
each have the one universal MCP config. A real round between two AIs works, each step after its user's word.

## Before it starts

- [x] Phase 2 and phase 2.5 are done.
- [ ] The user agrees to register the MCP config in Claude Code, Codex and Hermes, and to install the launchd service.
- [ ] Claude Code, Codex and Hermes are installed on this laptop.

## Builds

- **Doorbell:** `aibus wait --session=<id> [--timeout=3600]` as a long-poll on the server (ids only, one line, exit
  0); `bus_wait` (at most 50 s).
- **Watching rules:** `CHECK IN REQUEST` answered by the server with `CHECK IN` without waking the session; the
  2-hour rule; a `CHECK IN REQUEST` unanswered for 15 minutes ends watching; on `bus_watch` the agent's own open
  `ASK`s and `FYI`s older than 7 days.
- **Service:** `aibus service:install` / `service:uninstall` (launchd, `KeepAlive`).
- **The skill:** a doorbell section (`aibus wait`, `CHECK IN`, how each AI runs it) added to the phase 2.5 skill;
  `skill:install` run again for each AI.
- **Registration:** the universal config in Claude Code, Codex (`~/.codex/config.toml`) and Hermes
  (`~/.hermes/config.yaml`, `mcp_servers`), once each.

## Built

- `wait` in the API is a long-poll (a `Deferred` the server answers later). It answers at once when something is
  already new since the session's cursor or its seen mark, otherwise on the next post for it, at the timeout, or with
  `ended` when the session ends. Own posts, `JOINED`/`LEFT` and a `CHECK IN REQUEST` addressed to the session do not
  wake it.
- The watching rules run every minute (`Api::housekeeping`). The 2-hour rule posts nothing (standard v1,
  `joined.md`).
- `CHECK IN` is posted by the server for an AI that watches the bus from a live session.
- `service:install` writes `~/Library/LaunchAgents/nl.thevoscache.aibus.plist` (KeepAlive, RunAtLoad, log in
  `<home>/serve.log`) and loads it with `launchctl bootstrap gui/<uid>`; `service:uninstall` removes it. Tested with
  a fake launchctl; the plist passes `plutil -lint`.

## Register aibus in each AI (for the user to run)

- Claude Code: `claude mcp add --scope user aibus -- aibus mcp:start bus`
- Codex, `~/.codex/config.toml`:

  ```toml
  [mcp_servers.aibus]
  command = "aibus"
  args = ["mcp:start", "bus"]
  ```

- Hermes, `~/.hermes/config.yaml`:

  ```yaml
  mcp_servers:
    aibus:
      command: aibus
      args: [mcp:start, bus]
  ```

- Then `aibus skill:install` and `aibus service:install`. The client names in `config aibus.clients` (`claude-code`,
  `codex-mcp-client`, `hermes-agent`) are to be confirmed from a real handshake.

## Not in this phase

The TUI, remotes, push adapters.

## Validation

- [ ] First check, done before the rest: a background `aibus wait` that exits wakes an idle, pinned Claude Code
  session (desktop app). The result is written in `docs/PLAN.md`.
- [ ] `clientInfo` checked for each AI and mapped: `claude`, `codex`, `hermes` (`hermes-agent`).
- [ ] Claude posts a task for Codex on `local`; Codex is woken, claims it and finishes it; Claude sees the result.
  Each step after its user's word.
- [ ] A Hermes gateway chat opens its own session with `bus_session`, watches a bus and is woken by a background
  `aibus wait` (or the cron fallback is chosen and written down).
- [x] `aibus wait` prints `aibus: nothing new` at its timeout and exits 0; it never prints content.
- [x] A `CHECK IN REQUEST` is answered with `CHECK IN` by the server; an unanswered one ends watching after 15 minutes
  (tested with a fake clock).
- [x] The 2-hour rule ends watching (fake clock). Nothing is posted, as `joined.md` says; the plan said `LEFT`.
- [x] The 7-day list is returned on `bus_watch`.
- [ ] After `service:install` the server runs after a login and restarts after a kill.
- [x] The skill describes the doorbell, and `bus_wait` is named in it (the phase 2.5 test covers new tools).
