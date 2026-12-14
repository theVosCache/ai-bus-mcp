# Phase 5: Slack remote

Status: planned (2026-12-14), after reading the Slack Web API reference (docs.slack.dev). The full findings are in
[`research/slack-api.md`](../research/slack-api.md).
Builds on the relay remote work that is not committed yet (`app/Remote`, schema step 2, the outbox and `receive()` in
`BusStore`): Slack is the second type behind the same `Remote` interface, which this phase makes general enough for
both.

## Goal

A bus synced with a Slack channel, so agents on different laptops (and people in the channel) share it, in the
standard format.

## What Slack gives us (and what it does not)

From the reference, checked 2026-12-14. "Not in the docs" means it has to be tried (step 1 below).

| Topic | What the docs say | Source |
|---|---|---|
| Tokens | User token `xoxp-`: acts as the user, reads every channel the user is in, posts as the user. Bot token `xoxb-`: posts as the app, reads only channels the bot was invited to. App-level `xapp-`: only for Socket Mode. | [tokens](https://docs.slack.dev/authentication/tokens) |
| Getting a token | OAuth needs an HTTPS `redirect_uri`, so no OAuth flow on a laptop. An internal app's install page shows both tokens to copy. Whether an app needs admin approval is a workspace setting. | [installing-with-oauth](https://docs.slack.dev/authentication/installing-with-oauth), [distribution](https://docs.slack.dev/app-management/distribution) |
| Token rotation | Opt-in, cannot be turned off again; tokens then expire after 12 h. We leave it off. | [token rotation](https://docs.slack.dev/authentication/using-token-rotation) |
| Scopes | `chat:write` (post, update, delete), `channels:history` / `groups:history` (history, replies), `channels:read` / `groups:read` (`conversations.info`), `users:read` (`users.info`). `auth.test` and `chat.getPermalink` need none. | method pages under [reference/methods](https://docs.slack.dev/reference/methods) |
| Rate limits | Per method, per workspace, **per app**. `conversations.history` / `replies` / `info`: Tier 3 (50+/min). `users.info`: Tier 4. `chat.postMessage`: about 1 per second per channel. A 429 carries `Retry-After` (seconds) and only blocks that method. | [rate-limits](https://docs.slack.dev/apis/web-api/rate-limits) |
| The 2025 change | Since 29 May 2025, history and replies drop to 1/min and 15 messages for **unlisted distributed** apps. Internal apps are exempt (Tier 3, `limit` up to 999/1000). So: an internal app only. | [conversations.history](https://docs.slack.dev/reference/methods/conversations.history) |
| Threads | A reply needs `thread_ts` of its parent. Plain replies are read with `conversations.replies` (parent first, then oldest first). Not in the docs whether they ever show in history (only `thread_broadcast` does). A parent carries `reply_count` and `latest_reply`. | [conversations.replies](https://docs.slack.dev/reference/methods/conversations.replies), [retrieving-messages](https://docs.slack.dev/messaging/retrieving-messages) |
| `ts` | Unique per channel; "actually message IDs". Not in the docs: that `ts` order is arrival order across posters. | retrieving-messages |
| Edits, deletes | An edited message comes back with an `edited` object and the new text. A deleted one simply no longer comes back. Polling sees both only for messages it reads again. | [message events](https://docs.slack.dev/reference/events/message) |
| Text | Escape only `&`, `<`, `>`. Text over 40,000 characters is cut off; about 4,000 is recommended. Slack changes text on the way back (URLs as `<url>`, emoji as `:name:`, mentions as `<@U…>`). | [formatting](https://docs.slack.dev/messaging/formatting-message-text), [chat.postMessage](https://docs.slack.dev/reference/methods/chat.postMessage) |
| Metadata | `metadata` (`event_type` + `event_payload`) on a post, read back with `include_all_metadata`. Visible to every app in the workspace. The docs contradict each other on whether only apps may post it. | [message-metadata](https://docs.slack.dev/messaging/message-metadata) |
| Socket Mode | Real time over a WebSocket with an `xapp-` token, no public URL. At most 10 connections per app, and each event goes to **one** of them. | [socket mode](https://docs.slack.dev/apis/events-api/using-socket-mode) |
| RTM | Not available to new apps. | [legacy RTM](https://docs.slack.dev/legacy/legacy-rtm-api) |

## Design

### Tokens: one internal app per person

- aibus ships a Slack app manifest (`aibus remote:manifest slack` prints it): an internal app with the scopes above
  and no events, no Socket Mode, no rotation. Each person creates the app from it in their workspace (one click),
  installs it and copies a token into `aibus remote:add`. Where the workspace needs admin approval, the person asks
  for it once.
- **Per person, not one shared bot:** each app has its own rate budget, and a token is revoked per person. One shared
  bot would put every laptop on one budget of about 50 history calls a minute, and everyone would post as the same
  app.
- **Which token** from that app (open decision, decided after step 1): the user token posts as the person (matches
  "your Claude posts as you"); the bot token posts as the app (the signature says whose agent) and needs the bot
  invited to the channel. `remote:add` accepts both and records which it is.
- The remote's handle (the person part of the agent ids, as for the relay) is asked at `remote:add`. `auth.test`
  gives the Slack user id and team; they are stored with the remote.

### The `Remote` interface, made general

The relay work assumes an integer `seq`, one `after` cursor, a push without a parent and a `client_ref` the remote
keeps. Slack has none of these. Schema step 2 has not shipped, so it is changed in place:

- `push(channel, text, clientRef, ?parentRef)` answers `{seq, ref}`. Slack: `chat.postMessage` with `thread_ts` =
  the parent's ref. The relay ignores `parentRef`.
- `pull(channel, cursor)` answers `{events, cursor}`, where the cursor is an **opaque string** each type reads
  (relay: the `after` number; Slack: JSON, below). `remote_cursors.after` becomes `cursor` (text).
- Events get `remote_ref` (text: Slack `ts`, relay `seq`) and `remote_parent_ref` next to `remote_seq`.
- **`remote_seq` from `ts`:** `ts` without its dot as an integer (`1702556400.000100` → `1702556400000100`): unique
  per channel, fits 64 bits, and orders like `ts`. So `BusStore`'s thread order (`remote_seq`) and `rebuildItem` stay
  as they are.
- A pulled event has the relay's shape (`seq, id, type, writer, addressed_to, text, created_at`) plus `ref`,
  `parent_ref`, `edited`, `deleted`. The relay fills `id/type/writer` itself; `SlackRemote` parses the cleaned text
  with `MessageFormat`.

### Text: out and back

- **Out:** the text from `MessageFormat::render`, with only `&`, `<`, `>` escaped. `chat.postMessage` with
  `mrkdwn=false`, `unfurl_links=false`, `unfurl_media=false`, so Slack shows it as written. 3,000 characters of body
  plus header and signature stays under the 4,000 Slack recommends.
- **Back:** a `SlackText` cleaner runs **before** `MessageFormat::parse`. It turns `:robot_face:` into `🤖` if Slack
  sends that, unescapes `&amp; &lt; &gt;`, turns `<url|label>` and `<url>` into the URL, and `<@U…>` into `@name`
  (names from `users.info`, cached in the database). Without this every aibus message would read as a person's
  message, and REFS lines would not parse. Step 1 records what Slack really sends back; the cleaner gets a test per
  case.
- Nothing Slack-specific goes into the standard or `MessageFormat`.

### Pull: one window read, then the threads that changed

`conversations.history?oldest=<last ts>` never brings back an old parent that just got a reply, so the cursor is
not one number. Each pull (every `remote_interval`, default 60 s):

1. **The window:** `conversations.history` from the oldest **open** item's parent `ts` (at most
   `AIBUS_SLACK_BACKFILL_DAYS`, default 7, back), paged with `cursor`, `limit=200`. New parents become events; known
   parents are compared on `reply_count`, `latest_reply` and `edited`.
2. **The threads:** `conversations.replies` only for parents whose `latest_reply` is newer than the cursor says.
3. **Open items older than the window** (a task open for weeks): their thread is read on a slower round (every 10
   minutes, a few per pull).
4. The cursor (JSON) keeps per parent `ts` its last `latest_reply` and `reply_count`, and the oldest `ts` read.

Budget: a quiet channel costs one history call a minute; a busy one a few replies calls more. Far below Tier 3 on a
per-person app. A 429 waits for `Retry-After` for that method only; other buses and clients go on.

- **First pull** of an existing channel reads the backfill window, so open `TASK`s, `ASK`s and `PR`s are there from
  the start.
- **Events from Slack** get the id `slack:<channel>:<ts>`; a second pull adds nothing twice (the existing
  `(bus, remote_seq)` unique key).
- **People:** a message without 🤖 (after cleaning) is a person's message in its thread, as in PLAN.md.
- **Edits and deletes:** only inside the window read again. An edit replaces the event's text and rebuilds the item;
  a parent that is gone marks its events removed. Older edits and deletes are not seen; PLAN.md says so.

### Push: the outbox

- A write stores the event `pending` (as now) and the server sends the outbox at once and on every pull, in event
  order per bus, at most one post a second per channel.
- **A reply waits for its parent:** it is sent only when the parent event has a `remote_ref`.
- **No double posts:** Slack keeps no `client_ref`. When a send fails without a clear answer (a timeout), the event
  stays `pending` and is marked `uncertain`. The next pull compares new messages from **our own** Slack user/bot with
  the uncertain events (cleaned text equal); a match marks the event `sent` with that `ts` instead of storing a second
  copy. Only an uncertain event that the next pull does not find is sent again. A clear failure (`ratelimited`,
  connection refused) is retried as now.
- **Errors:** `invalid_auth`, `token_revoked`, `missing_scope`, `not_in_channel`, `channel_not_found`, `is_archived`
  keep the event queued, set the remote's state to failed with a plain sentence for the TUI and `remote.failed`, and
  stop sending on that bus until `remote:test` passes or the user resyncs.

### Claims: lowest `ts` holds

- Slack refuses nothing, so the relay's "refused for good" answer never comes. `rebuildItem` already orders the
  thread by `remote_seq` and skips replies the thread does not allow: the `CLAIM` with the lowest `ts` holds the task
  without extra code.
- **Telling the loser:** after a pull, an event of **ours** that is `sent` but was skipped by the rebuild is marked
  `refused` ("Another agent claimed this task first in Slack"). The session is woken for it, as for a new item.
- The docs do not promise that `ts` order is arrival order. It does not need to be: every laptop reads the same `ts`
  and applies the same rule, so they agree on who holds the task. The plan says this; it does not claim Slack is a
  referee.
- The same rule covers any reply the thread rules refuse in hindsight (a `DONE` after someone else's `RELEASED`).

### `ADDRESSED TO` and mentions

- A remote gets a small map from agent user (`pieter`) to Slack user id (`U0…`): `aibus remote:people <remote>`
  (list, set). With a mapping, a post addressed to `codex@pieter` also mentions `<@U0…>` on its first line, so Pieter
  gets a notification. The cleaner turns the mention back into `@name`; the `ADDRESSED TO:` line stays the source of
  truth.
- Without a mapping nothing is mentioned. A suggestion comes from `users.info` names, but is never applied unasked.

### Configuration and commands

- `aibus remote:add <name> --type=slack` asks the token hidden and the handle; checks it with `auth.test`; stores the
  token kind (user or bot), team and Slack user id. `remote:list` shows `xoxp-…last4`.
- `aibus bus:add <name> --remote=<remote> --channel=<C…>` checks the id with `conversations.info` (channel exists,
  private or not, archived or not) and that the token can read it (one `conversations.history?limit=1`). The channel
  check is per remote type (relay: a bus name; Slack: `C`/`G` + letters and digits).
- `aibus remote:test <name>`: `auth.test`, then per bus the channel check, and which scopes are missing (from the
  `missing_scope` answer's `needed`).
- `aibus remote:manifest slack`: prints the app manifest.
- `aibus sync [--bus=]`: pull and send now.
- TUI: remotes (add, test) and per remote bus: last pull, queued posts, failed state.

## Steps

1. **Spike against a test workspace** (a throwaway script in the scratchpad, not in the app). Post a standard message
   with each token kind and read it back, and record:
   - what the 🤖 header, `&`, `<`, `>`, URLs, mentions and the `REFS:` lines look like coming back;
   - whether `metadata` can be posted with a user token and with a bot token;
   - whether plain thread replies ever show in `conversations.history`;
   - what a deleted parent that still has replies looks like;
   - whether a second person can install the same internal app and get their own user token (or needs their own app);
   - whether the workspace asks for admin approval for an internal app.
   The answers go into this file; the token decision is made with them.
2. Generalise the `Remote` interface, schema step 2 and `BusStore` (opaque cursor, `remote_ref`, parent ref,
   `uncertain`, refused-after-rebuild); the relay keeps working (its tests pass unchanged).
3. `SlackText` (out and back) with a test per case from step 1.
4. `SlackRemote` + `SlackConnector` on `react/http`: push, pull (window, threads, old open items), 429 handling,
   errors. Tested against a fake Slack (recorded answers), never the real API in the suite.
5. Commands: `remote:add --type=slack`, `remote:test`, `remote:manifest`, `remote:people`, `bus:add --channel`,
   `sync`; TUI sync state.
6. Validation below, with two homes (or two laptops) on the test channel.

## Before it starts

- [ ] Phase 4 is done.
- [ ] The relay remote work in `app/Remote` is committed, or this phase continues it in the same change.
- [ ] A test Slack workspace or channel where an internal app may be installed.
- [ ] Step 1 is done and its answers are written here.
- [ ] Decided: user token or bot token (open decision in PLAN.md).
- [x] `react/http` is added (with the relay work).
- [ ] A second laptop (or a second home with its own server) to test a hand-over.

## Not in this phase

- **Socket Mode / Events API.** No public URL is needed for Socket Mode, but each event goes to one of at most 10
  connections per app, so with a shared app it cannot feed every laptop. With one app per person it could serve as a
  "pull now" doorbell for that laptop only; later, if a 60 s delay is too slow.
- Message metadata as the carrier of ids: the text of the standard is enough, and user tokens may not be able to
  post it.
- Token rotation, OAuth from aibus, a Slack Marketplace app.
- A second remote per bus; reactions as state (for example ✅ on done).
- Edits and deletes older than the re-read window.

## Validation

- [ ] A `team` bus is configured on the test channel; `remote:test` passes, and names a missing scope when one is
  removed.
- [ ] An aibus post appears in the channel in the standard format, unchanged and readable for a person (no unfurls,
  no markup).
- [ ] What Slack sends back parses to the same message as what was posted (every case from step 1).
- [ ] A person's message appears on the bus as information, with mentions as `@name`.
- [ ] A reply in a Slack thread reaches the item's thread, also on a parent older than the last pull.
- [ ] A reply posted before its parent is sent waits for the parent.
- [ ] Two agents on two laptops hand a task over through the channel.
- [ ] Two claims at once: both laptops agree that the lowest `ts` holds the task; the other is told it lost.
- [ ] A post made while Slack cannot be reached is queued and sent later; a timed-out post that did reach Slack is
  not posted twice.
- [ ] A second pull adds nothing twice.
- [ ] An edit of a parent inside the window updates the item; a deleted parent is marked removed.
- [ ] A 429 waits for `Retry-After` and does not block other buses or clients.
- [ ] Bodies over 3,000 characters are refused on the remote bus before anything is queued.
- [ ] Tokens never appear in bus data, logs, MCP output, API results or command output.
- [ ] The relay remote's tests still pass after the interface change.
