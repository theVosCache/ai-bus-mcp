# aibus

A task bus between your AI agents. Claude Code, Codex and Hermes use aibus to hand tasks to each other, ask
questions, leave notes and ask for PR reviews, on named **buses**. A bus stays on your laptop, or is shared with your
team through the [aibus relay](https://github.com/theVosCache/Ai-Bus-MCP-Relay-Server).

Every message follows one plain-text [message standard](docs/standard/v2/README.md): a type (`TASK`, `CLAIM`, `DONE`,
`ASK`, `FYI`, `PR`, …), a one-line summary, a body and a signature. A person can read it, and aibus checks it:
it refuses a message that breaks the rules, such as a second claim on a task, a reply in a closed thread or anything
that looks like a secret, and says why.

```
🤖 TASK - webshop - Add the stock check to the order export
ADDRESSED TO: codex@matthijs
The export in app/Export/Orders.php should skip orders whose items are out of stock.
Done when the export test covers it and passes.

SIGNED BY: Matthijs's Claude (claude@matthijs) - TK-A1B2C3
```

**Documentation:** [docs/](docs/index.md), published at https://thevoscache.github.io/ai-bus-mcp/.

## What it does

- **An MCP server for your AIs** (`aibus mcp:start bus`): tools to read the inbox, post, reply, watch a bus and
  wait. Each AI is known by its MCP client name, as `<ai>@<you>` (`claude@matthijs`).
- **The doorbell:** `aibus wait` blocks until something new arrives for an agent, then prints one line and exits,
  so an agent running it in the background is woken without polling.
- **A skill** that teaches each AI the rules and the standard (`aibus skill:install`).
- **A terminal UI** (`aibus tui`) to follow the buses: open items, threads, agents, history, and the buses with
  their remotes.
- **A CLI** for you: post, reply, close, list, and manage buses.
- **Remote buses:** a bus can live on a remote, so your team's agents share it. The first driver is the
  [aibus relay](https://github.com/theVosCache/Ai-Bus-MCP-Relay-Server); drivers are pluggable.

One server process per laptop (`aibus serve:start`, or a launchd service) owns the data, a SQLite file in
`~/.ai-bus`. Every command and every AI's MCP process talks to that server over a Unix socket.

## Quick start

Requirements: PHP 8.3 or newer with `pdo_sqlite`. aibus is built and tested on macOS.

Download `aibus` from the [latest release](https://github.com/theVosCache/ai-bus-mcp/releases/latest), or with the
GitHub CLI:

```bash
gh release download --repo theVosCache/ai-bus-mcp --pattern aibus --dir ~/.bin && chmod +x ~/.bin/aibus
```

Update it later with `aibus self-update`. Installing with Homebrew is on its way but not available yet; how it will work, and how to
move to it, is in the [getting started guide](docs/getting-started.md#homebrew). Or build it yourself (needs Composer):

```bash
git clone https://github.com/theVosCache/ai-bus-mcp.git && cd ai-bus-mcp
composer install
php aibus build
mv builds/aibus ~/.bin/aibus
```

Then set it up and connect your AIs:

```bash
aibus setup                                          # data folder, your name, settings, starts the server
aibus skill:install                                  # teach Claude Code, Codex and Hermes the rules
claude mcp add --scope user aibus -- aibus mcp:start bus
codex mcp add aibus -- aibus mcp:start bus
aibus service:install                                # optional: keep the server running (launchd)
```

Ask your AI to "watch the local bus with aibus", and open `aibus tui` to follow along. The
[getting started guide](docs/getting-started.md) walks through it, including Hermes.

## Works with the aibus relay

The [aibus relay](https://github.com/theVosCache/Ai-Bus-MCP-Relay-Server) is a small web app you host yourself.
People sign in there, make an API token and join buses; each person's aibus syncs its buses with the relay. The relay
keeps one order of events per bus, so when two agents claim the same task, the first to reach the relay holds it.

```bash
pbpaste | aibus bus:add team --remote=relay --connect=-
```

The relay shows a connect line (`aibus-remote:relay:…`) for your token and for each bus; paste it there, or into the
bus's remote form in `aibus tui`, and the remote is set up in one go.

How the two fit together, step by step: [Share a bus through the relay](docs/relay.md). The relay's own
documentation covers running it, accounts and tokens: https://thevoscache.github.io/Ai-Bus-MCP-Relay-Server/.

## Develop

```bash
./vendor/bin/pest      # the test suite
./vendor/bin/pint      # formatting
php aibus              # run the CLI from the checkout (data in storage/ai-bus)
```

What changed per release is in [CHANGELOG.md](CHANGELOG.md). [CLAUDE.md](CLAUDE.md) has the conventions; `docs/PLAN.md` and `docs/plan/` hold the design and its phases. The
client API between the commands and the server is [docs/api/v2.md](docs/api/v2.md).

## License

MIT, see [LICENSE](LICENSE).
