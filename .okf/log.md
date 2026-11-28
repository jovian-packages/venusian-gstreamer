# Log

## 2026-11-28

* **Version**: 0.11.3 in composer.json, with ext-gstreamer `^0.11.3`; nothing else changed.

## 2026-11-27

* **Fix**: `position()` read 0 while a flushing seek was on its way (playbin answers 0 until the seek's `ASYNC_DONE`), so a dragged slider fell back to the start: it now reads the seek's target until then. [Player](/architecture/player.md). 19 tests on NTS and ZTS.
* **Creation**: [Player](/architecture/player.md), [Testing](/runbooks/testing.md): `Jovian\Media\Gstreamer\GstreamerPlayer` and `GstreamerPlayerListener` on ext-gstreamer 6502f99 (`gst_bus_get_pollfd`, `gst_message_parse_buffering`); manifest, README, CI (macOS, debian:trixie). 18 tests on php@8.4 NTS and ZTS.
