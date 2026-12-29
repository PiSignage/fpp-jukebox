#!/bin/bash
# Idempotent automatic setup; never replace an existing pairing.
set -euo pipefail
base="$(cd -- "$(dirname -- "$0")" && pwd -P)"
test "$(id -u)" = 0
# If dependency setup or provisioning fails, the previous Online process
# must not keep running against files that have already been updated.
bash "$base/stop-manager.sh"
# On failure remove stale service definitions; retain the private pairing for a
# later retry. Local playback remains independent of optional Online setup.
trap 'rc=$?; if (( rc != 0 )); then bash "$base/remove-manager.sh" || true; fi' EXIT
if ! runuser -u fpp -- "$base/.venv/bin/python" -c 'import websockets, PIL' >/dev/null 2>&1; then
    bash "$base/prepare-dependencies.sh"
fi
# Root-controlled directory outside the web root. PHP and manager can read the
# credential; it is never returned to the browser.
python3 - <<'PY'
import os, stat, pwd, grp, secrets, tempfile
from pathlib import Path
directory=Path("/etc/fpp-jukebox-online")
directory.mkdir(mode=0o755, exist_ok=True)
st=directory.lstat()
if not stat.S_ISDIR(st.st_mode) or st.st_uid != 0 or st.st_mode & 0o022:
    raise RuntimeError("Unsafe service credential directory")
# FPP installation hooks may run with umask 077; mkdir mode is masked.
# Allow traversal only; the credential itself remains restricted to 0640.
directory.chmod(0o755)
path=directory/"admin.key"
if path.exists() or path.is_symlink():
    st=path.lstat()
    if not stat.S_ISREG(st.st_mode) or st.st_uid != pwd.getpwnam("fpp").pw_uid or st.st_gid != grp.getgrnam("www-data").gr_gid or stat.S_IMODE(st.st_mode)!=0o640:
        raise RuntimeError("Unsafe service credential file")
else:
    fd,tmp=tempfile.mkstemp(dir=directory)
    try:
        with os.fdopen(fd,"w") as f:
            f.write(secrets.token_hex(32)+"\n")
            f.flush()
            os.fsync(f.fileno())
            os.fchown(f.fileno(),pwd.getpwnam("fpp").pw_uid,grp.getgrnam("www-data").gr_gid)
            os.fchmod(f.fileno(),0o640)
        os.replace(tmp,path)
    finally:
        if os.path.exists(tmp): os.unlink(tmp)
PY
. "$base/../scripts/paths.sh"
runuser -u fpp -- env FPP_JUKEBOX_DATA_DIR="$JUKEBOX_DATA_DIR" "$base/.venv/bin/python" "$base/manager.py" provision-automatic
bash "$base/install-manager.sh"
