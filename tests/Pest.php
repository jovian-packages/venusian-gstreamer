<?php

declare(strict_types=1);

use Jovian\Media\Gstreamer\GstreamerPlayer;
use Jovian\Media\Gstreamer\GstreamerPlayerListener;

/*
| The player against GStreamer itself, with no toolkit. The video goes to an appsink that takes
| system memory and holds no end back (TEST_SINK): a sink taking any memory gets the VideoToolbox
| decoder's GL memory on macOS, and GStreamer's GL needs an NSApplication there (measured: a
| SIGSEGV in _io_surface_gl_memory_destroy on its Cocoa GL thread). The fixtures are a 1.2 s 160 x 120 H.264 clip and a 1 s AAC
| tone, played from disk and from PHP's built-in server on 127.0.0.1 with byte ranges
| (fixtures/serve.php). Reports arrive through dispatch(), so every wait polls the bus fd the
| way an event loop would and dispatches when it is readable.
*/

if (! extension_loaded('gstreamer')) {
    throw new RuntimeException('venusian-gstreamer tests need ext-gstreamer loaded.');
}

const TEST_SINK = 'appsink caps=video/x-raw max-buffers=1 drop=true wait-on-eos=false';

/** A listener that writes down what it is told. */
final class HeardReports implements GstreamerPlayerListener
{
    /** @var list<string> */
    public array $heard = [];

    /** @var list<?string> */
    public array $reasons = [];

    public function gstreamerLoaded(): void
    {
        $this->heard[] = 'loaded';
    }

    public function gstreamerPlaying(): void
    {
        $this->heard[] = 'playing';
    }

    public function gstreamerPaused(): void
    {
        $this->heard[] = 'paused';
    }

    public function gstreamerEnded(): void
    {
        $this->heard[] = 'ended';
    }

    public function gstreamerFailed(?string $reason): void
    {
        $this->heard[] = 'failed';
        $this->reasons[] = $reason;
    }

    /** @return list<string> what was heard, taken out */
    public function take(): array
    {
        [$heard, $this->heard] = [$this->heard, []];

        return $heard;
    }
}

/** Wait on the player's bus fd and dispatch until $done() holds or $seconds pass; say whether it held. */
function pumpUntil(GstreamerPlayer $player, Closure $done, float $seconds = 5.0): bool
{
    static $streams = [];
    $fd = $player->busFd();
    $stream = $streams[$fd] ??= fopen("php://fd/{$fd}", 'r');
    $until = microtime(true) + $seconds;
    while (! $done() && microtime(true) < $until) {
        $read = [$stream];
        $none = null;
        if (stream_select($read, $none, $none, 0, 10_000) === 1) {
            $player->dispatch();
        }
    }

    return $done();
}

function pumpFor(GstreamerPlayer $player, float $seconds): void
{
    pumpUntil($player, fn (): bool => false, $seconds);
}

function fixtureUrl(string $name): string
{
    return 'file://'.implode('/', array_map(rawurlencode(...), explode('/', __DIR__.'/fixtures/'.$name)));
}

/** The fixture's address on a server started once for the process. */
function servedUrl(string $name): string
{
    static $port = null;
    if (is_null($port)) {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        $dir = __DIR__.'/fixtures';
        $server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", "{$dir}/serve.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $dir);
        register_shutdown_function(static fn () => proc_terminate($server));
        // Until it answers: a refused connection while it starts is expected, not a warning.
        set_error_handler(static fn (): bool => true);
        $until = microtime(true) + 5.0;
        while (! stream_socket_client("tcp://127.0.0.1:{$port}", $code, $text, 0.1) && microtime(true) < $until) {
            usleep(20_000);
        }
        restore_error_handler();
    }

    return "http://127.0.0.1:{$port}/{$name}";
}
