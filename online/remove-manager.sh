#!/bin/bash
set -euo pipefail
test "$(id -u)" = 0
for unit in fpp-jukebox-online-manager.socket fpp-jukebox-online-manager.service fpp-jukebox-online.service; do
    if [[ -f "/etc/systemd/system/$unit" ]]; then
        systemctl disable --now "$unit"
        rm -f "/etc/systemd/system/$unit"
    fi
done
systemctl daemon-reload
# Do not delete credentials or the replay journal. Explicit re-enable required.
if [[ -d /home/fpp/.fpp-jukebox-online ]]; then
    runuser -u fpp -- python3 -c 'import os,tempfile; from pathlib import Path; p=Path("/home/fpp/.fpp-jukebox-online"); fd,name=tempfile.mkstemp(dir=p); os.write(fd,b"{\"enabled\":false}"); os.close(fd); os.replace(name,p/"enabled.json")'
fi
