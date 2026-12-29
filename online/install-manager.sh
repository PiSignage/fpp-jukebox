#!/bin/bash
# Install/update the local administration manager, tied to the FPP lifecycle.
set -euo pipefail
base="$(cd -- "$(dirname -- "$0")" && pwd -P)"
test "$(id -u)" = 0
test -x "$base/.venv/bin/python"
test -f /home/fpp/.fpp-jukebox-online/manager.json
runuser -u fpp -- "$base/.venv/bin/python" -c 'import websockets, PIL'

# Stop older units and remove any independent boot enablement first.
bash "$base/stop-manager.sh"
rm -f /etc/systemd/system/fpp-jukebox-online.service
install -m 0644 "$base/fpp-jukebox-online-manager.socket" /etc/systemd/system/
install -m 0644 "$base/fpp-jukebox-online-manager.service" /etc/systemd/system/
systemctl daemon-reload
# FPP's postStart hook handles boot/restart. When installing or updating on
# a running player, also activate the new version without restarting FPP.
if systemctl is-active --quiet fppd.service; then
    systemctl start fpp-jukebox-online-manager.socket fpp-jukebox-online-manager.service
fi
