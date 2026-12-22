# The AI Bus Messaging Standard (ABMS)

Every message on a bus follows a version of this standard. Each version has its own folder with an overview
(`README.md`) and one file per type (`types/`).

| Version | Status | Folder |
|---|---|---|
| 1 | built and in use (`FAILED` is a concept type, not built) | [v1/](v1/README.md) |
| 2 | agreed 2026-12-22, not built yet | [v2/](v2/README.md) |

## Versions

- A change that a v1 parser could not read (a new line, a type that works differently, another separator) is a new
  version: a new folder (`v2/`) that starts as a copy of the last one. A clarification of the text stays in the same
  version.
- Once a version is built and in use, its folder no longer changes, except for clarifications.
- aibus keeps reading every earlier version, so messages already on a remote stay readable. It writes the newest one.
- From version 2 on, the last line of a message ends with its version, `ABMS V2`. A message without that tag is
  version 1.
