# Phase 0: project setup

Status: done (commit `16142e6`).

## Goal

A Laravel Zero project named `aibus` with an MCP server and a production build, ready for the bus to be built on.

## Before it starts

- [x] The Laravel Zero skeleton in this folder.
- [x] mdvrc-v2 available as a read-only reference.

## Builds

- Laravel Zero renamed to `aibus`.
- `laravel/mcp` with `BusServer`, registered as `bus` (`aibus mcp:start bus`), and one tool, `aibus_info`.
- The mdvrc-v2 build structure: `box.json`, generators hidden in the PHAR, `config('aibus.home')`, the PHAR reading
  its `.env` from `~/.ai-bus`.
- Test helpers: `useTemporaryHome()`, `callThroughMcp()` (a real `mcp:start bus` process).
- `CLAUDE.md`.

## Validation

- [x] Pest passes (4 tests) and Pint is clean.
- [x] `aibus_info` answers through a real `mcp:start bus` process.
- [x] Every tool carries a read/write mark (a test fails without it).
- [x] A PHAR build (`2026.12.13.1`) runs and lists only aibus's own commands plus `mcp:inspector`/`mcp:start`.
