<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class HarnessTest extends TestCase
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

    public function testConfigIsReadFromIsolatedMediaDirectory(): void
    {
        $this->sandbox->config(['title' => 'Test Jukebox', 'queueLimit' => 3]);
        $result = $this->sandbox->request('config');
        self::assertSame(200, $result['status']);
        self::assertTrue($result['body']['success']);
        self::assertSame('Test Jukebox', $result['body']['config']['title']);
        self::assertSame(3, $result['body']['config']['queueLimit']);
    }

    public function testStatusUsesScriptedFppResponseAndFrozenClock(): void
    {
        $this->sandbox->config(['enabled' => true, 'scheduleEnabled' => true,
            'schedules' => [['start' => '17:00', 'end' => '19:00']]]);
        $this->sandbox->scriptFpp([
            ['path' => '/api/fppd/status', 'body' => $this->sandbox->fixture('fpp-idle')],
            ['path' => '/api/fppd/status', 'body' => $this->sandbox->fixture('fpp-playing')],
        ]);
        $inside = $this->sandbox->request('status')['body'];
        self::assertTrue($inside['available']);
        self::assertFalse($inside['playing']);

        $this->sandbox->setClock('2026-12-15T19:00:00+00:00');
        $outside = $this->sandbox->request('status')['body'];
        self::assertFalse($outside['available']);
        self::assertTrue($outside['playing']);
        self::assertSame('Smoke-Test.fseq', $outside['playlist']);
        self::assertSame([
            ['method' => 'GET', 'path' => '/api/fppd/status'],
            ['method' => 'GET', 'path' => '/api/fppd/status'],
        ], $this->sandbox->requests());
    }

    public function testQueueCanBeReadAndClearedInSandbox(): void
    {
        $this->sandbox->queue([['sequence' => 'Smoke-Test', 'title' => 'Smoke Test', 'artwork' => '']]);
        self::assertSame(1, $this->sandbox->request('queue')['body']['queueLength']);
        self::assertTrue($this->sandbox->request('queue/clear', 'POST')['body']['success']);
        self::assertSame(0, $this->sandbox->request('queue')['body']['queueLength']);
        self::assertSame([], $this->sandbox->requests());
    }

    public function testPlaybackLockIsSandboxedAndSharedBetweenWorkers(): void
    {
        $first = $this->sandbox->request('queue/clear', 'POST');
        self::assertSame(200, $first['status'], $this->sandbox->apiLog());
        self::assertTrue($first['body']['success']);

        $path = $this->sandbox->playbackLockFile();
        self::assertFileExists($path, 'The real API must create its lock inside the sandbox');
        $handle = fopen($path, 'r+');
        self::assertIsResource($handle);

        $this->sandbox->queue([['sequence' => 'Smoke-Test', 'title' => 'Smoke Test', 'artwork' => '']]);
        try {
            self::assertTrue(flock($handle, LOCK_EX | LOCK_NB), 'Acquire the same real lock from the test process');
            foreach ([
                $this->sandbox->request('queue/clear', 'POST'),
                $this->sandbox->secondRequest('queue/clear', 'POST'),
            ] as $response) {
                self::assertSame(503, $response['status'], $this->sandbox->apiLog());
                self::assertFalse($response['body']['success']);
            }
            self::assertSame(1, $this->sandbox->request('queue')['body']['queueLength']);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        self::assertSame(200, $this->sandbox->secondRequest('queue/clear', 'POST')['status'],
            $this->sandbox->apiLog());
        self::assertSame(0, $this->sandbox->request('queue')['body']['queueLength']);
        self::assertSame([], $this->sandbox->requests());
    }

    public function testDirectPlaybackCallsMockAndRecordsPlay(): void
    {
        $this->sandbox->config(['enabled' => true, 'queueEnabled' => false,
            'lockoutSeconds' => 0, 'sequences' => [[
                'sequence' => 'Smoke-Test', 'title' => 'Smoke Test',
                'enabled' => true, 'artwork' => '', 'order' => 0,
            ]]]);
        $this->sandbox->scriptFpp([
            ['path' => '/api/playlist/Smoke-Test.fseq/start', 'raw' => ''],
            ['path' => '/api/fppd/status', 'body' => $this->sandbox->fixture('fpp-playing')],
        ]);
        $result = $this->sandbox->request('play', 'POST', ['sequence' => 'Smoke-Test']);
        self::assertSame(200, $result['status']);
        self::assertTrue($result['body']['success']);
        self::assertSame('Smoke-Test', $result['body']['sequence']);
        self::assertSame(1, $this->sandbox->request('statistics')['body']['totalPlays']);
        self::assertSame([
            ['method' => 'GET', 'path' => '/api/playlist/Smoke-Test.fseq/start'],
            ['method' => 'GET', 'path' => '/api/fppd/status'],
        ], $this->sandbox->requests());
    }
}
