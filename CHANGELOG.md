# Changelog

Changes to `semitexa/media` that a consuming application can notice. Sections are
`## <version> — <date>` (newest first); `## Unreleased` collects changes until the
next release tag. This file is machine-read by `update:changelog` and the OS
"What's new" surface — keep entries short and operator-facing.

It begins after 2026.12.30.0435; what earlier releases changed is in their tags and pull requests.

## 2026.12.31.0130 — 2026-12-31

### Fixed
- On SQLite no file could be uploaded: the row that counts what a site stores was written in words only MySQL knows. It is counted on both databases now. On MySQL nothing changes.
