<?php
require_once __DIR__ . '/online/status_view.php';
$online = jukeboxOnlineStatusView();
$escape = static function ($value) { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); };
?>
<h2>Jukebox Online</h2>
<p>Optional online controller. Local playback continues independently.</p>
<p><strong>Development preview:</strong> Remote song selection is disabled.</p>
<table class="table table-striped">
<tr><th>Controller state</th><td><?= $escape($online['state'] ?? 'unknown') ?></td></tr>
<tr><th>WebSocket</th><td><?= $escape($online['websocket'] ?? 'unknown') ?></td></tr>
<tr><th>Last successful sync</th><td><?= $escape(isset($online['last_sync']) ? date('Y-m-d H:i:s', $online['last_sync']) : 'Not available') ?></td></tr>
<tr><th>Songs synchronised</th><td><?= $escape($online['song_count'] ?? 'Not available') ?></td></tr>
<tr><th>Artwork errors</th><td><?= $escape($online['artwork_errors'] ?? 'Not available') ?></td></tr>
<tr><th>Last error</th><td><?= $escape($online['error'] ?? 'None reported') ?></td></tr>
</table>
<p><button type="button" onclick="location.reload()">Refresh status</button></p>
<h3>Pairing and service management</h3>
<p>For this development version, pair and manage the service through SSH as the FPP administrator. No web-accessible privileged commands are enabled.</p>
<pre>cd ~/media/plugins/fpp-jukebox
online/.venv/bin/python online/controller.py pair --url https://YOUR-TEST-HOST
sudo systemctl enable --now fpp-jukebox-online
sudo systemctl disable --now fpp-jukebox-online</pre>
<p>Stop the service before pairing again. To unpair, revoke the controller in Jukebox Online, stop the service and run the controller's forget command.</p>
