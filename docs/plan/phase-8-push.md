# Phase 8: push adapters (optional)

## Goal

Ring the doorbell without polling, where an AI client offers a way in. The push still carries ids only.

## Before it starts

- [ ] Phase 3 is done; phase 5 for the Slack part.
- [ ] The push mechanism in question is stable enough to build on (see "What we found about pushing into a running
  session" in `docs/PLAN.md`; most were experimental or in research preview on 2026-12-13).

## Builds

One adapter per AI, each optional:

- Claude Code channels (CLI, `--channels`).
- Codex app-server (`thread/resume` + `turn/start` on the shared daemon socket).
- Hermes: a webhook route or an API conversation.
- Slack: the Events API or Socket Mode instead of pulling.

## Validation

- [ ] For each adapter built: an item for that AI wakes its session without `aibus wait`, within seconds.
- [ ] The push carries ids only; the agent reads the content through the tools.
- [ ] With the adapter off, `aibus wait` still works as before.
- [ ] For Slack: a message in the channel reaches the bus without waiting for `remote_interval`.
