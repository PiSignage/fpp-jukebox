<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class BackgroundPlaybackTest extends TestCase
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

    public static function modes(): iterable
    {
        // Command choices deliberately match the existing plugin policy.
        foreach (['none', 'sequence', 'playlist', 'video'] as $background) {
            foreach (['sequence', 'video'] as $contentType) {
                foreach ([false, true] as $queueEnabled) {
                    $insert = $contentType === 'video' || $background === 'playlist';
                    yield "$background / $contentType / queue " . ($queueEnabled ? 'on' : 'off') =>
                        [$background, $contentType, $queueEnabled, $insert];
                }
            }
        }
    }

    private function playback(string $filename, string $type): array
    {
        $status = $this->sandbox->fixture('fpp-playing');
        $status['current_playlist'] = [
            'playlist' => $filename,
            'type' => $type === 'video' ? 'media' : 'both',
            'generated' => true,
        ];
        $status['current_sequence'] = $type === 'video' ? '' : $filename;
        $status['current_song'] = $type === 'video' ? $filename : 'Music.mp3';
        return $status;
    }

    private function fppStatus(array $status): array
    {
        return ['path' => '/api/fppd/status', 'body' => $status];
    }

    private function command(string $encoded, bool $insert): array
    {
        return ['path' => $insert
            ? '/api/command/Insert%20Playlist%20Immediate/' . $encoded
            : '/api/playlist/' . $encoded . '/start', 'raw' => ''];
    }

    private function requestsMatch(array $steps): void
    {
        self::assertSame(array_map(static fn ($step) => [
            'method' => 'GET', 'path' => $step['path'],
        ], $steps), $this->sandbox->requests());
    }

    private function call(string $endpoint, array $steps, string $method = 'GET', ?array $body = null): array
    {
        $this->sandbox->scriptFpp($steps);
        $result = $this->sandbox->request($endpoint, $method, $body);
        self::assertSame(200, $result['status']);
        self::assertTrue($result['body']['success']);
        $this->requestsMatch($steps);
        return $result['body'];
    }

    private function waiting(): array
    {
        return array_column($this->sandbox->request('queue')['body']['queue'], 'sequence');
    }

    /** @dataProvider modes */
    public function testPlaybackAndQueueAcrossBackgroundModes(
        string $background, string $contentType, bool $queueEnabled, bool $insert
    ): void {
        $idle = $this->sandbox->fixture('fpp-idle');
        $backgroundItem = match ($background) {
            'sequence' => 'Background Animation',
            'playlist' => 'Evening Playlist',
            'video' => 'Background Video.mp4',
            default => '',
        };

        $backgroundStatus = match ($background) {
            'sequence' => $this->playback('Background Animation.FSEQ', 'sequence'),
            'playlist' => array_replace($this->playback('Evening Playlist', 'sequence'), [
                'current_playlist' => ['playlist' => 'Evening Playlist', 'type' => 'both', 'generated' => false],
                'current_sequence' => 'Playlist Item.fseq',
            ]),
            'video' => $this->playback('Background Video.mp4', 'video'),
            default => $idle,
        };

        // An empty configured playlist is still "no background".
        $backgroundType = $background === 'none' ? 'playlist' : $background;
        $a = $contentType === 'video' ? 'First Song.mp4' : 'First Song';
        $b = $contentType === 'video' ? 'Second Song.mp4' : 'Second Song.fseq';
        $aFile = $contentType === 'video' ? $a : 'First Song.fseq';
        $bFile = $b;
        $suffix = $contentType === 'video' ? '.mp4' : '.fseq';
        $aPlaying = $this->playback($aFile, $contentType);
        $bPlaying = $this->playback($bFile, $contentType);

        $this->sandbox->config([
            'enabled' => true,
            'queueEnabled' => $queueEnabled,
            'lockoutSeconds' => 0,
            'contentType' => $contentType,
            'backgroundType' => $backgroundType,
            'backgroundSequence' => $backgroundItem,
            'sequences' => array_map(static fn ($id) => [
                'sequence' => $id, 'title' => $id, 'enabled' => true, 'artwork' => '', 'order' => 0,
            ], [$a, $b]),
        ]);

        // Check the status snapshot that the touchscreen receives.
        $state = $this->call('status', [$this->fppStatus($backgroundStatus)]);
        self::assertSame($background !== 'none', $state['backgroundPlaying']);

        // An idle/background player must start the first guest selection
        // immediately, with no stop request and no queue entry.
        $initialChecks = ($queueEnabled || $insert)
            ? [$this->fppStatus($backgroundStatus)] : [];
        if ($initialChecks !== [] && $background !== 'none') {
            $initialChecks[] = $this->fppStatus($backgroundStatus);
        }
        $first = $this->call('play', array_merge($initialChecks, [
            $this->command('First%20Song' . $suffix, $insert),
            $this->fppStatus($aPlaying),
        ]), 'POST', ['sequence' => $a]);
        self::assertSame($a, $first['sequence']);
        self::assertFalse($first['queued'] ?? false);
        self::assertSame([], $this->waiting());
        self::assertSame(1, $this->sandbox->request('statistics')['body']['totalPlays']);

        $state = $this->call('status', [$this->fppStatus($aPlaying)]);
        self::assertFalse($state['backgroundPlaying']);

        // Requests during active guest playback either queue, or replace.
        $activeChecks = [$this->fppStatus($aPlaying)];
        if ($background !== 'none') {
            $activeChecks[] = $this->fppStatus($aPlaying);
        }

        if ($queueEnabled) {
            $second = $this->call('play', $activeChecks, 'POST', ['sequence' => $b]);
            self::assertTrue($second['queued']);
            self::assertSame(1, $second['position']);
            self::assertSame([$b], $this->waiting());
            self::assertSame(1, $this->sandbox->request('statistics')['body']['totalPlays']);

            // A second tablet must not start the queued item prematurely.
            $busy = $this->call('queue/next', $activeChecks, 'POST');
            self::assertTrue($busy['alreadyPlaying']);
            self::assertFalse($busy['queued']);
            self::assertSame([$b], $this->waiting());

            // Model FPP returning to background or idle after the first song.
            $resumeChecks = [$this->fppStatus($backgroundStatus)];
            if ($background !== 'none') {
                $resumeChecks[] = $this->fppStatus($backgroundStatus);
            }
            $next = $this->call('queue/next', array_merge($resumeChecks, [
                $this->command('Second%20Song' . $suffix, $insert),
                $this->fppStatus($bPlaying),
            ]), 'POST');
            self::assertTrue($next['queued']);
            self::assertSame($b, $next['sequence']);
            self::assertSame(0, $next['queueLength']);
            self::assertFalse($this->call('queue/next', [], 'POST')['queued']);
        } else {
            // Inserted guest content must be stopped before replacement.
            // Direct sequence starts replace playback without a separate stop.
            $replaceChecks = $insert
                ? array_merge($activeChecks, [['path' => '/api/playlists/stop', 'raw' => '']])
                : [];
            $second = $this->call('play', array_merge($replaceChecks, [
                $this->command('Second%20Song' . $suffix, $insert),
                $this->fppStatus($bPlaying),
            ]), 'POST', ['sequence' => $b]);
            self::assertFalse($second['queued'] ?? false);
            self::assertSame($b, $second['sequence']);
        }

        self::assertSame([], $this->waiting());
        $stats = $this->sandbox->request('statistics')['body'];
        self::assertSame(2, $stats['totalPlays']);
        self::assertSame(1, $stats['sequences'][$a]);
        self::assertSame(1, $stats['sequences'][$b]);
    }

    public static function videoStatuses(): iterable
    {
        yield 'video name differs from playlist' => ['playing', 'Generated media', 'media', 'Background Video.mp4', true, true];
        yield 'video path' => ['playing', 'Generated media', 'media', '/home/fpp/media/videos/Background Video.mp4', true, true];
        yield 'video without playlist name' => ['playing', '', 'media', 'Background Video.mp4', true, true];
        yield 'different video' => ['playing', 'Background Video.mp4', 'media', 'Guest Video.mp4', true, false];
        yield 'media not playing' => ['playing', 'Background Video.mp4', 'media', 'Background Video.mp4', false, false];
        yield 'stale idle filename' => ['idle', 'Background Video.mp4', 'media', 'Background Video.mp4', true, false];
        yield 'not standalone media' => ['playing', 'Background Video.mp4', 'both', 'Background Video.mp4', true, false];
    }

    /** @dataProvider videoStatuses */
    public function testVideoBackgroundStatusUsesActualMedia(
        string $statusName, string $playlist, string $type, string $song, bool $mediaPlaying, bool $expected
    ): void {
        $this->sandbox->config(['backgroundType' => 'video', 'backgroundSequence' => 'Background Video.mp4']);
        $status = [
            'status_name' => $statusName,
            'current_playlist' => ['playlist' => $playlist, 'type' => $type],
            'current_song' => $song,
            'media_playing' => $mediaPlaying,
        ];
        $data = $this->call('status', [$this->fppStatus($status)]);
        self::assertSame($expected, $data['backgroundPlaying']);
    }

    public static function currentFiles(): iterable
    {
        yield 'sequence inside playlist' => ['playing', 'Song A.fseq', 'Music.mp3', 'Song A.fseq'];
        yield 'media only item' => ['playing', '', 'Announcement.mp3', 'Announcement.mp3'];
        yield 'paths are reduced to filenames' => ['playing', '/home/fpp/media/sequences/Song A.fseq', '', 'Song A.fseq'];
        yield 'nothing reported' => ['playing', '', '', ''];
        yield 'stale idle filename' => ['idle', 'Song A.fseq', 'Music.mp3', ''];
    }

    /** @dataProvider currentFiles */
    public function testStatusReportsFilePlayingInsideBackgroundPlaylist(
        string $statusName, string $sequence, string $song, string $expected
    ): void {
        $this->sandbox->config(['backgroundType' => 'playlist', 'backgroundSequence' => 'Main Show']);
        $data = $this->call('status', [$this->fppStatus([
            'status_name' => $statusName,
            'current_playlist' => ['playlist' => 'Main Show', 'type' => 'both'],
            'current_sequence' => $sequence,
            'current_song' => $song,
        ])]);
        self::assertSame($expected, $data['currentFilename']);
    }

    public function testVideoCurrentFilenameUsesActualMediaRatherThanSequence(): void
    {
        $this->sandbox->config(['contentType' => 'video']);
        $status = [
            'status_name' => 'playing',
            'current_playlist' => ['playlist' => 'Background', 'type' => 'media'],
            'current_sequence' => 'Stale.fseq',
            'current_song' => '/home/fpp/media/videos/Video.mp4',
            'media_playing' => true,
        ];
        $data = $this->call('status', [$this->fppStatus($status)]);
        self::assertSame('Video.mp4', $data['currentFilename']);
        $status['media_playing'] = false;
        $data = $this->call('status', [$this->fppStatus($status)]);
        self::assertSame('', $data['currentFilename']);
    }

}
