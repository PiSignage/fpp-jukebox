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
            self::assertTrue($sandbox->request('statistics/reset', 'POST')['body']['success']);
            self::assertSame(0, $sandbox->secondRequest('statistics')['body']['totalPlays']);
        } finally {
            $sandbox->close();
        }
    }
}
