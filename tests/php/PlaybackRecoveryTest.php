<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class PlaybackRecoveryTest extends TestCase
{
    private ?ApiSandbox $sandbox = null;

    protected function setUp(): void
    {
        $this->sandbox = new ApiSandbox();
    }

    protected function tearDown(): void
    {
        $this->sandbox?->close();
    }

    private function item(string $name): array
    {
        return ['sequence' => $name, 'title' => $name, 'artwork' => ''];
    }

    private function configure(array $overrides = []): void
    {
        $this->sandbox->config(array_replace([
            'enabled' => true, 'queueEnabled' => false, 'lockoutSeconds' => 30,
            'sequences' => array_map(fn ($name) => array_merge($this->item($name), [
                'enabled' => true, 'order' => 0,
            ]), ['Song A', 'Song B', 'Video A.mp4']),
        ], $overrides));
    }

    private function playing(string $file = 'Song A.fseq'): array
    {
        $status = $this->sandbox->fixture('fpp-playing');
        $status['current_playlist']['playlist'] = $file;
        $status['current_sequence'] = $file;
        return $status;
    }

    private function fppStatus(array $body): array
    {
        return ['path' => '/api/fppd/status', 'body' => $body];
    }

    private function idle(): array
    {
        return $this->fppStatus($this->sandbox->fixture('fpp-idle'));
    }

    private function command(int $httpCode = 200): array
    {
        return ['path' => '/api/playlist/Song%20A.fseq/start', 'status' => $httpCode, 'raw' => ''];
    }

    private function call(string $endpoint, array $steps, int $httpCode = 200, ?array $body = null): array
    {
        $this->sandbox->scriptFpp($steps);
        $method = in_array($endpoint, ['play', 'queue/next'], true) ? 'POST' : 'GET';
        $result = $this->sandbox->request($endpoint, $method, $body);
        self::assertSame($httpCode, $result['status']);
        self::assertSame($httpCode === 200, $result['body']['success']);
        self::assertSame(array_map(static fn ($step) => ['method' => 'GET', 'path' => $step['path']], $steps),
            $this->sandbox->requests());
        return $result['body'];
    }

    private function play(array $steps, int $httpCode = 200, string $name = 'Song A'): array
    {
        return $this->call('play', $steps, $httpCode, ['sequence' => $name]);
    }

    private function assertPlays(int $count): void
    {
        self::assertSame($count, $this->sandbox->request('statistics')['body']['totalPlays']);
    }

    private function assertLockout(int $seconds): void
    {
        $status = $this->call('status', [$this->idle()]);
        self::assertSame($seconds, $status['lockoutRemaining']);
    }

    private function assertWaiting(array $names): void
    {
        self::assertSame($names, array_column($this->sandbox->request('queue')['body']['queue'], 'sequence'));
    }

    public static function unavailableStatuses(): iterable
    {
        yield 'HTTP failure' => [['path' => '/api/fppd/status', 'status' => 503, 'body' => ['status_name' => 'idle']]];
        yield 'invalid JSON' => [['path' => '/api/fppd/status', 'raw' => '{']];
        yield 'missing status' => [['path' => '/api/fppd/status', 'body' => ['current_playlist' => []]]];
    }

    /** @dataProvider unavailableStatuses */
    public function testUnavailableStatusIsNotReportedAsIdle(array $step): void
    {
        $this->configure();
        $error = $this->call('status', [$step], 503);
        self::assertArrayNotHasKey('playing', $error);
        self::assertFalse($this->call('status', [$this->idle()])['playing']);
    }

    public function testRejectedDirectCommandClearsLockoutAndAllowsRetry(): void
    {
        $this->configure();
        $this->play([$this->command(500)], 400);
        $this->assertPlays(0);
        $this->assertLockout(0);
        $this->play([$this->command(), $this->fppStatus($this->playing())]);
        $this->assertPlays(1);
        $this->assertLockout(30);
    }

    public function testRejectedStopDoesNotInsertOrRecordPlayback(): void
    {
        $this->configure(['backgroundType' => 'playlist', 'backgroundSequence' => 'Background']);
        $active = $this->fppStatus($this->playing('Song B.fseq'));
        $this->play([$active, $active, ['path' => '/api/playlists/stop', 'status' => 500, 'raw' => '']], 400);
        $this->assertPlays(0);
        $this->assertLockout(0);
    }

    public function testVerificationRetriesUntilRequestedFilenameActuallyPlays(): void
    {
        $this->configure();
        $contradictory = $this->playing();
        $contradictory['current_sequence'] = 'Song B.fseq';
        $this->play([
            $this->command(), $this->idle(),
            ['path' => '/api/fppd/status', 'status' => 503, 'raw' => ''],
            ['path' => '/api/fppd/status', 'raw' => '{'],
            $this->fppStatus($this->playing('Song B.fseq')),
            $this->fppStatus($contradictory),
            $this->fppStatus($this->playing()),
        ]);
        $this->assertPlays(1);
        $this->assertLockout(30);
    }

    public function testVerificationTimeoutClearsLockoutAndDoesNotRecordPlay(): void
    {
        $this->configure();
        $wrong = $this->fppStatus($this->playing('Song B.fseq'));
        $this->play(array_merge([$this->command()], array_fill(0, 12, $wrong)), 400);
        $this->assertPlays(0);
        $this->assertLockout(0);
    }

    public function testVideoIsVerifiedByActualPlayingMediaNotPlaylistLabel(): void
    {
        $this->configure(['contentType' => 'video']);
        $video = $this->playing('Generated media');
        $video['current_playlist']['type'] = 'media';
        $video['current_sequence'] = '';
        $video['current_song'] = 'Video A.mp4';
        $video['media_playing'] = false;
        $started = $video;
        $started['media_playing'] = true;
        $insert = ['path' => '/api/command/Insert%20Playlist%20Immediate/Video%20A.mp4', 'raw' => ''];
        $this->play([$this->idle(), $insert, $this->fppStatus($video), $this->fppStatus($started)], 200, 'Video A.mp4');
        $state = $this->call('status', [$this->fppStatus($started)]);
        self::assertSame('Video A.mp4', $state['contentFilename']);
        $this->assertPlays(1);
    }

    public function testQueueCommandFailureRestoresFirstItemAndRetryPlaysIt(): void
    {
        $this->configure(['queueEnabled' => true]);
        $this->sandbox->queue([$this->item('Song A'), $this->item('Song B')]);
        $this->call('queue/next', [$this->idle(), $this->command(500)], 400);
        $this->assertWaiting(['Song A', 'Song B']);
        $this->assertPlays(0);
        $next = $this->call('queue/next', [$this->idle(), $this->command(), $this->fppStatus($this->playing())]);
        self::assertSame('Song A', $next['sequence']);
        $this->assertWaiting(['Song B']);
        $this->assertPlays(1);
    }

    public function testQueueVerificationTimeoutRestoresFirstItem(): void
    {
        $this->configure(['queueEnabled' => true]);
        $this->sandbox->queue([$this->item('Song A'), $this->item('Song B')]);
        $this->call('queue/next', array_merge([$this->idle(), $this->command()], array_fill(0, 12, $this->idle())), 400);
        $this->assertWaiting(['Song A', 'Song B']);
        $this->assertPlays(0);
    }

    public function testFailedQueueStatusDoesNotDequeueOrStartPlayback(): void
    {
        $this->configure(['queueEnabled' => true]);
        $this->sandbox->queue([$this->item('Song A')]);
        $failure = ['path' => '/api/fppd/status', 'status' => 503, 'raw' => ''];
        $this->call('queue/next', [$failure], 503);
        $this->assertWaiting(['Song A']);
        $this->assertPlays(0);
        $this->call('queue/next', [$this->idle(), $this->command(), $this->fppStatus($this->playing())]);
        $this->assertWaiting([]);
        $this->assertPlays(1);
    }

    public function testFailedBackgroundStatusDoesNotTreatGuestAsBackgroundOrDequeue(): void
    {
        $this->configure(['queueEnabled' => true, 'backgroundSequence' => 'Background']);
        $this->sandbox->queue([$this->item('Song A')]);
        $this->call('queue/next', [
            $this->fppStatus($this->playing('Background.fseq')),
            ['path' => '/api/fppd/status', 'raw' => '{'],
        ], 503);
        $this->assertWaiting(['Song A']);
        $this->assertPlays(0);
    }

    public function testFailedPreflightDoesNotQueueOrReserveLockout(): void
    {
        $this->configure(['queueEnabled' => true]);
        $this->play([['path' => '/api/fppd/status', 'status' => 503, 'raw' => '']], 503);
        $this->assertWaiting([]);
        $this->assertLockout(0);
        $this->assertPlays(0);
    }

    public function testFailedBackgroundCheckDoesNotStopCurrentGuestVideo(): void
    {
        $this->configure(['contentType' => 'video', 'backgroundType' => 'video', 'backgroundSequence' => 'Background.mp4']);
        $this->play([
            $this->fppStatus($this->playing('Guest.mp4')),
            ['path' => '/api/fppd/status', 'status' => 500, 'raw' => ''],
        ], 503, 'Video A.mp4');
        $this->assertPlays(0);
        $this->assertLockout(0);
    }
}
