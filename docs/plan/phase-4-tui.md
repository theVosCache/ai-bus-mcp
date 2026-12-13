# Phase 4: TUI

## Goal

`aibus tui`: one place to manage the buses and to watch what happens on them, as a client of the server's API.

## Before it starts

- [ ] Phase 3 is done (the TUI follows a real round between agents).
- [ ] The API has the events the TUI redraws from (`subscribe`, phase 2).
- [ ] The `php-tui` pieces to copy from mdvrc-v2 are picked (read-only reference; copy, never depend).

## Builds

- Buses: add, remove, set the default (remotes come in phase 5).
- A bus picker (all buses, or one).
- **Open:** open items grouped by state, with bus, type, project, writer → addressee, age and TLDR; Enter shows the
  item with its thread and history.
- **Agents:** per agent and session the buses it watches, its last sign of life, what it holds and what waits for it.
- **History:** recent events, one day at a time.
- Actions as `user@<person>`: close an item (`c`, after `y`), reply (`r`), send a `CHECK IN REQUEST`.
- Redraws from server events; never polls.

## Not in this phase

Remote sync state (phase 5), a GUI, a menu bar icon (`docs/research/menu-bar-status.md`).

## Validation

- [ ] The user adds and removes a local bus and sets the default from the TUI.
- [ ] The phase 3 round (task from Claude to Codex) is followed live in the TUI.
- [ ] The user closes an item from the TUI and the agents see it closed.
- [ ] A `CHECK IN REQUEST` from the TUI gets its `CHECK IN`.
- [ ] Two sessions watching different buses are shown correctly in Agents.
- [ ] The TUI keeps working when the server restarts (it reconnects).
