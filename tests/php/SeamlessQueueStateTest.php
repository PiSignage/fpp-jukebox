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
            ? $this->sandbox->secondRequest('queue/advance', 'POST')
            : $this->sandbox->request('queue/advance', 'POST');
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

    public function testLinkedRequestSurvivesHandoffAndCancellation(): void
    {
        $this->sandbox->queue([
            array_merge($this->queueItem('Song B'), ['requestId' => 'request-b']),
            array_merge($this->queueItem('Song C'), ['requestId' => 'request-c']),
        ]);
        $this->submitPending();
        $this->sandbox->scriptFpp([$this->playingStep('Song B', 20)]);
        $this->assertTick('started');
        $removed = $this->sandbox->request('queue/remove', 'POST', ['index' => 0, 'expectedSequence' => 'Song C']);
        self::assertSame(200, $removed['status']);
        $activity = $this->sandbox->request('statistics/activity')['body'];
        self::assertSame(['cancelled', 'started'], array_column($activity['activity'], 'kind'));
        self::assertSame(['request-c', 'request-b'], array_column($activity['activity'], 'requestId'));
        $filtered = $this->sandbox->request('statistics/activity?kind=cancelled&sequence=Song%20C');
        self::assertSame(200, $filtered['status']);
        self::assertCount(1, $filtered['body']['activity']);
        self::assertSame(1, (int)$filtered['body']['eventCounts']['cancelled']);
    }

    public function testTwoWorkersReserveOnlyOneItemAndCountOnlyConfirmedPlayback(): void
    {
        $steps = [$this->playingStep(), $this->insertStep()];
        $this->sandbox->scriptFpp($steps);
        $overlap = $this->sandbox->overlap('queue/advance', null,
            function (ApiSandbox $sandbox): array {
                $busy = $sandbox->secondRequest('queue/advance', 'POST');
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

    public function testProductionRoutePerformsNoCommandWhenIneligible(): void
    {
        $steps = [$this->playingStep('Song A', 20)];
        $this->sandbox->scriptFpp($steps);
        $this->assertTick('ineligible');
        $this->assertFppRequests($steps);
    }

    private function saveSettingsChanges(array $changes): array
    {
        $config = $this->sandbox->request('config')['body']['config'];
        return $this->sandbox->request('admin/save', 'POST', array_replace($config, $changes));
    }

    public function testAdminClearKeepsCommittedInsertionAndBlocksOrdinaryQueueNext(): void
    {
        $this->submitPending();
        $this->sandbox->scriptFpp([]);
        $queue = $this->sandbox->request('queue')['body'];
        self::assertTrue($queue['pendingInsertion']);
        self::assertTrue($queue['queue'][0]['committed']);
        self::assertArrayNotHasKey('advanceToken', $queue['queue'][0]);
        self::assertArrayNotHasKey('committed', $queue['queue'][1]);

        $clear = $this->sandbox->request('queue/clear', 'POST');
        self::assertSame(200, $clear['status']);
        self::assertTrue($clear['body']['pendingInsertion']);
        self::assertSame('Song B', $clear['body']['pendingSequence']);
        self::assertSame([], $this->queueEntries());

        $next = $this->sandbox->secondRequest('queue/next', 'POST');
        self::assertSame(200, $next['status']);
        self::assertTrue($next['body']['pendingInsertion']);
        self::assertFalse($next['body']['queued']);
        $this->assertFppRequests([]);

        $steps = [$this->playingStep('Song B', 30)];
        $this->sandbox->scriptFpp($steps);
        $this->assertTick('started', true);
        self::assertSame(1, $this->playCount());
        self::assertSame([], $this->queueEntries());
        self::assertArrayNotHasKey('pendingInsertion', $this->sandbox->request('queue')['body']);
        $this->assertFppRequests($steps);
    }

    public function testCannotRemoveCommittedItemButMayRemoveLaterSong(): void
    {
        $this->submitPending();
        $this->sandbox->scriptFpp([]);
        $blocked = $this->sandbox->request('queue/remove', 'POST', ['index' => 0, 'expectedSequence' => 'Song B']);
        self::assertSame(409, $blocked['status']);
        $removed = $this->sandbox->request('queue/remove', 'POST', ['index' => 1, 'expectedSequence' => 'Song C']);
        self::assertSame(200, $removed['status']);
        self::assertSame(['Song B'], array_column($this->queueEntries(), 'sequence'));
        $this->assertFppRequests([]);
    }

    public function testNewSelectionCannotJumpCommittedInsertionEvenAfterClear(): void
    {
        $this->submitPending();
        $this->sandbox->scriptFpp([]);
        $this->sandbox->request('queue/clear', 'POST');
        $selected = $this->sandbox->secondRequest('play', 'POST', ['sequence' => 'Song C']);
        self::assertSame(200, $selected['status']);
        self::assertTrue($selected['body']['queued']);
        self::assertFalse($selected['body']['startQueue']);
        self::assertSame(['Song C'], array_column($this->queueEntries(), 'sequence'));
        $this->assertFppRequests([]);

        $steps = [$this->playingStep('Song B', 30)];
        $this->sandbox->scriptFpp($steps);
        $this->assertTick('started');
        self::assertSame(['Song C'], array_column($this->queueEntries(), 'sequence'));
        $this->assertFppRequests($steps);
    }

    public function testDisablingQueuePreservesPendingAndBlocksImmediateReplacement(): void
    {
        $this->submitPending();
        $this->sandbox->scriptFpp([]);
        $saved = $this->saveSettingsChanges(['queueEnabled' => false]);
        self::assertSame(200, $saved['status']);
        self::assertTrue($saved['body']['pendingInsertion']);
        self::assertSame([], $this->queueEntries());
        self::assertSame(409, $this->sandbox->request('play', 'POST', ['sequence' => 'Song C'])['status']);
        $this->assertFppRequests([]);

        $steps = [$this->playingStep('Song B', 30)];
        $this->sandbox->scriptFpp($steps);
        $this->assertTick('started', true);
        self::assertSame(1, $this->playCount());
        $this->assertFppRequests($steps);
    }

    public function testDisablingJukeboxClearsWaitingItemsButKeepsPending(): void
    {
        $this->submitPending();
        $this->sandbox->scriptFpp([]);
        $saved = $this->saveSettingsChanges(['enabled' => false]);
        self::assertSame(200, $saved['status']);
        self::assertTrue($saved['body']['pendingInsertion']);
        self::assertSame([], $this->queueEntries());
        $next = $this->sandbox->request('queue/next', 'POST');
        self::assertFalse($next['body']['available']);
        self::assertTrue($next['body']['pendingInsertion']);
        $this->assertFppRequests([]);

        $steps = [$this->playingStep('Song B', 30)];
        $this->sandbox->scriptFpp($steps);
        $this->assertTick('started');
        self::assertSame(1, $this->playCount());
        $this->assertFppRequests($steps);
    }

    public function testScheduleCloseClearsWaitingEvenDuringFppStatusFailure(): void
    {
        $this->saveSettingsChanges(['scheduleEnabled' => true, 'schedules' => [
            ['start' => '18:00', 'end' => '18:01']
        ]]);
        $this->submitPending();
        $this->sandbox->setClock('2026-12-15T18:01:00+00:00');
        $steps = [['path' => '/api/fppd/status', 'status' => 503, 'raw' => ''],
            $this->playingStep('Song B', 30)];
        $this->sandbox->scriptFpp($steps);
        self::assertSame(503, $this->tick()['status']);
        self::assertSame([], $this->queueEntries());
        self::assertTrue($this->sandbox->request('queue')['body']['pendingInsertion']);
        $this->assertTick('started', true);
        self::assertSame(1, $this->playCount());
        $this->assertFppRequests($steps);
    }

    public function testDoesNotCommitIfEstimatedStartIsAtScheduleEnd(): void
    {
        $this->saveSettingsChanges(['scheduleEnabled' => true, 'schedules' => [
            ['start' => '18:00', 'end' => '18:01']
        ]]);
        $this->sandbox->setClock('2026-12-15T18:00:57+00:00');
        $steps = [$this->playingStep()];
        $this->sandbox->scriptFpp($steps);
        $this->assertTick('ineligible');
        $this->assertFppRequests($steps);
        self::assertSame(['Song B', 'Song C'], array_column($this->queueEntries(), 'sequence'));
        self::assertArrayNotHasKey('pendingInsertion', $this->sandbox->request('queue')['body']);
    }

    public function testCanCommitWhenEstimatedStartIsBeforeScheduleEnd(): void
    {
        $this->saveSettingsChanges(['scheduleEnabled' => true, 'schedules' => [
            ['start' => '18:00', 'end' => '18:01']
        ]]);
        $this->sandbox->setClock('2026-12-15T18:00:56+00:00');
        $this->submitPending();
    }

    public function testOvernightScheduleBoundaryPreventsCommit(): void
    {
        $this->sandbox->setClock('2026-12-16T01:59:57+00:00');
        $this->saveSettingsChanges(['scheduleEnabled' => true, 'schedules' => [
            ['start' => '22:00', 'end' => '02:00']
        ]]);
        $steps = [$this->playingStep()];
        $this->sandbox->scriptFpp($steps);
        $this->assertTick('ineligible');
        $this->assertFppRequests($steps);
    }

    public function testStatisticsResetCannotResurrectPreviouslyCountedHandoff(): void
    {
        $this->submitPending();
        $this->sandbox->failAdvanceClear(true);
        $steps = [$this->playingStep('Song B', 20)];
        $this->sandbox->scriptFpp($steps);
        self::assertSame(400, $this->tick()['status']);
        self::assertSame(1, $this->playCount());
        self::assertSame(200, $this->sandbox->request('statistics/reset', 'POST')['status']);
        self::assertSame(0, $this->playCount());
        $this->sandbox->failAdvanceClear(false);
        $this->assertTick('started', true);
        self::assertSame(0, $this->playCount());
        $this->assertFppRequests($steps);
    }

    public function testPendingUsesOriginalBackgroundAndContentAfterSettingsChange(): void
    {
        $this->submitPending();
        $this->sandbox->scriptFpp([]);
        self::assertSame(200, $this->saveSettingsChanges([
            'backgroundSequence' => 'Different Background', 'contentType' => 'video'
        ])['status']);
        self::assertSame([], $this->queueEntries());
        $next = $this->sandbox->request('queue/next', 'POST');
        self::assertTrue($next['body']['pendingInsertion']);
        $this->assertFppRequests([]);
        $steps = [$this->playingStep('Song B', 30)];
        $this->sandbox->scriptFpp($steps);
        $this->assertTick('started', true);
        self::assertSame(1, $this->playCount());
        $this->assertFppRequests($steps);
    }

    public function testCorruptJournalBlocksPlaybackButAdminCanClearWaitingQueue(): void
    {
        $this->sandbox->rawAdvanceState('{');
        $this->sandbox->scriptFpp([]);
        self::assertSame(400, $this->sandbox->request('play', 'POST', ['sequence' => 'Song C'])['status']);
        self::assertSame(400, $this->sandbox->request('queue/next', 'POST')['status']);
        $clear = $this->sandbox->request('queue/clear', 'POST');
        self::assertSame(200, $clear['status']);
        self::assertTrue($clear['body']['pendingInsertionUnknown']);
        self::assertSame([], $this->queueEntries());
        $this->assertFppRequests([]);
    }

    public function testReenableAfterFailedUnavailableClearCannotReviveWaitingItems(): void
    {
        $this->submitPending();
        $this->sandbox->scriptFpp([]);
        $this->sandbox->failQueueRename(true);
        self::assertSame(400, $this->saveSettingsChanges(['enabled' => false])['status']);
        self::assertSame(400, $this->saveSettingsChanges(['enabled' => true])['status']);
        self::assertFalse($this->sandbox->request('config')['body']['config']['enabled']);

        $this->sandbox->failQueueRename(false);
        self::assertSame(200, $this->saveSettingsChanges(['enabled' => true])['status']);
        self::assertSame([], $this->queueEntries());
        self::assertTrue($this->sandbox->request('queue')['body']['pendingInsertion']);
        $this->assertFppRequests([]);
    }

    public function testStatusAdvertisesEligibleAdvanceWithoutMutatingQueueOrSendingCommand(): void
    {
        $steps = [$this->playingStep('Song A', 10), $this->playingStep()];
        $this->sandbox->scriptFpp($steps);
        $early = $this->sandbox->request('status')['body'];
        self::assertFalse($early['advanceRequired']);
        $eligible = $this->sandbox->request('status')['body'];
        self::assertTrue($eligible['advanceRequired']);
        self::assertFalse($eligible['pendingInsertion']);
        self::assertSame([$this->queueItem('Song B'), $this->queueItem('Song C')], $this->queueEntries());
        self::assertSame(0, $this->playCount());
        $this->assertFppRequests($steps);
    }

    public function testStatusAdvertisesPendingEvenAfterDisablingQueue(): void
    {
        $this->submitPending();
        $this->saveSettingsChanges(['queueEnabled' => false]);
        $steps = [$this->playingStep('Song B', 30)];
        $this->sandbox->scriptFpp($steps);
        $status = $this->sandbox->request('status')['body'];
        self::assertFalse($status['queueEnabled']);
        self::assertTrue($status['advanceRequired']);
        self::assertTrue($status['pendingInsertion']);
        $this->assertFppRequests($steps);
    }

    public function testStatusDoesNotAdvertiseSameSongOrEmptyQueue(): void
    {
        $this->sandbox->queue([$this->queueItem('Song A')]);
        $steps = [$this->playingStep(), $this->playingStep()];
        $this->sandbox->scriptFpp($steps);
        self::assertFalse($this->sandbox->request('status')['body']['advanceRequired']);
        $this->sandbox->queue([]);
        self::assertFalse($this->sandbox->request('status')['body']['advanceRequired']);
        $this->assertFppRequests($steps);
    }

    public function testProductionHandoffReturnsConfirmedSelectionMetadata(): void
    {
        $this->sandbox->queue([['sequence' => 'Song B', 'title' => 'Guest Song B', 'artwork' => 'images/B Cover.png']]);
        $steps = [$this->playingStep(), $this->insertStep(), $this->playingStep('Song B', 25)];
        $this->sandbox->scriptFpp($steps);
        $this->assertTick('pending');
        $confirmed = $this->assertTick('started', true);
        self::assertSame('Song B', $confirmed['sequence']);
        self::assertSame('Guest Song B', $confirmed['title']);
        self::assertSame('/api/file/images/B%20Cover.png', $confirmed['artwork']);
        self::assertSame(0, $confirmed['queueLength']);
        $this->assertFppRequests($steps);
    }
    public function testDetailedStatisticsCountConfirmedHandoffOnce(): void
    {
        $this->submitPending();
        $this->sandbox->scriptFpp([$this->playingStep('Song B', 20)]);
        $this->assertTick('started');
        $stats = $this->sandbox->request('statistics')['body'];
        self::assertSame(1, $stats['totalPlays']);
        self::assertCount(1, $stats['recentPlays']);
        self::assertSame('Song B', $stats['recentPlays'][0]['sequence']);
        self::assertNull($stats['recentPlays'][0]['waitSeconds']);
        $details = array_values($stats['dailyDetails']);
        self::assertSame(1, array_sum($details[0]['hours']));
        self::assertIsInt($stats['detailSince']);
        $this->sandbox->request('statistics/reset', 'POST');
        $reset = $this->sandbox->request('statistics')['body'];
        self::assertSame(0, $reset['totalPlays']);
        self::assertSame([], $reset['recentPlays']);
        self::assertSame([], $reset['dailyDetails']);
        self::assertNull($reset['detailSince']);
    }
}
