#!/bin/bash
# Explicit opt-in; does not replace existing provisioning.
set -euo pipefail
base=/home/fpp/media/plugins/fpp-jukebox/online
test "$(id -u)" = 0
if test -e /home/fpp/.fpp-jukebox-online/manager.json; then
    echo "Existing provisioning retained. Use the existing manager or migrate explicitly."
    exit 1
fi
runuser -u fpp -- python3 -m venv "$base/.venv"
runuser -u fpp -- "$base/.venv/bin/python" -m pip install -r "$base/requirements.txt"
runuser -u fpp -- "$base/.venv/bin/python" "$base/manager.py" provision-production
bash "$base/install-manager.sh"
