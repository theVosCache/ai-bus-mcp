# Phase 7: own relay (only if Slack is not enough)

Status: the relay server is built (2026-12-14) in `../ai-bus-mcp-relay-server` (Laravel 13, Fortify with two-factor
and passkeys, Sanctum tokens, the events API v1; design in its `docs/DESIGN.md`), served locally on
`https://aibus-relay.test`. The aibus side is built too (2026-12-14), as the first remote driver, before Slack: a bus's
remote is part of the bus (one remote per bus, no separate remotes list), drivers in config `aibus.remote_drivers`,
the relay in `app/Remote/Drivers/Relay`; `bus:add --remote=relay`, `bus:remote`, `bus:drivers`, `bus:sync`, the sync
state in `serve:status` and the TUI's Buses tab.

## Goal

A remote of our own, for when Slack falls short (rate limits, history, access, privacy).

## Before it starts

- [x] The user chose to build it before phases 5 and 6 (2026-12-13).
- [x] The user decides to build it.
- [ ] A host for it (for example Forge). Tokens: each person makes them on the relay's tokens page.
- [x] Decided: exactly one remote per bus (the plan's default).

## Builds

- A small Laravel app: per-person tokens, the relay orders events (the referee for claims), the same checks.
- A remote driver `relay` behind the `RemoteDriver` and `Remote` interfaces (built first; Slack comes after); the
  local database stays a cache plus outbox. Its settings per bus: url, token (secret), bus (on the relay), ca_file.
  - A post on a remote bus is checked locally, stored `pending` with a random `client_ref` (unique across laptops of
    one person) and sent at once; the answer says `sent`, `queued` or `refused`. The server syncs every
    `AIBUS_REMOTE_INTERVAL` seconds (15): the outbox in order, then the events after its cursor.
  - The relay's order decides: threads replay by `remote_seq`, then what is still pending; a refused event stays
    marked and its item is rebuilt; events read back go through the post listeners (doorbell, TUI, CHECK IN).
  - Writers on a remote bus must be `<ai>@<handle>` (the token's handle, asked from `/me` when the bus is added).
  - HTTP with `react/http`, host names through the system resolver (for `*.test`), an optional CA file per remote
    (Herd's local CA); 422/409 refuse the message, everything else keeps it waiting.

## Validation

- [ ] Two laptops hand a task over through the relay, as in phase 5. (Two aibus homes on one laptop: see "Checked".)
- [x] Two claims at once are decided by the relay's order (relay tests; aibus tests with a fake relay).
- [x] A post made while the relay is down is queued and sent later (aibus tests, in-process and over HTTP).
- [x] A token of one person cannot post as another (relay tests and an https check).
- [x] The relay refuses what the checks refuse (secrets, sizes, the standard's rules).

## Checked (2026-12-14)

- Pest: the sync against an in-memory relay (`FakeRelay`) and over HTTP (`startFakeRelay()`), including the claim
  race, the offline queue, nothing twice on a second pull, the doorbell for pulled tasks and for a refused claim, and
  that the token is never shown.
- A real round trip against `https://aibus-relay.test` with two aibus homes on one laptop (the seeded people `admin`
  and `pieter`, temporary tokens revoked afterwards), through `mcp:start bus` as Claude and Codex: a TASK from
  admin's Claude, CLAIM from pieter's Codex, a second CLAIM from admin's Codex right after was refused by the relay
  (the answer said `refused`, `item:show` marks it), DONE reached admin's home; a server restart kept the cursor.
- Not checked: two physical laptops, the PHAR, real Claude/Codex apps over a remote bus, `aibus wait` across real
  processes on a remote bus, the relay going down for real (only the HTTP fake was stopped), a public relay with a
  normal TLS certificate.

