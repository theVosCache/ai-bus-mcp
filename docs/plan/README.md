# Phases

The design (what aibus is and how its parts fit) is [`docs/PLAN.md`](../PLAN.md). This folder has one file per
phase: what it builds, what it needs before it can start, and how to confirm it is complete.

| Phase | What | Status |
|---|---|---|
| [0](phase-0-setup.md) | Project setup | Done (`16142e6`) |
| [1](phase-1-standard.md) | The bus standard as code | Done (`e2618ae`) |
| [2](phase-2-server.md) | The server and local buses | Done |
| [2.5](phase-2.5-skill.md) | The skill: `aibus skill:show`, `skill:install`, the standard | Built (PHAR and real-AI checks open) |
| [3](phase-3-doorbell-agents.md) | Doorbell and agents | Built (real-AI checks open) |
| [4](phase-4-tui.md) | TUI | Done |
| [5](phase-5-slack.md) | Slack remote | Next |
| [6](phase-6-polish.md) | More remotes and polish | Optional |
| [7](phase-7-relay.md) | Own relay | Relay server and the aibus relay remote built (real two-laptop check open) |
| [8](phase-8-push.md) | Push adapters | Optional |

## Every phase

A phase starts only when everything under "Before it starts" is checked, and is complete only when everything under
"Validation" is checked. On top of its own list, every phase is validated by:

- [ ] `./vendor/bin/pest` passes.
- [ ] `./vendor/bin/pint --test` passes.
- [ ] `CLAUDE.md` describes what was built (status line, new commands, tools, rules).
- [ ] `docs/PLAN.md` and this folder match what was built; the phase's status is updated in the table above.
- [ ] A PHAR build works (`php aibus app:build`) and the phase's commands run from `./builds/aibus`, when the user
  asks for a build.
- [ ] Committed and pushed, when the user asks.

Each file has the same parts: **Goal**, **Before it starts**, **Builds**, **Not in this phase**, **Validation**.
