---
type: Module
title: Player
description: GstreamerPlayer - one playbin drawing into the video sink its owner describes, the bus read through its file descriptor, what it reports and when, buffering holds, exact seeks, looping and release.
resource: src/GstreamerPlayer.php
tags: [gstreamer, media, player]
status: draft
generated: { by: claude-opus/5.5, at: 2026-11-27T07:11:25Z }
sources:
  - id: player
    resource: src/GstreamerPlayer.php
    title: GstreamerPlayer
  - id: listener
    resource: src/GstreamerPlayerListener.php
    title: GstreamerPlayerListener
  - id: ext-gstreamer
    resource: ../../php-io-extensions/gstreamer/stubs/gst.stub.php
    title: ext-gstreamer (6502f99 adds gst_bus_get_pollfd, GPollFD and gst_message_parse_buffering)
---

# Overview

`GstreamerPlayer` is a player with no opinion about who uses it: it knows nothing about Topside or a toolkit, and draws nothing itself. It takes a URI (a file URI, or http or https), sends the video to the sink its owner describes, and reports to a `GstreamerPlayerListener`: `gstreamerLoaded`, `gstreamerPlaying`, `gstreamerPaused`, `gstreamerEnded`, `gstreamerFailed(?string)`.[^listener]

| Call | GStreamer |
|---|---|
| construct | `gst_init_check`, `gst_parse_launch('playbin video-sink="<sink> name=venusian-video-sink"')` (the launch grammar makes the element for playbin's element-typed property; a sink GStreamer cannot make throws `GstError`), the bus, `gst_bus_get_pollfd` |
| `load($uri)` | `GST_STATE_NULL`, the waiting messages dropped, `uri` by `gst_util_set_object_arg`, `GST_STATE_PAUSED`. Null unloads |
| `play()`, `pause()` | `GST_STATE_PLAYING`, `GST_STATE_PAUSED`; `play()` at the end seeks to 0 first; `play()` while the buffer is short waits for it |
| `seek($seconds)` | `gst_element_seek_simple`, `GST_SEEK_FLAG_FLUSH | GST_SEEK_FLAG_ACCURATE`: the time asked for. Before the preroll it waits for it |
| `setMuted()` | playbin's `mute` by `gst_util_set_object_arg` |
| `setLoop()` | at the end, a flushing seek to 0 in place of the end |
| `position()`, `duration()` | `gst_element_query_position` / `_duration` in `GST_FORMAT_TIME`, once prerolled; 0 and null before. While a flushing seek is on its way (until its `ASYNC_DONE`), the time it goes to: playbin reads 0 until then (measured), as `GtkMediaStream` reports its target while seeking |
| `videoSink()` | `gst_bin_get_by_name` for the named sink, once prerolled (playbin puts it in its tree then, measured); null for audio. The player keeps the reference |
| `busFd()`, `dispatch()` | the bus fd, readable while messages wait; `gst_bus_timed_pop_filtered($bus, 0, …)` until empty, every message not read dropped |
| `release()` | `GST_STATE_NULL`, messages dropped, sink, bus and playbin unreferenced |

# Reports

* Loaded: the first `GST_MESSAGE_ASYNC_DONE` after a load (the preroll; a flushing seek makes others).
* Playing: playbin's own `GST_MESSAGE_STATE_CHANGED` to PLAYING. Paused: PLAYING to PAUSED, unless held by buffering. Each start and each stop is reported once.
* Ended: `GST_MESSAGE_EOS`; the player then pauses, and that pause is the end. With looping on there is no end.
* Failed: the first `GST_MESSAGE_ERROR` of a load, with the text `gst_message_parse_error` throws as `GstError`; the errors after it are dropped (each failure posts two or three). Measured: a missing file "Resource not found.", a file that is not media "This appears to be a text file", a refused connection "Internal data stream error.", a 404 "Not Found". The playbin goes to NULL.
* Buffering (`GST_MESSAGE_BUFFERING`, `gst_message_parse_buffering`): below 100% while asked to play, held in PAUSED; at 100%, PLAYING again. A hold is not a pause, and `isPlaying()` is false during it.
* A new `load()` drops every waiting message first, so the old source reports nothing.

# Threads and loops

Every call is on the PHP thread: ext-gstreamer binds no callback. The owner adds `busFd()` to its own event loop (on GTK, `g_unix_fd_add`) and calls `dispatch()` when it is readable. The listener is held weakly.

# macOS and the sink

GStreamer's GL elements on macOS need an NSApplication running on the main thread (GStreamer warns so). A sink that takes any memory (`fakesink`, `fakevideosink`) lets the VideoToolbox decoder hand it GL memory, and without an NSApplication that crashes (measured: SIGSEGV in `_io_surface_gl_memory_destroy` on the Cocoa GL thread, at the second play of a clip). With no toolkit the sink is one that takes system memory: `appsink caps=video/x-raw`. In a GTK process, GTK runs the NSApplication.

[^listener]: GstreamerPlayerListener
