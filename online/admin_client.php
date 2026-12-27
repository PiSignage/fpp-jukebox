<?php
function jukeboxOnlineAdminRequest($action, $key, $code = '')
{
    if (!in_array($action, ['pair','pair-production','enable','disable','restart','sync','forget'], true) ||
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
