# Phase 7: own relay (only if Slack is not enough)

Status: the relay server is built (2026-12-14) in `../ai-bus-mcp-relay-server` (Laravel 13, Fortify with two-factor
and passkeys, Sanctum tokens, the events API v1; design in its `docs/DESIGN.md`), served locally on
`https://aibus-relay.test`. The aibus side (a `RelayRemote` behind phase 5's `Remote` interface) waits for phase 5.

## Goal

A remote of our own, for when Slack falls short (rate limits, history, access, privacy).

## Before it starts

- [x] The user chose to build it before phases 5 and 6 (2026-12-13).
- [x] The user decides to build it.
- [ ] A host for it (for example Forge). Tokens: each person makes them on the relay's tokens page.
- [x] Decided: exactly one remote per bus (the plan's default).

## Builds

- A small Laravel app: per-person tokens, the relay orders events (the referee for claims), the same checks.
- A second remote type, `relay`, behind the phase 5 `Remote` interface; the local database stays a cache plus outbox.

## Validation

- [ ] Two laptops hand a task over through the relay, as in phase 5.
- [x] Two claims at once are decided by the relay's order (relay tests).
- [ ] A post made while the relay is down is queued and sent later.
- [x] A token of one person cannot post as another (relay tests and an https check).
- [x] The relay refuses what the checks refuse (secrets, sizes, the standard's rules).
