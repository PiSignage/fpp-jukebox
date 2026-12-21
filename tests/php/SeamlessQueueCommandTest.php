<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../api.php';

/**
 * Pure URL tests: no FPP requests, queue writes or playback state changes.
 */
final class SeamlessQueueCommandTest extends TestCase
{
    public static function filenames(): iterable
    {
        yield 'sequence without extension' => ['Song', 'sequence', 'Song.fseq'];
        yield 'sequence with spaces' => ['Amazing Grace', 'sequence', 'Amazing%20Grace.fseq'];
        yield 'multiple spaces' => ['One  More Sleep.fseq', 'sequence', 'One%20%20More%20Sleep.fseq'];
        yield 'uppercase extension' => ['Song.FSEQ', 'sequence', 'Song.FSEQ'];
        yield 'literal plus' => ['A+B', 'sequence', 'A%2BB.fseq'];
        yield 'literal percent escape' => ['A%20B', 'sequence', 'A%2520B.fseq'];
        yield 'reserved characters' => ['Rock & Roll #1?.fseq', 'sequence', 'Rock%20%26%20Roll%20%231%3F.fseq'];
        yield 'unicode' => ['Étoile Noël', 'sequence', '%C3%89toile%20No%C3%ABl.fseq'];
        yield 'video with spaces' => ['Christmas Video.mp4', 'video', 'Christmas%20Video.mp4'];
        yield 'video literal plus' => ['A+B.MP4', 'video', 'A%2BB.MP4'];
        yield 'video literal percent' => ['A%20B.mp4', 'video', 'A%2520B.mp4'];
    }

    /** @dataProvider filenames */
    public function testAfterCurrentCommandIsExplicitAndPreservesFilename(
        string $filename, string $contentType, string $encoded
    ): void {
        $origin = 'http://127.0.0.1';
        $afterCurrent = $origin . '/api/command/Insert%20Playlist%20After%20Current/' . $encoded;
        $immediate = $origin . '/api/command/Insert%20Playlist%20Immediate/' . $encoded;
        $direct = $origin . '/api/playlist/' . $encoded . '/start';

        self::assertSame($afterCurrent,
            jukeboxPlaybackUrl($filename, $contentType, 'playlist', true, true));

        // Existing callers must continue to use the current command.
        self::assertSame($immediate,
            jukeboxPlaybackUrl($filename, $contentType, 'playlist', true));
        self::assertSame($immediate,
            jukeboxPlaybackUrl($filename, $contentType, 'playlist', true, false));

        foreach (['sequence', 'video', 'playlist'] as $backgroundType) {
            self::assertSame($contentType === 'video' ? $immediate : $direct,
                jukeboxPlaybackUrl($filename, $contentType, $backgroundType, false));
        }

        foreach (['sequence', 'video'] as $backgroundType) {
            self::assertSame($contentType === 'video' ? $immediate : $direct,
                jukeboxPlaybackUrl($filename, $contentType, $backgroundType, true));
        }
    }
}
