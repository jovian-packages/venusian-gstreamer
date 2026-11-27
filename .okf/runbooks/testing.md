---
type: Runbook
title: Testing
description: Pest suite against GStreamer in a scratch copy, files and a local HTTP server, a system-memory appsink, php84 and zhp.
resource: tests/
tags: [gstreamer, pest]
status: draft
generated: { by: claude-opus/5.5, at: 2026-11-27T07:11:25Z }
sources:
  - id: pest
    resource: tests/Pest.php
    title: tests/Pest.php
---

# Overview

`tests/GstreamerPlayerTest.php` drives a real playbin; nothing is shown on screen and nothing is heard (muted). The video goes to `TEST_SINK`, an `appsink` that takes system memory (`caps=video/x-raw`), keeps one buffer (`max-buffers=1 drop=true`) and holds no end back (`wait-on-eos=false`): see [Player](/architecture/player.md) for why a sink taking any memory crashes on macOS without an NSApplication. The fixtures are `tests/fixtures/clip.mp4` (1.2 s 160 x 120 H.264) and `tone.m4a` (1 s AAC), the files venusian-avkit, venusian-appkit and venusian-qt use, played from disk and over HTTP from PHP's built-in server on 127.0.0.1 (`fixtures/serve.php` answers byte ranges).[^pest]

Reports arrive through `dispatch()`: every wait selects on the bus fd (`php://fd/<fd>`) and dispatches when it is readable (`pumpUntil`, `pumpFor`). `HeardReports` is a listener that writes down what it is told.

Covers: nothing loaded, an unknown sink, loading paused and playing to the end (a file, audio, both over HTTP), a pause, an exact seek (0.55 s reads 0.55 s), a seek before the preroll, playing again after the end, looping with no end, muting, the sink once prerolled and none for audio, four sources that fail once with GStreamer's reason, a source left behind that reports nothing, unloading and release.

1. Copy the package (no vendor) to a scratch dir.
2. `php84 $(which composer) install`; `php84 vendor/bin/pest` and `zhp vendor/bin/pest`. ext-gstreamer must be installed in both.

Delete the copy after.

[^pest]: tests/Pest.php
