#!/bin/bash
# Explicit opt-in, standard FPP layout. Run as root after provisioning as fpp.
set -euo pipefail
base=/home/fpp/media/plugins/fpp-jukebox/online
test "$(id -u)" = 0
test -x "$base/.venv/bin/python"
test -f /home/fpp/.fpp-jukebox-online/manager.json
runuser -u fpp -- "$base/.venv/bin/python" -c 'import websockets, PIL'
if systemctl cat fpp-jukebox-online.service >/dev/null 2>&1; then
    systemctl disable --now fpp-jukebox-online.service
fi
install -m 0644 "$base/fpp-jukebox-online-manager.socket" /etc/systemd/system/
install -m 0644 "$base/fpp-jukebox-online-manager.service" /etc/systemd/system/
systemctl daemon-reload
systemctl enable --now fpp-jukebox-online-manager.socket fpp-jukebox-online-manager.service
