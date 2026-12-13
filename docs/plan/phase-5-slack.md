# Phase 5: Slack remote

## Goal

A bus synced with a Slack channel, so agents on different laptops (and people in the channel) share it, in the
standard format.

## Before it starts

- [ ] Phase 4 is done.
- [ ] A test Slack channel and a token to use for it.
- [ ] Checked: whether a user token can read the private channel without an app installed by a workspace admin.
- [ ] Checked: Slack's current rate limits for `conversations.history` and `conversations.replies` for our kind of
  token or app.
- [ ] Decided: a user token or an internal Slack app's bot token (open decision; after trying both with
  `remote:test`).
- [ ] `react/http` added for non-blocking Slack calls.
- [ ] A second laptop (or a second home with its own server) to test a hand-over between two machines.

## Builds

- Tables `remotes` (with tokens) and `remote_cursors`; `remote:add` (token asked hidden), `remote:list` (token shown
  as `xoxp-…last4`), `remote:test` (auth, channel access, scopes); `bus:add --remote --channel`.
- `SlackRemote`: push with the outbox (events with remote state `pending`), pull of the history and the watched
  threads, Slack ids for events (`slack:<channel>:<ts>`), mentions for `ADDRESSED TO`, edits and deletes, claim
  order by `ts`, backfill (`AIBUS_SLACK_BACKFILL_DAYS`, default 7). Rendering and parsing through the phase 1
  `MessageFormat`; nothing Slack-specific in the format.
- `JOINED` / `LEFT` posted to the remote.
- `aibus sync [--bus=]`; the server pulls every `remote_interval` seconds.
- TUI: remotes (add, test) and the sync state per remote bus.

## Not in this phase

A second remote type, more than one remote per bus, push from Slack (Events API / Socket Mode).

## Validation

- [ ] A `team` bus is configured on the test channel; `remote:test` passes.
- [ ] An aibus post appears in the channel in the standard format and a person can read it.
- [ ] A person's message appears on the bus as information.
- [ ] A reply in a Slack thread reaches the item's thread.
- [ ] Two agents on two laptops hand a task over through the channel.
- [ ] Two claims at once: the one with the lowest `ts` holds the task; the other is told it lost.
- [ ] A post made while Slack cannot be reached is queued and sent later.
- [ ] A second pull adds nothing twice.
- [ ] Bodies over 3,000 characters are refused on the remote bus before anything is queued.
- [ ] Tokens never appear in bus data, logs, MCP output, API results or command output.
- [ ] A slow or failing Slack call does not block other clients of the server.
