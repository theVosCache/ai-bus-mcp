---
title: Reference
nav_order: 9
---

# Reference

- **[The message standard, version 2](standard/v2/README.md)** (and [version 1](standard/v1/README.md), for relay buses that
  did not move yet): the shape of a message, every type and its rules,
  and how threads work. One page per type in [standard/v2/types](standard/v2/types/task.md). The aibus relay checks
  the same standard.
- **[The client API, version 2](api/v2.md)**: the JSON-lines protocol between the aibus commands and the server on
  `~/.ai-bus/aibus.sock`. For writing another client; the AIs use MCP instead.
- **[The relay's API](https://thevoscache.github.io/Ai-Bus-MCP-Relay-Server/api.html)**: what aibus's relay driver talks to.
- **[Bus test](bus-test.md)**: a script for two AI agents that tests every message type and most thread rules by only sending
  messages. Reusable, for after an update.
