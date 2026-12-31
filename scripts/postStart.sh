#!/bin/bash
# FPP waits for this hook. Queue service startup and return immediately.
if [[ -f /etc/systemd/system/fpp-jukebox-online-manager.service && -f /etc/systemd/system/fpp-jukebox-online-manager.socket ]]; then
    systemctl --no-block start fpp-jukebox-online-manager.socket fpp-jukebox-online-manager.service || true
fi
