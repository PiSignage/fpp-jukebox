#!/bin/bash
# Use the same upgrade path for active and inactive installations.
set -euo pipefail
base="$(cd -- "$(dirname -- "$0")" && pwd -P)"
exec bash "$base/install-manager.sh"
