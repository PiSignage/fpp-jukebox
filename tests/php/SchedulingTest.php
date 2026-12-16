<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class SchedulingTest extends TestCase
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

    public static function windows(): array
    {
        $normal = [['start' => '16:00', 'end' => '21:00']];
        $overnight = [['start' => '22:00', 'end' => '02:00']];
        $multiple = [
            ['start' => '09:00', 'end' => '12:00'],
            ['start' => '16:00', 'end' => '21:00'],
        ];
        $overlap = [
            ['start' => '16:00', 'end' => '18:00'],
            ['start' => '17:00', 'end' => '21:00'],
        ];
        $allDay = [['start' => '12:00', 'end' => '12:00']];
        $malformed = [
            null, 'not a row', 123,
            ['start' => ['16:00'], 'end' => '21:00'],
            ['start' => '16:00', 'end' => ['21:00']],
            ['start' => '16:00'],
            ['start' => '24:00', 'end' => '21:00'],
            ['start' => '16:60', 'end' => '21:00'],
            ['start' => '6:00', 'end' => '21:00'],
            ['start' => false, 'end' => '21:00'],
            ['start' => "16:00\n", 'end' => '21:00'],
        ];

        return [
            'before opening' => [$normal, '2026-12-15T15:59:59+00:00', false],
            'at opening' => [$normal, '2026-12-15T16:00:00+00:00', true],
            'during schedule' => [$normal, '2026-12-15T18:30:00+00:00', true],
            'last second before closing' => [$normal, '2026-12-15T20:59:59+00:00', true],
            'at closing' => [$normal, '2026-12-15T21:00:00+00:00', false],
            'after closing' => [$normal, '2026-12-15T21:01:00+00:00', false],
            'overnight before opening' => [$overnight, '2026-12-15T21:59:00+00:00', false],
            'overnight at opening' => [$overnight, '2026-12-15T22:00:00+00:00', true],
            'overnight just before midnight' => [$overnight, '2026-12-15T23:59:59+00:00', true],
            'overnight exactly midnight' => [$overnight, '2026-12-16T00:00:00+00:00', true],
            'overnight last second' => [$overnight, '2026-12-16T01:59:59+00:00', true],
            'overnight at closing' => [$overnight, '2026-12-16T02:00:00+00:00', false],
            'first schedule' => [$multiple, '2026-12-15T10:00:00+00:00', true],
            'gap between schedules' => [$multiple, '2026-12-15T13:00:00+00:00', false],
            'second schedule' => [$multiple, '2026-12-15T17:00:00+00:00', true],
            'overlapping windows' => [$overlap, '2026-12-15T17:30:00+00:00', true],
            'first overlap closes while second continues' => [$overlap, '2026-12-15T18:00:00+00:00', true],
            'after all overlaps close' => [$overlap, '2026-12-15T21:00:00+00:00', false],
            'all day midnight' => [$allDay, '2026-12-15T00:00:00+00:00', true],
            'all day before equal boundary' => [$allDay, '2026-12-15T11:59:00+00:00', true],
            'all day at equal boundary' => [$allDay, '2026-12-15T12:00:00+00:00', true],
            'all day near midnight' => [$allDay, '2026-12-15T23:59:59+00:00', true],
            'empty schedule' => [[], '2026-12-15T18:00:00+00:00', false],
            'invalid rows alone' => [$malformed, '2026-12-15T18:00:00+00:00', false],
            'invalid row then valid row' => [array_merge($malformed, $normal), '2026-12-15T18:00:00+00:00', true],
            'invalid newline is not a valid start' => [[['start' => "16:00\n", 'end' => '21:00']], '2026-12-15T18:00:00+00:00', false],
            'spring before clock jump' => [[['start' => '01:00', 'end' => '03:00']], '2026-03-29T00:59:59+00:00', false],
            'spring after clock jump' => [[['start' => '01:00', 'end' => '03:00']], '2026-03-29T01:00:00+00:00', true],
            'spring local closing time' => [[['start' => '01:00', 'end' => '03:00']], '2026-03-29T02:00:00+00:00', false],
            'autumn first occurrence' => [[['start' => '01:00', 'end' => '02:00']], '2026-10-25T00:30:00+00:00', true],
            'autumn second occurrence' => [[['start' => '01:00', 'end' => '02:00']], '2026-10-25T01:30:00+00:00', true],
            'autumn local closing time' => [[['start' => '01:00', 'end' => '02:00']], '2026-10-25T02:00:00+00:00', false],
        ];
    }

    /** @dataProvider windows */
    public function testStatusRespectsLocalSchedule(array $schedules, string $instant, bool $expected): void
    {
        $this->sandbox->config(['enabled' => true, 'scheduleEnabled' => true, 'schedules' => $schedules]);
        $this->sandbox->setClock($instant);
        $this->sandbox->scriptFpp([['path' => '/api/fppd/status', 'body' => $this->sandbox->fixture('fpp-idle')]]);
        $status = $this->sandbox->request('status');
        self::assertSame(200, $status['status']);
        self::assertTrue($status['body']['success']);
        self::assertSame($expected, $status['body']['scheduled']);
        self::assertSame($expected, $status['body']['available']);
        self::assertSame([['method' => 'GET', 'path' => '/api/fppd/status']], $this->sandbox->requests());
    }

    public static function enableStates(): array
    {
        return [
            'scheduling disabled and enabled manually' => [true, false, [], true, true],
            'scheduling disabled and disabled manually' => [false, false, [], true, false],
            'within schedule but disabled manually' => [false, true, [['start' => '16:00', 'end' => '21:00']], true, false],
            'outside schedule and disabled manually' => [false, true, [['start' => '08:00', 'end' => '12:00']], false, false],
        ];
    }

    /** @dataProvider enableStates */
    public function testManualEnableAndScheduleCombine(bool $enabled, bool $scheduleEnabled, array $schedules, bool $scheduled, bool $available): void
    {
        $this->sandbox->config(compact('enabled', 'scheduleEnabled', 'schedules'));
        $this->sandbox->scriptFpp([['path' => '/api/fppd/status', 'body' => $this->sandbox->fixture('fpp-playing')]]);
        $status = $this->sandbox->request('status')['body'];
        self::assertSame($enabled, $status['enabled']);
        self::assertSame($scheduled, $status['scheduled']);
        self::assertSame($available, $status['available']);
        self::assertTrue($status['playing'], 'Availability must not change the actual playback state');
        self::assertSame([['method' => 'GET', 'path' => '/api/fppd/status']], $this->sandbox->requests());
    }

    public static function deniedSelections(): array
    {
        return [
            'manual disable' => [false, [['start' => '16:00', 'end' => '21:00']], 'The jukebox is currently disabled.'],
            'outside hours' => [true, [['start' => '08:00', 'end' => '12:00']], 'The jukebox is currently outside its scheduled hours.'],
            'no configured hours' => [true, [], 'The jukebox is currently outside its scheduled hours.'],
        ];
    }

    /** @dataProvider deniedSelections */
    public function testUnavailableSelectionNeverReachesFpp(bool $enabled, array $schedules, string $message): void
    {
        $this->sandbox->config([
            'enabled' => $enabled, 'scheduleEnabled' => true, 'schedules' => $schedules,
            'queueEnabled' => true, 'sequences' => [[
                'sequence' => 'Smoke-Test', 'title' => 'Smoke Test', 'enabled' => true,
                'artwork' => '', 'order' => 0,
            ]],
        ]);
        $result = $this->sandbox->request('play', 'POST', ['sequence' => 'Smoke-Test']);
        self::assertSame(400, $result['status']);
        self::assertFalse($result['body']['success']);
        self::assertSame($message, $result['body']['message']);
        self::assertSame([], $this->sandbox->requests());
        self::assertSame(0, $this->sandbox->request('queue')['body']['queueLength']);
    }
}
