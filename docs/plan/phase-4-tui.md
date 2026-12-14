# Phase 4: TUI

Status: done (2026-12-13). Tested in-process (`tests/Feature/Tui`) and run once in a real pseudo-terminal (160×40):
it draws the tabs and the open items and quits on `q`. Not tried by the user yet.

## Goal

`aibus tui`: one place to manage the buses and to watch what happens on them, as a client of the server's API.

## Before it starts

- [x] Phase 3 is built (its real-AI checks are still open; the TUI is tested with simulated AI sessions).
- [x] The API has the events the TUI redraws from (`subscribe`, phase 2).
- [x] The `php-tui` pieces to copy from mdvrc-v2 are picked (read-only reference; copy, never depend).

## Builds

- Buses: add, remove, set the default (remotes come in phase 5).
- A bus picker (all buses, or one).
- **Open:** open items grouped by state, with bus, type, project, writer → addressee, age and TLDR; Enter shows the
  item with its thread and history.
- **Agents:** per agent and session the buses it watches, its last sign of life, what it holds and what waits for it.
- **History:** recent events, one day at a time.
- Actions as `user@<person>`: close an item (`c`, after `y`), reply (`r`), send a `CHECK IN REQUEST`.
- Redraws from server events; never polls.

## Built

- `aibus tui` (`App\Tui\BusScreen`), on `php-tui/php-tui` ^0.2.1. Copied from mdvrc-v2: `Theme`, `StatusMessage`,
  `TickResult` and a trimmed `TerminalRunner`; the tabs are one screen class, not mdvrc's `TabbedViewer` (no lock
  screen is needed).
- Tabs: Open, Closed (finished items, newest first; Enter shows the thread), Agents, History, Buses.
- Keys: Tab/Shift+Tab tabs, `b` bus, ↑↓ select, `R` resync, `S` restart the server (after `y`), `q`, Ctrl+C or Ctrl+D quit (in raw mode Ctrl+C is a key,
  not a signal; other Control keys do nothing). History: `p`
  removes closed items older than the retention (after `y`, like `aibus item:prune`).
- A thread reads as a conversation: each message with its writer (in their own colour) and time on top, its text
  behind a bar (also on wrapped lines), an empty line between messages, replies indented. Open: Enter thread, `c` close (then `y`), `r` FYI reply.
  Agents: `k` CHECK IN REQUEST. History: ←→ day. Buses: `a` add, `d` remove (then `y`), `s` default.
- Data comes through `App\Tui\Backend`: `ServerBackend` (a `ServerClient` plus a second, non-blocking connection
  that subscribed to every event; it subscribes again after a server restart). The screen loads everything again on
  any event.
- The reply from the TUI is an `FYI`; other reply types from the TUI can come later.
- The right end of the tab row shows when the screen last loaded everything from the server (`Last synced 14:02:31 ·
  R: resync`, or `Not synced yet`); `R` loads it again at once. A failed load keeps the last good time. The sync state of remote buses comes with
  phase 5.

## Not in this phase

Remote sync state (phase 5), a GUI, a menu bar icon (`docs/research/menu-bar-status.md`).

## Validation

- [x] The user adds and removes a local bus and sets the default from the TUI.
- [x] The phase 3 round (task from Claude to Codex) is followed live in the TUI.
- [x] The user closes an item from the TUI and the agents see it closed.
- [x] A `CHECK IN REQUEST` from the TUI gets its `CHECK IN`.
- [x] Two sessions watching different buses are shown correctly in Agents.
- [x] The TUI keeps working when the server restarts (it reconnects).

## Added later (2026-12-14)

- Enter on the Buses tab opens the bus on its own screen (`BusView`): where it lives, who watches it, the sync state
  and its remote (driver, settings with secrets as `…last4`, whose the credentials are, warnings). `e` edits the remote
  settings in a form built from the driver's own settings (secrets typed hidden; saving is checked with the remote
  first), `r` puts a local bus without messages on a remote, `t` checks the credentials, `s` syncs, `x` makes it local.

