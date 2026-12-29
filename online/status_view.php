<?php
// Public diagnostic data only; never read the credential directory.
function jukeboxOnlineStatusView($path = '/dev/shm/fpp-jukebox/online-status.json', $now = null)
{
    $now = $now ?? time();
    $raw = @file_get_contents($path, false, null, 0, 8192);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($data) || !is_int($data['updated_at'] ?? null) ||
        $data['updated_at'] > $now + 5 || $now - $data['updated_at'] > 90) {
        return ['state' => 'inactive', 'websocket' => 'unknown'];
    }
    $result = [];
    foreach (['state', 'websocket', 'error', 'sync_phase'] as $key) {
        if (is_string($data[$key] ?? null)) $result[$key] = substr($data[$key], 0, 80);
    }
    foreach (['last_sync', 'song_count', 'artwork_errors', 'sync_done', 'sync_total'] as $key) {
        if (is_int($data[$key] ?? null) && $data[$key] >= 0) $result[$key] = $data[$key];
    }
    return $result;
}
