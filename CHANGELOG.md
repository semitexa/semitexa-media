# Changelog

Changes to `semitexa/media` that a consuming application can notice. Sections are
`## <version> — <date>` (newest first); `## Unreleased` collects changes until the
next release tag. This file is machine-read by `update:changelog` and the OS
"What's new" surface — keep entries short and operator-facing.

It begins after 2026.12.30.0435; what earlier releases changed is in their tags and pull requests.

## 2026.12.31.2212 — 2026-12-31

### Added
- With `EVENTS_ASYNC=0` the worker container makes the variants of uploaded pictures: `media:work` takes them from the database. They waited for `media:drain` before.
- `media:work --until-idle` makes the variants that wait and exits (with `EVENTS_ASYNC=0`).

### Changed
- An upload is read without imagick: size, type and orientation come from the file itself, and one that is cut off, changed or made up is refused as before. The web server draws no picture any more, so a large one takes next to no memory in it. Damage inside the picture data of a WebP or AVIF shows only when `media:work` draws it: the upload is taken and its variants fail. So does a sound picture too large for the limits ImageMagick has in the image: about 89 million pixels, or 38 million in a PNG with transparency.
- An animation of more than 5 000 frames is refused: drawing one held `media:work` for minutes.
- The size kept for an animated GIF is the animation's, where it was that of its last frame.
- A project with an `ImageProcessorInterface` of its own: uploads are read by `ImageReaderInterface` now; bind that one too if yours takes other formats.

### Fixed
- A packed Flash film uploaded as a picture ended the web server's worker, and with it the requests it was serving: 200 KB of it are unpacked to all the memory there is. Only the six formats a web page shows are looked into now.
- `media:work` without arguments reads the queue variants are sent to when `MEDIA_WORKER_TRANSPORT` names another one than the default.

## 2026.12.31.0130 — 2026-12-31

### Fixed
- On SQLite no file could be uploaded: the row that counts what a site stores was written in words only MySQL knows. It is counted on both databases now. On MySQL nothing changes.
