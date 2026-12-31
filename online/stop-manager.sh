#!/bin/bash
# Used by install/update/uninstall (never by synchronous FPP lifecycle hooks).
set -euo pipefail
units=()
for unit in fpp-jukebox-online-manager.socket fpp-jukebox-online-manager.service fpp-jukebox-online.service; do
    if systemctl cat "$unit" >/dev/null 2>&1; then
        units+=("$unit")
    fi
done
if (( ${#units[@]} )); then
    # One transaction prevents socket activation during teardown.
    systemctl stop "${units[@]}"
    for unit in "${units[@]}"; do
        # The current manager and socket intentionally have no [Install]
        # section. Only remove actual legacy boot enablement; attempting to
        # disable static units prints a misleading warning.
        state="$(systemctl is-enabled "$unit" 2>/dev/null)" || true
        case "$state" in
            enabled|linked) systemctl disable "$unit";;
            enabled-runtime|linked-runtime) systemctl disable --runtime "$unit";;
        esac
    done
fi
