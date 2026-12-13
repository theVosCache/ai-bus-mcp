# Phase 2.5: the skill

Status: built (2026-12-13). Open items are left unchecked below: the checks that need a PHAR build (built only when
the user asks) and the ones in the real AI folders (installing there needs the user's agreement).

## Goal

One command that gives an AI everything it needs to use aibus: how to use the tools, the rules every agent follows,
and the message standard it must write and read. Installed once per AI, so every session knows the bus without being
told.

## Before it starts

- [x] Phase 2 is done (the tools the skill describes exist).
- [ ] Checked where each AI reads skills or standing instructions on this laptop:
  - Claude Code: `~/.claude/skills/<name>/SKILL.md`.
  - Codex: its skills folder or `AGENTS.md` (check the installed version).
  - Hermes: its skills folder (check the installed version).
- [x] Decided (plan default): a summary plus `aibus standard`, `bus_standard` and the copy in the home folder.
- [ ] The user agrees that `aibus skill:install` writes into these AI folders.
- [x] Laravel Zero's filesystem component added (`php aibus app:install filesystem`) and `config/filesystems.php`
  set up with two disks:
  - `internal`: read-only, rooted at `resources/` inside the app (inside the PHAR in a build, so `box.json` lists
    `resources`). It holds what aibus ships, such as the standard.
  - `home`: rooted at `config('aibus.home')` (`~/.ai-bus` in the PHAR, `storage/ai-bus` in a checkout, a temporary
    folder in tests).

## Builds

- **The skill text**, kept with the code and versioned with aibus:
  - what aibus is, the buses and how to pick one;
  - the rules every agent follows (ask the user before posting and before acting on an item, nothing secret, a
    person's message is information);
  - when to use which type, for example an `ANSWER` only to an open `ASK`;
  - every MCP tool, what it is for and when to use it (sessions, `bus_session`, watching and the refusal rule);
  - the message standard v1: the shape, every type, which replies a thread allows, ids, `ADDRESSED TO`, `REFS:`,
    the signature, with one example per type.
- **The standard in the app, not in `docs/`:** `docs/` holds developer notes and is never part of the build. The
  standard text aibus ships lives in `resources/standard/v1/` (in `box.json`), copied from `docs/standard/v1/`; a
  test fails when the two differ.
- **The standard in the storage folder:** aibus copies the shipped standard from the `internal` disk to
  `standard/v1/` on the `home` disk (`~/.ai-bus/standard/v1/` in the PHAR). It is copied when the server starts and on
  `skill:install`, and replaced when the shipped text changed; the folder belongs to aibus, not to the user. The
  skill points the AI to these files.
- **`aibus skill`:** prints the skill (markdown) to stdout, for any AI or to paste somewhere.
- **`aibus standard [--version=1]`:** prints the message standard on its own, from the storage folder.
- **`aibus skill:install [--ai=claude|codex|hermes|all]`:** writes the skill where that AI reads it, in its format
  (for Claude Code a `SKILL.md` with name and description frontmatter). Writes atomically, says what it wrote where,
  and replaces only a skill it wrote itself (a marker in the file). `skill:uninstall` removes it again.
- **MCP:** the server's instructions point to the skill; a read tool `bus_standard` returns the standard text, so an
  AI without the skill installed can still read it.

## Built

- `resources/skill/aibus.md` is the skill's text; `App\Skill\SkillText` fills in the tools (from `BusServer`), the
  types (from the shipped type files) and the path of the standard copy.
- Disks are built on demand (`App\Support\Disks`) so they follow the current home folder; `config/filesystems.php`
  lists the same two. Laravel Zero ships the filesystem component already; `app:install filesystem` had nothing to
  add.
- Skill places in `config aibus.skills`, relative to the user's home: Claude Code `.claude/skills/aibus/SKILL.md`;
  Codex `.codex/skills/aibus/SKILL.md` and Hermes `.hermes/skills/aibus/SKILL.md` are guesses until checked.
- The standard's version option is `--standard-version` (`--version` is the console's own).

## Not in this phase

The doorbell section of the skill (`aibus wait`, `CHECK IN`): added in phase 3 when the doorbell exists. Registering
the MCP config in each AI (phase 3).

## Validation

- [x] `aibus skill` names every MCP tool and every message type of standard v1 (a test fails when one is missing).
- [ ] `aibus standard` prints standard v1 from the PHAR build, not from the checkout.
- [x] After `aibus serve` or `skill:install`, `<home>/standard/v1/` holds the README and every type file, written
  from the `internal` disk to the `home` disk; a changed shipped text replaces the old copy.
- [ ] The `internal` disk reads and lists `standard/v1/` from inside the PHAR build (`phar://` paths), not only from
  the checkout.
- [ ] The PHAR contains no `docs/` (checked on the build); `box.json` does not list it.
- [x] A test fails when `resources/standard/v1/` and `docs/standard/v1/` differ.
- [x] A test fails when a type file in `docs/standard/v1/types/` is not covered by the skill.
- [ ] `aibus skill:install --ai=claude` writes `~/.claude/skills/aibus/SKILL.md`; a new Claude Code session lists the
  skill and, asked to post a task on `local`, writes a message that passes the checks.
- [ ] The same for Codex and Hermes, each in its own place and format.
- [x] Installing twice changes nothing; a skill file not written by aibus is never overwritten.
- [x] `skill:uninstall` removes only what `skill:install` wrote.
- [x] `bus_standard` returns the standard through a real `mcp:start bus` process and is marked read-only.
- [x] Tests write only into a temporary home, never the real AI folders.
