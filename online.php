<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/online/status_view.php';
require_once __DIR__ . '/online/admin_client.php';
$result = null;
$serviceKey = jukeboxOnlineServiceKey();
$csrf = jukeboxOnlineCsrf($serviceKey);
if (!headers_sent()) header("Cache-Control: no-store");
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['online_action'])) {
    if (!jukeboxOnlineValidCsrf($csrf, $_POST['online_csrf'] ?? null) || !jukeboxRequestOriginAllowed($_SERVER, true)) {
        $result = ['ok'=>false,'message'=>'Invalid administration request. Reload the page.'];
    } else {
        $result = jukeboxOnlineAdminRequest($_POST['online_action'], $serviceKey, trim(is_string($_POST['online_code'] ?? null) ? $_POST['online_code'] : ''));
    }
}
$online = jukeboxOnlineStatusView();
$escape = static function ($value) { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); };
$state = $online['state'] ?? 'inactive';
$connected = $state === 'synced' && ($online['websocket'] ?? '') === 'subscribed';
$label = $connected ? 'Connected' : (['synced'=>'HTTP connected','disabled'=>'Disabled','inactive'=>'Setup required','unpaired'=>'Not paired','connecting'=>'Connecting','recovering'=>'Reconnecting','error'=>'Connection error','authentication_failed'=>'Pairing required'][$state] ?? 'Not connected');
?>
<style>
.jbo-wrap{max-width:760px;margin:20px auto;color:inherit}
.jbo-card{border:1px solid #a0a0a066;border-radius:12px;padding:22px;margin-bottom:16px}
.jbo-head{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
.jbo-head h2{margin:0;font-size:24px}
.jbo-pill{border:1px solid #a0a0a088;border-radius:20px;padding:5px 12px;font-size:13px}
.jbo-connected{color:#16803c;border-color:#16803c}
.jbo-field{display:block;margin:16px 0}
.jbo-field input{display:block;width:100%;box-sizing:border-box;padding:11px;margin-top:6px;border:1px solid #999;border-radius:6px;background:transparent;color:inherit}
.jbo-primary{display:block;width:100%;background:#2563eb;color:white;border:0;border-radius:7px;padding:12px;font-weight:600;cursor:pointer}
.jbo-actions{display:flex;gap:8px;flex-wrap:wrap;margin:12px 0}
.jbo-actions button{padding:8px 14px;border:1px solid #999;border-radius:6px;background:transparent;color:inherit;cursor:pointer}
.jbo-muted{font-size:13px;opacity:.85}
.jbo-rule{border:0;border-top:1px solid #9995;margin:18px 0}
.jbo-table{width:100%;border-collapse:collapse}
.jbo-table th,.jbo-table td{text-align:left;padding:9px;border-bottom:1px solid #9994}
.jbo-card progress{width:100%}
.jbo-actions button[hidden]{display:none!important}
.jbo-feedback{display:flex;align-items:flex-start;gap:12px;padding:14px 16px;margin:16px 0;border:1px solid;border-left-width:4px;border-radius:8px;line-height:1.5}
.jbo-feedback-success{background:#eaf7ee;color:#14532d;border-color:#26934e}
.jbo-feedback-error{background:#fff0f0;color:#842029;border-color:#c43b48}
.jbo-feedback-icon{flex:none;width:24px;height:24px;line-height:22px;text-align:center;border:1px solid currentColor;border-radius:50%;font-weight:bold}
.jbo-feedback strong{display:block;margin-bottom:3px}
.jbo-feedback-close{margin-left:auto;flex:none;background:transparent;color:inherit;border:0;font-size:24px;line-height:1;cursor:pointer;padding:2px 5px}
.jbo-feedback-close:focus-visible{outline:2px solid currentColor;outline-offset:2px}
</style>
<div class="jbo-wrap">
<section class="jbo-card">
<div class="jbo-head"><h2>Jukebox Online</h2><span id="jbo-status"><span class="jbo-pill <?= $connected ? 'jbo-connected' : '' ?>"><?= $escape($label) ?></span></span></div>
<p>Connect your Jukebox to Jukebox Online and allow visitors to select songs using their phones.</p>
<p><a href="plugin.php?plugin=fpp-jukebox&amp;page=content.php">Back to Jukebox settings</a></p>
<p class="jbo-muted">Optional: connecting sends the display title, song catalogue, artwork, public settings, playback and queue state to the paired website. Use public-safe titles and images. Disconnect stops Online transfers.</p>
<hr class="jbo-rule">
<p class="jbo-muted">Website</p>
<p><a href="https://jukebox-online.fpp-zettle.co.uk" target="_blank" rel="noopener noreferrer">jukebox-online.fpp-zettle.co.uk</a></p>
<?php if ($result !== null): ?>
<?php $actionOk = ($result['ok'] ?? false) === true; ?>
<div class="jbo-feedback <?= $actionOk ? 'jbo-feedback-success' : 'jbo-feedback-error' ?>" role="<?= $actionOk ? 'status' : 'alert' ?>" aria-atomic="true">
<span class="jbo-feedback-icon" aria-hidden="true"><?= $actionOk ? '&#10003;' : '!' ?></span>
<div><strong><?= $actionOk ? 'Request accepted' : 'Action unsuccessful' ?></strong><div><?= $escape($result['message']) ?></div></div>
<button type="button" class="jbo-feedback-close" aria-label="Dismiss message" onclick="this.parentElement.remove()">&times;</button>
</div>
<?php endif; ?>
<form method="post" autocomplete="off">
<input type="hidden" name="online_csrf" value="<?= $escape($csrf) ?>">
<?php if ($csrf === ""): ?><p>Online management unavailable. Run the plugin installer again.</p><?php endif; ?>
<div id="jbo-guidance" data-state="<?= $escape($state) ?>">
<?php if ($state === 'inactive'): ?><p>Online manager unavailable. Local playback is unaffected. For first-time optional setup, run the following command as an administrator on FPP:</p><pre>sudo bash /home/fpp/media/plugins/fpp-jukebox/online/setup-production.sh</pre><p>This recovery command is only needed if automatic installation failed. Existing provisioning is retained.</p><?php elseif ($state === 'unpaired' || $state === 'authentication_failed'): ?><p>Generate a pairing code on the website to connect this controller.</p><?php elseif ($state === 'disabled'): ?><p>Online access is disabled. Enable to resume the existing pairing.</p><?php else: ?><p>Manage your existing connection below. Re-pair only if you intend to replace it.</p><?php endif; ?>
</div>

<div id="jbo-quick-actions" class="jbo-actions">
<button type="submit" name="online_action" value="enable" <?= $state === 'disabled' ? '' : 'hidden' ?>>Enable</button>
<button type="submit" name="online_action" value="sync" <?= $state === 'synced' ? '' : 'hidden' ?>>Sync Now</button>
<button type="submit" name="online_action" value="disable" <?= in_array($state,['synced','connecting','recovering','error'],true) ? '' : 'hidden' ?>>Disconnect</button>
</div>
<details id="jbo-pairing" <?= in_array($state,['unpaired','authentication_failed'],true) ? 'open' : '' ?>><summary>Pair or replace controller</summary>
<label class="jbo-field">Pairing code<input type="password" name="online_code" maxlength="16" placeholder="Enter your 16-character pairing code" autocomplete="off" spellcheck="false"></label>
<button class="jbo-primary" name="online_action" value="pair-production" onclick="return confirm('Connect to the production website? A successful pairing replaces the existing local pairing.')">Connect to Jukebox Online</button>
<p class="jbo-muted">Don't have a pairing code? Create a show on the Jukebox Online website.</p>
<button name="online_action" value="pair">Pair with configured website</button>
</details>
<hr class="jbo-rule">
<p>Your local jukebox will continue working without an internet connection.</p>
<details><summary>Connection management</summary>
<div class="jbo-actions">
<button name="online_action" value="enable">Enable</button>
<button name="online_action" value="disable">Disable</button>
<button name="online_action" value="restart">Restart</button>
<button name="online_action" value="sync">Sync Now</button>
<button name="online_action" value="forget" onclick="return confirm('Revoke this controller on the website first. Remove local credentials?')">Forget pairing</button>
</div>
<div class="jbo-actions">
<button name="online_action" value="clear-history" onclick="return confirm('Clear expired request history? Active requests and recent acknowledgements will be retained.')">Clear Expired Request History</button>
</div>
<p class="jbo-muted">Expired Online request IDs and results are automatically removed after one day while FPP is running. This button clears expired records outside the five-minute acknowledgement window without affecting the queue or pairing.</p>
<p class="jbo-muted">For existing development installations only: pairing with the configured website retains its existing origin. Never use production credentials over HTTP/WS. Use a trusted HTTPS administration connection.</p>
</details>
</form>
</section>
<section class="jbo-card">
<h3>Connection status</h3>
<table id="online-status-table" class="jbo-table">
<tr><th>Controller state</th><td><?= $escape($state) ?></td></tr>
<tr><th>WebSocket</th><td><?= $escape($online['websocket'] ?? 'unknown') ?></td></tr>
<tr><th>Last successful sync</th><td><?= $escape(isset($online['last_sync']) ? date('Y-m-d H:i:s', $online['last_sync']) : 'Not available') ?></td></tr>
<tr><th>Songs synchronised</th><td><?= $escape($online['song_count'] ?? 'Not available') ?></td></tr>
<tr><th>Artwork errors</th><td><?= $escape($online['artwork_errors'] ?? 'Not available') ?></td></tr>
<tr><th>Last error</th><td><?= $escape($online['error'] ?? 'None reported') ?></td></tr>
</table>
<div id="online-sync-progress"><progress max="<?= max(1,(int)($online['sync_total'] ?? 0)) ?>" value="<?= (int)($online['sync_done'] ?? 0) ?>"></progress><span><?= $escape(($online['sync_phase'] ?? 'Idle') . ' — ' . ($online['sync_done'] ?? 0) . ' / ' . ($online['sync_total'] ?? 0)) ?></span></div>
<div class="jbo-actions"><button type="button" onclick="location.replace(location.href)">Refresh status</button></div>
</section>
</div>
<script>
(async function refreshOnlineStatus(){
 try {
  const response=await fetch(location.href,{cache:'no-store',signal:AbortSignal.timeout(5000)});
  if(response.ok){const doc=new DOMParser().parseFromString(await response.text(),'text/html');
   for(const id of ['jbo-status','jbo-guidance','jbo-quick-actions','online-status-table','online-sync-progress']){const next=doc.getElementById(id),current=document.getElementById(id);if(next&&current)current.replaceChildren(...Array.from(next.childNodes));}}
 }catch(e){}finally{setTimeout(refreshOnlineStatus,2000);}
})();
</script>
