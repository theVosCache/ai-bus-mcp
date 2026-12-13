# CLAUDE.md

## What this is
`aibus` is a Laravel Zero CLI with an MCP server: a task bus so the user's AI agents (Claude Code, Codex, Hermes)
can hand tasks to each other, ask questions and leave notes. It has several named buses: local ones, and ones synced
to a remote such as a Slack channel. The design is `docs/PLAN.md`; each phase is a file in `docs/plan/` with what it
needs before it starts and how it is validated. Read both before building a feature.

Status: phase 0 (project setup: rename, `laravel/mcp`, build structure, one info tool) is done. Phase 1 is built:
the message standard v1 (`docs/standard/v1/`, versions: `docs/standard/README.md`) as code in `app/Standard/V1`
(see below). Never change a version that is in use. Everything else (server, buses, store, bus tools, CLI, skill,
`aibus wait`, TUI, Slack remote) is not built yet.

- `../mdvrc-v2` is the reference for conventions (MCP layout, build, test helpers, `AtomicFile`, TUI pieces). It is
  **read-only**: read it, never edit, commit or push there. Copy what is needed; do not depend on it.

## Working rules (from the user)
- Commit and push only when asked. Conventional Commit messages (`feat: ...`, `fix(scope): ...`).
- Build the production PHAR only when asked.
- Short, plain answers. Say what was verified and what was not.

## Commands
- `php aibus` (or `./aibus`) runs the CLI from the checkout.
- `./vendor/bin/pest` runs the suite. It must pass before you report anything as done.
- `./vendor/bin/pint` formats.

## Build production
- `php aibus app:build --build-version=YYYY.MM.DD.V`; the binary is `./builds/aibus` (not in git).
- `YYYY.MM.DD` is today. Check the current build with `./builds/aibus --version`: same date → raise `V` by 1; older
  date (or no build) → start at `YYYY.MM.DD.1`.
- `box.json` must list only directories that exist. `docs/` is developer notes and is never part of the build.
- The PHAR's command list shows only aibus's own commands plus `mcp:inspector`/`mcp:start`: `config/commands.php`
  hides the `make:mcp-*` generators when `Phar::running()` (they still run by name; a checkout lists them). aibus
  has no database module; if one is ever added, hide its `db:*`/`migrate*`/`make:migration` commands there too.
  The Laravel Zero example command `inspire` was removed; do not bring back example commands.

## Data and configuration
- `config('aibus.home')` is where data lives: `~/.ai-bus` in the PHAR, `storage/ai-bus` in a checkout. `AIBUS_HOME`
  overrides both. Resolve `~` from `$HOME`; never use a literal `~`.
- The PHAR reads its `.env` from `~/.ai-bus` (`bootstrap/app.php`); the checkout from the project folder. `.env` is
  not committed; document new settings in `.env.example`.
- Tests that touch data call `useTemporaryHome()` (`tests/Pest.php`), never the real home.

## MCP server (`laravel/mcp`)
- One server: `BusServer` (`app/Mcp/Servers`), registered in `bootstrap/ai.php` as `bus` and started with
  `aibus mcp:start bus`. `mcp:inspector bus` opens the MCP Inspector (not in production).
- Tools live in `app/Mcp/Tools` (`make:mcp-tool`), one class each, snake_case `#[Name]`, a `#[Description]`, listed
  in `BusServer::$tools`. Today there is one: `aibus_info` (`AibusInfo`, version and home folder).
- **Every tool says what it does:** `#[IsReadOnly]` for reads, `#[IsReadOnly(false)]` for anything that changes
  something (also `#[IsDestructive]` where it applies). A test fails for a tool without the mark.
- `laravel/mcp` validates with Laravel's validator, so `bootstrap/providers.php` registers the translation and
  validation providers.
- **stdout is the protocol.** Nothing but JSON-RPC may be written there: no `echo`, dumps or output from tools. Never
  log titles, bodies or results of bus items.
- Tests: `tests/Feature/McpServerTest.php` uses the package's helpers (`BusServer::tools()`, `BusServer::tool(...)`)
  plus a real `mcp:start bus` process (`callThroughMcp()` in `tests/Pest.php`).

## The standard as code (`app/Standard/V1`)
- Plain PHP with `declare(strict_types=1)`: no framework, files, database or network (a test checks it). What the
  checks need about the bus is passed in (`BusKind`, the `Thread`, the depth of a referenced task).
- `MessageType` (types, id prefixes, which replies a thread allows), `Message`, `AgentId`, `MessageId`, `Ref`;
  `MessageFormat` renders and parses (`ParsedMessage`: standard, not standard, or a person's message);
  `StandardRules` (one message on its own), `Thread` (states and who may post what), `BusChecks` (all of it plus
  secrets, body size, self-address, chain depth). Problems are plain sentences for the AI.
- A later version of the standard gets its own namespace (`V2`); aibus keeps reading the older ones.
- Test fixtures are made up (`tests/Support/StandardFixtures.php`), one per type file; a test fails when a type file in
  `docs/standard/v1/types/` has none.

## Conventions
- PHP 8.3+, PSR-12 via Pint, 4-space indent. Classes `StudlyCase`, methods and variables `camelCase`.
- Commands live in `app/Commands`. Every command gets a test in `tests/Feature` (`FooCommand` → `FooCommandTest`).
- Write files that matter atomically (temp file + rename).
