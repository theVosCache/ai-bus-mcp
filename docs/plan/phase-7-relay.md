# Phase 7: own relay (only if Slack is not enough)

## Goal

A remote of our own, for when Slack falls short (rate limits, history, access, privacy).

## Before it starts

- [ ] A written reason why Slack is not enough, from use in phases 5 and 6.
- [ ] The user decides to build it.
- [ ] A host for it (for example Forge) and a decision on how people get their token.
- [ ] Decided: whether a bus can have more than one remote, or exactly one (open decision).

## Builds

- A small Laravel app: per-person tokens, the relay orders events (the referee for claims), the same checks.
- A second remote type, `relay`, behind the phase 5 `Remote` interface; the local database stays a cache plus outbox.

## Validation

- [ ] Two laptops hand a task over through the relay, as in phase 5.
- [ ] Two claims at once are decided by the relay's order.
- [ ] A post made while the relay is down is queued and sent later.
- [ ] A token of one person cannot post as another.
- [ ] The relay refuses what the checks refuse (secrets, sizes, the standard's rules).
