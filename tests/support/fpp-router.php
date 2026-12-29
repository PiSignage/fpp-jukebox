<?php
// Scripted FPP HTTP stub; matches raw request targets, including URL encoding.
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

$script = json_decode(file_get_contents($root . '/fpp-script.json'), true, 512, JSON_THROW_ON_ERROR);
$requests = json_decode(file_get_contents($root . '/fpp-requests.json'), true, 512, JSON_THROW_ON_ERROR);
$expected = $script[count($requests)] ?? null;
$actual = ['method' => $_SERVER['REQUEST_METHOD'], 'path' => $_SERVER['REQUEST_URI']];
$requests[] = $actual;
file_put_contents($root . '/fpp-requests.json', json_encode($requests, JSON_THROW_ON_ERROR), LOCK_EX);

if (!$expected || $actual['method'] !== ($expected['method'] ?? 'GET') ||
    $actual['path'] !== $expected['path']) {
    http_response_code(500);
    echo json_encode(['error' => 'Unexpected FPP request', 'actual' => $actual, 'expected' => $expected]);
    return;
}

// Optional simulated wall-clock advance while an FPP request is in flight.
if (isset($expected['clock'])) {
    file_put_contents($root . '/clock.txt',
        (string) (new DateTimeImmutable($expected['clock']))->getTimestamp(), LOCK_EX);
}

// Simulate an admin saving settings while an FPP call is in flight.
if (isset($expected['config'])) {
    file_put_contents($root . '/relocated-config/plugin.fpp-jukebox.json',
        json_encode($expected['config'], JSON_THROW_ON_ERROR), LOCK_EX);
}

http_response_code($expected['status'] ?? 200);
echo array_key_exists('raw', $expected)
    ? $expected['raw']
    : json_encode($expected['body'] ?? [], JSON_THROW_ON_ERROR);
