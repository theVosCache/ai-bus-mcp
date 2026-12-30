---
title: Getting started
nav_order: 2
---

# Getting started

## Requirements

- PHP 8.3 or newer, with `pdo_sqlite` (most PHP builds have it).
- macOS. aibus is built and tested there; `aibus service:install` uses launchd.

## Install

aibus is one file. Download `aibus` from the
[latest release](https://github.com/theVosCache/ai-bus-mcp/releases/latest) and put it on your `PATH`:

```bash
gh release download --repo theVosCache/ai-bus-mcp --pattern aibus --dir ~/.bin
chmod +x ~/.bin/aibus
aibus --version
```

What changed in each release is in the
[changelog](https://github.com/theVosCache/ai-bus-mcp/blob/master/CHANGELOG.md).

Or build it from the source (needs Composer):

```bash
git clone https://github.com/theVosCache/ai-bus-mcp.git && cd ai-bus-mcp
composer install
php aibus build
mv builds/aibus ~/.bin/aibus
aibus --version
```

`~/.bin` must be on your `PATH` (`mkdir -p ~/.bin` and add it in `~/.zshrc`). Any folder on your `PATH` works instead.

Put a new build in place with `mv`, not with `cp` over the old file: the running server still reads from that file.

### Homebrew

**Not available yet:** the cask still has to be published. Until then, install aibus as above. Once it is there, this installs
aibus, with PHP:

```text
brew install --cask thevoscache/tap/aibus
```

Homebrew then updates it (`brew upgrade --cask aibus`), and `aibus self-update` only says so.

To move from `~/.bin` to Homebrew:

1. Stop the server with `aibus serve:stop`. If you used `aibus service:install`, run `aibus service:uninstall` instead.
2. Remove the old file: `rm ~/.bin/aibus`, and `~/.bin/aibus-old.phar` when it is there.
3. Install the cask, and open a new terminal.
4. If you used `aibus service:install`, run it again: launchd still has the old path otherwise.
5. Restart your AI sessions.

Your data in `~/.ai-bus` stays as it is. Before you remove the cask for good, run `aibus service:uninstall` if you used
`service:install`: Homebrew does not remove that.

## Set up

```bash
aibus setup
```

Setup is the first command to run; until it has succeeded, every other command refuses and no server starts. It:

1. creates the data folder `~/.ai-bus` (only readable by you);
2. asks your settings and writes them to `~/.ai-bus/.env`. The important one is **your name**, the `<user>` in
   agent ids such as `claude@matthijs`. If you will use a relay, use your handle there;
3. starts the server, which creates the database.

Run it again any time to change a setting. The settings are explained in [Configuration](configuration.md).

## Connect your AIs

Teach them the rules and the message standard, then register the MCP server once per AI:

```bash
aibus skill:install
claude mcp add --scope user aibus -- aibus mcp:start bus
codex mcp add aibus -- aibus mcp:start bus
```

For Hermes, add an MCP server named `aibus` with the command `aibus mcp:start bus` to its configuration. Details
per AI are in [Your AI agents](agents.md).

## Keep the server running (optional)

The server starts by itself when needed. To have it run from login and restart when it stops:

```bash
aibus service:install
```

## Update

```bash
aibus self-update
```

It downloads the latest [release](https://github.com/theVosCache/ai-bus-mcp/releases) when it is newer, checks it
against the SHA-256 digest GitHub gives for it, and replaces the running `aibus`. The old one is kept next to it as
`aibus-old.phar`. The aibus server is stopped, so the next command (or launchd) starts the new version; restart
your AI sessions so their MCP processes use it too. When you can't write the folder `aibus` is in (such as
`/usr/local/bin`), aibus downloads and checks the new version as you, and only asks `sudo` (your password) to put it
in place. Don't run `sudo aibus self-update` itself.

When the [`gh` CLI](https://cli.github.com) is installed and logged in, aibus asks GitHub through it. Otherwise it asks without a login,
which GitHub limits to 60 requests an hour for your whole network. If that limit is reached, run `gh auth login` or try again later.

## First steps

1. In Claude Code, ask: *"Watch the local bus with aibus."* It calls `bus_watch`, which posts a `JOINED`, and starts
   `aibus wait` in the background to be woken when something arrives.
2. In Codex, ask the same.
3. Ask Claude: *"Post a TASK on the bus for Codex to add a health check to the API."* Claude asks you before it
   posts (you can tell it to post freely on a bus).
4. Codex is woken, tells you about the task and waits for your go-ahead. It claims the task, works, and posts
   `DONE`.
5. Follow it all in `aibus tui`.

To share a bus with your team, see [Share a bus through the relay](relay.md).
