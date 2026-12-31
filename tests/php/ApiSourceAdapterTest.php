<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ApiSourceAdapterTest extends TestCase
{
    public function testApiSourceAdaptationSupportsWindowsAndUnixCheckouts(): void
    {
        $source = file_get_contents(__DIR__ . '/../../api.php');
        self::assertIsString($source);

        $lf = str_replace(["\r\n", "\r"], "\n", $source);
        $crlf = str_replace("\n", "\r\n", $lf);
        $origin = 'http://127.0.0.1:12345';

        $adapted = ApiSandbox::adaptApiSource($lf, $origin);
        self::assertSame($adapted, ApiSandbox::adaptApiSource($crlf, $origin));
        self::assertSame(1, substr_count($adapted, 'jukeboxTestFppResponseBarrier();'));
        self::assertStringNotContainsString('http://127.0.0.1/', $adapted);
        self::assertStringContainsString($origin . '/api/', $adapted);
        self::assertStringContainsString('@jukeboxTestQueueRename($temporary, $path)', $adapted);
        self::assertStringContainsString('jukeboxTestMonotonicTime()', $adapted);
        self::assertSame(1, substr_count($adapted, 'jukeboxTestRuntimeDirectory()'));
        self::assertStringNotContainsString('/dev/shm/fpp-jukebox', $adapted);
        self::assertStringContainsString('flock($handle, LOCK_EX | LOCK_NB)', $adapted);
    }
}
