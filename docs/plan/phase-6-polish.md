# Phase 6: more remotes and polish (optional)

## Goal

aibus in daily use with more than one remote and the per-bus settings proven.

## Before it starts

- [ ] Phase 5 is done and in daily use for a while.
- [ ] The user picks which items below are worth doing.

## Builds

- More than one Slack remote in use (another workspace or app token), side by side.
- Per-bus settings in use: rate limit, remote interval, backfill, who may be addressed.
- Optional: mirror only some types to a remote (for example `DONE` and `FYI` of a local bus copied to Slack).
- Optional: the SwiftBar menu bar plugin (`docs/research/menu-bar-status.md`).

## Not in this phase

A remote type other than Slack (phase 7).

## Validation

- [ ] Two remotes (two tokens) sync two buses at the same time, each to its own channel.
- [ ] Each per-bus setting changes behaviour on that bus only (a test per setting).
- [ ] If mirroring is built: only the chosen types reach the remote.
