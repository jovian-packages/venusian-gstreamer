<?php

namespace Jovian\Media\Gstreamer;

/**
 * What a GstreamerPlayer reports about its media.
 */
interface GstreamerPlayerListener
{
    /** The media prerolled after a load: paused at its start, videoSink() set for a video. */
    public function gstreamerLoaded(): void;

    /** The media started playing. */
    public function gstreamerPlaying(): void;

    /** The media stopped short of its end. */
    public function gstreamerPaused(): void;

    /** The media reached its end. */
    public function gstreamerEnded(): void;

    /** The media cannot be played; $reason is GStreamer's error text. */
    public function gstreamerFailed(?string $reason): void;
}
