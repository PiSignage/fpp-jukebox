#!/bin/bash
# fpp-install.sh - Jukebox plugin installer
# Called by FPP when the plugin is installed or updated.

set -e

PLUGIN_DIR="$(cd -- "$(dirname -- "$0")/.." && pwd -P)"
PLUGIN_NAME="fpp-jukebox"

# Resolve FPP's logs directory the documented way (supports a relocated
# media directory) rather than hard-coding /home/fpp/media/logs, and use
# the single FPP-conformant log file (plugin-<repoName>.log) for both this
# install script and the daemon, per the plugin guidelines' logging rules.
. "$PLUGIN_DIR/scripts/paths.sh"
. "$PLUGIN_DIR/scripts/logging.sh"
trap 'rc=$?; if (( rc != 0 )); then log "Jukebox install failed (exit $rc)"; fi' EXIT

log "=== Jukebox install started (user=$(whoami), uid=$(id -u))"

# Stop the older Online process before moving its durable request journal.
bash "$PLUGIN_DIR/online/stop-manager.sh"
runuser -u fpp -- mkdir -p "$JUKEBOX_CONFIG_DIR"
log "Migrating Jukebox storage (retaining settings, statistics, queue and pairing)..."
runuser -u fpp -- python3 "$PLUGIN_DIR/scripts/storage.py" migrate \
    "$JUKEBOX_MEDIA_DIR" "$JUKEBOX_CONFIG_DIR" "$JUKEBOX_RAM_DIR" \
    --example "$PLUGIN_DIR/config/fpp-jukebox.json.example"

# Prepare and install an idle manager; no cloud pairing or enable on fresh install.
if ! bash "$PLUGIN_DIR/online/setup-production.sh"; then
    log "Online setup failed; local jukebox remains installed."
fi

log "=== Jukebox install complete ==="
exit 0
