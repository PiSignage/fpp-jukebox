<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class PlaybackConcurrencyTest extends TestCase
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

    private function config(array $changes = []): array
    {
        return array_replace([
            'enabled' => true, 'queueEnabled' => true, 'queueLimit' => 3,
            'lockoutSeconds' => 30, 'allowDuplicateQueueSongs' => false,
            'sequences' => array_map(fn ($name) => array_merge($this->item($name), [
                'enabled' => true, 'order' => 0,
            ]), ['Song A', 'Song B', 'Song C']),
        ], $changes);
    }

    private function configure(array $changes = []): void
    {
        $this->sandbox->config($this->config($changes));
    }

    private function active(string $file = 'Song A.fseq'): array
    {
        $status = $this->sandbox->fixture('fpp-playing');
        $status['current_playlist']['playlist'] = $file;
        $status['current_sequence'] = $file;
        return ['path' => '/api/fppd/status', 'body' => $status];
    }

    private function idle(): array
    {
        return ['path' => '/api/fppd/status', 'body' => $this->sandbox->fixture('fpp-idle')];
    }

    private function command(string $letter, int $code = 200): array
    {
        return ['path' => '/api/playlist/Song%20' . $letter . '.fseq/start', 'status' => $code, 'raw' => ''];
    }

    private function assertResponse(array $response, int $code = 200): array
    {
        self::assertSame($code, $response['status']);
        self::assertSame($code === 200, $response['body']['success']);
        return $response['body'];
    }

    private function assertBusy(array $response): void
    {
        $data = $this->assertResponse($response, 503);
        self::assertStringContainsString('busy', strtolower($data['message']));
    }

    private function assertRequests(array $steps): void
    {
        self::assertSame(array_map(static fn ($step) => ['method' => 'GET', 'path' => $step['path']], $steps),
            $this->sandbox->requests());
    }

    private function queueNames(bool $second = false): array
    {
        $result = $second ? $this->sandbox->secondRequest('queue') : $this->sandbox->request('queue');
        return array_column($this->assertResponse($result)['queue'], 'sequence');
    }

    private function total(bool $second = false): int
    {
        $result = $second ? $this->sandbox->secondRequest('statistics') : $this->sandbox->request('statistics');
        return $this->assertResponse($result)['totalPlays'];
    }

    public function testOverlappingDirectSelectionsStartOnlyOneAndEnforceSharedLockout(): void
    {
        $this->configure(['queueEnabled' => false]);
        $steps = [$this->command('A'), $this->active()];
        $this->sandbox->scriptFpp($steps);
        $overlap = $this->sandbox->overlap('play', ['sequence' => 'Song A'], function (ApiSandbox $sandbox): void {
            $this->assertBusy($sandbox->secondRequest('play', 'POST', ['sequence' => 'Song B']));
            $this->assertBusy($sandbox->secondRequest('play', 'POST', ['sequence' => 'Song A']));
            self::assertSame(0, $this->total(true));
        });
        $this->assertResponse($overlap['first']);
        $this->assertRequests($steps);
        self::assertSame(1, $this->total());

        // The lock is released, but the other tablet must respect the shared lockout.
        $this->sandbox->scriptFpp([]);
        $locked = $this->assertResponse($this->sandbox->secondRequest('play', 'POST', ['sequence' => 'Song B']), 400);
        self::assertStringContainsString('Please wait', $locked['message']);
        $this->assertRequests([]);
        $this->sandbox->setClock('2026-12-15T18:00:30+00:00');
        $steps = [$this->command('B'), $this->active('Song B.fseq')];
        $this->sandbox->scriptFpp($steps);
        $this->assertResponse($this->sandbox->secondRequest('play', 'POST', ['sequence' => 'Song B']));
        $this->assertRequests($steps);
        self::assertSame(2, $this->total());
    }

    public function testOverlappingDuplicateQueueRequestsCannotCreateDuplicate(): void
    {
        $this->configure();
        $steps = [$this->active()];
        $this->sandbox->scriptFpp($steps);
        $overlap = $this->sandbox->overlap('play', ['sequence' => 'Song B'], function (ApiSandbox $sandbox): void {
            $this->assertBusy($sandbox->secondRequest('play', 'POST', ['sequence' => 'Song B']));
            self::assertSame([], $this->queueNames(true));
        });
        self::assertTrue($this->assertResponse($overlap['first'])['queued']);
        $this->assertRequests($steps);
        $this->sandbox->scriptFpp($steps);
        $error = $this->assertResponse($this->sandbox->secondRequest('play', 'POST', ['sequence' => 'Song B']), 400);
        self::assertStringContainsString('already in the queue', $error['message']);
        self::assertSame(['Song B'], $this->queueNames());
    }

    public function testOverlappingSelectionsCannotExceedLastQueueSlot(): void
    {
        $this->configure(['queueLimit' => 2]);
        $this->sandbox->queue([$this->item('Song A')]);
        $steps = [$this->active()];
        $this->sandbox->scriptFpp($steps);
        $overlap = $this->sandbox->overlap('play', ['sequence' => 'Song B'], function (ApiSandbox $sandbox): void {
            $this->assertBusy($sandbox->secondRequest('play', 'POST', ['sequence' => 'Song C']));
            self::assertSame(['Song A'], $this->queueNames(true));
        });
        self::assertSame(2, $this->assertResponse($overlap['first'])['position']);
        $this->assertRequests($steps);
        $this->sandbox->scriptFpp($steps);
        $error = $this->assertResponse($this->sandbox->secondRequest('play', 'POST', ['sequence' => 'Song C']), 400);
        self::assertStringContainsString('queue is full', $error['message']);
        self::assertSame(['Song A', 'Song B'], $this->queueNames());
    }

    public function testOverlappingQueueNextStartsExactlyOneHeadAndRecordsOnePlay(): void
    {
        $this->configure();
        $this->sandbox->queue([$this->item('Song A'), $this->item('Song B')]);
        $steps = [$this->idle(), $this->command('A'), $this->active()];
        $this->sandbox->scriptFpp($steps);
        $overlap = $this->sandbox->overlap('queue/next', null, function (ApiSandbox $sandbox): void {
            $this->assertBusy($sandbox->secondRequest('queue/next', 'POST'));
        });
        self::assertSame('Song A', $this->assertResponse($overlap['first'])['sequence']);
        $this->assertRequests($steps);
        self::assertSame(['Song B'], $this->queueNames());
        self::assertSame(1, $this->total());
        $this->sandbox->scriptFpp([$this->active()]);
        $next = $this->assertResponse($this->sandbox->secondRequest('queue/next', 'POST'));
        self::assertTrue($next['alreadyPlaying']);
        self::assertSame(['Song B'], $this->queueNames());
        self::assertSame(1, $this->total());
    }

    public function testAdminMutationsAndStatisticsResetCannotRaceQueueAdvance(): void
    {
        $this->configure();
        $this->sandbox->queue([$this->item('Song A'), $this->item('Song B')]);
        $steps = [$this->idle(), $this->command('A'), $this->active()];
        $this->sandbox->scriptFpp($steps);
        $overlap = $this->sandbox->overlap('queue/next', null, function (ApiSandbox $sandbox): void {
            $this->assertBusy($sandbox->secondRequest('queue/remove', 'POST', ['index' => 0]));
            $this->assertBusy($sandbox->secondRequest('queue/clear', 'POST'));
            $this->assertBusy($sandbox->secondRequest('statistics/reset', 'POST'));
            $this->assertBusy($sandbox->secondRequest('admin/save', 'POST', $this->config(['queueEnabled' => false])));
            self::assertSame(['Song A', 'Song B'], $this->queueNames(true));
            self::assertSame(0, $this->total(true));
        });
        $this->assertResponse($overlap['first']);
        $this->assertRequests($steps);
        self::assertSame(['Song B'], $this->queueNames());
        self::assertSame(1, $this->total());
        $this->assertResponse($this->sandbox->secondRequest('queue/remove', 'POST', ['index' => 0]));
        self::assertSame([], $this->queueNames());
        $this->assertResponse($this->sandbox->secondRequest('statistics/reset', 'POST'));
        self::assertSame(0, $this->total());
    }

    public function testRejectedStartReleasesLockAndDoesNotLeaveSharedLockout(): void
    {
        $this->configure(['queueEnabled' => false]);
        $steps = [$this->command('A', 500)];
        $this->sandbox->scriptFpp($steps);
        $overlap = $this->sandbox->overlap('play', ['sequence' => 'Song A'], function (ApiSandbox $sandbox): void {
            $this->assertBusy($sandbox->secondRequest('play', 'POST', ['sequence' => 'Song B']));
        });
        $this->assertResponse($overlap['first'], 400);
        $this->assertRequests($steps);
        self::assertSame(0, $this->total());
        $steps = [$this->command('B'), $this->active('Song B.fseq')];
        $this->sandbox->scriptFpp($steps);
        $this->assertResponse($this->sandbox->secondRequest('play', 'POST', ['sequence' => 'Song B']));
        $this->assertRequests($steps);
        self::assertSame(1, $this->total());
    }

    public function testVerificationFailureRestoresQueueAndReleasesLockForNextTablet(): void
    {
        $this->configure();
        $this->sandbox->queue([$this->item('Song A'), $this->item('Song B')]);
        $steps = array_merge([$this->idle(), $this->command('A')], array_fill(0, 12, $this->idle()));
        $this->sandbox->scriptFpp($steps);
        $overlap = $this->sandbox->overlap('queue/next', null, function (ApiSandbox $sandbox): void {
            $this->assertBusy($sandbox->secondRequest('queue/next', 'POST'));
        });
        $this->assertResponse($overlap['first'], 400);
        $this->assertRequests($steps);
        self::assertSame(['Song A', 'Song B'], $this->queueNames());
        self::assertSame(0, $this->total());
        $steps = [$this->idle(), $this->command('A'), $this->active()];
        $this->sandbox->scriptFpp($steps);
        $this->assertResponse($this->sandbox->secondRequest('queue/next', 'POST'));
        $this->assertRequests($steps);
        self::assertSame(['Song B'], $this->queueNames());
        self::assertSame(1, $this->total());
    }

    public function testScheduleClosesDuringOverlappingQueueRequests(): void
    {
        $this->configure(['scheduleEnabled' => true, 'schedules' => [['start' => '17:00', 'end' => '18:01']]]);
        $this->sandbox->queue([$this->item('Song A')]);
        $steps = [$this->idle()];
        $this->sandbox->scriptFpp($steps);
        $overlap = $this->sandbox->overlap('queue/next', null, function (ApiSandbox $sandbox): void {
            $sandbox->setClock('2026-12-15T18:01:00+00:00');
            $this->assertBusy($sandbox->secondRequest('queue/next', 'POST'));
        });
        self::assertFalse($this->assertResponse($overlap['first'])['available']);
        $this->assertRequests($steps);
        self::assertSame([], $this->queueNames());
        self::assertSame(0, $this->total());
    }

    public function testDisablingQueueInAdminClearsWaitingItemsWithoutAnyFppCommand(): void
    {
        $this->configure();
        $this->sandbox->queue([$this->item('Song B'), $this->item('Song C')]);
        $this->sandbox->scriptFpp([]);
        $this->assertResponse($this->sandbox->request('admin/save', 'POST', $this->config(['queueEnabled' => false])));
        self::assertSame([], $this->queueNames());
        self::assertFalse($this->assertResponse($this->sandbox->request('config'))['config']['queueEnabled']);
        $next = $this->assertResponse($this->sandbox->secondRequest('queue/next', 'POST'));
        self::assertFalse($next['queued']);
        self::assertSame(0, $next['queueLength']);
        $this->assertResponse($this->sandbox->request('admin/save', 'POST', $this->config()));
        self::assertSame([], $this->queueNames());
        $this->assertRequests([]);
    }

    public function testReenablingLegacyDisabledQueueDiscardsOldEntries(): void
    {
        $this->configure(['queueEnabled' => false]);
        $this->sandbox->queue([$this->item('Song A')]);
        $this->sandbox->scriptFpp([]);
        $this->assertResponse($this->sandbox->request('admin/save', 'POST', $this->config()));
        self::assertSame([], $this->queueNames());
        $this->assertRequests([]);
    }

    public function testFailedClearLeavesQueueDisabledAndBlocksReenableUntilRecovered(): void
    {
        $this->configure();
        $this->sandbox->queue([$this->item('Song B')]);
        $this->sandbox->scriptFpp([]);
        $this->sandbox->failQueueRename(true);
        $this->assertResponse($this->sandbox->request('admin/save', 'POST', $this->config(['queueEnabled' => false])), 400);
        self::assertFalse($this->assertResponse($this->sandbox->request('config'))['config']['queueEnabled']);
        $this->assertResponse($this->sandbox->request('admin/save', 'POST', $this->config()), 400);
        self::assertFalse($this->assertResponse($this->sandbox->request('config'))['config']['queueEnabled']);
        self::assertSame(['Song B'], $this->queueNames());
        $this->sandbox->failQueueRename(false);
        $this->assertResponse($this->sandbox->request('admin/save', 'POST', $this->config()));
        self::assertSame([], $this->queueNames());
        $this->assertRequests([]);
    }

    public function testSavingEnabledQueueSettingsDoesNotClearWaitingItems(): void
    {
        $this->configure();
        $this->sandbox->queue([$this->item('Song B')]);
        $this->sandbox->scriptFpp([]);
        $this->assertResponse($this->sandbox->request('admin/save', 'POST', $this->config(['queueLimit' => 4])));
        self::assertSame(['Song B'], $this->queueNames());
        $this->assertRequests([]);
    }

    public function testBothTabletStatusResponsesReflectQueueSettingsWithoutStoppingPlayback(): void
    {
        $this->configure();
        $this->sandbox->queue([$this->item('Song B')]);
        $steps = array_fill(0, 6, $this->active());
        $this->sandbox->scriptFpp($steps);

        $checkBoth = function (bool $queueEnabled): void {
            foreach ([
                $this->sandbox->request('status'),
                $this->sandbox->secondRequest('status'),
            ] as $response) {
                $data = $this->assertResponse($response);
                self::assertSame($queueEnabled, $data['queueEnabled']);
                self::assertTrue($data['playing']);
                self::assertSame('Song A.fseq', $data['contentFilename']);
            }
        };

        $checkBoth(true);
        $this->assertResponse($this->sandbox->request('admin/save', 'POST',
            $this->config(['queueEnabled' => false])));
        $checkBoth(false);
        self::assertSame([], $this->queueNames(true));
        $this->assertResponse($this->sandbox->request('admin/save', 'POST', $this->config()));
        $checkBoth(true);
        self::assertSame([], $this->queueNames(true));
        $this->assertRequests($steps);
    }

}
