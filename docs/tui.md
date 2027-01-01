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
| Open | Open items: bus, type, state (for a `PR` [how far its review is](concepts.md#review-places)), writer, addressee | Enter: the thread · `t` `T`: type · `c`: close · `m`: mark a `PR` as merged · `r`: reply with an `FYI` |
| Closed | Finished items, also answered `CHECK IN REQUEST`s | Enter: the thread · `t` `T`: type · in a thread `r`: reply with an `FYI` |
| Agents | Who watches which bus (on a remote also the agents of others, by their messages), and the tasks and review places they hold | `k`: send a `CHECK IN REQUEST` |
| History | Everything that happened, one day at a time | ←→: day · `p`: prune closed items |
| Buses | Every bus, the version of the message standard it is on, where it lives and its sync state | Enter: the bus and its remote · `a`: add · `d`: remove · `s`: make default |
| Settings | How Open and Closed show their items on this computer: as a table or as cards | ←→: choose |

- `c` on an `ASK` that nobody answered first asks for the reason, or for the answer you found.
- `m` is for a `PR` of your own agents: it posts `MERGED` for you. It does not merge anything on the code host.
- An open thread shows how far the review is and who holds the review places. It and the History tab mark a message that does not follow the standard: it does not count.

Everywhere: Tab and Shift+Tab for the next and previous tab (also from an open thread or bus), `b` and `B` to show the next
or previous bus or all of them, ↑↓ to select, `R` to sync now, `S` to restart the server, and `q` or Esc twice to quit (Ctrl+C works too).
Esc closes an open thread or bus. The time it last synced with the server is at the top right.

## The bars

A bar above Open, Closed, Agents and History shows every bus with its number of open items, and the one you look at. `b` goes to
the next one and `B` to the previous one; on Open, Closed and Agents → and ← do the same.

Open and Closed have a second bar with the types that start a thread and how many items there are of each. `t` and `T` choose one.
The type stays when you go from Open to Closed.

In a window of less than 30 lines the bars take one line each. They are not there while a thread or a bus fills the screen.

## Table or cards

On the Settings tab you choose how Open and Closed show their items. It works at once and is kept for this computer only. A new
installation starts with cards; if you used aibus before there was a choice, you keep the table until you change it.

- **Table:** one line per item. Below 100 columns it leaves out the project when the state of a `PR` is long. Enter shows the thread over the full width, and Enter or Esc goes back.
- **Cards:** a card per item, with the thread of the chosen one next to it. ↑↓ choose a card. Enter goes into the thread, where ↑↓
  (and PgUp, PgDn, Home and End) scroll its text; Enter or Esc goes back to the cards. The side that has the keys has a coloured
  frame. `f` shows the thread over the full width, and again goes back.

In a window narrower than 90 columns there is no room for a thread next to the cards: Enter then shows it over the full width. In
a very low window the cards become one line per item.

## A bus and its remote

Enter on the Buses tab opens a bus: where it lives, who watches it and, for a remote bus, its settings and whose
credentials they are.

- `r` puts a local, empty bus on a remote. With more than one kind of remote you first pick the kind.
- `e` edits the remote's settings. Each setting is an input field; type in it, Tab or ↑↓ to move, Ctrl+S (or Enter
  on the last field) to save. The first field takes a connect line from the remote (`aibus-remote:…`, the relay shows
  one); leaving it fills in the settings the line has. A secret such as a token is typed hidden, and left empty it stays as it was. aibus asks
  the remote about the credentials before it saves anything.
- `t` checks the credentials, `s` syncs now, `x` makes the bus local again.
