<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ScheduledQueueTest extends TestCase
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

    private function configure(array $changes = []): void
    {
        $this->sandbox->config(array_replace([
            'enabled' => true,
            'scheduleEnabled' => true,
            'schedules' => [['start' => '16:00', 'end' => '21:00']],
            'queueEnabled' => true,
            'lockoutSeconds' => 0,
            'sequences' => array_map(static fn ($name) => [
                'sequence' => $name, 'title' => $name, 'enabled' => true, 'artwork' => '', 'order' => 0,
            ], ['Song-A', 'Song-B', 'Song-C']),
        ], $changes));
    }

    private function item(string $name): array
    {
        return ['sequence' => $name, 'title' => $name, 'artwork' => ''];
    }

    private function playing(string $filename): array
    {
        $status = $this->sandbox->fixture('fpp-playing');
        $status['current_playlist']['playlist'] = $filename;
        $status['current_sequence'] = $filename;
        return $status;
    }

    private function fppStatus(array $status): array
    {
        return ['path' => '/api/fppd/status', 'body' => $status];
    }

    private function play(string $name): array
    {
        $response = $this->sandbox->request('play', 'POST', ['sequence' => $name]);
        self::assertSame(200, $response['status']);
        self::assertTrue($response['body']['success']);
        return $response['body'];
    }

    private function next(): array
    {
        $response = $this->sandbox->request('queue/next', 'POST');
        self::assertSame(200, $response['status']);
        self::assertTrue($response['body']['success']);
        return $response['body'];
    }

    private function waiting(): array
    {
        $result = $this->sandbox->request('queue')['body'];
        self::assertSame(count($result['queue']), $result['queueLength']);
        return array_column($result['queue'], 'sequence');
    }

    private function assertRequests(array $steps): void
    {
        self::assertSame(array_map(static fn ($step) => ['method' => 'GET', 'path' => $step['path']], $steps),
            $this->sandbox->requests());
    }

    public function testScheduledQueuePlaysInOrderThenDrainsWithoutBackground(): void
    {
        $this->configure();
        $idle = $this->fppStatus($this->sandbox->fixture('fpp-idle'));
        $a = $this->fppStatus($this->playing('Song-A.fseq'));
        $b = $this->fppStatus($this->playing('Song-B.fseq'));
        $c = $this->fppStatus($this->playing('Song-C.fseq'));
        $steps = [
            $idle, ['path' => '/api/playlist/Song-A.fseq/start', 'raw' => ''], $a,
            $a, $a,
            $idle, ['path' => '/api/playlist/Song-B.fseq/start', 'raw' => ''], $b,
            $idle, ['path' => '/api/playlist/Song-C.fseq/start', 'raw' => ''], $c,
        ];
        $this->sandbox->scriptFpp($steps);
        self::assertFalse($this->play('Song-A')['queued'] ?? false);
        self::assertTrue($this->play('Song-B')['queued']);
        self::assertTrue($this->play('Song-C')['queued']);
        self::assertSame(['Song-B', 'Song-C'], $this->waiting());
        self::assertSame('Song-B', $this->next()['sequence']);
        self::assertSame(['Song-C'], $this->waiting());
        self::assertSame('Song-C', $this->next()['sequence']);
        self::assertSame([], $this->waiting());
        self::assertFalse($this->next()['queued']);
        self::assertSame(3, $this->sandbox->request('statistics')['body']['totalPlays']);
        $this->assertRequests($steps);
    }

    public static function backgroundModes(): array
    {
        return [
            'sequence' => ['sequence', 'Background', 'Background.fseq', '/api/playlist/Song-B.fseq/start'],
            'playlist' => ['playlist', 'Background', 'Background', '/api/command/Insert%20Playlist%20Immediate/Song-B.fseq'],
        ];
    }

    /** @dataProvider backgroundModes */
    public function testResumedBackgroundAllowsNextQueuedSongInsideSchedule(string $type, string $configured, string $reported, string $command): void
    {
        $this->configure(['backgroundType' => $type, 'backgroundSequence' => $configured]);
        $this->sandbox->queue([$this->item('Song-B'), $this->item('Song-C')]);
        $background = $this->fppStatus($this->playing($reported));
        $steps = [$background, $background, ['path' => $command, 'raw' => ''],
            $this->fppStatus($this->playing('Song-B.fseq'))];
        $this->sandbox->scriptFpp($steps);
        $result = $this->next();
        self::assertTrue($result['queued']);
        self::assertSame('Song-B', $result['sequence']);
        self::assertSame(['Song-C'], $this->waiting());
        $this->assertRequests($steps);
    }

    public function testActiveGuestSongDoesNotRemoveQueueItem(): void
    {
        $this->configure();
        $this->sandbox->queue([$this->item('Song-B')]);
        $steps = [$this->fppStatus($this->playing('Song-A.fseq'))];
        $this->sandbox->scriptFpp($steps);
        $result = $this->next();
        self::assertFalse($result['queued']);
        self::assertTrue($result['alreadyPlaying']);
        self::assertSame(['Song-B'], $this->waiting());
        $this->assertRequests($steps);
    }

    public function testExactClosingDiscardsWaitingSongsWithoutContactingFpp(): void
    {
        $this->configure();
        $this->sandbox->queue([$this->item('Song-B'), $this->item('Song-C')]);
        $this->sandbox->setClock('2026-12-15T21:00:00+00:00');
        $result = $this->next();
        self::assertFalse($result['queued']);
        self::assertFalse($result['available']);
        self::assertTrue($result['enabled']);
        self::assertFalse($result['scheduled']);
        self::assertSame(0, $result['queueLength']);
        self::assertSame([], $this->waiting());
        self::assertSame(0, $this->sandbox->request('statistics')['body']['totalPlays']);
        self::assertSame([], $this->sandbox->requests());
    }

    public function testScheduleClosesDuringFppStatusCheckBeforeDequeue(): void
    {
        $this->configure();
        $this->sandbox->queue([$this->item('Song-B')]);
        $this->sandbox->setClock('2026-12-15T20:59:59+00:00');
        $steps = [array_merge(
            $this->fppStatus($this->sandbox->fixture('fpp-idle')),
            ['clock' => '2026-12-15T21:00:00+00:00']
        )];
        $this->sandbox->scriptFpp($steps);
        $result = $this->next();
        self::assertFalse($result['available']);
        self::assertSame([], $this->waiting());
        $this->assertRequests($steps);
    }

    public function testManualDisableDiscardsQueueEvenWithinHours(): void
    {
        $this->configure(['enabled' => false]);
        $this->sandbox->queue([$this->item('Song-B')]);
        $result = $this->next();
        self::assertFalse($result['available']);
        self::assertFalse($result['enabled']);
        self::assertTrue($result['scheduled']);
        self::assertSame([], $this->waiting());
        self::assertSame([], $this->sandbox->requests());
    }

    public function testConditionalClearClosesQueueAndCannotClearReopenedWindow(): void
    {
        $this->configure();
        $this->sandbox->queue([$this->item('Song-B')]);
        $this->sandbox->setClock('2026-12-15T21:00:00+00:00');
        $closed = $this->sandbox->request('queue/clear', 'POST', ['onlyIfUnavailable' => true]);
        self::assertSame(200, $closed['status']);
        self::assertTrue($closed['body']['cleared']);
        self::assertSame([], $this->waiting());

        $this->sandbox->setClock('2026-12-16T16:00:00+00:00');
        $this->sandbox->queue([$this->item('Song-C')]);
        $stale = $this->sandbox->request('queue/clear', 'POST', ['onlyIfUnavailable' => true]);
        self::assertTrue($stale['body']['success']);
        self::assertTrue($stale['body']['available']);
        self::assertFalse($stale['body']['cleared']);
        self::assertSame(['Song-C'], $this->waiting());
        self::assertSame([], $this->sandbox->requests());
    }

    public function testAdminClearRemainsUnconditionalInsideSchedule(): void
    {
        $this->configure();
        $this->sandbox->queue([$this->item('Song-B')]);
        self::assertTrue($this->sandbox->request('queue/clear', 'POST')['body']['success']);
        self::assertSame([], $this->waiting());
        self::assertSame([], $this->sandbox->requests());
    }

    public function testOvernightQueueCanAdvanceAfterMidnightAndStopsAtClosing(): void
    {
        $this->configure(['schedules' => [['start' => '22:00', 'end' => '02:00']]]);
        $this->sandbox->queue([$this->item('Song-B'), $this->item('Song-C')]);
        $this->sandbox->setClock('2026-12-16T00:01:00+00:00');
        $steps = [$this->fppStatus($this->sandbox->fixture('fpp-idle')),
            ['path' => '/api/playlist/Song-B.fseq/start', 'raw' => ''],
            $this->fppStatus($this->playing('Song-B.fseq'))];
        $this->sandbox->scriptFpp($steps);
        self::assertSame('Song-B', $this->next()['sequence']);
        $this->sandbox->setClock('2026-12-16T02:00:00+00:00');
        self::assertFalse($this->next()['available']);
        self::assertSame([], $this->waiting());
        $this->assertRequests($steps);
    }
}
