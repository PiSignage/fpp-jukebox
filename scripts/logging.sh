#!/bin/bash
# Append as the FPP user, never as root to a player-writable path.
# Reopen for each message so FPP controls rotation.
log() {
    local msg="[$(date '+%Y-%m-%d %H:%M:%S')] $*"
    if runuser -u fpp -- mkdir -p "$JUKEBOX_LOG_DIR" 2>/dev/null; then
        printf '%s\n' "$msg" | runuser -u fpp -- tee -a "$JUKEBOX_LOG_FILE" >/dev/null 2>&1 || true
    fi
    printf '%s\n' "$msg"
}
