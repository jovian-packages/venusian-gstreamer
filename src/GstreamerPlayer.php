<?php

namespace Jovian\Media\Gstreamer;

use GPollFD;
use GstBus;
use GstError;
use GstElement;
use GstMessage;
use RuntimeException;
use WeakReference;

/**
 * One GStreamer playbin. Each source is loaded paused at its start. A file URI and an http or
 * https URI both play; playbin downloads a remote source itself and, while its buffer is short
 * of what it needs, the player holds it paused and starts it again once it is full (GStreamer's
 * rule for network sources). A hold is not a pause.
 *
 * The video goes to the sink the owner describes (playbin's video-sink): this player draws
 * nothing itself and knows no toolkit. On macOS, GStreamer's GL elements need an NSApplication
 * running on the main thread; a sink that takes any memory lets the VideoToolbox decoder hand it
 * GL memory, so without an NSApplication the sink is one that takes system memory. Every call is on the PHP thread. The owner watches
 * busFd() in its own event loop and calls dispatch() when it is readable; reports go to the
 * listener from there.
 *
 * Reports: playbin's own state changes give playing and paused, the end of stream the end, the
 * first error of a load a failure (the errors after it are the same failure told again). At the
 * end the player pauses: that pause is the end, not a pause. play() at the end starts again from
 * the start. Looping seeks back to the start at the end, so the player never stops and posts no
 * end. A seek is exact. Each start and each stop is reported once. The listener is held weakly.
 */
final class GstreamerPlayer
{
    /** The name the video sink is given in the playbin, for videoSink(). */
    private const string SINK_NAME = 'venusian-video-sink';

    /** The bus messages the player reads; every other one is popped and dropped. */
    private const int MESSAGES = GST_MESSAGE_EOS | GST_MESSAGE_ERROR | GST_MESSAGE_STATE_CHANGED | GST_MESSAGE_ASYNC_DONE | GST_MESSAGE_BUFFERING;

    private GstElement $playbin;

    private GstBus $bus;

    private GPollFD $poll;

    /** @var WeakReference<GstreamerPlayerListener> */
    private WeakReference $listener;

    private ?GstElement $sink = null;

    private bool $hasSource = false;

    /** Prerolled since the last load. */
    private bool $loaded = false;

    /** A seek asked for before the media prerolled. */
    private ?float $pendingSeek = null;

    /** The time a flushing seek is on its way to: playbin reads 0 until the seek is done. */
    private ?float $seeking = null;

    /** play() was asked for, and no pause since. */
    private bool $wanted = false;

    /** Playing was reported, and nothing has stopped it since. */
    private bool $playing = false;

    /** Held paused while the buffer fills. */
    private bool $holding = false;

    /** The buffer is full enough to play (always, for a source with no buffering). */
    private bool $buffered = true;

    private bool $ended = false;

    private bool $failed = false;

    private bool $muted = false;

    private bool $looping = false;

    private bool $released = false;

    /**
     * @param string $videoSink playbin's video sink as a launch description: an element factory,
     *     with its properties where it needs them (appsink caps=video/x-raw)
     *
     * @throws RuntimeException When GStreamer cannot be initialized.
     * @throws GstError When GStreamer cannot make $videoSink.
     */
    public function __construct(GstreamerPlayerListener $listener, string $videoSink)
    {
        if (! gst_init_check($argv)) {
            throw new RuntimeException('GStreamer cannot be initialized.');
        }

        $this->listener = WeakReference::create($listener);
        $this->playbin = gst_parse_launch('playbin video-sink="'.$videoSink.' name='.self::SINK_NAME.'"');
        $this->bus = gst_element_get_bus($this->playbin);
        $this->poll = new GPollFD();
        gst_bus_get_pollfd($this->bus, $this->poll);
    }

    /**
     * Load the media at $uri (null: unload), paused at its start. What the old media reports
     * after this is not heard.
     */
    public function load(?string $uri): void
    {
        gst_element_set_state($this->playbin, GST_STATE_NULL);
        $this->drop();
        $this->forgetSink();
        [$this->loaded, $this->pendingSeek, $this->seeking, $this->wanted, $this->playing] = [false, null, null, false, false];
        [$this->holding, $this->buffered, $this->ended, $this->failed] = [false, true, false, false];
        $this->hasSource = ! is_null($uri);

        if ($this->hasSource) {
            gst_util_set_object_arg($this->playbin, 'uri', $uri);
            gst_element_set_state($this->playbin, GST_STATE_PAUSED);
        }
    }

    public function play(): void
    {
        if (! $this->hasSource || $this->failed) {
            return;
        }

        if ($this->ended) {
            $this->ended = false;
            $this->seekTo(0.0);
        }

        $this->wanted = true;
        if ($this->buffered) {
            gst_element_set_state($this->playbin, GST_STATE_PLAYING);
        } else {
            $this->holding = true;
        }
    }

    public function pause(): void
    {
        if (! $this->hasSource || $this->failed) {
            return;
        }

        $this->wanted = false;
        $held = $this->holding;
        $this->holding = false;
        gst_element_set_state($this->playbin, GST_STATE_PAUSED);

        // A held player is already paused: no state change will come to report the stop.
        if ($held && $this->playing) {
            $this->playing = false;
            $this->listener->get()?->gstreamerPaused();
        }
    }

    /**
     * @param float $seconds from the start
     */
    public function seek(float $seconds): void
    {
        if (! $this->hasSource || $this->failed) {
            return;
        }

        $this->ended = false;
        if ($this->loaded) {
            $this->seekTo($seconds);
        } else {
            $this->pendingSeek = $seconds;
        }
    }

    public function setMuted(bool $muted): void
    {
        $this->muted = $muted;
        gst_util_set_object_arg($this->playbin, 'mute', $muted ? 'true' : 'false');
    }

    public function isMuted(): bool
    {
        return $this->muted;
    }

    public function setLoop(bool $loop): void
    {
        $this->looping = $loop;
    }

    public function isLooping(): bool
    {
        return $this->looping;
    }

    /**
     * Seconds from the start; 0 with nothing loaded. While a seek is on its way, the time it
     * goes to: playbin reads 0 until the seek is done (measured), as GtkMediaStream reports
     * its seek target while seeking.
     */
    public function position(): float
    {
        if (! is_null($this->seeking) || ! is_null($this->pendingSeek)) {
            return $this->seeking ?? $this->pendingSeek;
        }

        if (! $this->loaded || ! gst_element_query_position($this->playbin, GST_FORMAT_TIME, $position)) {
            return 0.0;
        }

        return max(0.0, $position / GST_SECOND);
    }

    /**
     * Seconds; null until the media prerolled and reports one.
     */
    public function duration(): ?float
    {
        if (! $this->loaded || ! gst_element_query_duration($this->playbin, GST_FORMAT_TIME, $duration) || $duration <= 0) {
            return null;
        }

        return $duration / GST_SECOND;
    }

    public function isPlaying(): bool
    {
        return $this->playing && ! $this->holding;
    }

    /**
     * The video sink playbin made from the description: null until the media prerolled, and for a
     * source with no video. The player keeps the reference.
     */
    public function videoSink(): ?GstElement
    {
        if ($this->loaded && is_null($this->sink)) {
            $this->sink = gst_bin_get_by_name($this->playbin, self::SINK_NAME);
        }

        return $this->sink;
    }

    /**
     * The bus's file descriptor, readable while messages wait: call dispatch() then.
     */
    public function busFd(): int
    {
        return $this->poll->fd;
    }

    /**
     * Read every waiting bus message and report what it says.
     */
    public function dispatch(): void
    {
        while (! $this->released && ! is_null($message = gst_bus_timed_pop_filtered($this->bus, 0, self::MESSAGES))) {
            $this->read($message);
            gst_message_unref($message);
        }
    }

    /**
     * Playback stopped, the playbin gone: nothing is reported after this.
     */
    public function release(): void
    {
        if ($this->released) {
            return;
        }

        $this->released = true;
        gst_element_set_state($this->playbin, GST_STATE_NULL);
        $this->drop();
        $this->forgetSink();
        gst_object_unref($this->bus);
        gst_object_unref($this->playbin);
    }

    private function read(GstMessage $message): void
    {
        $listener = $this->listener->get();

        switch ($message->type()) {
            case GST_MESSAGE_ERROR:
                if ($this->failed) {
                    return;
                }
                $this->failed = true;
                [$this->playing, $this->wanted, $this->holding] = [false, false, false];
                try {
                    gst_message_parse_error($message, $debug);
                    $reason = null;
                } catch (GstError $error) {
                    $reason = $error->getMessage();
                }
                gst_element_set_state($this->playbin, GST_STATE_NULL);
                $listener?->gstreamerFailed($reason);

                return;

            case GST_MESSAGE_ASYNC_DONE:
                // After the preroll, each ASYNC_DONE is a flushing seek done.
                if ($this->loaded) {
                    $this->seeking = null;

                    return;
                }
                if ($this->failed) {
                    return;
                }
                $this->loaded = true;
                if (! is_null($this->pendingSeek)) {
                    $this->seekTo($this->pendingSeek);
                    $this->pendingSeek = null;
                }
                $listener?->gstreamerLoaded();

                return;

            case GST_MESSAGE_STATE_CHANGED:
                if ($message->src() !== $this->playbin) {
                    return;
                }
                gst_message_parse_state_changed($message, $old, $new, $pending);
                if ($new === GST_STATE_PLAYING && ! $this->playing) {
                    $this->playing = true;
                    $listener?->gstreamerPlaying();
                } elseif ($old === GST_STATE_PLAYING && $new === GST_STATE_PAUSED && $this->playing && ! $this->holding) {
                    $this->playing = false;
                    $listener?->gstreamerPaused();
                }

                return;

            case GST_MESSAGE_EOS:
                if ($this->looping) {
                    $this->seekTo(0.0);

                    return;
                }
                [$this->ended, $this->playing, $this->wanted] = [true, false, false];
                gst_element_set_state($this->playbin, GST_STATE_PAUSED);
                $listener?->gstreamerEnded();

                return;

            case GST_MESSAGE_BUFFERING:
                gst_message_parse_buffering($message, $percent);
                $this->buffered = $percent >= 100;
                if (! $this->buffered && $this->wanted && ! $this->holding) {
                    $this->holding = true;
                    gst_element_set_state($this->playbin, GST_STATE_PAUSED);
                } elseif ($this->buffered && $this->holding) {
                    $this->holding = false;
                    if ($this->wanted) {
                        gst_element_set_state($this->playbin, GST_STATE_PLAYING);
                    }
                }

                return;
        }
    }

    private function seekTo(float $seconds): void
    {
        // A seek playbin refuses posts no ASYNC_DONE: nothing is on its way then.
        $this->seeking = gst_element_seek_simple($this->playbin, GST_FORMAT_TIME, GST_SEEK_FLAG_FLUSH | GST_SEEK_FLAG_ACCURATE, (int) round($seconds * GST_SECOND)) ? $seconds : null;
    }

    /** Pop and drop every message waiting: they belong to media the player moved on from. */
    private function drop(): void
    {
        while (! is_null($message = gst_bus_timed_pop_filtered($this->bus, 0, GST_MESSAGE_ANY))) {
            gst_message_unref($message);
        }
    }

    private function forgetSink(): void
    {
        if (! is_null($this->sink)) {
            gst_object_unref($this->sink);
            $this->sink = null;
        }
    }
}
