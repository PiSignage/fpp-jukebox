<?php
require_once __DIR__ . '/online/status_view.php';
require_once __DIR__ . '/online/admin_client.php';
$result = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['online_action'])) {
    $result = jukeboxOnlineAdminRequest($_POST['online_action'], $_POST['online_key'] ?? '', $_POST['online_code'] ?? '');
}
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
<p><strong>Security:</strong> HTTP/WS development mode is available only through explicit SSH provisioning for private IPv4 test servers. Never use production credentials in this mode.</p>
<p>The trusted website origin and administration key must first be provisioned over SSH. The key is required for every action; it is never stored by this page.</p>
<?php if ($result !== null): ?><p role="status"><?= $escape($result['message']) ?></p><?php endif; ?>
<form method="post" autocomplete="off">
<label>Administration key <input type="password" name="online_key" required minlength="20" maxlength="256" autocomplete="off"></label>
<label>Pairing code <input type="text" name="online_code" maxlength="16" autocomplete="off"></label>
<p>
<button name="online_action" value="pair">Pair controller</button>
<button name="online_action" value="enable">Enable</button>
<button name="online_action" value="disable">Disable</button>
<button name="online_action" value="restart">Restart</button>
<button name="online_action" value="forget" onclick="return confirm('Revoke this controller on the website first. Remove local credentials?')">Forget pairing</button>
</p>
</form>
<p>Use this page only over a trusted HTTPS administration connection. Forgetting pairing removes local credentials; revoke the controller on the website separately.</p>
