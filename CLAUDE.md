# CLAUDE.md

## What this is
`aibus` is a Laravel Zero CLI with an MCP server: a task bus so the user's AI agents (Claude Code, Codex, Hermes)
can hand tasks to each other, ask questions and leave notes. It has several named buses: local ones, and ones synced
to a remote such as a Slack channel. The design is `docs/PLAN.md`; each phase is a file in `docs/plan/` with what it
needs before it starts and how it is validated. Read both before building a feature.

Status: phases 0, 1 and 2 are done: the standard as code (the ABMS package), the server (`aibus serve:start`), local
buses in SQLite, sessions and watching, the MCP bus tools and the CLI. Phase 2.5 is built: the skill (`aibus skill:show`,
`skill:install`, `standard`, `bus_standard`). Phase 3 is built: the doorbell (`aibus wait`,
`bus_wait`), automatic `CHECK IN`, the watching rules and `service:install`. Phase 4 is built: `aibus tui`. The relay
remote is built as the first remote driver: `bus:add --remote=relay`, `bus:remote`, `bus:drivers`, `bus:sync`. Not
built yet: a Slack driver (5).

On the shared packages since 2026-12-19 (branch `refactor/packages-layout`, the workspace's
`docs/ai-bus-mcp/build_plan/aibus_packages/`, phases 0 to 3; the release 0.5.0 is phase 4): `thevoscache/mcp-suite-common`
(home, setup, build, self-update, `AtomicFile`), `-service` (the server, its client, launchd) and `-tui` (the TUI).
No copy of package code in `app/` (a test checks it). Something aibus needs that a package lacks goes into the
package first.

- `../mdvrc-v2` is the reference for conventions (MCP layout, build, test helpers, `AtomicFile`, TUI pieces). It is
  **read-only**: read it, never edit, commit or push there. Copy what is needed; do not depend on it.

## Layout
Laravel Zero's own folders stay where they are: `app/Commands` (every command), `app/Console`, `app/Providers`. The
tool's code is under `app/Aibus` (the suite's `app/<Tool>/` layout, 2026-12-18); the tests mirror it
(`tests/Unit/Aibus`, `tests/Feature/Aibus`), and the command tests, `tests/Support` and the no-copies test stay where
they are.
```
app/Aibus/
  Aibus.php       who the tool is (`Tool`: aibus, home .ai-bus, AIBUS_, theVosCache/ai-bus-mcp), for the packages
  Server/         the service (`serve:start`): AibusService (its ServiceDefinition), BusState (sessions, waits,
                  events), RemoteAnswers, Session, and the API methods in handler classes (`Methods/`)
  Client/         BusClient: the blocking client on the service package's ServiceClient
  Bus/            BusStore, BusRegistry, Draft, Posted and the SQLite schema steps (`Storage/`)
  Remote/         what aibus works with for a remote bus: Remote, RemoteSync, BusRemote, ConnectLine, value objects
  RemoteDrivers/  the driver contract (RemoteDriver, RemoteDrivers, DriverSetting) and the drivers (`Relay/`)
  Skill/          the skill and standard files
  Mcp/            `aibus mcp:start bus`: BusServer, BusConnection, the tools (`Tools/`), the skill (`Skills/`)
  Tui/            `aibus tui`: AibusScreen, BusData, the views, the backend, and the tabs (`Tabs/`)
  Lifecycle/      hooks into the common package: AibusSetup (setup) and StopServiceAfterUpdate (self-update)
  Support/        Disks, ShellEnvironment (a server started from here does not inherit the .env's settings)
```

## Working rules (from the user)
- Commit and push only when asked. Conventional Commit messages (`feat: ...`, `fix(scope): ...`).
- Build the production PHAR only when asked.
- Short, plain answers. Say what was verified and what was not.

## Commands
- `php aibus` (or `./aibus`) runs the CLI from the checkout.
- Times are stored in UTC and shown with the common package's `LocalTime` (PHP itself runs in UTC, so never
  `date_default_timezone_get()`). `history` with a `day` uses the zone of the service (`timezone` in `status`), and so
  does the History tab.
- `./vendor/bin/pest` runs the suite (not with `--parallel`: it changes the environment of the processes the tests start). It must pass before you report anything as done.
- `./vendor/bin/pint` formats; `composer check` runs Pint, Larastan and Rector (dry run), as CI does.

## Build production
- Local builds: `php aibus build` (the common package): the version from git (a release on a clean checkout of a
  version tag: `0.6.2`; else the next patch as `0.6.3-dev`), without a build number; the binary is `./builds/aibus`
  (not in git). Versions up to 0.6.1 had one (`0.6.1+2026.12.28.1`): `self-update` still reads those.
- **Releases** use semantic versions (`0.1.0`), like the relay. A version tag on master runs
  `.github/workflows/release.yml` (the gateway's flow, PHP 8.3): tests, `php aibus build` (the version is
  exactly the tag, which is checked), a smoke test of the PHAR and a GitHub release with it (a tag that is not a version
  or not on master is refused). It commits nothing to master. Its notes
  are the tag's section of `CHANGELOG.md`, so first move the `[Unreleased]` notes under `## [<version>] - <date>`
  (and add its link at the bottom), commit, then tag. Keep `[Unreleased]` up to date with every user-facing change.
- `aibus self-update` is the common package's (GitHub releases API, through the `gh` CLI when it has a login, asset `aibus`, SHA-256 digest checked, only
  newer versions); `App\Aibus\Lifecycle\StopServiceAfterUpdate` connects to the server before the swap and stops it
  after. Laravel Zero's own command is removed in `config/commands.php`.
- `.github/workflows/tests.yml` runs `composer check` (Pint, Larastan level 8, Rector) and Pest on PHP 8.3 to
  8.6 for every push to master and every PR. Rector leaves `RemoteSync` without `throw_if`.
- `php tests/Phar/quiet-session.php builds/aibus` checks with a real PHAR that an open AI session survives an update (Pest has
  no PHAR to test), and `tests/Phar/new-settings.php` that a server starts with the settings that are in the `.env` now. The service package (0.5.1) holds the PHAR at the start of every command for that. Both workflows run it. Do not build
  while the tests run: the build changes `config/app.php` for a moment.
- `box.json` must list only directories that exist; `vendor` goes in through a `finder` with `exclude-dev-files`, so
  the PHAR holds no Pest, PHPStan, Rector or Mockery; the tests of our own packages are excluded by name. `docs/` is developer notes and is never part of the build.
- The PHAR's command list shows only aibus's own commands plus `mcp:inspector`/`mcp:start`: `config/commands.php`
  hides the `make:mcp-*` generators when `Phar::running()` (they still run by name; a checkout lists them). The
  database is used without Laravel Zero's database component, so no `db:*`/`migrate*`/`make:*` database commands
  exist (see "Server and storage").
  The Laravel Zero example command `inspire` was removed; do not bring back example commands.

## Data and configuration
- `aibus setup` (the common package's, with `App\Aibus\Lifecycle\AibusSetup`) is the first command to run: it creates
  the home folder (0700), asks the settings (person, retention days, remote interval) and writes them
  to the `.env` in the home (0600, the common `EnvFile`), then restarts or starts the server, which brings the database
  up to date. It never opens the database itself. On success it writes `AIBUS_SETUP_EXECUTED=true`. Until then
  `App\Console\Kernel` (`GuardsSetup`) refuses every command except setup, help, build, self-update and the ones
  `AibusSetup::allowedBeforeSetup()` names (so no server starts), and the MCP tools answer that aibus is not set up.
  Tests run with the flag on (`phpunit.xml.dist`); setup's own tests bind `mcp-suite-common.env_file`.
- `config('aibus.home')` is where data lives: `~/.ai-bus` in the PHAR, `storage/ai-bus` in a checkout. `AIBUS_HOME`
  overrides both. Resolve `~` from `$HOME`; never use a literal `~`. The packages get it as their `HomeFolder`
  (`AppServiceProvider`).
- The PHAR reads its `.env` from the home (`PharEnvironment::apply` in `bootstrap/app.php`, so `AIBUS_HOME` moves the
  `.env` too); the checkout from the project folder. `.env` is not committed; document new settings in `.env.example`.
- Tests that touch data call `useTemporaryHome()` (`tests/Pest.php`), never the real home.

## Server and storage (phase 2, on the service package since 2026-12-19)
- `aibus serve:start` (the service package's command, `App\Aibus\Server\AibusService`): the client API
  (`docs/api/v2.md`) on `<home>/aibus.sock`, one JSON object per line. A checkout with `APP_ENV=local` has its socket in
  `~/.dev/aibus/` (`AibusService::socketFile()`); tests run as `testing`. One server per home folder (`aibus.lock`, which
  the dev build holds besides the package's lock next to its socket). It
  is the only process that opens the database; every other command and the MCP processes are clients
  (`App\Aibus\Client\BusClient`, blocking, starts the server when it is not running and aibus is set up, reconnects
  and resumes its sessions after a restart).
- API v2: the package's hello, then `session.open` (with `ai` for an MCP client aibus knows, or `agent`); a v1 hello
  is refused. The methods are handler classes in `app/Aibus/Server/Methods` (buses, sessions, watching and `wait`,
  messages, remotes, `server.stop`); a refusal is a `BusException`, answered as the service's error with `problems`.
  `aibus serve:status` is aibus's own; `serve:stop` (which Homebrew runs before an upgrade, also before `setup`) and
  `service:install`/`service:uninstall` are the package's (label
  `nl.thevoscache.aibus`, in `config('aibus.user_home')/Library/LaunchAgents`).
- One SQLite file `<home>/aibus.sqlite` (0600). The schema is numbered steps in `App\Aibus\Bus\Storage\Database` (no
  migration files: the migrator cannot list files in a PHAR). Laravel Zero's database component is off
  (`database.useDefaultProvider` false); only `DatabaseServiceProvider` is registered, so there are no `migrate*`,
  `db:*` or `make:model` commands. Add a schema change as a new step; never edit a step that shipped.
- `App\Aibus\Bus\BusStore` posts (checked by `BusChecks`, one transaction per post), reads items,
  inboxes and seen marks, and watching. Sessions live only in the service's memory (`BusState`).
- The doorbell: `wait` is a long-poll (the package's `Deferred`); timers go through the package's `Timers` (the
  event loop in the service, `ManualTimers` in tests: `fire()` runs timeouts, `tick()` the every-minute watching
  rules).
- Tests: `useBusDatabase()` and `Tests\Support\InProcessApi` (the service in-process on manual timers) for the store
  and the API; `startServer()` / `serverClient()` for a real `aibus serve:start`; `Tests\Support\McpProcess` for a real
  `mcp:start bus` session kept open; every API method has a test through a real socket (`SocketApiTest`).

## Skill and standard files (phase 2.5)
- `resources/` ships inside the PHAR (`box.json`); `docs/` never does. The standard aibus ships is
  `resources/standard/`, a copy of `docs/standard/v1/` and `v2/`: change both together (a test compares them).
- Two disks (`App\Aibus\Support\Disks`): `internal` (resources/, only read) and `home` (the home folder). The standard is
  copied to `<home>/standard/` on `serve` and `skill:install`.
- The skill is `resources/skill/aibus.md` filled in by `App\Aibus\Skill\SkillText`; a new tool or type shows up in it by
  itself (a test checks every tool and type is named).
- The MCP server serves the full skill (`App\Aibus\Mcp\Skills\AibusSkill`, `BusServer::$skills`, laravel/mcp's skills
  extension): `skill://aibus/SKILL.md` plus the standard as `skill://aibus/standard/v2/...`. `skill:install` writes
  only a small wrapper (`SkillText::WRAPPER`) that points there or to `aibus skill:show`, and only replaces files
  carrying `SkillText::MARKER`.

## Remote buses (drivers)
- A bus has at most one remote, set when the bus is added: a driver name (`buses.remote`), that driver's settings
  (`buses.remote_settings`, secrets included) and the handle the remote gave for them (`buses.remote_handle`). There
  is no separate list of remotes.
- Drivers are listed in config `aibus.remote_drivers` (name => class implementing
  `App\Aibus\RemoteDrivers\RemoteDriver`: its settings, checks, `where` and `connect`). The rest of aibus only knows
  `App\Aibus\Remote\Remote` (identify, push, pull with an opaque cursor) and its value objects in `app/Aibus/Remote`;
  nothing outside `app/Aibus/RemoteDrivers/<Name>` knows a driver's details. The relay driver is
  `app/Aibus/RemoteDrivers/Relay` (`react/http`, system lookup for `*.test`, optional CA file).
- `RemoteSync`: one sync per bus at a time, outbox in order, then pull after the cursor. A remote bus is a cache plus
  outbox: events carry `remote_state` (`pending`, `sent`, `received`, `refused`), `remote_seq` (the remote's order),
  `remote_ref`, `client_ref`, `remote_error`. Threads replay in the remote's order; `BusStore::rebuildItem()`
  recomputes an item. Pulled events go through `BusStore::receive()`, which fires the post listeners.
- A connect line (`App\Aibus\Remote\ConnectLine`) is a remote's settings in one line to paste: `aibus-remote:<driver>:`
  + base64url (no padding) of a JSON object of string settings, every key optional. The relay shows them; the TUI
  form's first field and `bus:add`/`bus:remote --connect` read them. It can hold a token: treat it as a secret.
- Agents may add buses and change remote settings (`bus_add`, `bus_remote`), never a secret: the server refuses
  secret keys from an AI connection. A remote without its secrets is stored with an empty handle: `BusRemote::waiting()`.
  It is not synced and refuses posts; the answer carries `command` (`RemoteDrivers::credentialsCommand`) for the user.
  Removing a bus or its remote stays with the user.
- Never log or print a secret setting; lists show `…last4`. Tests use `Tests\Support\FakeRelay` (an in-memory
  driver, registered in config `aibus.remote_drivers`) or `startFakeRelay()` (the relay API over HTTP with `php -S`,
  used with the real relay driver), never a real relay.

## TUI (phase 4, on the TUI package since 2026-12-19)
- `aibus tui` is `App\Aibus\Tui\AibusScreen`: the package's `TabbedViewer` (title: the bus shown; right: when it last
  synced) with one `Tab` per tab in `Tui/Tabs`: `ItemsTab` (Open and Closed), `AgentsTab`, `HistoryTab`, `BusesTab`, `SettingsTab`, on
  the base `BusTab` (shared keys b, R, S, q, Ctrl+C/D; a yes/no question; a one-line input; a view inside the tab
  that takes Esc). `BusData` loads everything from the service on every event it pushes. It is a client of the API
  only (`App\Aibus\Tui\Backend`, `ServerBackend`). Esc twice quits (the package's rule), as `q` does.
- The bars (`BusData::busBar()`, `typeBar()`) are drawn by the tab itself, with the package's `Bar::stack()`. Open and Closed show a table or cards
  (`ItemCard` on the package's `CardList`, the chosen item's thread next to them). `TuiSettings` keeps that choice in the `.env`
  (`AIBUS_TUI_ITEMS`); nothing saved is the table, and only a first `aibus setup` saves the cards. Keep both styles working and tested.
- Keys can come several at a time before a draw, so what a key acts on comes from the selected row (`followChosen()`), never from what
  was drawn last.
- A thread is a `ThreadView` on the package's `ScrollablePreview`. Enter on the Buses tab opens `BusView`: the bus,
  its watchers and its remote; its remote settings form is built from the driver's settings (`remote.drivers`), so
  every driver works there; secrets are typed hidden. The form is aibus's own (`RemoteForm`, on the package's
  `TextInput` and `Theme`): the package's `Form` cannot fill fields from a connect line yet.
- Tests drive the screen with `Tests\Support\ApiBackend` (on `InProcessApi`) and read it with `renderWidget()`.

## MCP server (`laravel/mcp`)
- One server: `BusServer` (`app/Aibus/Mcp`), registered in `bootstrap/ai.php` as `bus` and started with
  `aibus mcp:start bus`. `mcp:inspector bus` opens the MCP Inspector (not in production).
- Tools live in `app/Aibus/Mcp/Tools` (`make:mcp-tool` puts them in `app/Mcp/Tools`: move them), one class each,
  snake_case `#[Name]`, a `#[Description]`, listed in `BusServer::$tools`. The bus tools extend `BusTool`: thin calls
  to the server through `App\Aibus\Mcp\BusConnection`.
- Which AI a process is comes from the MCP client's name in the handshake (`App\Aibus\Mcp\Methods\RecordingInitialize`, config
  `aibus.clients`). Any other client names itself: the bus tools answer "tell aibus who you are" until it calls
  `bus_session` with `agent` (`claude@matthijs`), which becomes the connection's session.
- **Every tool says what it does:** `#[IsReadOnly]` for reads, `#[IsReadOnly(false)]` for anything that changes
  something (also `#[IsDestructive]` where it applies). A test fails for a tool without the mark.
- `laravel/mcp` validates with Laravel's validator, so `bootstrap/providers.php` registers the translation and
  validation providers.
- **stdout is the protocol.** Nothing but JSON-RPC may be written there: no `echo`, dumps or output from tools. Never
  log titles, bodies or results of bus items.
- Tests: `tests/Feature/Aibus/Mcp/McpServerTest.php` uses the package's helpers (`BusServer::tools()`, `BusServer::tool(...)`)
  plus a real `mcp:start bus` process (`callThroughMcp()` in `tests/Pest.php`).

## The standard as code (the ABMS package)
- The rules are in `thevoscache/mcp-suite-abms` (`packages/abms` in the workspace), shared with the relay server: how a
  message is written and read, `Thread` (states and who may post what) and `BusChecks`. aibus holds no copy (a test checks
  it); a rule changes in the package. The text of the standard stays here, in `docs/standard/`.
- **Every bus is on a version** (`buses.standard`): local buses on version 2, a remote bus on what its remote says
  (`RemotePage::$standard`, `RemoteError` `wrong_version`). `MoveToVersion2` moves a bus, never back; `BusStore` writes and reads
  in the bus's version. On version 1 everything stays as in 0.5.0, its faults too: `V1\MessageFormat` and `replayV1()`.
- On version 2 `items` holds the review places of a `PR` (`reviewers`, `places`) and `events.problems` why a message from a
  remote does not count; both follow from the texts (`Thread::fromTexts()`, `rebuildItem()`).
- Test messages, one per type: the package's `Testing\V1Messages` and `V2Messages`. A test fails when a type file in
  `docs/standard/<version>/types/` has none.

## Conventions
- PHP 8.3 to 8.6: `config.platform.php` is 8.3.0; no 8.4-only language features (Rector's PHP 8.3 set). PSR-12 via
  Pint, 4-space indent. `composer check` (Pint, Larastan level 8, Rector) passes before anything is done. Classes `StudlyCase`, methods and variables `camelCase`.
- Commands live in `app/Commands`. Every command gets a test in `tests/Feature` (`FooCommand` → `FooCommandTest`).
- Commands are grouped by what they act on (`bus:`, `item:`, `serve:`, `service:`, `skill:`); only `setup`,
  `tui` and `wait` stay at the top level (`wait` is the command agents run). The class name follows the name: `item:list` →
  `ItemListCommand`.
- Write files that matter atomically (temp file + rename).
