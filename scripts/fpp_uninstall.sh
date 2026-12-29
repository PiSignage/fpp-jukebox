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

# Stop optional services before removing plugin files; retain private settings.
if [[ -f /etc/systemd/system/fpp-jukebox-online-manager.service || -f /etc/systemd/system/fpp-jukebox-online-manager.socket || -f /etc/systemd/system/fpp-jukebox-online.service ]]; then
    log "Stopping and removing online manager and socket..."
    bash "$PLUGIN_DIR/online/remove-manager.sh"
    log "Online manager and socket removed; private pairing retained."
fi

# Never remove the generic shared placeholder: ownership cannot be established.

log "=== Jukebox uninstall complete. Config and media left in place. ==="
