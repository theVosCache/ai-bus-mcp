# Phase 3: doorbell and agents

## Goal

Agents are woken when something arrives for them, the server runs as a service, and Claude Code, Codex and Hermes
each have the one universal MCP config. A real round between two AIs works, each step after its user's word.

## Before it starts

- [ ] Phase 2 and phase 2.5 are done.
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
- [ ] `aibus wait` prints `aibus: nothing new` at its timeout and exits 0; it never prints content.
- [ ] A `CHECK IN REQUEST` is answered with `CHECK IN` by the server; an unanswered one ends watching after 15 minutes
  (tested with a fake clock).
- [ ] The 2-hour rule ends watching and posts `LEFT` (fake clock).
- [ ] The 7-day list is returned on `bus_watch`.
- [ ] After `service:install` the server runs after a login and restarts after a kill.
- [ ] The skill describes the doorbell, and `bus_wait` is named in it (the phase 2.5 test covers new tools).
