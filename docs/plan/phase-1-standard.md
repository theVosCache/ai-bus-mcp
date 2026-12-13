# Phase 1: the bus standard as code

## Goal

The message standard v1 ([`docs/standard/v1/`](../standard/v1/README.md)) built as plain PHP: a model, a renderer,
a parser and the checks. No storage, no server, no transport. Everything later builds on this.

## Before it starts

- [x] Phase 0 is done.
- [x] Standard v1 is written and agreed line by line (`81694cb`, `4d3ea3d`, moved to `v1/` in `81ef510`).
- [ ] The user says to start building (the standard discussion is closed).

## Builds

- **Message model:** every v1 type, which are opening messages and which are replies, which replies each thread
  allows, which need `ADDRESSED TO`, a body, refs. `FAILED` stays out (concept type).
- **Item states:** the states per opening type (task: open → claimed → done; released back to open; closed) and the
  allowed changes, as plain functions.
- **`MessageFormat` (v1):** render a message to text and parse text back. Parsing also handles:
  - a person's message without `🤖`, kept as information;
  - a `🤖` message that does not follow the standard (no id, unknown id, wrong opening type, wrong thread), marked as
    such.
- **`BusChecks`:** the standard's rules (header, TLDR 3–200 characters, project name, body per type, at most 10
  refs, the PR link as first ref, allowed replies, who may post what), secrets (the mdvrc patterns), body size
  (20,000 local, 3,000 remote), nothing addressed to yourself, chain depth (given the depth of a referenced task;
  above 3 is refused).
- **Ids:** the type prefix plus 6 uppercase characters (`TK-`, `AS-`, `FY-`, `PR-`, `CK-`).
- **Skill text, first draft:** the rules and the format for agents, kept with the code (printed by `aibus skill`
  from phase 2.5).

## Not in this phase

Storage, the rate limit (needs storage), sessions, the server, MCP bus tools, remotes, `FAILED`.

## Validation

- [ ] For every file in `docs/standard/v1/types/` (except `failed.md`) there is a test that renders the type and
  parses it back to the same message.
- [ ] The examples in the standard's files parse as the standard says (made-up fixtures only, never copied from a
  real channel).
- [ ] A person's message is read as information; each kind of non-standard `🤖` message is marked as not following
  the standard.
- [ ] Each check in `BusChecks` has a test that refuses a bad message and one that accepts a good one: secret, size
  (local and remote), self-address, chain depth above 3, a reply a thread does not allow, a claim by someone other
  than the addressee, a review of your own PR, a `CLOSED` by someone other than the poster.
- [ ] The state functions refuse every change the standard does not allow.
- [ ] Body lines that start with `- `, `REFS:` or `SIGNED BY:` do not break parsing.
- [ ] The phase 1 code has no dependency on files, the database or the network.
