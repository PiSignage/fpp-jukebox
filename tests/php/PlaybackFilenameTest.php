<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/config.php';

final class PlaybackFilenameTest extends TestCase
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

    private function config(string $name, string $contentType, bool $playlist): array
    {
        return [
            'enabled' => true,
            'queueEnabled' => false,
            'lockoutSeconds' => 0,
            'contentType' => $contentType,
            'backgroundType' => $playlist ? 'playlist' : 'sequence',
            'backgroundSequence' => 'Background',
            'sequences' => [[
                'sequence' => $name, 'title' => 'Guest selection',
                'enabled' => true, 'artwork' => '', 'order' => 0,
            ]],
        ];
    }

    public static function filenames(): iterable
    {
        // The encoded segments are independent expectations, not generated
        // with the same PHP function as the implementation under test.
        $sequences = [
            'extensionless' => ['Song', 'Song.fseq', 'Song.fseq'],
            'spaces' => ['Amazing Grace', 'Amazing Grace.fseq', 'Amazing%20Grace.fseq'],
            'spaces with extension' => ['Amazing Grace.fseq', 'Amazing Grace.fseq', 'Amazing%20Grace.fseq'],
            'multiple spaces' => ['One  More Sleep', 'One  More Sleep.fseq', 'One%20%20More%20Sleep.fseq'],
            'plus' => ['A+B', 'A+B.fseq', 'A%2BB.fseq'],
            'literal percent escape' => ['A%20B', 'A%20B.fseq', 'A%2520B.fseq'],
            'reserved characters' => ["Rock & Roll #1?.fseq", "Rock & Roll #1?.fseq", 'Rock%20%26%20Roll%20%231%3F.fseq'],
            'apostrophe' => ["It's Christmas", "It's Christmas.fseq", 'It%27s%20Christmas.fseq'],
            'unicode at start' => ['Étoile Noël', 'Étoile Noël.fseq', '%C3%89toile%20No%C3%ABl.fseq'],
            'uppercase extension' => ['Song.FSEQ', 'Song.FSEQ', 'Song.FSEQ'],
            'literal repeated extension' => ['Song.fseq.fseq', 'Song.fseq.fseq', 'Song.fseq.fseq'],
            'leading space' => [' Song.fseq', ' Song.fseq', '%20Song.fseq'],
        ];

        foreach ($sequences as $label => [$name, $file, $encoded]) {
            foreach ([false, true] as $playlist) {
                yield $label . ($playlist ? ' insert' : ' direct') =>
                    [$name, $file, $encoded, 'sequence', $playlist];
            }
        }

        yield 'video spaces' => ['Christmas Video.mp4', 'Christmas Video.mp4', 'Christmas%20Video.mp4', 'video', false];
        yield 'video plus' => ['A+B.MP4', 'A+B.MP4', 'A%2BB.MP4', 'video', true];
        yield 'video literal percent' => ['A%20B.mp4', 'A%20B.mp4', 'A%2520B.mp4', 'video', false];
        yield 'video unicode' => ['Étoile.mp4', 'Étoile.mp4', '%C3%89toile.mp4', 'video', true];
    }

    /** @dataProvider filenames */
    public function testImmediateAndQueuedPlaybackPreserveFilename(
        string $name, string $file, string $encoded, string $contentType, bool $playlist
    ): void {
        $config = $this->config($name, $contentType, $playlist);
        $this->sandbox->config($config);

        $insert = $contentType === 'video' || $playlist;
        $path = $insert
            ? '/api/command/Insert%20Playlist%20Immediate/' . $encoded
            : '/api/playlist/' . $encoded . '/start';

        $idle = ['path' => '/api/fppd/status', 'body' => $this->sandbox->fixture('fpp-idle')];
        $playing = $this->sandbox->fixture('fpp-playing');
        // Exercise locale-independent extraction from a reported full path.
        $playing['current_playlist']['playlist'] = '/home/fpp/media/' . $file;
        $playing['current_sequence'] = $contentType === 'video' ? '' : $file;
        $playing['current_song'] = $contentType === 'video' ? '/home/fpp/media/' . $file : 'Song.mp3';
        $started = ['path' => '/api/fppd/status', 'body' => $playing];
        $command = ['path' => $path, 'raw' => ''];
        $steps = $insert ? [$idle, $command, $started] : [$command, $started];
        $this->sandbox->scriptFpp($steps);

        $result = $this->sandbox->request('play', 'POST', ['sequence' => $name]);
        self::assertSame(200, $result['status']);
        self::assertTrue($result['body']['success']);
        self::assertSame($name, $result['body']['sequence']);
        self::assertSame(array_map(static fn ($step) => ['method' => 'GET', 'path' => $step['path']], $steps),
            $this->sandbox->requests());

        // Queue the identical configured ID, then advance it when idle.
        $config['queueEnabled'] = true;
        $this->sandbox->config($config);
        $this->sandbox->queue([['sequence' => $name, 'title' => 'Guest selection', 'artwork' => '']]);
        $steps = [$idle, $command, $started];
        $this->sandbox->scriptFpp($steps);
        $next = $this->sandbox->request('queue/next', 'POST');
        self::assertSame(200, $next['status']);
        self::assertTrue($next['body']['success']);
        self::assertTrue($next['body']['queued']);
        self::assertSame($name, $next['body']['sequence']);
        self::assertSame(0, $next['body']['queueLength']);
        self::assertSame(array_map(static fn ($step) => ['method' => 'GET', 'path' => $step['path']], $steps),
            $this->sandbox->requests());

        $stats = $this->sandbox->request('statistics')['body'];
        self::assertSame(2, $stats['totalPlays']);
        self::assertSame(2, $stats['sequences'][$name]);
    }

    public static function invalidNames(): iterable
    {
        yield 'array' => [['Song']];
        yield 'number' => [123];
        yield 'relative path' => ['../Song'];
        yield 'absolute path' => ['/music/Song'];
        yield 'backslash path' => ['folder\\Song'];
        yield 'dot' => ['.'];
        yield 'dot dot' => ['..'];
        yield 'control character' => ["Song\x00"];
    }

    /** @dataProvider invalidNames */
    public function testInvalidRequestDoesNotContactFpp($name): void
    {
        $this->sandbox->config($this->config('Song', 'sequence', false));
        $result = $this->sandbox->request('play', 'POST', ['sequence' => $name]);
        self::assertSame(400, $result['status']);
        self::assertFalse($result['body']['success']);
        self::assertSame([], $this->sandbox->requests());
        self::assertSame(0, $this->sandbox->request('statistics')['body']['totalPlays']);
    }

    public function testInventoryExtractionPreservesLiteralFilename(): void
    {
        foreach (['Étoile.fseq', ' Song.fseq', 'A%20B.fseq', 'A+B.mp4'] as $filename) {
            self::assertSame($filename, jukeboxFilenameFromPath('/home/fpp/media/' . $filename));
            self::assertSame($filename, jukeboxFilenameFromPath($filename));
            self::assertTrue(jukeboxIsValidContentFilename($filename));
        }
    }

    public function testInvalidQueuedFilenameIsNotDiscarded(): void
    {
        $config = $this->config('Song', 'sequence', false);
        $config['queueEnabled'] = true;
        $this->sandbox->config($config);
        $item = ['sequence' => '../Song', 'title' => 'Invalid', 'artwork' => ''];
        $this->sandbox->queue([$item]);
        $this->sandbox->scriptFpp([['path' => '/api/fppd/status', 'body' => $this->sandbox->fixture('fpp-idle')]]);
        $result = $this->sandbox->request('queue/next', 'POST');
        self::assertSame(400, $result['status']);
        self::assertFalse($result['body']['success']);
        self::assertSame([$item], $this->sandbox->request('queue')['body']['queue']);
        self::assertSame([['method' => 'GET', 'path' => '/api/fppd/status']], $this->sandbox->requests());
    }
}
