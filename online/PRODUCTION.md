# Jukebox Online production guide

Jukebox Online is optional. Local touchscreen playback does not require an account or internet connection.

## Getting started

1. Install or update FPP Jukebox through FPP Plugin Manager using a release that includes Online support.
2. Configure enabled songs, artwork, availability and queue settings in FPP.
3. Register at https://jukebox-online.fpp-zettle.co.uk and create a show.
4. Open the show's Controller page and generate a single-use pairing code (valid for ten minutes).
5. Open Jukebox Online in FPP, enter the code and connect. No separate administration key is required.
6. Wait for Connected, WebSocket subscription and song synchronisation. Open the visitor URL or scan its QR code and request a song.

Pairing replaces the previous controller for that show. Keep codes private. FPP remains authoritative for availability, playback and the queue.

## Connection management

- Sync Now requests a fresh catalogue and state sync.
- Disconnect disables the online connection without forgetting pairing.
- Enable reconnects using retained credentials.
- Restart restarts the controller when enabled.
- Forget pairing removes local pairing; revoke the controller on the website when retiring it.

## Troubleshooting

If setup is unavailable, rerun the plugin installer. Advanced recovery on FPP: sudo bash /home/fpp/media/plugins/fpp-jukebox/online/setup-production.sh.
If offline, check internet access, DNS, system clock and HTTPS/WSS connectivity. No inbound port forwarding is needed. If authentication fails, generate a new code. If artwork fails, check the configured local image and use Sync Now.
Local playback remains available during an internet outage, subject to FPP settings. Expired remote requests are not intended to replay.

## Security and privacy

Enable FPP password protection and restrict administration to a trusted network. Use HTTPS where available. Do not expose FPP administration or its local API directly to the internet.
The manager uses an internal credential outside the web root; PHP derives a separate CSRF token. Local processes with access to the credential (including other plugins running as fpp) are trusted. This is not isolation between plugins.
Online sends enabled song metadata, artwork, relevant configuration, playback and queue state to the website. Visitor links are public; do not include private information in titles, images or donation links. Sequence files are not uploaded by the online controller.

## Upgrade, uninstall and reinstall

Upgrades retain existing configuration, pairing and the connection setting. The local manager starts with FPP and stops with FPP; it is not independently enabled at boot. Updates replace the old manager and restart it only when FPP is running. Uninstall removes the manager, socket and local administration key. FPP 10.4+ Reinstall preserves the connection setting; an ordinary uninstall disables the retained pairing. Older FPP versions do not distinguish Reinstall from Uninstall, so explicitly Enable after reinstalling. Revoke on the website and forget locally before permanently retiring a controller.
Keep backups private. Do not delete private state during routine upgrades.

## Release verification

On a test FPP: verify clean-state installation, Not paired with idle manager, code-only pairing, sync, local and remote requests, CSRF rejection, native password protection, outage recovery, revocation, uninstall and reinstall. Check that both lifecycle hooks are executable and that Donate remains unaffected. Do not perform destructive tests on the live display.
