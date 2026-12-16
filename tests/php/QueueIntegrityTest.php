<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class QueueIntegrityTest extends TestCase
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

    private function configuration(array $overrides = []): array
    {
        return array_replace([
            'enabled' => true, 'queueEnabled' => true, 'queueLimit' => 3,
            'allowDuplicateQueueSongs' => false, 'lockoutSeconds' => 0,
            'sequences' => array_map(fn ($name) => array_merge($this->item($name), [
                'enabled' => true, 'order' => 0,
            ]), ['Song A', 'Song B', 'Song C', 'Song D']),
        ], $overrides);
    }

    private function configure(array $overrides = []): void
    {
        $this->sandbox->config($this->configuration($overrides));
    }

    private function active(string $filename = 'Guest.fseq'): array
    {
        $status = $this->sandbox->fixture('fpp-playing');
        $status['current_playlist']['playlist'] = $filename;
        $status['current_sequence'] = $filename;
        return ['path' => '/api/fppd/status', 'body' => $status];
    }

    private function idle(): array
    {
        return ['path' => '/api/fppd/status', 'body' => $this->sandbox->fixture('fpp-idle')];
    }

    private function command(string $letter): array
    {
        return ['path' => '/api/playlist/Song%20' . $letter . '.fseq/start', 'raw' => ''];
    }

    private function call(string $endpoint, array $steps = [], int $httpCode = 200, ?array $body = null): array
    {
        $this->sandbox->scriptFpp($steps);
        $method = in_array($endpoint, ['play', 'queue/next', 'queue/remove', 'queue/clear'], true) ? 'POST' : 'GET';
        $result = $this->sandbox->request($endpoint, $method, $body);
        self::assertSame($httpCode, $result['status']);
        self::assertSame($httpCode === 200, $result['body']['success']);
        self::assertSame(array_map(static fn ($step) => ['method' => 'GET', 'path' => $step['path']], $steps),
            $this->sandbox->requests());
        return $result['body'];
    }

    private function select(string $name, int $httpCode = 200, ?array $steps = null): array
    {
        return $this->call('play', $steps ?? [$this->active()], $httpCode, ['sequence' => $name]);
    }

    private function assertQueue(array $names, ?int $limit = null): void
    {
        $queue = $this->call('queue');
        self::assertSame($names, array_column($queue['queue'], 'sequence'));
        self::assertSame(count($names), $queue['queueLength']);
        if ($limit !== null) {
            self::assertSame($limit, $queue['queueLimit']);
        }
    }

    public function testLimitAndPositionsAndRemovalFreesSpace(): void
    {
        $this->configure(['queueLimit' => 2]);
        $a = $this->select('Song A');
        self::assertSame(1, $a['position']);
        self::assertSame(1, $a['queueLength']);
        self::assertSame(2, $a['queueLimit']);
        self::assertFalse($a['startQueue']);
        self::assertSame(2, $this->select('Song B')['position']);
        $this->select('Song C', 400);
        $this->assertQueue(['Song A', 'Song B'], 2);
        self::assertSame(1, $this->call('queue/remove', [], 200, ['index' => 0])['queueLength']);
        self::assertSame(2, $this->select('Song C')['position']);
        $this->assertQueue(['Song B', 'Song C'], 2);
        self::assertSame(0, $this->call('statistics')['totalPlays']);
    }

    public function testMinimumQueueLimitIsOne(): void
    {
        foreach ([0, -7] as $limit) {
            $this->configure(['queueLimit' => $limit]);
            $this->call('queue/clear');
            self::assertSame(1, $this->select('Song A')['queueLimit']);
            $this->select('Song B', 400);
            $this->assertQueue(['Song A'], 1);
        }
    }

    public function testDuplicatePolicyRejectsOnlyWaitingDuplicateWhenDisabled(): void
    {
        $this->configure();
        $this->select('Song A');
        $error = $this->select('Song A', 400);
        self::assertStringContainsString('already in the queue', $error['message']);
        $this->assertQueue(['Song A']);
        // Re-selecting the actively playing item is allowed if not already waiting.
        $this->select('Song B', 200, [$this->active('Song B.fseq')]);
        $this->assertQueue(['Song A', 'Song B']);
    }

    public function testDuplicatesAllowedPreserveSeparatePositionsAndLimit(): void
    {
        $this->configure(['allowDuplicateQueueSongs' => true, 'queueLimit' => 2]);
        self::assertSame(1, $this->select('Song A')['position']);
        self::assertSame(2, $this->select('Song A')['position']);
        $this->select('Song A', 400);
        $this->assertQueue(['Song A', 'Song A']);
        $this->call('queue/remove', [], 200, ['index' => 1, 'expectedSequence' => 'Song A']);
        $this->assertQueue(['Song A']);
    }

    public function testInvalidRemovalIndexesNeverDeleteFirstItem(): void
    {
        $this->configure();
        $this->sandbox->queue([$this->item('Song A'), $this->item('Song B')]);
        foreach ([[], ['index' => null], ['index' => -1], ['index' => 99],
            ['index' => false], ['index' => true], ['index' => 'nonsense'],
            ['index' => '0'], ['index' => 0.5], ['index' => []]] as $body) {
            $this->call('queue/remove', [], 400, $body);
            $this->assertQueue(['Song A', 'Song B']);
        }
    }

    public function testStaleAdminRemovalDoesNotDeleteDifferentSong(): void
    {
        $this->configure();
        $this->sandbox->queue([$this->item('Song A'), $this->item('Song B'), $this->item('Song C')]);
        $this->call('queue/remove', [], 200, ['index' => 0, 'expectedSequence' => 'Song A']);
        $this->call('queue/remove', [], 409, ['index' => 1, 'expectedSequence' => 'Song B']);
        $this->assertQueue(['Song B', 'Song C']);
        $this->call('queue/remove', [], 200, ['index' => 0, 'expectedSequence' => 'Song B']);
        $this->assertQueue(['Song C']);
    }

    public function testManualClearIsIdempotentAndDoesNotContactFpp(): void
    {
        $this->configure();
        $this->sandbox->queue([$this->item('Song A'), $this->item('Song B')]);
        for ($i = 0; $i < 2; $i++) {
            $result = $this->call('queue/clear');
            self::assertTrue($result['cleared']);
            self::assertSame(0, $result['queueLength']);
            $this->assertQueue([]);
        }
    }

    public static function waitingModes(): iterable
    {
        yield 'idle' => [false];
        yield 'background' => [true];
    }

    /** @dataProvider waitingModes */
    public function testNewSelectionCannotJumpWaitingQueue(bool $background): void
    {
        $this->configure($background ? ['backgroundSequence' => 'Background'] : []);
        $this->sandbox->queue([$this->item('Song A'), $this->item('Song B')]);
        $checks = $background
            ? [$this->active('Background.fseq'), $this->active('Background.fseq')]
            : [$this->idle()];
        $added = $this->select('Song C', 200, $checks);
        self::assertTrue($added['startQueue']);
        self::assertSame(3, $added['position']);
        $this->assertQueue(['Song A', 'Song B', 'Song C']);
        foreach (['A', 'B', 'C'] as $letter) {
            $next = $this->call('queue/next', array_merge($checks, [
                $this->command($letter), $this->active('Song ' . $letter . '.fseq'),
            ]));
            self::assertSame('Song ' . $letter, $next['sequence']);
        }
        $this->assertQueue([]);
        self::assertSame(3, $this->call('statistics')['totalPlays']);
    }

    public function testDisabledQueueDoesNotPlayWaitingItemsOrBlockDirectSelection(): void
    {
        $this->configure(['queueEnabled' => false]);
        $this->sandbox->queue([$this->item('Song B')]);
        $next = $this->call('queue/next');
        self::assertFalse($next['queued']);
        self::assertFalse($next['queueEnabled']);
        $this->select('Song A', 200, [$this->command('A'), $this->active('Song A.fseq')]);
        $this->assertQueue(['Song B']);
    }

    public function testQueueDisabledDuringStatusCheckPreventsDequeue(): void
    {
        $this->configure();
        $this->sandbox->queue([$this->item('Song B')]);
        $idle = $this->idle();
        $idle['config'] = $this->configuration(['queueEnabled' => false]);
        $result = $this->call('queue/next', [$idle]);
        self::assertFalse($result['queueEnabled']);
        $this->assertQueue(['Song B']);
    }

    public function testMalformedQueueIsNotSilentlyOverwrittenAndAdminCanClear(): void
    {
        $this->configure();
        foreach (['{', '{}', '{"0":{"sequence":"Song A"}}', 'null'] as $raw) {
            $this->sandbox->rawQueue($raw);
            $this->call('queue', [], 400);
            $this->select('Song A', 400, []);
            $this->call('queue/next', [], 400);
            $this->call('queue/remove', [], 400, ['index' => 0]);
            self::assertSame($raw, $this->sandbox->readRawQueue());
        }
        $this->call('queue/clear');
        $this->assertQueue([]);
    }

    public function testMalformedWaitingDetailsAreNotDiscarded(): void
    {
        $this->configure();
        $this->sandbox->queue([['sequence' => 'Song A']]);
        $this->call('queue/next', [$this->idle()], 400);
        $this->assertQueue(['Song A']);
    }
    public function testFailedQueueReplacementLeavesOriginalBytesIntact(): void
    {
        $this->configure();
        $this->sandbox->queue([$this->item('Song A')]);
        $original = $this->sandbox->readRawQueue();
        $this->sandbox->failQueueRename(true);
        $this->select('Song B', 400);
        self::assertSame($original, $this->sandbox->readRawQueue());
        $this->call('queue/remove', [], 400, ['index' => 0]);
        self::assertSame($original, $this->sandbox->readRawQueue());
        $this->call('queue/clear', [], 400);
        self::assertSame($original, $this->sandbox->readRawQueue());
        $this->call('queue/next', [$this->idle()], 400);
        self::assertSame($original, $this->sandbox->readRawQueue());
        $this->sandbox->failQueueRename(false);
        $this->select('Song B');
        $this->assertQueue(['Song A', 'Song B']);
    }

    public function testFullWaitingQueueDoesNotAllowIdleSelectionToJumpIt(): void
    {
        $this->configure(['queueLimit' => 2]);
        $this->sandbox->queue([$this->item('Song A'), $this->item('Song B')]);
        $this->select('Song C', 400, [$this->idle()]);
        $this->assertQueue(['Song A', 'Song B']);
    }

    public function testUnavailableSelectionDoesNotChangeWaitingQueue(): void
    {
        $config = $this->configuration();
        $config['sequences'][3]['enabled'] = false;
        $this->sandbox->config($config);
        $this->sandbox->queue([$this->item('Song A')]);
        $this->select('Song D', 400, []);
        $this->select('Unknown', 400, []);
        $this->assertQueue(['Song A']);
    }

}
