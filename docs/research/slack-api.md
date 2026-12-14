# Research: the Slack Web API as a remote for a bus

Status: research for phase 5 ([`plan/phase-5-slack.md`](../plan/phase-5-slack.md)). Written 2026-12-14 from the Slack
reference on docs.slack.dev. Nothing here has been tried against a real workspace yet. "Not in the docs" means the
docs do not say, and it has to be tried. Lines marked *inference* are our own reading, not what the docs say.

## The question

How can the aibus server (a long-running PHP process on a laptop, no public URL) keep a bus in sync with one Slack
channel? It has to post opening messages and replies in threads, read back the channel and its threads (people's
messages too), and do this from several laptops, each with its own token, on the same channel.

## Tokens

- **User token (`xoxp-`)**: comes from an OAuth install with `user_scope`, in `authed_user.access_token`. It has "the
  same access a user has": every public channel and every private channel the user is in. Its posts appear as the
  user, with their name and icon.
- **Bot token (`xoxb-`)**: comes from installing the app and belongs to the app. It reads only channels the bot is in,
  so the bot must be invited to a private channel. Its posts appear as the app.
- **App-level token (`xapp-`)**: made under the app's Basic Information. Only used for Socket Mode
  (`apps.connections.open`).
- **Admin approval**: a workspace setting. Some workspaces let only admins install apps, or ask for an approval
  request. Not in the docs: whether an internal (single-workspace) app is exempt.
- **OAuth on a laptop**: the `redirect_uri` "must use HTTPS". The examples call `http://` URLs and URLs with a port
  bad, and localhost is not mentioned. So aibus cannot run the OAuth flow itself.
  - *Inference:* the token is copied from the app's settings page after installing (OAuth & Permissions).
- **More than one person on one app**: acting for other users needs an OAuth flow per user. Not in the docs: whether a
  second user can authorize an internal app that is already installed and get their own `xoxp-`.
- **Token rotation**: opt-in, for bot, user and app-level tokens. Once on, tokens expire every 12 hours
  (`expires_in` 43200) and are refreshed with single-use refresh tokens. "Token rotation may not be turned off once
  it's turned on."

Sources: [tokens](https://docs.slack.dev/authentication/tokens),
[installing with OAuth](https://docs.slack.dev/authentication/installing-with-oauth),
[distribution](https://docs.slack.dev/app-management/distribution),
[token rotation](https://docs.slack.dev/authentication/using-token-rotation),
[apps.connections.open](https://docs.slack.dev/reference/methods/apps.connections.open).

## Scopes

The same for user and bot tokens.

| Method | Scope |
|---|---|
| `chat.postMessage`, `chat.update`, `chat.delete` | `chat:write` |
| `chat.getPermalink` | none |
| `conversations.history`, `conversations.replies` | `channels:history` (public) / `groups:history` (private) |
| `conversations.info` | `channels:read` / `groups:read` |
| `users.info` | `users:read` |
| `auth.test` | none |
| `reactions.add` / `reactions.get` | `reactions:write` / `reactions:read` |

The method pages list the scopes but do not say which one goes with which kind of channel. The table follows the scope
names. Source: each method's page under [reference/methods](https://docs.slack.dev/reference/methods).

## Rate limits

- **Tiers**: Tier 1 is 1+ calls a minute, Tier 2 20+, Tier 3 50+, Tier 4 100+, and some methods have a special
  limit. Limits count **per method, per workspace, per app**.
- **Per method**:
  - `conversations.history`, `conversations.replies`, `conversations.info`, `chat.update`, `chat.delete`, the
    reactions methods and `apps.connections.open`: Tier 3.
  - `users.info`: Tier 4.
  - `chat.postMessage`: special. "Generally" 1 message a second per channel, plus a workspace-wide limit of several
    hundred a minute. Short bursts are allowed, with "no guarantee" they are kept.
  - `chat.getPermalink`, `auth.test`: special, "hundreds of requests per minute".
- **The 29 May 2025 change**:
  - Which apps: "unlisted" apps, meaning apps installed outside their own organization that are not in the
    Marketplace, created or newly installed after that date.
  - For those apps, `conversations.history` and `conversations.replies` drop to Tier 1 (1 call a minute), and
    `limit` defaults to 15 and cannot go higher.
  - Internal apps, Marketplace apps and older installs keep Tier 3, with `limit` up to 999 (history) and 1000
    (replies). **An internal app is exempt.**
- **Too many calls**: HTTP 429 with a `Retry-After` header in seconds and the error `ratelimited`. The wait applies
  only to that method in that workspace.
- The stated limits assume cursor pagination; without it they are stricter.

Sources: [rate limits](https://docs.slack.dev/apis/web-api/rate-limits),
[conversations.history](https://docs.slack.dev/reference/methods/conversations.history),
[conversations.replies](https://docs.slack.dev/reference/methods/conversations.replies),
[chat.postMessage](https://docs.slack.dev/reference/methods/chat.postMessage).

## Reading: history and threads

- **`conversations.history`**:
  - Arguments: `channel`, `cursor`, `oldest` and `latest` (ts strings; defaults 0 and now), `inclusive` (only with
    `oldest` or `latest`), `limit` (default 100, max 999, 200 or fewer recommended) and `include_all_metadata`.
  - It answers with `has_more` and `response_metadata.next_cursor`. An empty `next_cursor` means the end.
  - To fetch one message: `oldest=<ts>&inclusive=true&limit=1`.
- **`conversations.replies`**:
  - Needs `channel` and `ts`: the parent's, or the `ts` of any message in the thread.
  - Also takes `cursor`, `limit` (default 1000), `oldest`, `latest`, `inclusive` and `include_all_metadata`.
  - Returns the parent first, then the replies, oldest first.
- **Thread fields**:
  - A parent has `thread_ts == ts`; a reply has the parent's `thread_ts`. A parent keeps its `thread_ts` even after
    all its replies are deleted.
  - Parents carry `reply_count` and `reply_users` (at most 5, "sometimes contains bot IDs"). `latest_reply` and
    `reply_users_count` appear in examples but are not defined.
- **Replies in history**: not in the docs whether plain replies ever show up there. The docs only say to use
  `conversations.replies` "to retrieve a message from a thread".
  - *Inference:* only a `thread_broadcast` (a reply also sent to the channel) shows in history. It carries
    `thread_ts` and `root`, a copy of the parent.
- **Subtypes**: `bot_message`, `channel_join` / `channel_leave`, `group_join` / `group_leave`, `message_changed`,
  `message_deleted`, `message_replied`, `thread_broadcast`, `me_message`, `file_share`, `channel_topic`,
  `channel_purpose`, `channel_name`, and others. `reply_broadcast` is no longer sent.
- **Edits**: an edited message comes back with an `edited` object (who and when) and the new text. "The original text
  of the message is not available."
- **Deletes**: "The original message will no longer return in history calls". The records of edits and deletes
  (hidden subtypes) do not come back in `conversations.history` either.
  - So polling notices a delete only when a message it knew is missing from a read.
  - Not in the docs: what a deleted parent that still has replies looks like.

Sources: [conversations.history](https://docs.slack.dev/reference/methods/conversations.history),
[conversations.replies](https://docs.slack.dev/reference/methods/conversations.replies),
[retrieving messages](https://docs.slack.dev/messaging/retrieving-messages),
[message events](https://docs.slack.dev/reference/events/message),
[thread_broadcast](https://docs.slack.dev/reference/events/message/thread_broadcast),
[message_deleted](https://docs.slack.dev/reference/events/message/message_deleted).

## `ts`

- `ts` is "guaranteed unique within the context of a channel or conversation". It looks like a time, but ts values are
  "actually message IDs".
- Messages are addressed by channel and `ts` in `chat.update`, `chat.delete` and `chat.getPermalink`.
- Not in the docs: that `ts` order is the order messages arrived from different posters. Replies come back "earliest
  first".
  - *Inference:* Slack's server sets `ts`, so "the lowest `ts` wins" is a rule every laptop can apply the same way. It
    is a rule we choose, not a promise Slack makes.

Source: [retrieving messages](https://docs.slack.dev/messaging/retrieving-messages).

## Writing: text and formatting

- **Length**: text over 40,000 characters is cut off with a `message_truncated` warning. About 4,000 is recommended,
  because longer text "may be split into multiple messages".
  - `markdown_text` has a limit of 12,000.
  - The page lists no `msg_too_long` error; the related errors are `msg_blocks_too_long` and `no_text`.
- **Escaping**: only `&` → `&amp;`, `<` → `&lt;`, `>` → `&gt;`. "You shouldn't encode the entire piece of text."
- **Mentions and links**:
  - `<@U…>` mentions a user (a notification only if they are in the channel).
  - `<#C…>` links a channel, `<!subteam^ID>` a user group, and there are `<!here>`, `<!channel>`, `<!everyone>`.
  - A link is `<url|text>`.
  - `link_names` now links only user groups, not people.
- **Options**:
  - `mrkdwn=false` turns off markup in the top-level text.
  - `parse=none` stops automatic links. The formatting page and the `chat.postMessage` page disagree about
    `parse=full`.
  - `unfurl_links=false` and `unfurl_media=false` stop previews.
  - With `blocks`, `text` is the fallback, and "Mobile notifications exclusively use message.text".
- **Text changes on the way back**:
  - A bare URL comes back as `<https://…>`, a labelled one as `<url|text>`.
  - Emoji can come back as `:name:`.
  - Mentions come back as `<@U…>`.
  - The answer to a post warns "Your message may mutate". The `message` in that answer is what Slack stored.
  - *Inference:* compare against what Slack stored, not what was sent, and clean the text before parsing it.

Sources: [formatting message text](https://docs.slack.dev/messaging/formatting-message-text),
[chat.postMessage](https://docs.slack.dev/reference/methods/chat.postMessage).

## Message metadata

- `chat.postMessage` and `chat.update` take `metadata={"event_type": …, "event_payload": {…}}`.
  - `event_type` may hold letters, digits, `_` and `-`, but no dots.
  - A wrong type gives an `invalid_metadata_schema` warning and the metadata is dropped.
  - No size is given, only the error `metadata_too_large`.
- **Reading it back**: `include_all_metadata=true` on `conversations.history` and `conversations.replies`. The Events
  API needs `message_metadata:read`. Not in the docs: the scope needed to read it through the Web API.
- **Who sees it**: people see the text and blocks; the metadata "is what Slack and other apps use". It is "accessible
  to any app or user who is a member of that workspace", so it is not private.
- **Who can post it**: the docs contradict each other.
  - The error tables of `chat.postMessage` and `chat.update` list `metadata_must_be_sent_from_app`: "Message metadata
    can only be posted or updated using an app-level token."
  - Every example on the metadata page uses an `xoxb-` token.
  - *Inference:* bot tokens can post it and user tokens probably cannot. Has to be tried.

Source: [message metadata](https://docs.slack.dev/messaging/message-metadata).

## Real time without a public URL

- **Socket Mode**:
  - `apps.connections.open` with an `xapp-` token gives a temporary `wss://` URL.
  - The `hello` message gives `approximate_connection_time`. Slack sends `disconnect` about 10 seconds ahead, or
    `refresh_requested`. Expect a refresh "once every few hours".
  - Every `envelope_id` must be acknowledged; no deadline is given.
  - At most **10 connections per app**, and "each payload may be sent to any of the connections".
  - Not allowed for Marketplace apps.
  - *Inference:* with one app shared by many laptops, each event reaches only one laptop, so it cannot feed every
    laptop. With one app per person it could tell that laptop to pull now.
- **Events**: `message.groups` (scope `groups:history`) for private channels, and `message.channels` for public ones
  (by the same pattern; that page was not read).
- **RTM**: "Granular permission Slack apps cannot use the RTM API". Classic apps can no longer be created.

Sources: [Socket Mode](https://docs.slack.dev/apis/events-api/using-socket-mode),
[message.groups](https://docs.slack.dev/reference/events/message.groups),
[legacy RTM](https://docs.slack.dev/legacy/legacy-rtm-api).

## Other details

- **`chat.getPermalink`**: needs `channel` and `message_ts`. A reply's link carries `thread_ts` and `cid`.
- **`conversations.info`**: gives `is_private`, `is_archived`, `is_channel` and `is_group`. `is_member` is not
  documented.
- **`chat.update`**: only your own messages; otherwise `cant_update_message`. A workspace's edit settings can give
  `edit_window_closed`.
- **`chat.delete`**: a bot token "may delete only messages posted by that bot". A user token deletes what that user
  may delete in Slack.
- **Posting under a custom name**: `username`, `icon_emoji` and `icon_url` need `chat:write.customize`. `as_user` is
  legacy, only for classic apps.
- **`users.info`**: `profile.display_name` and `profile.real_name` may be missing or empty.
- **Errors named on the method pages**:
  - auth and access: `not_authed`, `invalid_auth`, `token_revoked`, `token_expired`, `account_inactive`,
    `missing_scope`, `no_permission`
  - the channel: `not_in_channel`, `channel_not_found`, `is_archived`
  - rate limits: `ratelimited` (`chat.postMessage` also lists `rate_limited`)
  - messages and threads: `thread_not_found`, `message_not_found`, `cant_update_message`, `cant_delete_message`,
    `edit_window_closed`, `msg_blocks_too_long`
  - metadata: `invalid_metadata_format`, `invalid_metadata_schema`, `metadata_too_large`,
    `metadata_must_be_sent_from_app`
  - arguments: `invalid_cursor`, `invalid_ts_oldest`, `invalid_ts_latest`
  - reactions: `already_reacted`

## What this means for aibus

These conclusions are worked out in phase 5's plan.

- **An internal app**, so history and replies stay at Tier 3. **One app per person**, because limits are per app:
  each laptop gets its own budget, and a token can be revoked per person.
- The token is **copied from the app's page**: OAuth needs an HTTPS redirect, which a laptop does not have.
- **Reading**:
  - `history?oldest=<last ts>` never brings back an old parent that just got a reply. So the pull reads a window
    (back to the oldest open item) and calls `replies` only for threads whose `latest_reply` changed.
  - Edits and deletes are seen only inside that window.
- **Order**: `ts` works as the order of events (unique per channel). The lowest `ts` holds a claimed task.
- **Posting twice**: Slack keeps no idempotency key, so a post that timed out has to be looked for in the next read
  before it is sent again.
- **Cleaning**: text read back has to be cleaned (escapes, links, mentions, emoji) before `MessageFormat` parses it.
- **Left out**: Socket Mode (events are spread over connections) and metadata (user tokens may not be able to post
  it).

## To try against a real workspace

1. What the `🤖` header, `&`, `<`, `>`, URLs, mentions and `REFS:` lines look like when read back.
2. Whether a user token and a bot token can post `metadata`.
3. Whether plain thread replies ever show in `conversations.history`.
4. What a deleted parent that still has replies looks like.
5. Whether a second person can install the same internal app and get their own user token, or needs an app of their
   own.
6. Whether the workspace asks admin approval for an internal app.
7. Whether `ts` order holds up as the tie-break when two laptops post in the same second.
