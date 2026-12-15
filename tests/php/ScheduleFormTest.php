<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/config.php';

final class ScheduleFormTest extends TestCase
{
    public function testFormPreservesOrderAndOvernightOrEqualTimes(): void
    {
        self::assertSame([
            ['start' => '16:00', 'end' => '21:00'],
            ['start' => '22:00', 'end' => '02:00'],
            ['start' => '00:00', 'end' => '00:00'],
        ], jukeboxSchedulesFromForm(['16:00', '22:00', '00:00'], ['21:00', '02:00', '00:00']));
    }

    public function testMissingOrMalformedFormContainersProduceNoRows(): void
    {
        foreach ([[null, null], ['16:00', '21:00'], [['16:00'], null], [[], []]] as [$starts, $ends]) {
            self::assertSame([], jukeboxSchedulesFromForm($starts, $ends));
        }
    }

    public function testMalformedAndIncompleteRowsAreSkippedWithoutAddingDefaults(): void
    {
        self::assertSame([
            ['start' => '09:00', 'end' => '12:00'],
        ], jukeboxSchedulesFromForm(
            ['bad', ['16:00'], '16:00', '09:00', '22:00', '24:00'],
            ['21:00', '21:00', ['21:00'], '12:00', '', '01:00']
        ));
        self::assertSame([], jukeboxSchedulesFromForm(['16:00'], []));
    }

    public function testFormDoesNotReindexUnmatchedStartAndEndValues(): void
    {
        self::assertSame([
            ['start' => '16:00', 'end' => '21:00'],
        ], jukeboxSchedulesFromForm([2 => '16:00', 4 => '22:00'], [2 => '21:00', 3 => '02:00']));
    }

    public function testAdminDisplayFiltersInvalidRowsRatherThanInventingTimes(): void
    {
        self::assertSame([
            ['start' => '16:00', 'end' => '21:00'],
        ], jukeboxValidScheduleRows([null, ['start' => '10:00'], ['start' => '16:00', 'end' => '21:00']]));
        self::assertSame([], jukeboxValidScheduleRows([]));
    }
}
