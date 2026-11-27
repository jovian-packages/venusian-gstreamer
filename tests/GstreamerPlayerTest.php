<?php

declare(strict_types=1);

use Jovian\Media\Gstreamer\GstreamerPlayer;

beforeEach(function (): void {
    $this->reports = new HeardReports();
    $this->player = new GstreamerPlayer($this->reports, TEST_SINK);
    $this->player->setMuted(true);
});

afterEach(function (): void {
    $this->player->release();
});

function loaded(GstreamerPlayer $player, HeardReports $reports): void
{
    expect(pumpUntil($player, fn (): bool => in_array('loaded', $reports->heard, true), 10.0))->toBeTrue();
}

it('has nothing loaded, and a bus fd', function (): void {
    expect($this->player->position())->toBe(0.0)
        ->and($this->player->duration())->toBeNull()
        ->and($this->player->isPlaying())->toBeFalse()
        ->and($this->player->videoSink())->toBeNull()
        ->and($this->player->busFd())->toBeGreaterThan(0);
});

it('refuses a video sink GStreamer has no element for', function (): void {
    expect(fn () => new GstreamerPlayer($this->reports, 'no_such_sink_xyz'))->toThrow(GstError::class);
});

it('loads paused at the start, then plays to the end', function (string $source, float $length): void {
    $this->player->load(str_starts_with($source, 'http:') ? servedUrl(substr($source, 5)) : fixtureUrl($source));
    loaded($this->player, $this->reports);
    pumpFor($this->player, 0.3);
    $before = [$this->reports->take(), $this->player->position(), $this->player->isPlaying()];
    $this->player->play();
    pumpUntil($this->player, fn (): bool => in_array('ended', $this->reports->heard, true), 10.0);

    expect($before)->toBe([['loaded'], 0.0, false])
        ->and($this->reports->take())->toBe(['playing', 'ended'])
        ->and($this->player->duration())->toEqualWithDelta($length, 0.1)
        ->and($this->player->isPlaying())->toBeFalse();
})->with([
    'a file' => ['clip.mp4', 1.2],
    'an audio file' => ['tone.m4a', 1.0],
    'a clip over HTTP' => ['http:clip.mp4', 1.2],
    'audio over HTTP' => ['http:tone.m4a', 1.0],
]);

it('reports a pause, and seeks to the time asked for', function (): void {
    $this->player->load(fixtureUrl('tone.m4a'));
    loaded($this->player, $this->reports);
    $this->player->play();
    pumpUntil($this->player, fn (): bool => in_array('playing', $this->reports->heard, true));
    $this->player->pause();
    pumpUntil($this->player, fn (): bool => in_array('paused', $this->reports->heard, true));
    $this->player->seek(0.55);
    pumpFor($this->player, 0.3);

    expect($this->reports->take())->toBe(['loaded', 'playing', 'paused'])
        ->and($this->player->position())->toEqualWithDelta(0.55, 0.01)
        ->and($this->player->isPlaying())->toBeFalse();
});

it('seeks before the media prerolls, once it has', function (): void {
    $this->player->load(fixtureUrl('clip.mp4'));
    $this->player->seek(0.9);
    loaded($this->player, $this->reports);
    pumpFor($this->player, 0.3);

    expect($this->player->position())->toEqualWithDelta(0.9, 0.01);
});

it('plays again from the start after the end', function (): void {
    $this->player->load(fixtureUrl('clip.mp4'));
    loaded($this->player, $this->reports);
    $this->player->play();
    pumpUntil($this->player, fn (): bool => in_array('ended', $this->reports->heard, true), 10.0);
    $this->reports->take();
    $this->player->play();
    pumpUntil($this->player, fn (): bool => in_array('playing', $this->reports->heard, true));

    expect($this->player->position())->toBeLessThan(0.6)
        ->and($this->reports->take())->toBe(['playing']);
});

it('loops with no end, and keeps playing', function (): void {
    $this->player->setLoop(true);
    $this->player->load(fixtureUrl('clip.mp4'));
    loaded($this->player, $this->reports);
    $this->player->play();
    pumpFor($this->player, 3.0);

    expect($this->reports->take())->toBe(['loaded', 'playing'])
        ->and($this->player->isPlaying())->toBeTrue()
        ->and($this->player->isLooping())->toBeTrue();
});

it('mutes, before and after the source', function (): void {
    $this->player->setMuted(false);
    $before = $this->player->isMuted();
    $this->player->load(fixtureUrl('tone.m4a'));
    $this->player->setMuted(true);
    loaded($this->player, $this->reports);

    expect($before)->toBeFalse()
        ->and($this->player->isMuted())->toBeTrue();
});

it('gives the sink element once prerolled, and none for audio', function (): void {
    $player = new GstreamerPlayer($this->reports, TEST_SINK);
    $player->load(fixtureUrl('clip.mp4'));
    $early = $player->videoSink();
    loaded($player, $this->reports);
    $video = $player->videoSink();
    $name = gst_object_get_name($video);
    $player->load(fixtureUrl('tone.m4a'));
    $this->reports->take();
    loaded($player, $this->reports);
    $audio = $player->videoSink();
    $player->release();

    expect($early)->toBeNull()
        ->and($video)->toBeInstanceOf(GstAppSink::class)
        ->and($name)->toBe('venusian-video-sink')
        ->and($audio)->toBeNull();
});

it('reports a source it cannot play, once, with a reason', function (Closure $source, string $reason): void {
    $this->player->load($source());
    pumpUntil($this->player, fn (): bool => $this->reports->heard !== [], 10.0);
    pumpFor($this->player, 0.3);
    $this->player->play();
    pumpFor($this->player, 0.2);

    expect($this->reports->take())->toBe(['failed'])
        ->and($this->reports->reasons[0])->toBe($reason)
        ->and($this->player->isPlaying())->toBeFalse();
})->with([
    'a missing file' => [fn (): string => fixtureUrl('none.mp4'), 'Resource not found.'],
    'a file that is not media' => [fn (): string => fixtureUrl('serve.php'), 'This appears to be a text file'],
    'a refused connection' => [fn (): string => 'http://127.0.0.1:1/clip.mp4', 'Internal data stream error.'],
    'a page not found' => [fn (): string => servedUrl('none.mp4'), 'Not Found'],
]);

it('reports nothing for a source it moved on from', function (): void {
    $this->player->load(fixtureUrl('none.mp4'));
    $this->player->load(fixtureUrl('tone.m4a'));
    loaded($this->player, $this->reports);
    pumpFor($this->player, 0.3);

    expect($this->reports->take())->toBe(['loaded']);
});

it('unloads, and reports nothing once released', function (): void {
    $this->player->load(fixtureUrl('clip.mp4'));
    loaded($this->player, $this->reports);
    $this->player->play();
    $this->player->load(null);
    $unloaded = [$this->player->position(), $this->player->duration(), $this->player->isPlaying()];
    $this->reports->take();
    $this->player->load(fixtureUrl('clip.mp4'));
    $this->player->release();
    $this->player->dispatch();

    expect($unloaded)->toBe([0.0, null, false])
        ->and($this->reports->take())->toBe([]);
});

it('reads the time asked for while a seek is on its way, as a dragged slider does', function (): void {
    $this->player->load(fixtureUrl('clip.mp4'));
    loaded($this->player, $this->reports);
    $this->player->play();
    pumpUntil($this->player, fn (): bool => in_array('playing', $this->reports->heard, true));
    $read = [];
    foreach ([0.2, 0.4, 0.6, 0.8] as $seconds) {
        $this->player->seek($seconds);
        $read[] = $this->player->position();
        pumpFor($this->player, 0.016);
    }

    expect($read)->toBe([0.2, 0.4, 0.6, 0.8])
        ->and($this->player->position())->toBeGreaterThanOrEqual(0.8)
        ->and($this->reports->take())->toBe(['loaded', 'playing']);
});
