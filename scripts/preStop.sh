#!/bin/bash
# Stop the socket as well as the manager so it cannot reactivate on a request.
# Never wait for the controller or systemd inside an FPP hook.
units=()
for unit in fpp-jukebox-online-manager.socket fpp-jukebox-online-manager.service; do
    if [[ -f "/etc/systemd/system/$unit" ]]; then
        units+=("$unit")
    fi
done
if (( ${#units[@]} )); then
    systemctl --no-block stop "${units[@]}" || true
fi
