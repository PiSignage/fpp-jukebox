#!/bin/bash
# Explicit opt-in; does not replace existing provisioning.
set -euo pipefail
base=/home/fpp/media/plugins/fpp-jukebox/online
test "$(id -u)" = 0
if test -e /home/fpp/.fpp-jukebox-online/manager.json; then
    echo "Existing provisioning retained. Preparing dependencies and resuming installation."
    bash "$base/prepare-dependencies.sh"
    bash "$base/install-manager.sh"
    exit 0
fi
bash "$base/prepare-dependencies.sh"
runuser -u fpp -- "$base/.venv/bin/python" "$base/manager.py" provision-production
bash "$base/install-manager.sh"
