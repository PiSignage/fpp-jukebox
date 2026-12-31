<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class StatisticsMigrationTest extends TestCase
{
    public function testRecentActivityMigrationIsIdempotentAndResetClearsHistory(): void
    {
        $sandbox = new ApiSandbox();
        try {
            $sandbox->legacyStats([
                'totalPlays' => 1, 'sequences' => ['Song A' => 1], 'daily' => [],
                'recentPlays' => [['timestamp' => 1797350400, 'sequence' => 'Song A', 'waitSeconds' => 12]],
            ]);
            $first = $sandbox->request('statistics/activity');
            self::assertSame(200, $first['status']);
            self::assertCount(1, $first['body']['activity']);
            self::assertSame('started', $first['body']['activity'][0]['kind']);
            self::assertNull($first['body']['activity'][0]['requestId']);
            self::assertCount(1, $sandbox->secondRequest('statistics/activity')['body']['activity']);
            self::assertTrue($sandbox->request('statistics/reset', 'POST')['body']['success']);
            self::assertSame([], $sandbox->request('statistics/activity')['body']['activity']);
        } finally {
            $sandbox->close();
        }
    }

    public function testLegacyCountsSurviveMigrationAndResetDoesNotReimport(): void
    {
        $sandbox = new ApiSandbox();
        try {
            $sandbox->legacyStats([
                'totalPlays' => 9, 'sequences' => ['Song A' => 9],
                'daily' => ['2026-12-15' => ['totalPlays' => 4, 'sequences' => ['Song A' => 4]]],
            ]);
            $first = $sandbox->request('statistics');
            self::assertSame(200, $first['status']);
            self::assertSame(9, $first['body']['totalPlays']);
            self::assertSame(['Song A' => 9], $first['body']['sequences']);
            self::assertSame(['2026-12-15' => []], $first['body']['dailyDetails']);
            self::assertSame(9, $sandbox->secondRequest('statistics')['body']['totalPlays']);
            self::assertFileExists($sandbox->stateFile('stats.sqlite'));
            self::assertFileExists($sandbox->stateFile('stats.json'));
            self::assertTrue($sandbox->request('statistics/reset', 'POST')['body']['success']);
            self::assertFileDoesNotExist($sandbox->stateFile('stats.json'));
            // Even an old copy restored by mistake must not overwrite the DB.
            $sandbox->legacyStats(['totalPlays' => 9, 'sequences' => [], 'daily' => []]);
            self::assertSame(0, $sandbox->secondRequest('statistics')['body']['totalPlays']);
        } finally {
            $sandbox->close();
        }
    }

    public function testMissingStorageMarkerDoesNotCreateStatisticsDatabase(): void
    {
        $sandbox = new ApiSandbox();
        try {
            unlink($sandbox->stateFile('storage-v2.ready'));
            self::assertSame(503, $sandbox->request('statistics')['status']);
            self::assertFileDoesNotExist($sandbox->stateFile('stats.sqlite'));
        } finally {
            $sandbox->close();
        }
    }

    public function testQueueResponseDoesNotExposeStatisticsBookkeeping(): void
    {
        $sandbox = new ApiSandbox();
        try {
            $sandbox->queue([['sequence' => 'song', 'title' => 'Song', 'artwork' => '',
                'requestId' => 'local-private-id', 'queuedAt' => 1797350400]]);
            $queue = $sandbox->request('queue')['body']['queue'];
            self::assertSame('song', $queue[0]['sequence']);
            self::assertArrayNotHasKey('requestId', $queue[0]);
            self::assertArrayNotHasKey('queuedAt', $queue[0]);
        } finally {
            $sandbox->close();
        }
    }
}
