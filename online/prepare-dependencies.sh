#!/bin/bash
# FPP 10+ installs declared packages before this hook. Older FPP releases
# don't process dependencies.packages, so install only missing Debian packages.
set -euo pipefail
base="$(cd -- "$(dirname -- "$0")" && pwd -P)"
test "$(id -u)" = 0
missing=()
for package in python3-pil python3-websockets; do
    if ! runuser -u fpp -- /usr/bin/python3 "$base/check-dependencies.py" "$package" >/dev/null 2>&1; then
        missing+=("$package")
    fi
done
if (( ${#missing[@]} )); then
    # A fallback for older/manual installs, not a general package upgrade.
    # No pip or private production virtual environment.
    DEBIAN_FRONTEND=noninteractive timeout 180 apt-get update
    DEBIAN_FRONTEND=noninteractive timeout 180 apt-get -y --no-install-recommends install "${missing[@]}"
fi
runuser -u fpp -- /usr/bin/python3 "$base/check-dependencies.py"
