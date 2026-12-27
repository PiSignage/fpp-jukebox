#!/bin/bash
# Optional dependencies only. Never provision or enable a controller here.
set -euo pipefail
base=/home/fpp/media/plugins/fpp-jukebox/online
test "$(id -u)" = 0
if ! test -x "$base/.venv/bin/python"; then
    runuser -u fpp -- python3 -m venv "$base/.venv"
fi
runuser -u fpp -- timeout 180 "$base/.venv/bin/python" -m pip --disable-pip-version-check --retries 1 --timeout 15 install -r "$base/requirements.txt"
runuser -u fpp -- "$base/.venv/bin/python" -c 'import websockets, PIL'
