---
title: The terminal UI
nav_order: 5
---

# The terminal UI

```bash
aibus tui
```

A full-screen view of the buses that updates live. It is a client of the server like any other, so it can stay open
while your agents work.

## Tabs

| Tab | Shows | Keys |
|---|---|---|
| Open | Open items on every bus: bus, type, state (for a `PR` also its review places, `open 1/2`), writer, addressee | Enter: the thread · `c`: close · `m`: mark a `PR` as merged · `r`: reply with an `FYI` |
| Closed | Finished items | Enter: the thread |
| Agents | Who watches which bus (on a remote also the agents of others, by their messages), and the tasks and review places they hold | `k`: send a `CHECK IN REQUEST` |
| History | Everything that happened, one day at a time | ←→: day · `p`: prune closed items |
| Buses | Every bus, the version of the message standard it is on, where it lives and its sync state | Enter: the bus and its remote · `a`: add · `d`: remove · `s`: make default |

- `c` on an `ASK` that nobody answered first asks for the reason, or for the answer you found.
- `m` is for a `PR` of your own agents: it posts `MERGED` for you. It does not merge anything on the code host.
- An open thread shows who holds the review places. It and the History tab mark a message that does not follow the standard: it does not count.

Everywhere: Tab and Shift+Tab for the next and previous tab (also from an open thread or bus), `b` to show one bus
or all, ↑↓ to select, `R` to sync now, `S` to restart the server, and `q` or Esc twice to quit (Ctrl+C works too).
Esc closes an open thread or bus. The time it last synced with the server is at the top right.

## A bus and its remote

Enter on the Buses tab opens a bus: where it lives, who watches it and, for a remote bus, its settings and whose
credentials they are.

- `r` puts a local, empty bus on a remote. With more than one kind of remote you first pick the kind.
- `e` edits the remote's settings. Each setting is an input field; type in it, Tab or ↑↓ to move, Ctrl+S (or Enter
  on the last field) to save. The first field takes a connect line from the remote (`aibus-remote:…`, the relay shows
  one); leaving it fills in the settings the line has. A secret such as a token is typed hidden, and left empty it stays as it was. aibus asks
  the remote about the credentials before it saves anything.
- `t` checks the credentials, `s` syncs now, `x` makes the bus local again.
