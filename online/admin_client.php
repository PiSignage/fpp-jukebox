<?php
function jukeboxOnlineServiceKey(): string
{
    $key = @file_get_contents("/etc/fpp-jukebox-online/admin.key");
    $key = is_string($key) ? trim($key) : "";
    return preg_match("/\\A[a-f0-9]{64}\\z/", $key) ? $key : "";
}
function jukeboxOnlineCsrf(string $key): string
{
    return $key === "" ? "" : hash_hmac("sha256", "jukebox-online-admin-csrf-v1", $key);
}
function jukeboxOnlineValidCsrf(string $expected, $provided): bool
{
    return $expected !== "" && is_string($provided) && hash_equals($expected, $provided);
}
function jukeboxOnlineAdminRequest($action, $key, $code = '')
{
    if (!in_array($action, ['pair','pair-production','enable','disable','restart','sync','forget','clear-history'], true) ||
        !is_string($key) || strlen($key) < 20 || strlen($key) > 256 ||
        !is_string($code) || strlen($code) > 16) {
        return ['ok'=>false,'message'=>'Invalid administration request.'];
    }
    $socket = @stream_socket_client('unix:///run/fpp-jukebox-online-admin.sock', $errno, $error, 2);
    if (!$socket) return ['ok'=>false,'message'=>'Online manager is not installed or running.'];
    stream_set_timeout($socket, 25);
    $payload = json_encode(['action'=>$action,'key'=>$key,'code'=>$code]);
    if ($payload === false) { fclose($socket); return ['ok'=>false,'message'=>'Invalid request.']; }
    fwrite($socket, $payload . "\n");
    $raw = fgets($socket, 4096);
    fclose($socket);
    $result = is_string($raw) ? json_decode($raw,true) : null;
    return is_array($result) && is_string($result['message'] ?? null) ? $result :
        ['ok'=>false,'message'=>'Manager response unavailable. Refresh status before retrying.'];
}
