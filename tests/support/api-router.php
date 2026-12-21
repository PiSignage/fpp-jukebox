<?php
// Test-only adapter for the FPP plugin router. Never deploy this to FPP.
declare(strict_types=1);

header('Content-Type: application/json');
$root = getenv('JUKEBOX_TEST_ROOT');
if (PHP_SAPI !== 'cli-server' || !$root || !is_file($root . '/clock.txt')) {
    http_response_code(500);
    echo '{"error":"Missing test sandbox"}';
    return;
}

if ($_SERVER['REQUEST_URI'] === '/__health') {
    echo '{"ok":true}';
    return;
}

date_default_timezone_set('Europe/London');

// FPP's json() helper is not available in the standalone test server.
function json(array $data): string
{
    return json_encode($data, JSON_THROW_ON_ERROR);
}

// Keep the real playback lock inside this test's directory on every runner.
function jukeboxTestTempDir(): string
{
    return getenv('JUKEBOX_TEST_ROOT') . '/tmp';
}

function jukeboxTestTime(): int
{
    return (int) file_get_contents(getenv('JUKEBOX_TEST_ROOT') . '/clock.txt');
}

function jukeboxTestDate(string $format, ?int $timestamp = null): string
{
    return date($format, $timestamp ?? jukeboxTestTime());
}

// Request-local clock: verification sleeps advance virtual time, not wall time.
$jukeboxTestElapsedMicroseconds = 0;
function jukeboxTestMonotonicTime(): float
{
    return $GLOBALS['jukeboxTestElapsedMicroseconds'] / 1000000;
}

function jukeboxTestUsleep(int $microseconds): void
{
    $GLOBALS['jukeboxTestElapsedMicroseconds'] += $microseconds;
}

function jukeboxTestQueueRename(string $from, string $to): bool
{
    if (basename($to) === 'plugin.fpp-jukebox-queue' &&
        is_file(getenv('JUKEBOX_TEST_ROOT') . '/fail-queue-rename')) {
        return false;
    }
    if (basename($to) === 'plugin.fpp-jukebox-advance.json' &&
        trim((string) file_get_contents($from)) === '[]' &&
        is_file(getenv('JUKEBOX_TEST_ROOT') . '/fail-advance-clear')) {
        return false;
    }
    return rename($from, $to);
}

// One-shot barrier after a real FPP HTTP response. The production
// playback lock is untouched; only the response delivery is delayed.
function jukeboxTestFppResponseBarrier(): void
{
    $root = getenv('JUKEBOX_TEST_ROOT');
    $arm = $root . '/barrier-arm';
    if (!is_file($arm) || !@rename($arm, $root . '/barrier-reached')) {
        return;
    }

    $deadline = microtime(true) + 15;
    do {
        clearstatcache();
        if (is_file($root . '/barrier-release')) {
            return;
        }
        usleep(10000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException('Test FPP response barrier timed out');
}

$settings = [
    'mediaDirectory' => $root . '/media',
    'configDirectory' => $root . '/media/config',
];

require $root . '/media/plugins/fpp-jukebox/api.php';

$prefix = '/api/plugin/fpp-jukebox/';
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
// Test-only entry point to the exact settings-save helper used by content.php.
if ($path === $prefix . 'admin/save' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $newConfig = json_decode(file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
    $result = jukeboxSaveAdminConfig(JUKEBOX_CONFIG_FILE, $newConfig);
    http_response_code($result['httpCode']);
    echo json($result);
    return;
}

// Stage 3 is intentionally not registered in the production router.
if ($path === $prefix . 'queue/advance-test' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    echo jukeboxProcessAdvanceQueue();
    return;
}

foreach (getEndpointsfppJukebox() as $endpoint) {
    if ($path === $prefix . $endpoint['endpoint'] &&
        $_SERVER['REQUEST_METHOD'] === $endpoint['method']) {
        echo call_user_func($endpoint['callback']);
        return;
    }
}

http_response_code(404);
echo '{"success":false,"message":"Unknown test route"}';
