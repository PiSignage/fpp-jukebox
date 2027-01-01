<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/assets.php';

final class AssetVersionTest extends TestCase
{
    public function testEachAssetHasAStableIndependentContentVersion(): void
    {
        $directory = sys_get_temp_dir() . '/jukebox-assets-' . bin2hex(random_bytes(8));
        mkdir($directory . '/www/css', 0700, true);
        mkdir($directory . '/www/js', 0700, true);
        $css = $directory . '/www/css/jukebox.css';
        $js = $directory . '/www/js/jukebox.js';

        try {
            file_put_contents($css, 'body { color: red; }');
            file_put_contents($js, 'console.log("a");');
            $mtime = time() - 120;
            touch($css, $mtime);
            touch($js, $mtime);

            $cssUrl = jukeboxAssetUrl('www/css/jukebox.css', $directory);
            $jsUrl = jukeboxAssetUrl('www/js/jukebox.js', $directory);
            self::assertSame('/plugin.php?plugin=fpp-jukebox&file=www/css/jukebox.css&nopage=1&v='
                . hash('sha256', 'body { color: red; }'), $cssUrl);
            self::assertSame($jsUrl, jukeboxAssetUrl('www/js/jukebox.js', $directory));

            // Deployments can retain timestamps; content still determines the version.
            file_put_contents($css, 'body { color: blue; }');
            touch($css, $mtime);
            self::assertNotSame($cssUrl, jukeboxAssetUrl('www/css/jukebox.css', $directory));
            self::assertSame($jsUrl, jukeboxAssetUrl('www/js/jukebox.js', $directory));

            $updatedCssUrl = jukeboxAssetUrl('www/css/jukebox.css', $directory);
            file_put_contents($js, 'console.log("b");');
            touch($js, $mtime);
            self::assertSame($updatedCssUrl, jukeboxAssetUrl('www/css/jukebox.css', $directory));
            self::assertNotSame($jsUrl, jukeboxAssetUrl('www/js/jukebox.js', $directory));

            touch($css, $mtime + 10);
            self::assertSame($updatedCssUrl, jukeboxAssetUrl('www/css/jukebox.css', $directory));
        } finally {
            unlink($css);
            unlink($js);
            rmdir($directory . '/www/css');
            rmdir($directory . '/www/js');
            rmdir($directory . '/www');
            rmdir($directory);
        }
    }

    public function testMissingAssetRetainsItsNormalUrl(): void
    {
        self::assertSame('/plugin.php?plugin=fpp-jukebox&file=www/js/missing.js&nopage=1',
            jukeboxAssetUrl('www/js/missing.js', sys_get_temp_dir() . '/missing-jukebox-root'));
    }

    public function testUnsafePathIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        jukeboxAssetUrl('../outside.js');
    }

    public function testTouchscreenAndStatisticsReferenceHashedAssets(): void
    {
        $root = dirname(__DIR__, 2);
        ob_start();
        try {
            require $root . '/www/index.php';
            $html = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
        foreach (['www/css/jukebox.css', 'www/css/category-tabs.css', 'www/js/jukebox.js', 'www/js/qrcode.min.js'] as $path) {
            self::assertFileExists($root . '/' . $path);
            self::assertStringContainsString(htmlspecialchars(jukeboxAssetUrl($path), ENT_QUOTES, 'UTF-8'), $html);
            self::assertStringContainsString('&v=' . hash_file('sha256', $root . '/' . $path), html_entity_decode($html));
        }
        self::assertStringContainsString("jukeboxAssetUrl('js/vendor/chart.umd.min.js')",
            (string) file_get_contents($root . '/statistics.php'));
        self::assertFileExists($root . '/js/vendor/chart.umd.min.js');
    }
}
