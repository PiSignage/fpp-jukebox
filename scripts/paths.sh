#!/bin/bash
# Source from plugin scripts. FPP's common supplies relocated media/config paths.
JUKEBOX_PLUGIN_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd -P)"
case $- in *u*) jukebox_restore_nounset=1; set +u;; *) jukebox_restore_nounset=0;; esac
: "${FPPDIR:=/opt/fpp}"
if [[ -r "${FPPDIR}/scripts/common" ]]; then
    . "${FPPDIR}/scripts/common" 2>/dev/null || true
fi
JUKEBOX_MEDIA_DIR="${MEDIADIR:-$(dirname "$(dirname "$JUKEBOX_PLUGIN_DIR")")}"
JUKEBOX_CONFIG_DIR="${CFGDIR:-$JUKEBOX_MEDIA_DIR/config}"
JUKEBOX_DATA_DIR="$JUKEBOX_MEDIA_DIR/plugindata/fpp-jukebox"
JUKEBOX_LOG_DIR="${LOGDIR:-$JUKEBOX_MEDIA_DIR/logs}"
JUKEBOX_LOG_FILE="$JUKEBOX_LOG_DIR/plugin-fpp-jukebox.log"
JUKEBOX_RAM_DIR="/dev/shm/fpp-jukebox"
if [[ "$jukebox_restore_nounset" == 1 ]]; then set -u; fi
