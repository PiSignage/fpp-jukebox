# Optional production setup

Production origin: https://jukebox-online.fpp-zettle.co.uk.

## First installation
The normal plugin installer prepares Python dependencies and installs an idle manager. Open Jukebox Online in FPP and enter a website pairing code. No separate administration key or SSH command is needed. If automatic setup fails, rerun sudo bash /home/fpp/media/plugins/fpp-jukebox/online/setup-production.sh.

The manager uses an internal credential outside the web root. PHP derives a separate CSRF token from it; the internal credential is never rendered. FPP administration access is the trust boundary. Enable FPP password protection and use trusted HTTPS administration; without password protection any network user able to access the administration page can manage online pairing. Other local PHP code running as www-data can access the internal credential. This is not isolation from other plugins.

## Upgrade and reinstall
Existing provisioning and credentials are retained. An ordinary upgrade refreshes the installed manager. Reinstall restores the manager if private provisioning remains; after a successful uninstall the controller remains disabled until explicitly enabled. If setup was interrupted, rerun the setup command. It does not overwrite existing provisioning.

## Removal
Disable online access first. Uninstall stops and removes the optional systemd units and retains private credentials and the replay journal. Revoke the controller on the website if permanently retiring it. Forget pairing in FPP before uninstall if local credentials should be removed. Do not manually delete private state as part of a routine upgrade.

## Lifecycle verification (spare test FPP only)
- Fresh installation: local playback works, no controller paired, no manager provisioned.
- Explicit setup: key requested, manager installed, pairing succeeds.
- Upgrade: existing credentials retained, local and remote playback work.
- Disable and reboot: remote playback stays disabled.
- Uninstall: socket and service absent, private state retained.
- Reinstall: manager restored, remote playback remains disabled until enabled.
- Enable: existing valid pairing reconnects.
- Website unavailable: local playback works; reconnect after service recovery.
- Revocation: remote access stops and requires a new pairing.

Do not perform destructive tests on the live display.
