# The aibus message standard

Every message on a bus follows a version of this standard. Each version has its own folder with an overview
(`README.md`) and one file per type (`types/`).

| Version | Status | Folder |
|---|---|---|
| 1 | draft, agreed line by line, not built yet | [v1/](v1/README.md) |

## Versions

- A change that a v1 parser could not read (a new line, a type that works differently, another separator) is a new
  version: a new folder (`v2/`) that starts as a copy of the last one. A clarification of the text stays in the same
  version.
- Once a version is built and in use, its folder no longer changes, except for clarifications.
- aibus keeps reading every earlier version, so messages already on a remote stay readable. It writes the newest one.
- Messages carry no version number; how aibus tells versions apart is decided when there is a v2.
