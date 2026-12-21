<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../api.php';

final class SeamlessQueuePlanningTest extends TestCase
{
    private static function planningConfig(): array
    {
        return [
            'enabled' => true, 'queueEnabled' => true, 'scheduleEnabled' => false,
            'backgroundType' => 'playlist', 'backgroundSequence' => 'Background',
            'contentType' => 'sequence',
            'sequences' => [
                ['sequence' => 'Song A', 'enabled' => true],
                ['sequence' => 'Song B', 'enabled' => true],
                ['sequence' => 'Song C', 'enabled' => true],
            ],
        ];
    }

    private static function planningStatus(): array
    {
        return [
            'status_name' => 'playing',
            'seconds_remaining' => '2',
            'current_playlist' => ['playlist' => 'Song A.fseq', 'generated' => true],
            'current_sequence' => 'Song A.fseq',
        ];
    }

    private static function planningQueue(): array
    {
        return [
            ['sequence' => 'Song B', 'title' => 'B', 'artwork' => 'images/b.png'],
            ['sequence' => 'Song C', 'title' => 'C', 'artwork' => ''],
        ];
    }

    public static function eligibleTimings(): iterable
    {
        foreach ([1, 2, 3, '1', '2', '3'] as $seconds) {
            yield gettype($seconds) . '-' . $seconds => [$seconds];
        }
    }

    /** @dataProvider eligibleTimings */
    public function testPlansOnlyTheFifoHeadWithoutChangingInputs($seconds): void
    {
        $config = self::planningConfig();
        $status = self::planningStatus();
        $status['seconds_remaining'] = $seconds;
        $queue = self::planningQueue();
        $originalQueue = $queue;

        self::assertSame([
            'currentSequence' => 'Song A',
            'next' => $queue[0],
            'contentType' => 'sequence',
            'secondsRemaining' => (int) $seconds,
            'url' => 'http://127.0.0.1/api/command/Insert%20Playlist%20After%20Current/Song%20B.fseq',
        ], jukeboxAdvanceQueuePlan($config, $status, $queue));
        self::assertSame($originalQueue, $queue);
    }

    public static function ineligibleTimings(): iterable
    {
        foreach ([null, 0, '0', -1, 4, '10', true, false, 1.5, '2.5', '2s', '', [], ' 2', '2e0'] as $index => $seconds) {
            yield 'timing-' . $index => [$seconds];
        }
    }

    /** @dataProvider ineligibleTimings */
    public function testRejectsInvalidOrOutOfWindowTiming($seconds): void
    {
        $status = self::planningStatus();
        $status['seconds_remaining'] = $seconds;
        self::assertNull(jukeboxAdvanceQueuePlan(self::planningConfig(), $status, self::planningQueue()));
    }

    public static function blockedCases(): iterable
    {
        yield 'jukebox disabled' => [['enabled' => false], [], self::planningQueue()];
        yield 'queue disabled' => [['queueEnabled' => false], [], self::planningQueue()];
        yield 'schedule unavailable' => [['scheduleEnabled' => true, 'schedules' => []], [], self::planningQueue()];
        yield 'no background' => [['backgroundSequence' => ''], [], self::planningQueue()];
        yield 'sequence background' => [['backgroundType' => 'sequence'], [], self::planningQueue()];
        yield 'video background' => [['backgroundType' => 'video'], [], self::planningQueue()];
        yield 'unknown content type' => [['contentType' => 'unknown'], [], self::planningQueue()];
        yield 'background playing' => [[], ['current_playlist' => ['playlist' => 'Background']], self::planningQueue()];
        yield 'idle' => [[], ['status_name' => 'idle'], self::planningQueue()];
        yield 'paused' => [[], ['status_name' => 'paused'], self::planningQueue()];
        yield 'global pause' => [[], ['global_pause' => ['active' => true]], self::planningQueue()];
        yield 'unrelated media' => [[], ['current_playlist' => ['playlist' => 'External.fseq'],
            'current_sequence' => 'External.fseq'], self::planningQueue()];
        yield 'contradictory report' => [[], ['current_sequence' => 'External.fseq'], self::planningQueue()];
        yield 'named playlist' => [[], ['current_playlist' => ['playlist' => 'Song A.fseq', 'generated' => false]], self::planningQueue()];
        yield 'empty queue' => [[], [], []];
        yield 'unreadable queue' => [[], [], null];
        yield 'malformed queue' => [[], [], ['item' => self::planningQueue()[0]]];
        yield 'invalid FIFO head' => [[], [], [['sequence' => '../Song B'], self::planningQueue()[1]]];
        yield 'malformed details' => [[], [], [['sequence' => 'Song B', 'title' => [], 'artwork' => ''], self::planningQueue()[1]]];
        yield 'unconfigured head' => [[], [], [['sequence' => 'Unknown', 'title' => 'Unknown', 'artwork' => ''], self::planningQueue()[1]]];
        yield 'disabled head' => [['sequences' => [
            ['sequence' => 'Song A', 'enabled' => true],
            ['sequence' => 'Song B', 'enabled' => false],
            ['sequence' => 'Song C', 'enabled' => true],
        ]], [], self::planningQueue()];
        yield 'disabled current song' => [['sequences' => [
            ['sequence' => 'Song A', 'enabled' => false],
            ['sequence' => 'Song B', 'enabled' => true],
        ]], [], self::planningQueue()];
    }

    /** @dataProvider blockedCases */
    public function testIneligibleStateDoesNotProduceAPlan(array $configChanges, array $statusChanges, $queue): void
    {
        self::assertNull(jukeboxAdvanceQueuePlan(
            array_replace(self::planningConfig(), $configChanges),
            array_replace(self::planningStatus(), $statusChanges),
            $queue
        ));
    }

    public function testUnavailableStatusDoesNotProduceAPlan(): void
    {
        self::assertNull(jukeboxAdvanceQueuePlan(self::planningConfig(), null, self::planningQueue()));
    }

    public function testSameSongCanBeNextWhenAlreadyInTheQueue(): void
    {
        $queue = [['sequence' => 'Song A', 'title' => 'A', 'artwork' => '']];
        $plan = jukeboxAdvanceQueuePlan(self::planningConfig(), self::planningStatus(), $queue);
        self::assertNotNull($plan);
        self::assertSame($queue[0], $plan['next']);
    }

    public function testVideoPlanningPreservesExtensionAndSpaces(): void
    {
        $config = array_replace(self::planningConfig(), [
            'contentType' => 'video',
            'sequences' => [
                ['sequence' => 'Video A.mp4', 'enabled' => true],
                ['sequence' => 'Video B.mp4', 'enabled' => true],
            ],
        ]);
        $status = [
            'status_name' => 'playing', 'seconds_remaining' => '2', 'media_playing' => true,
            'current_playlist' => ['playlist' => 'Video A.mp4', 'generated' => true],
            'current_song' => '/home/fpp/media/videos/Video A.mp4',
        ];
        $queue = [['sequence' => 'Video B.mp4', 'title' => 'B', 'artwork' => '']];
        $plan = jukeboxAdvanceQueuePlan($config, $status, $queue);
        self::assertNotNull($plan);
        self::assertSame('Video A.mp4', $plan['currentSequence']);
        self::assertSame('http://127.0.0.1/api/command/Insert%20Playlist%20After%20Current/Video%20B.mp4', $plan['url']);
        $status['media_playing'] = false;
        self::assertNull(jukeboxAdvanceQueuePlan($config, $status, $queue));
    }
}
