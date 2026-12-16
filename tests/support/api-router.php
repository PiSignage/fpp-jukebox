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
    if (is_file(getenv('JUKEBOX_TEST_ROOT') . '/fail-queue-rename')) {
        return false;
    }
    return rename($from, $to);
}

$settings = [
    'mediaDirectory' => $root . '/media',
    'configDirectory' => $root . '/media/config',
];

require $root . '/media/plugins/fpp-jukebox/api.php';

$prefix = '/api/plugin/fpp-jukebox/';
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
foreach (getEndpointsfppJukebox() as $endpoint) {
    if ($path === $prefix . $endpoint['endpoint'] &&
        $_SERVER['REQUEST_METHOD'] === $endpoint['method']) {
        echo call_user_func($endpoint['callback']);
        return;
    }
}

http_response_code(404);
echo '{"success":false,"message":"Unknown test route"}';
