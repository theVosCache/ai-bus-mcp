# Research: a menu bar icon for the server status

Status: research for later, not planned in a phase. Written 2026-12-13.

## The question

Can aibus show an icon in the macOS menu bar with the state of the aibus server (running or not, who watches which bus,
whether the remotes sync)?

## What the icon should show

- A dot: the server runs and every remote syncs (green), a remote fails or a session is quiet too long (orange), the
  server is not running (grey or red).
- A menu with:
  - The sessions and the buses each one watches.
  - The open items per bus, or only a count.
  - The last sync per remote.
  - Actions: start or stop the server, sync now, open `aibus tui` in a terminal.

## Constraints

- Laravel Zero (PHP) cannot draw a macOS menu bar item. The icon is always another program.
- That program is a client of the client API (`docs/PLAN.md`, "Client API"), like the TUI and a GUI. It never reads
  `~/.ai-bus` or the database itself.
- It must work while the server is down, at least to show that and to start it.

## Options

### 1. SwiftBar or xbar plugin

SwiftBar (and xbar, its older sibling) run a script every N seconds and turn its output into a menu bar item and
menu.

- aibus needs `aibus serve:status --json` (planned in phase 2) and a small plugin script that turns it into SwiftBar's
  text format, for example `aibus.10s.sh`. `aibus` could install the script itself (`aibus menubar:install`).
- Menu items can run commands, such as `aibus serve:start`, `aibus sync` and opening a terminal with `aibus tui`.
- Cost: about a day, and no new language. It needs the free SwiftBar app installed.
- Downsides: it polls, by default every few seconds, and starts `aibus` (the PHP PHAR) on every poll. It cannot
  update live, and its look is limited to text, SF Symbols and simple images.

### 2. A native Swift menu bar app

A small SwiftUI app with `MenuBarExtra`.

- It connects to the Unix socket, sends `hello` as client kind `gui` and `subscribe`, and redraws from events, so it
  never polls and updates at once.
- It can start the server (`aibus serve:start` or through launchd) when the socket is not there.
- It can grow into the GUI: a window for items and threads next to the menu.
- Cost: a second language and toolchain (Xcode, Swift), its own build, signing and notarisation for distribution,
  and its own releases.
- Fits best if the GUI is also going to be native macOS.

### 3. NativePHP

NativePHP builds desktop apps from a Laravel app, and supports menu bar apps.

- It stays in PHP, but runs on Electron (or Tauri). That is a large runtime for one icon, and a second Laravel app
  next to the Laravel Zero CLI.
- Only worth it if the GUI is going to be built with NativePHP anyway.

## Recommendation

1. First the SwiftBar plugin. It needs only `aibus serve:status --json`, which phase 2 builds anyway, so it is cheap and
   shows quickly whether a menu bar icon is useful in daily work.
2. Later, when the GUI's framework is chosen: make the menu bar part of the GUI. If that is native macOS, option 2;
   if it is NativePHP, option 3.

## Open questions

- Which states count as "orange": a failing remote, a session without a sign of life for some minutes, a
  `CHECK IN REQUEST` without answer, items waiting for the user?
- Should the icon also notify (a macOS notification for a task addressed to the user's agents), or only show state?
- Not verified: SwiftBar's current version and maintenance status, and its plugin format details. Check before
  building.
