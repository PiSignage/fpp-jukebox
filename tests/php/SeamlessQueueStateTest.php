<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class SeamlessQueueStateTest extends TestCase
{
    private ?ApiSandbox $sandbox = null;

    protected function setUp(): void
    {
        $this->sandbox = new ApiSandbox();
        $this->sandbox->config([
            'enabled' => true, 'queueEnabled' => true, 'scheduleEnabled' => false,
            'backgroundType' => 'playlist', 'backgroundSequence' => 'Background',
            'contentType' => 'sequence',
            'sequences' => array_map(static fn ($name) => [
                'sequence' => $name, 'title' => $name, 'enabled' => true,
                'artwork' => '', 'order' => 0
            ], ['Song A', 'Song B', 'Song C']),
        ]);
        $this->sandbox->queue([$this->queueItem('Song B'), $this->queueItem('Song C')]);
    }

    protected function tearDown(): void
    {
        $this->sandbox?->close();
    }

    private function queueItem(string $name): array
    {
        return ['sequence' => $name, 'title' => $name, 'artwork' => ''];
    }

    private function playingStep(string $name = 'Song A', int $remaining = 2): array
    {
        return ['path' => '/api/fppd/status', 'body' => [
            'status_name' => 'playing', 'seconds_remaining' => (string) $remaining,
            'current_playlist' => ['playlist' => $name . '.fseq', 'generated' => true],
            'current_sequence' => $name . '.fseq',
        ]];
    }

    private function backgroundStep(): array
    {
        return ['path' => '/api/fppd/status', 'body' => [
            'status_name' => 'playing', 'current_playlist' => ['playlist' => 'Background',
                'generated' => false], 'seconds_remaining' => '30',
        ]];
    }

    private function insertStep(int $code = 200): array
    {
        return ['path' => '/api/command/Insert%20Playlist%20After%20Current/Song%20B.fseq',
            'status' => $code, 'raw' => ''];
    }

    private function tick(bool $second = false): array
    {
        return $second
            ? $this->sandbox->secondRequest('queue/advance-test', 'POST')
            : $this->sandbox->request('queue/advance-test', 'POST');
    }

    private function assertTick(string $expected, bool $second = false): array
    {
        $response = $this->tick($second);
        self::assertSame(200, $response['status']);
        self::assertTrue($response['body']['success']);
        self::assertSame($expected, $response['body']['advanceState']);
        return $response['body'];
    }

    private function queueEntries(): array
    {
        return $this->sandbox->request('queue')['body']['queue'];
    }

    private function playCount(): int
    {
        return $this->sandbox->request('statistics')['body']['totalPlays'];
    }

    private function assertFppRequests(array $steps): void
    {
        self::assertSame(array_map(static fn ($step) => ['method' => 'GET', 'path' => $step['path']], $steps),
            $this->sandbox->requests());
    }

    private function submitPending(int $code = 200): void
    {
        $steps = [$this->playingStep(), $this->insertStep($code)];
        $this->sandbox->scriptFpp($steps);
        $result = $this->assertTick('pending');
        self::assertSame($code === 200, $result['accepted']);
        $this->assertFppRequests($steps);
        self::assertSame(0, $this->playCount());
        self::assertSame(['Song B', 'Song C'], array_column($this->queueEntries(), 'sequence'));
    }

    public function testTwoWorkersReserveOnlyOneItemAndCountOnlyConfirmedPlayback(): void
    {
        $steps = [$this->playingStep(), $this->insertStep()];
        $this->sandbox->scriptFpp($steps);
        $overlap = $this->sandbox->overlap('queue/advance-test', null,
            function (ApiSandbox $sandbox): array {
                $busy = $sandbox->secondRequest('queue/advance-test', 'POST');
                self::assertSame(503, $busy['status']);
                return $busy;
            });
        self::assertSame('pending', $overlap['first']['body']['advanceState']);
        $this->assertFppRequests($steps);
        self::assertSame(0, $this->playCount());
        self::assertSame(['Song B', 'Song C'], array_column($this->queueEntries(), 'sequence'));

        $steps = [$this->playingStep(), $this->playingStep('Song B', 20)];
        $this->sandbox->scriptFpp($steps);
        $this->assertTick('pending', true);
        $this->assertTick('started', true);
        $this->assertFppRequests($steps);
        self::assertSame(['Song C'], array_column($this->queueEntries(), 'sequence'));
        self::assertSame(1, $this->playCount());
    }

    public function testFailedHttpCommandIsNotRepeatedAndCanStillBeConfirmed(): void
    {
        $this->submitPending(500);
        $steps = [$this->playingStep(), $this->playingStep('Song B', 30)];
        $this->sandbox->scriptFpp($steps);
        $this->assertTick('pending', true);
        $this->assertTick('started');
        $this->assertFppRequests($steps);
        self::assertSame(1, $this->playCount());
    }

    public function testUnavailableStatusKeepsReservationWithoutRetry(): void
    {
        $this->submitPending();
        $steps = [['path' => '/api/fppd/status', 'status' => 503, 'raw' => ''],
            $this->playingStep('Song B', 20)];
        $this->sandbox->scriptFpp($steps);
        self::assertSame(503, $this->tick()['status']);
        self::assertSame(0, $this->playCount());
        $this->assertTick('started', true);
        $this->assertFppRequests($steps);
    }

    public function testFallbackReleasesJournalOnlyAfterGracePeriod(): void
    {
        $this->submitPending(500);
        $steps = [$this->backgroundStep(), $this->backgroundStep()];
        $this->sandbox->scriptFpp($steps);
        $this->sandbox->setClock('2026-12-15T18:00:04+00:00');
        $this->assertTick('pending');
        $this->sandbox->setClock('2026-12-15T18:00:08+00:00');
        $this->assertTick('fallback', true);
        $this->assertFppRequests($steps);
        self::assertSame(['Song B', 'Song C'], array_column($this->queueEntries(), 'sequence'));
        self::assertSame(0, $this->playCount());
    }

    public function testConsecutiveIdenticalSongsUseNormalProgression(): void
    {
        $this->sandbox->queue([$this->queueItem('Song A')]);
        $steps = [$this->playingStep()];
        $this->sandbox->scriptFpp($steps);
        $this->assertTick('ineligible');
        $this->assertFppRequests($steps);
        self::assertSame([$this->queueItem('Song A')], $this->queueEntries());
    }

    public function testReservationFailureDoesNotSendCommand(): void
    {
        $this->sandbox->failQueueRename(true);
        $steps = [$this->playingStep()];
        $this->sandbox->scriptFpp($steps);
        self::assertSame(400, $this->tick()['status']);
        $this->assertFppRequests($steps);
        self::assertSame([$this->queueItem('Song B'), $this->queueItem('Song C')], $this->queueEntries());
    }

    public function testConfirmedStateRecoversFromQueueWriteFailure(): void
    {
        $this->submitPending();
        $this->sandbox->failQueueRename(true);
        $steps = [$this->playingStep('Song B', 20)];
        $this->sandbox->scriptFpp($steps);
        self::assertSame(400, $this->tick()['status']);
        self::assertSame(0, $this->playCount());
        $this->sandbox->failQueueRename(false);
        // Confirmation was durable; a status response is no longer needed.
        $this->assertTick('started', true);
        $this->assertFppRequests($steps);
        self::assertSame(1, $this->playCount());
    }

    public function testRetryAfterJournalClearFailureDoesNotCountTwice(): void
    {
        $this->submitPending();
        $this->sandbox->failAdvanceClear(true);
        $steps = [$this->playingStep('Song B', 20)];
        $this->sandbox->scriptFpp($steps);
        self::assertSame(400, $this->tick()['status']);
        self::assertSame(1, $this->playCount());
        $this->sandbox->failAdvanceClear(false);
        $this->assertTick('started', true);
        $this->assertFppRequests($steps);
        self::assertSame(1, $this->playCount());
        self::assertSame(['Song C'], array_column($this->queueEntries(), 'sequence'));
    }

    public function testReservedIdentityDoesNotRemoveLaterDuplicate(): void
    {
        $this->sandbox->queue([$this->queueItem('Song B'), $this->queueItem('Song B')]);
        $this->submitDuplicatePending();
        // Simulate administrative removal of the reserved item.
        $this->sandbox->queue([$this->queueItem('Song B')]);
        $steps = [$this->playingStep('Song B', 20)];
        $this->sandbox->scriptFpp($steps);
        $this->assertTick('started');
        $this->assertFppRequests($steps);
        self::assertSame([$this->queueItem('Song B')], $this->queueEntries());
        self::assertSame(1, $this->playCount());
    }

    private function submitDuplicatePending(): void
    {
        $steps = [$this->playingStep(), $this->insertStep()];
        $this->sandbox->scriptFpp($steps);
        $this->assertTick('pending');
        $this->assertFppRequests($steps);
    }

    public function testMalformedJournalFailsClosed(): void
    {
        foreach (['{', '{}', '{"phase":"pending"}'] as $raw) {
            $this->sandbox->rawAdvanceState($raw);
            $this->sandbox->scriptFpp([]);
            self::assertSame(400, $this->tick()['status']);
            $this->assertFppRequests([]);
        }
    }

    public function testProductionRouteIsNotYetExposed(): void
    {
        self::assertSame(404, $this->sandbox->request('queue/advance', 'POST')['status']);
        $this->assertFppRequests([]);
    }
}
