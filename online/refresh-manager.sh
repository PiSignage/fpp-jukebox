#!/bin/bash
set -euo pipefail
base=/home/fpp/media/plugins/fpp-jukebox/online
test "$(id -u)" = 0
test -x "$base/.venv/bin/python"
test -f /etc/systemd/system/fpp-jukebox-online-manager.service
# Preserve systemd enablement and the persisted controller enabled flag.
active=false
if systemctl is-active --quiet fpp-jukebox-online-manager.service; then active=true; fi
install -m 0644 "$base/fpp-jukebox-online-manager.service" /etc/systemd/system/
install -m 0644 "$base/fpp-jukebox-online-manager.socket" /etc/systemd/system/
systemctl daemon-reload
if "$active"; then systemctl restart fpp-jukebox-online-manager.service; fi
