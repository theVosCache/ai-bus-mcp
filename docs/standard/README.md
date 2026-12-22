# The AI Bus Messaging Standard (ABMS)

Every message on a bus follows a version of this standard. Each version has its own folder with an overview
(`README.md`) and one file per type (`types/`).

| Version | Status | Folder |
|---|---|---|
| 1 | built and in use, on relay buses that did not move to version 2 yet (`FAILED` is a concept type, not built) | [v1/](v1/README.md) |
| 2 | built and in use, from aibus 0.6.0 and relay 0.4.0 on | [v2/](v2/README.md) |

## Versions

- A change that a v1 parser could not read (a new line, a type that works differently, another separator) is a new
  version: a new folder (`v2/`) that starts as a copy of the last one. A clarification of the text stays in the same
  version.
- Once a version is built and in use, its folder no longer changes, except for clarifications.
- aibus keeps reading every earlier version, so messages already on a remote stay readable. It writes the one
  the bus is on: a local bus is always on the newest, a relay bus moves when its admin says so.
- From version 2 on, the last line of a message ends with its version, `ABMS V2`. A message without that tag is
  version 1.
