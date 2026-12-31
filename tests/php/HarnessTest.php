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

    public function testAdminSaveWritesPlainJsonSettingsAndPreservesStructuredValues(): void
    {
        $config = ['title' => "A \"quoted\" show\nTitle", 'enabled' => true,
            'queueEnabled' => false, 'qrcode' => ['url' => 'https://example.test/?key=a=b'],
            'futureSetting' => ['nested' => [1, 2]]];
        $response = $this->sandbox->request('admin/save', 'POST', $config);
        self::assertSame(200, $response['status'], $this->sandbox->apiLog());
        self::assertTrue($response['body']['success']);
        $raw = $this->sandbox->readRawConfig();
        self::assertStringStartsWith('{', $raw);
        self::assertSame($config, json_decode($raw, true, 512, JSON_THROW_ON_ERROR));
        self::assertSame($config['title'], $this->sandbox->request('config')['body']['config']['title']);
    }

    public function testLegacySettingsAreReadableButSaveWaitsForMigration(): void
    {
        $legacy = $this->sandbox->legacyConfigFile();
        $native = 'jukeboxConfig = {"title":"Retained","queueEnabled":true}' . "\n";
        file_put_contents($legacy, $native);
        $this->sandbox->queue([['sequence' => 'Smoke-Test', 'title' => 'Smoke Test']]);
        self::assertSame('Retained', $this->sandbox->request('config')['body']['config']['title']);
        $response = $this->sandbox->request('admin/save', 'POST', ['title' => 'New', 'queueEnabled' => false]);
        self::assertSame(503, $response['status'], $this->sandbox->apiLog());
        self::assertFalse($response['body']['success']);
        self::assertFileDoesNotExist($this->sandbox->configFile());
        self::assertSame($native, file_get_contents($legacy));
        self::assertSame(1, $this->sandbox->request('queue')['body']['queueLength']);

        // Simulate the installer publishing the JSON destination and removing
        // the previous filename. The next admin save can proceed normally.
        $this->sandbox->rawConfig('{"title":"Retained","queueEnabled":true}');
        unlink($legacy);
        $response = $this->sandbox->request('admin/save', 'POST', ['title' => 'New', 'queueEnabled' => false]);
        self::assertSame(200, $response['status'], $this->sandbox->apiLog());
        self::assertSame('New', json_decode($this->sandbox->readRawConfig(), true, 512, JSON_THROW_ON_ERROR)['title']);
        self::assertFileDoesNotExist($legacy);
    }

    public function testRamIsRecreatedWithoutDiscardingDurableQueueAfterReboot(): void
    {
        $this->sandbox->queue([['sequence' => 'Smoke-Test', 'title' => 'Smoke Test', 'artwork' => '']]);
        $ram = dirname($this->sandbox->playbackLockFile());
        self::assertTrue(rmdir($ram), 'Simulate an empty temporary filesystem after reboot');
        self::assertSame(1, $this->sandbox->request('queue')['body']['queueLength']);
        self::assertSame(200, $this->sandbox->request('queue/clear', 'POST')['status']);
        self::assertFileExists($this->sandbox->playbackLockFile());
        self::assertFileExists($this->sandbox->stateFile('queue.json'));
        self::assertSame(0, $this->sandbox->request('queue')['body']['queueLength']);
    }

    public function testIncompleteMigrationRefusesPlaybackMutations(): void
    {
        $this->sandbox->queue([['sequence' => 'Smoke-Test', 'title' => 'Smoke Test', 'artwork' => '']]);
        unlink($this->sandbox->stateFile('storage-v2.ready'));
        $response = $this->sandbox->request('queue/clear', 'POST');
        self::assertSame(503, $response['status']);
        self::assertSame(1, $this->sandbox->request('queue')['body']['queueLength']);
    }

    public function testFppFailureLogsAreSanitisedAndFollowRotation(): void
    {
        $this->sandbox->config(['enabled' => true, 'queueEnabled' => false,
            'lockoutSeconds' => 0, 'sequences' => [[
                'sequence' => 'Private-Title', 'title' => 'Private Title',
                'enabled' => true, 'artwork' => '', 'order' => 0,
            ]]]);
        $log = $this->sandbox->pluginLogFile();
        for ($i = 0; $i < 2; $i++) {
            $this->sandbox->scriptFpp([
                ['path' => '/api/playlist/Private-Title.fseq/start', 'status' => 500,
                    'raw' => 'PRIVATE_RESPONSE_TOKEN'],
            ]);
            $this->sandbox->request('play', 'POST', ['sequence' => 'Private-Title']);
            self::assertFileExists($log);
            $text = (string) file_get_contents($log);
            self::assertStringContainsString('Local FPP request failed (HTTP 500)', $text);
            self::assertStringNotContainsString('PRIVATE_RESPONSE_TOKEN', $text);
            self::assertStringNotContainsString('Private-Title', $text);
            self::assertStringNotContainsString('/api/playlist/', $text);
            if ($i === 0) {
                self::assertTrue(rename($log, $log . '.1'));
            }
        }
        self::assertStringContainsString('Local FPP request failed (HTTP 500)',
            (string) file_get_contents($log . '.1'));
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
        self::assertFileExists($this->sandbox->stateFile('stats.sqlite'));
        self::assertFileExists($this->sandbox->runtimeFile('lockout.json'));
        self::assertSame([
            ['method' => 'GET', 'path' => '/api/playlist/Smoke-Test.fseq/start'],
            ['method' => 'GET', 'path' => '/api/fppd/status'],
        ], $this->sandbox->requests());
    }
}
