#!/bin/bash
# fpp-install.sh - Jukebox plugin installer
# Called by FPP when the plugin is installed or updated.

set -e

PLUGIN_DIR="$(dirname "$0")"
PLUGIN_NAME="fpp-jukebox"

# Resolve FPP's logs directory the documented way (supports a relocated
# media directory) rather than hard-coding /home/fpp/media/logs, and use
# the single FPP-conformant log file (plugin-<repoName>.log) for both this
# install script and the daemon, per the plugin guidelines' logging rules.
: "${FPPDIR:=/opt/fpp}"
. "${FPPDIR}/scripts/common" 2>/dev/null || true
LOGDIR="$(getSetting logDirectory 2>/dev/null)"
LOGDIR="${LOGDIR:-/home/fpp/media/logs}"
LOGFILE="${LOGDIR}/plugin-${PLUGIN_NAME}.log"

log() {
    local msg="[$(date '+%Y-%m-%d %H:%M:%S')] $*"
    mkdir -p "$LOGDIR" 2>/dev/null || true
    echo "$msg" >> "$LOGFILE" 2>/dev/null || echo "$msg"
}

log "=== Jukebox install started (user=$(whoami), , uid=$(id -u))"

# ── Create media directories ──
# (log() already mkdir -p's $LOGDIR on every call)
# Do this FIRST so the media log path is available.
mkdir -p /home/fpp/media/config
mkdir -p /home/fpp/media/images

# ── Make scripts executable ──
log "Setting script permissions..."
chmod +x "${PLUGIN_DIR}/scripts/"*.sh 2>/dev/null || true

# ── Change logfile owner to fpp ──
chown fpp:fpp "${LOGFILE}"

PLUGIN_PATH="/home/fpp/media/plugins/${PLUGIN_NAME}"
log "Plugin Path: ${PLUGIN_PATH}"

# ── Write default config if none exists ── 
CONFIG="/home/fpp/media/config/plugin.${PLUGIN_NAME}.json"
if [[ ! -f "$CONFIG" ]]; then
    log "Write default config to $CONFIG"
    cp "${PLUGIN_PATH}/config/${PLUGIN_NAME}.json.example" "$CONFIG" 2>/dev/null || \
cat > "$CONFIG" <<'JSONEOF'
{
    "enabled": true,
    "title": "Jukebox",
    "scheduleEnabled": false,
    "schedules": [
        {
            "start": "18:00",
            "end": "20:00"
        }
    ],
    "lockoutSeconds": 30,
    "lockoutStarts": "play",
    "queueEnabled": false,
    "queueLimit": 5,
    "allowDuplicateQueueSongs": false,
    "contentType": "sequence",
    "backgroundType": "sequence",
    "backgroundSequence": "",
    "clockFormat": "24",
    "showSongProgress": true,
    "qrcode": {
        "enabled": false,
        "buttonText": "Support Our Charity",
        "title": "Support Our Charity",
        "url": "",
        "message": "Scan the QR code with your phone to visit our page."
    },
    "theme": {
        "preset": "default",
        "background": "#111111",
        "cardBackground": "#222222",
        "panelBackground": "#252525",
        "text": "#ffffff",
        "accent": "#ffffff",
        "accentText": "#000000",
        "playingBorder": "#ffffff",
        "queuedBorder": "#b0b0b0"
    },
    "ui": {
        "hideClock": false,
        "hideAttractScreen": false,
        "layout": "grid",
        "highlightPlaying": true,
        "highlightQueued": true,
        "showQueuePositions": true,
        "showMostPopular": true
    },
    "sequences": []
}
JSONEOF
fi

# ── Write default stats if none exists ──
STATS="/home/fpp/media/config/plugin.${PLUGIN_NAME}-stats.json"
if [[ ! -f "$STATS" ]]; then
    log "Write default stats to $STATS"
    cp "${PLUGIN_PATH}/config/${PLUGIN_NAME}-stats.json.example" "$STATS" 2>/dev/null || \
cat > "$STATS" <<'JSONEOF'
{
    "totalPlays": 0,
    "sequences": []
}
JSONEOF
fi

# ── Change config files owner to fpp ──
chown fpp:fpp "${CONFIG}"
chown fpp:fpp "${STATS}"

PLACEHOLDERIMAGE=/home/fpp/media/images/placeholder.jpg
if [[ ! -f "$PLACEHOLDERIMAGE" ]]; then
	log "=== Jukebox Placehoolder image not found, Copy placeholder image to images folder ==="
	cp "${PLUGIN_PATH}/assets/img/placeholder.jpg" "${PLACEHOLDERIMAGE}"
	chown fpp:fpp "${PLACEHOLDERIMAGE}"
else
    log "=== Jukebox Place holder image found ==="
fi

# Prepare dependencies without enabling online access or changing credentials.
# Fresh installations remain local-only until explicitly provisioned.
if ! runuser -u fpp -- "${PLUGIN_PATH}/online/.venv/bin/python" -c "import websockets, PIL" >/dev/null 2>&1; then
    log "Preparing optional online dependencies..."
    if ! bash "${PLUGIN_PATH}/online/prepare-dependencies.sh"; then
        log "Online dependency preparation failed; local jukebox remains installed."
    fi
fi

# Only refresh an explicitly installed online integration.
if [[ -f /etc/systemd/system/fpp-jukebox-online-manager.service ]]; then
    log "Refreshing existing online manager..."
    if ! bash "${PLUGIN_PATH}/online/refresh-manager.sh"; then
        log "Online manager refresh failed; local jukebox remains installed."
    fi
elif [[ -f /home/fpp/.fpp-jukebox-online/manager.json ]]; then
    log "Restoring previously provisioned online manager..."
    if ! bash "${PLUGIN_PATH}/online/install-manager.sh"; then
        log "Online manager restoration failed; local jukebox remains installed."
    fi
fi

log "=== Jukebox install complete ==="

exit 0