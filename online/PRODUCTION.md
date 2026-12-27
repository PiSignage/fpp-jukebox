# Optional production setup

Production origin: https://jukebox-online.fpp-zettle.co.uk.

## First installation
The normal plugin installer prepares optional Python dependencies as fpp. It does not create a cloud account, pair a controller or enable remote playback. Local playback remains available if dependency preparation fails.

To opt in, run on FPP:
```sh
sudo bash /home/fpp/media/plugins/fpp-jukebox/online/setup-production.sh
```
Choose a unique administration key of at least 20 characters. Do not reuse your website password. Open Jukebox Online in FPP, generate a pairing code on the production website and enter the code and key. Successful production pairing enables synchronisation.

The separate key is retained because FPP authentication and CSRF coverage for direct plugin PHP requests have not been verified. The Unix socket group alone is not an administrator authentication boundary. Never expose FPP administration to the public internet. Use a trusted HTTPS administration connection.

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
