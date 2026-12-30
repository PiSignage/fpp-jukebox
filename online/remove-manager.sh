#!/bin/bash
# Stop and remove every Online service/socket created by this plugin.
set -euo pipefail
test "$(id -u)" = 0
base="$(cd -- "$(dirname -- "$0")" && pwd -P)"
bash "$base/stop-manager.sh"
for unit in fpp-jukebox-online-manager.socket fpp-jukebox-online-manager.service fpp-jukebox-online.service; do
    rm -f "/etc/systemd/system/$unit"
done
systemctl daemon-reload
# This key is regenerated during installation. Unlike pairing credentials, it
# is only a local service credential and must not be left outside plugin storage.
rm -f /etc/fpp-jukebox-online/admin.key
rmdir /etc/fpp-jukebox-online 2>/dev/null || true
