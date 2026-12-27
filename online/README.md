# Optional online controller — Stage 7A/B foundation

Development only. Do not install on the live display yet. This controller is deliberately read-only: it never claims requests or sends playback/queue commands. It publishes availability=false until Stage 7C. Pairing replaces credentials on the chosen cloud show; use a disposable show.

Run as the unprivileged FPP user, with Python 3.10+ and a separate virtual environment:
```sh
cd ~/media/plugins/fpp-jukebox
python3 -m venv online/.venv
online/.venv/bin/pip install -r online/requirements.txt
online/.venv/bin/python -m unittest discover -s online
online/.venv/bin/python online/controller.py pair --url https://YOUR-TEST-HOST
online/.venv/bin/python online/controller.py run
```
The server must expose trusted HTTPS and WSS; the Windows Herd .test address is not automatically accessible from FPP. Credentials are stored in ~/.fpp-jukebox-online/credentials.json with restricted permissions. Run the status command to inspect sync state. Stop with Ctrl+C. Revoke the controller in the website before using forget to delete local credentials.

The local API is loopback-only from this process; if FPP requires authentication on loopback, integration needs additional configuration. No automatic service installation or web admin settings are included yet. Artwork is converted to JPEG within server limits; unsupported artwork is skipped and retried. No local playback state is modified.

## Optional systemd service

On a spare FPP with the standard /home/fpp layout, after creating the virtual environment and pairing as fpp, review the unit and run:

```sh
sudo install -m 0644 online/fpp-jukebox-online.service /etc/systemd/system/fpp-jukebox-online.service
sudo systemctl daemon-reload
sudo systemctl enable --now fpp-jukebox-online
sudo systemctl status fpp-jukebox-online
```

Disable with `sudo systemctl disable --now fpp-jukebox-online`. Stop before re-pairing. The unit is not installed automatically. The Jukebox Online FPP menu shows sanitized runtime diagnostics only. Web pairing and privileged service controls are deferred until the FPP administration authentication and permission model can be tested. The unit assumes the standard fpp user and home directory; verify on the target device. No live display changes are required.

## Optional web administration manager

On a spare FPP, as fpp, run `online/.venv/bin/python online/manager.py provision` to configure a trusted HTTPS origin and a unique strong administration key. Then explicitly run `sudo bash online/install-manager.sh`. This replaces the earlier standalone service with an unprivileged manager; it starts disabled unless previously enabled through the manager. The FPP page requires the key for every action. Use a trusted HTTPS FPP admin connection. No sudo or shell execution is exposed through PHP. The website origin is deliberately provisioned through SSH, not accepted from a browser. Revoke on the website before forgetting credentials. To remove the manager, disable and stop both manager.socket and manager.service (full names fpp-jukebox-online-manager.socket and fpp-jukebox-online-manager.service), remove their unit files and daemon-reload. Credentials remain unless explicitly forgotten. Verify www-data is the actual PHP group on the target FPP. Do not install on the live display. Automatic upgrade/uninstall hooks and live refresh remain outstanding.

### Private LAN development (test credentials only)

Use Laravel on port 8000 and Reverb on 8080. Set REVERB_HOST to the same private IPv4 address as the Laravel origin and REVERB_SCHEME=http. Explicitly opt in using `python controller.py pair --url http://192.168.1.132:8000 --development` or `python manager.py provision --development` before installing/restarting the manager. Run as fpp using the online virtual environment. HTTP and WS are unencrypted; use isolated test credentials and revoke them afterwards. Plaintext WebSocket discovery must match the private IPv4 API host. HTTPS/WSS remain the default, with certificate verification and no redirect following. Reprovision and pair without the flag for production. Do not run the standalone controller and manager simultaneously.
