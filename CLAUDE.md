# CLAUDE.md

## What this is
`aibus` is a Laravel Zero CLI with an MCP server: a task bus so the user's AI agents (Claude Code, Codex, Hermes)
can hand tasks to each other, ask questions and leave notes. It has several named buses: local ones, and ones synced
to a remote such as a Slack channel. The design is `docs/PLAN.md`; each phase is a file in `docs/plan/` with what it
needs before it starts and how it is validated. Read both before building a feature.

Status: phases 0, 1 and 2 are done: the standard as code (`app/Standard/V1`), the server (`aibus serve:start`), local
buses in SQLite, sessions and watching, the MCP bus tools and the CLI. Phase 2.5 is built: the skill (`aibus skill:show`,
`skill:install`, `standard`, `bus_standard`). Phase 3 is built: the doorbell (`aibus wait`,
`bus_wait`), automatic `CHECK IN`, the watching rules and `service:install`. Phase 4 is built: `aibus tui`. The relay
remote is built as the first remote driver: `bus:add --remote=relay`, `bus:remote`, `bus:drivers`, `bus:sync`. Not
built yet: a Slack driver (5).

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
- Local builds: `php aibus app:build --build-version=YYYY.MM.DD.V`; the binary is `./builds/aibus` (not in git).
- `YYYY.MM.DD` is today. Check the current build with `./builds/aibus --version`: same date → raise `V` by 1; older
  date (or no build) → start at `YYYY.MM.DD.1`.
- **Releases** use semantic versions (`0.1.0`), like the relay; the date + number above is only for local builds,
  to see when a PHAR was built. A version tag on master runs `.github/workflows/release.yml`: tests, builds the PHAR
  with the tag as its version and publishes a GitHub release with it (a tag that is not a version is refused). Its
  notes are the tag's section of `CHANGELOG.md`, so first move the `[Unreleased]` notes under
  `## [<version>] - <date>` (and add its link at the bottom), commit, then tag. Keep `[Unreleased]` up to date with
  every user-facing change.
- `aibus self-update` is our own `App\Commands\SelfUpdateCommand` with `App\Updater\GithubReleaseStrategy` (GitHub
  releases API, asset `aibus`, SHA-256 digest checked, only newer versions). Laravel Zero's own command is removed in
  `config/commands.php`: once the PHAR is swapped nothing new can be loaded from it, so ours prepares everything first
  and after the swap only stops the server, prints with `fwrite` and exits. Its stock strategies use Packagist.
- `box.json` must list only directories that exist. `docs/` is developer notes and is never part of the build.
- The PHAR's command list shows only aibus's own commands plus `mcp:inspector`/`mcp:start`: `config/commands.php`
  hides the `make:mcp-*` generators when `Phar::running()` (they still run by name; a checkout lists them). The
  database is used without Laravel Zero's database component, so no `db:*`/`migrate*`/`make:*` database commands
  exist (see "Server and storage").
  The Laravel Zero example command `inspire` was removed; do not bring back example commands.

## Data and configuration
- `aibus setup` is the first command to run: it creates the data folder (0700), asks the settings and writes them to the
  `.env` aibus reads (config `aibus.env_file`, else `app()->environmentFilePath()`), then (re)starts the server, which
  brings the database up to date. It never opens the database itself. On success it writes
  `AIBUS_SETUP_EXECUTED=true`. Until then `App\Console\Kernel` refuses every command except setup and help-type ones
  (so no server starts), and the MCP tools answer that aibus is not set up. Tests run with the flag on
  (`phpunit.xml.dist`); setup's own tests turn it off.
- `config('aibus.home')` is where data lives: `~/.ai-bus` in the PHAR, `storage/ai-bus` in a checkout. `AIBUS_HOME`
  overrides both. Resolve `~` from `$HOME`; never use a literal `~`.
- The PHAR reads its `.env` from `~/.ai-bus` (`bootstrap/app.php`); the checkout from the project folder. `.env` is
  not committed; document new settings in `.env.example`.
- Tests that touch data call `useTemporaryHome()` (`tests/Pest.php`), never the real home.

## Server and storage (phase 2)
- `aibus serve:start` (`App\Server\Server`, ReactPHP): the client API (`docs/api/v1.md`, `App\Server\Api`) on
  `<home>/aibus.sock`, one JSON object per line. One server per home folder (`aibus.lock`). It is the only process
  that opens the database; every other command and the MCP processes are clients (`App\Client\ServerClient`,
  blocking, starts the server when it is not running, reconnects and resumes its sessions after a restart).
- One SQLite file `<home>/aibus.sqlite` (0600). The schema is numbered steps in `App\Bus\Storage\Database` (no
  migration files: the migrator cannot list files in a PHAR). Laravel Zero's database component is off
  (`database.useDefaultProvider` false); only `DatabaseServiceProvider` is registered, so there are no `migrate*`,
  `db:*` or `make:model` commands. Add a schema change as a new step; never edit a step that shipped.
- `App\Bus\BusStore` posts (checked by `BusChecks` plus the rate limit, one transaction per post), reads items,
  inboxes and seen marks, and watching. Sessions live only in the server's memory (`Api`).
- The doorbell: `wait` is a long-poll (`App\Server\Deferred`); timers go through `App\Server\Timers` (the ReactPHP
  loop in the server, `ManualTimers` in tests: `fire()` runs timeouts, `tick()` the every-minute watching rules).
- Tests: `useBusDatabase()` for the store and the API in-process; `startServer()` / `serverClient()` for a real
  `aibus serve:start`; `Tests\Support\McpProcess` for a real `mcp:start bus` session kept open.

## Skill and standard files (phase 2.5)
- `resources/` ships inside the PHAR (`box.json`); `docs/` never does. The standard aibus ships is
  `resources/standard/v1/`, a copy of `docs/standard/v1/`: change both together (a test compares them).
- Two disks (`App\Support\Disks`): `internal` (resources/, only read) and `home` (the home folder). The standard is
  copied to `<home>/standard/v1/` on `serve` and `skill:install`.
- The skill is `resources/skill/aibus.md` filled in by `App\Skill\SkillText`; a new tool or type shows up in it by
  itself (a test checks every tool and type is named).
- The MCP server serves the full skill (`App\Mcp\Skills\AibusSkill`, `BusServer::$skills`, laravel/mcp's skills
  extension): `skill://aibus/SKILL.md` plus the standard as `skill://aibus/standard/v1/...`. `skill:install` writes
  only a small wrapper (`SkillText::WRAPPER`) that points there or to `aibus skill:show`, and only replaces files
  carrying `SkillText::MARKER`.

## Remote buses (drivers)
- A bus has at most one remote, set when the bus is added: a driver name (`buses.remote`), that driver's settings
  (`buses.remote_settings`, secrets included) and the handle the remote gave for them (`buses.remote_handle`). There
  is no separate list of remotes.
- Drivers are listed in config `aibus.remote_drivers` (name => class implementing `App\Remote\RemoteDriver`: its
  settings, checks, `where` and `connect`). The rest of aibus only knows `App\Remote\Remote` (identify, push, pull
  with an opaque cursor) and its value objects; nothing outside `app/Remote/Drivers/<Name>` knows a driver's details.
  The relay driver is `app/Remote/Drivers/Relay` (`react/http`, system lookup for `*.test`, optional CA file).
- `RemoteSync`: one sync per bus at a time, outbox in order, then pull after the cursor. A remote bus is a cache plus
  outbox: events carry `remote_state` (`pending`, `sent`, `received`, `refused`), `remote_seq` (the remote's order),
  `remote_ref`, `client_ref`, `remote_error`. Threads replay in the remote's order; `BusStore::rebuildItem()`
  recomputes an item. Pulled events go through `BusStore::receive()`, which fires the post listeners.
- A connect line (`App\Remote\ConnectLine`) is a remote's settings in one line to paste: `aibus-remote:<driver>:`
  + base64url (no padding) of a JSON object of string settings, every key optional. The relay shows them; the TUI
  form's first field and `bus:add`/`bus:remote --connect` read them. It can hold a token: treat it as a secret.
- Agents may add buses and change remote settings (`bus_add`, `bus_remote`), never a secret: the server refuses
  secret keys from an AI connection. A remote without its secrets is stored with an empty handle: `BusRemote::waiting()`.
  It is not synced and refuses posts; the answer carries `command` (`RemoteDrivers::credentialsCommand`) for the user.
  Removing a bus or its remote stays with the user.
- Never log or print a secret setting; lists show `…last4`. Tests use `Tests\Support\FakeRelay` (an in-memory
  driver, registered in config `aibus.remote_drivers`) or `startFakeRelay()` (the relay API over HTTP with `php -S`,
  used with the real relay driver), never a real relay.

## TUI (phase 4)
- `aibus tui` is `App\Tui\BusScreen` on php-tui, run by `App\Tui\TerminalRunner` (copied and trimmed from
  mdvrc-v2, as are `Theme`, `StatusMessage` and `TickResult`). It is a client of the API only (`App\Tui\Backend`).
- Enter on the Buses tab opens `App\Tui\BusView`: the bus, its watchers and its remote. The remote settings form is
  built from the driver's settings (`remote.drivers`), so every driver works there; secrets are typed hidden.
  php-tui has no input widget: a field is `App\Tui\TextInput` (copied from mdvrc-v2) drawn in `Theme::field`.
- Tests drive the screen with `Tests\Support\ApiBackend` (an in-process Api) and read it with `renderWidget()`.

## MCP server (`laravel/mcp`)
- One server: `BusServer` (`app/Mcp/Servers`), registered in `bootstrap/ai.php` as `bus` and started with
  `aibus mcp:start bus`. `mcp:inspector bus` opens the MCP Inspector (not in production).
- Tools live in `app/Mcp/Tools` (`make:mcp-tool`), one class each, snake_case `#[Name]`, a `#[Description]`, listed
  in `BusServer::$tools`. The bus tools extend `BusTool`: thin calls to the server through `App\Mcp\BusConnection`.
- Which AI a process is comes from the MCP client's name in the handshake (`RecordingInitialize`, config
  `aibus.clients`). Any other client names itself: the bus tools answer "tell aibus who you are" until it calls
  `bus_session` with `agent` (`claude@matthijs`), which becomes the connection's session.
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
- PHP 8.4+ (Symfony 8 needs 8.4.1), PSR-12 via Pint, 4-space indent. Classes `StudlyCase`, methods and variables `camelCase`.
- Commands live in `app/Commands`. Every command gets a test in `tests/Feature` (`FooCommand` → `FooCommandTest`).
- Commands are grouped by what they act on (`bus:`, `item:`, `serve:`, `service:`, `skill:`); only `setup`,
  `tui` and `wait` stay at the top level (`wait` is the command agents run). The class name follows the name: `item:list` →
  `ItemListCommand`.
- Write files that matter atomically (temp file + rename).
