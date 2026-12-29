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
        systemctl disable "$unit"
    done
fi
