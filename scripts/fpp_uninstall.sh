#!/bin/bash
# fpp-uninstall.sh - Jukebox plugin uninstaller
# Called by FPP when the plugin is removed. Mirrors fpp_install.sh's

set -e

PLUGIN_DIR="$(cd -- "$(dirname -- "$0")/.." && pwd -P)"
PLUGIN_NAME="fpp-jukebox"

log() {
    echo "[$(date '+%Y-%m-%d %H:%M:%S')] $*"
}

trap 'rc=$?; if [ "$rc" -ne 0 ]; then log "Jukebox uninstall failed (exit $rc)"; fi' EXIT
log "=== Jukebox uninstall started ==="

# Remove manager/socket and the local administration key even after an
# interrupted installation. Re-running this command is safe.
bash "$PLUGIN_DIR/online/remove-manager.sh"

# The separate storage-migration stage will handle legacy private state.
# Retain existing show configuration and pairing for now, but do not leave
# the Online controller enabled after a genuine removal.
if [[ "${FPP_PLUGIN_REINSTALL:-0}" != "1" && -d /home/fpp/.fpp-jukebox-online ]]; then
    runuser -u fpp -- python3 -c 'import os,tempfile; from pathlib import Path; p=Path("/home/fpp/.fpp-jukebox-online"); fd,name=tempfile.mkstemp(dir=p); os.write(fd,b"{\"enabled\":false}"); os.close(fd); os.replace(name,p/"enabled.json")'
fi

# Never remove the generic shared placeholder: ownership cannot be established.
log "=== Jukebox uninstall complete. Config and media left in place. ==="
