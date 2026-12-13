# Phase 1: the bus standard as code

Status: built (2026-12-13), tests in `tests/Unit/Standard`. Not committed yet.

## Goal

The message standard v1 ([`docs/standard/v1/`](../standard/v1/README.md)) built as plain PHP: a model, a renderer,
a parser and the checks. No storage, no server, no transport. Everything later builds on this.

Phase 1 has two halves: writing the standard (done) and building it as code (this file's "Builds").

## Before it starts

- [x] Phase 0 is done.
- [x] Standard v1 is written and agreed line by line (`81694cb`, `4d3ea3d`, moved to `v1/` in `81ef510`).
- [x] The user says to start building (2026-12-13).

## Builds

- **Message model:** every v1 type, which are opening messages and which are replies, which replies each thread
  allows, which need `ADDRESSED TO`, a body, refs. `FAILED` stays out (concept type).
- **Item states:** the states per opening type (task: open → claimed → done; released back to open; closed) and the
  allowed changes, as plain functions.
- **`MessageFormat` (v1):** render a message to text and parse text back. Parsing also handles:
  - a person's message without `🤖`, kept as information;
  - a `🤖` message that does not follow the standard (no id, unknown id, wrong opening type, wrong thread), marked as
    such.
- **Context as input:** without storage, the checks get what they need passed in: the thread (the opening message and
  its replies; none when the id does not exist, which also tells a new `FYI` from an `FYI` reply), whether the bus is
  local or remote, and the depth of a referenced task.
- **`BusChecks`:** the standard's rules (header, TLDR 3–200 characters, project name, body per type, at most 10
  refs, the PR link as first ref, allowed replies, who may post what), secrets (the mdvrc patterns), body size
  (20,000 local, 3,000 remote), nothing addressed to yourself, chain depth (given the depth of a referenced task;
  above 3 is refused).
- **Ids:** the type prefix plus 6 uppercase characters (`TK-`, `AS-`, `FY-`, `PR-`, `CK-`).
- The skill text moved to phase 2.5.

## Not in this phase

Storage, the rate limit (needs storage), sessions, the server, MCP bus tools, remotes, `FAILED`.

## Validation

- [x] For every file in `docs/standard/v1/types/` (except `failed.md`) there is a test that renders the type and
  parses it back to the same message.
- [x] The examples in the standard's files parse as the standard says (made-up fixtures only, never copied from a
  real channel).
- [x] A person's message is read as information; each kind of non-standard `🤖` message is marked as not following
  the standard.
- [x] Each check in `BusChecks` has a test that refuses a bad message and one that accepts a good one: secret, size
  (local and remote), self-address, chain depth above 3, a reply a thread does not allow, a claim by someone other
  than the addressee, a review of your own PR, a `CLOSED` by someone other than the poster.
- [x] The state functions refuse every change the standard does not allow.
- [x] Body lines that start with `- `, `REFS:` or `SIGNED BY:` do not break parsing.
- [x] Header: the project name rules (lowercase, digits, `-`, at most 40), the TLDR of 3–200 characters counted as
  characters (with 🤖 and accents), a TLDR that contains ` - `, and the three header shapes (project, AI id for
  `JOINED`/`LEFT`, none for the `CHECK IN` types).
- [x] `FYI` without a project: `🤖 FYI - staging - down until 14:00` is refused (it reads as a project name).
- [x] Refs: each kind parses (issue, `repo:path#line`, a link, a bus id); more than 10 is refused; a `PR` without its
  link as the first ref is refused; a link with `user:password@` is refused.
- [x] `ADDRESSED TO:` only counts on line 2 and holds one addressee; `REQUEST CHANGES` and `CHECK IN REQUEST` without
  it do not follow the standard; `REQUEST CHANGES` addressed to someone other than the PR's poster is refused.
- [x] Who may post: `UPDATE`, `DONE` and `RELEASED` only by the holder; an `ASK` in a task thread only by the holder
  and only one open at a time; an `UPDATE` in a `PR` thread only by the PR's poster; `CHECK IN` only by the
  addressee; something already done, merged or closed cannot be closed again.
- [x] Signature: no empty line above it, not the last line, or an id whose prefix does not fit (a `MERGED` with a
  `TK-` id) do not follow the standard.
- [x] `CLAIMS:` is read only on `LEFT`, right below line 1.
- [x] `FAILED` is read as a known concept type, not an unknown type, and changes nothing.
- [x] An `ANSWER` in a task thread without an open `ASK` is kept, marked as not following the standard, and changes
  nothing; aibus refuses to post one (agreed 2026-12-13, written in `answer.md`).
- [x] `docs/standard/v1/README.md` no longer says nothing is built.
- [x] The phase 1 code has no dependency on files, the database or the network.
