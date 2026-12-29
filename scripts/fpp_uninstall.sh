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

. "$PLUGIN_DIR/scripts/paths.sh"
reinstall=()
if [[ "${FPP_PLUGIN_REINSTALL:-0}" == "1" ]]; then
    reinstall=(--reinstall)
fi
runuser -u fpp -- python3 "$PLUGIN_DIR/scripts/storage.py" uninstall \
    "$JUKEBOX_MEDIA_DIR" "$JUKEBOX_CONFIG_DIR" "$JUKEBOX_RAM_DIR" "${reinstall[@]}"

# Never remove the generic shared placeholder or user-selected artwork.
log "=== Jukebox uninstall complete ==="
