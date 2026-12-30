# Jukebox Online production guide

Jukebox Online is optional. Local touchscreen playback does not require an account or internet connection.

## Getting started

1. Install or update FPP Jukebox through FPP Plugin Manager using a release that includes Online support.
2. Configure enabled songs, artwork, availability and queue settings in FPP.
3. Register at https://jukebox-online.fpp-zettle.co.uk and create a show.
4. Open the show's Controller page and generate a single-use pairing code (valid for ten minutes).
5. In FPP open Content Setup → Jukebox, select Jukebox Online, enter the code and connect. No separate administration key is required.
6. Wait for Connected, WebSocket subscription and song synchronisation. Open the visitor URL or scan its QR code and request a song.

Pairing replaces the previous controller for that show. Keep codes private. FPP remains authoritative for availability, playback and the queue.

## Connection management

- Sync Now requests a fresh catalogue and state sync.
- Disconnect disables the online connection without forgetting pairing.
- Enable reconnects using retained credentials.
- Restart restarts the controller when enabled.
- Forget pairing removes local pairing; revoke the controller on the website when retiring it.
- Clear Expired Request History deletes expired journal entries outside the five-minute acknowledgement retry window, without changing pairing or the queue.

## Troubleshooting

If setup is unavailable, rerun the plugin installer. Advanced recovery on FPP: sudo bash /home/fpp/media/plugins/fpp-jukebox/online/setup-production.sh.
If offline, check internet access, DNS, system clock and HTTPS/WSS connectivity. No inbound port forwarding is needed. If authentication fails, generate a new code. If artwork fails, check the configured local image and use Sync Now.
Local playback remains available during an internet outage, subject to FPP settings. Expired remote requests are not intended to replay.

## Security and privacy

Enable FPP password protection and restrict administration to a trusted network. Use HTTPS where available. Do not expose FPP administration or its local API directly to the internet.
The manager uses an internal credential outside the web root; PHP derives a separate CSRF token. Local processes with access to the credential (including other plugins running as fpp) are trusted. This is not isolation between plugins.
Online is off until the operator pairs. The controller sends enabled song
metadata, artwork, public configuration (including a configured QR link),
playback, queue state, most-popular song and request acknowledgements to
`jukebox-online.fpp-zettle.co.uk` or the explicitly configured test website
and its designated WebSocket server. Pairing and bearer authentication are
sent only to the paired HTTP API; the WebSocket uses channel authorisation.
Visitor links are public; do not include private information in titles,
images or links. Sequence files and raw statistics are not uploaded.

The request journal records request IDs, expiry and outcome rather than names
or contact information. It automatically removes records 24 hours after expiry
when FPP is running; the idle manager also performs this cleanup when Online
is disconnected. If the player is powered off, cleanup resumes when it starts.
Use Clear Expired Request History for immediate cleanup of records whose
five-minute acknowledgement grace period has elapsed. Active requests and
eligible acknowledgements are never deleted by that control. Request lifetime
is bounded to at most one day, so ordinary records are retained for at most
approximately two days while the player is running. The website maintains its
own independent data handling.

The plugin exposes no separate TCP listener and installs no tunnel. FPP's own
web server still exposes the local API to its network; do not expose it to
the internet. The local root-controlled service authentication key is owned
by fpp and readable by the web server group only (0640); cloud credentials
and the request journal remain private (0600).

## Upgrade, uninstall and reinstall

Upgrades retain existing configuration, statistics, queue, advance journal,
pairing credentials, enabled setting and the durable remote request journal.
The local manager starts and stops with FPP; updates replace the old manager
without restarting FPP. The installer resolves the configured media directory
and moves legacy data to the supported layout:

- Jukebox settings: `<configDirectory>/plugin.fpp-jukebox.json` (standalone
  JSON). An update converts the previous `plugin.fpp-jukebox` key/value
  file without changing its settings. Back up this JSON file explicitly;
  tools that only recognise native FPP plugin settings may not include it.
- Durable data: `<mediaDirectory>/plugindata/fpp-jukebox/`, including the
  private `online/` directory. Credentials and request journals are mode 0600.
- Volatile checks: `/dev/shm/fpp-jukebox/` (lockout, process locks and public
  Online status). They are recreated after a reboot; the queue and advance
  journal remain durable.
- The separate root-controlled local administration key remains in
  `/etc/fpp-jukebox-online/admin.key`; it is recreated on install and removed on
  uninstall. It is not a cloud pairing token.

Run an update through Plugin Manager on a spare player before deploying to a
live show. Back up old settings and private Online state before updating; this
is a one-way storage-format migration. If legacy data conflicts with a
destination, migration stops without overwriting the files; investigate and
retry rather than deleting the older pairing or request journal.

FPP 10.4+ **Reinstall** keeps durable settings, play history, pairing and
connection preferences. A normal **Uninstall** removes the plugin-owned
configuration, data, Online credentials, RAM files, manager, socket and local
administration key. Shared artwork and other plugins' files are not removed.
Revoke the controller on the website before retiring it permanently.
Older FPP versions cannot distinguish Reinstall from Uninstall: back up
settings and private data first, and be prepared to restore or re-pair.

## Release verification

On a test FPP: verify clean-state installation, Not paired with idle manager, code-only pairing, sync, local and remote requests, CSRF rejection, native password protection, outage recovery, revocation, uninstall and reinstall. Check that both lifecycle hooks are executable and that Donate remains unaffected. Do not perform destructive tests on the live display.

## Dependencies and logs

FPP 10 and newer install the required Debian packages (`python3-pil` and
`python3-websockets`) from the plugin's dependency declaration. For FPP 8/9,
which do not process this declaration, the installer checks the system Python
imports and installs only missing packages. The Online manager and controller
use the system Python; no production virtual environment or pip installation
is needed. An older unused virtual environment is not automatically deleted.
The developer-only requirements file is not used by the FPP installer.
If dependency setup fails, local Jukebox remains installed; resolve the
package problem and rerun setup. Uninstall does not directly remove shared
Python packages.

Find the single plugin log in FPP's log viewer or in
`<logDirectory>/plugin-fpp-jukebox.log`. Install/uninstall diagnostics, local
playback failures and Online connection/manager events append to this file.
FPP controls its rotation; uninstall leaves the log available for diagnosis.
The log intentionally omits song names, request URLs, response bodies, pairing
codes and tokens. Repeated Online error messages are rate-limited. The
Online status screen continues to show connection and synchronisation state.
