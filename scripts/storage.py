"""Migrate plugin-owned storage as the unprivileged FPP user, never as root."""
import argparse
from contextlib import contextmanager, nullcontext
import fcntl
import json
import os
from pathlib import Path
import shutil
import stat
import tempfile

NAME = "fpp-jukebox"
CONFIG_NAME = "plugin." + NAME
SETTINGS_NAME = CONFIG_NAME + ".json"
ONLINE_FILES = (
    "manager.json", "credentials.json", "enabled.json", "requests.sqlite3",
    "requests.sqlite3-journal", "requests.sqlite3-wal", "requests.sqlite3-shm",
)
STATS_SUFFIXES = ("", "-journal", "-wal", "-shm")
LEGACY_STATS_FILES = tuple(CONFIG_NAME + "-stats.sqlite" + suffix for suffix in STATS_SUFFIXES)
OLD_CONFIG_FILES = (
    CONFIG_NAME, CONFIG_NAME + "-stats.json",
    CONFIG_NAME + "-queue", CONFIG_NAME + "-advance.json", CONFIG_NAME + "-lockout.json",
    *LEGACY_STATS_FILES,
)


def present(path):
    return path.exists() or path.is_symlink()


def owned_dir(path, mode):
    path.mkdir(mode=mode, parents=True, exist_ok=True)
    st = path.lstat()
    if not stat.S_ISDIR(st.st_mode) or st.st_uid != os.geteuid():
        raise RuntimeError("Unsafe plugin storage directory")
    path.chmod(mode)


def read_regular(path):
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(fd, "rb") as stream:
        if not stat.S_ISREG(os.fstat(stream.fileno()).st_mode):
            raise RuntimeError("Invalid plugin storage file")
        return stream.read()


def sync_dir(path):
    fd = os.open(path, os.O_RDONLY | os.O_DIRECTORY)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)


def write_new(path, content):
    # Caller holds the migration locks. Never replace an existing destination.
    if present(path):
        if read_regular(path) != content:
            raise RuntimeError("Conflicting plugin files; migration stopped without overwriting data")
        path.chmod(0o600)
        sync_dir(path.parent)
        return
    fd, name = tempfile.mkstemp(prefix=".migration-", dir=path.parent)
    tmp = Path(name)
    try:
        with os.fdopen(fd, "wb") as stream:
            stream.write(content)
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(tmp, path)
        sync_dir(path.parent)
    finally:
        tmp.unlink(missing_ok=True)


def move_file(source, target, transform=lambda content: content):
    if present(source):
        write_new(target, transform(read_regular(source)))
        source.unlink()
        sync_dir(source.parent)


def setting_bytes(raw, native=False):
    # Extract the GC2C native setting unchanged rather than round-tripping
    # numbers, unknown keys or Unicode through another JSON encoder.
    content = raw.decode("utf-8").strip()
    if native:
        key, separator, value = content.partition("=")
        if separator and key.strip() == "jukeboxConfig":
            content = value.strip()
            if content.startswith('"{') and content.endswith('}"'):
                content = content[1:-1]

    def reject_constant(value):
        raise ValueError("Invalid JSON constant in Jukebox settings")

    value = json.loads(content, parse_constant=reject_constant)
    if not isinstance(value, dict):
        raise ValueError("The existing Jukebox settings are not a JSON object")
    return (content + "\n").encode("utf-8")


def settings_signature(content):
    # Ignore only JSON formatting and object key order. Preserve number
    # spellings and types instead of rounding large values to floats or
    # comparing booleans as integers.
    return json.loads(content, parse_int=lambda number: ("int", number),
                      parse_float=lambda number: ("float", number))


def migrate_settings(config, sources, example):
    """Restore standalone JSON, keeping all copies if settings conflict."""
    target = config / SETTINGS_NAME
    candidates = []
    for directory in sources:
        for name in (SETTINGS_NAME, CONFIG_NAME):
            path = directory / name
            if present(path):
                candidates.append((path, setting_bytes(read_regular(path), native=name == CONFIG_NAME)))
    if candidates:
        content = candidates[0][1]
        signature = settings_signature(content)
        if any(settings_signature(candidate) != signature for _, candidate in candidates):
            raise RuntimeError("Conflicting Jukebox settings; migration stopped without overwriting data")
        if present(target):
            # Preserve existing valid JSON byte-for-byte, including formatting.
            target.chmod(0o600)
            sync_dir(target.parent)
        else:
            write_new(target, content)
        for source, _ in candidates:
            if source != target:
                source.unlink()
                sync_dir(source.parent)
    else:
        write_new(target, setting_bytes(read_regular(example)))


@contextmanager
def lock_file(path):
    fd = os.open(path, os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW, 0o600)
    try:
        if not stat.S_ISREG(os.fstat(fd).st_mode):
            raise RuntimeError("Invalid playback lock")
        fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        yield
    finally:
        os.close(fd)


def migrate_online(legacy, target):
    if not present(legacy):
        owned_dir(target, 0o700)
        return
    st = legacy.lstat()
    if not stat.S_ISDIR(st.st_mode) or st.st_uid != os.geteuid():
        raise RuntimeError("Unsafe legacy Online directory")
    # A legacy standalone controller must not be running. The systemd manager
    # has already been stopped by the installer before we copy SQLite state.
    with lock_file(legacy / "controller.lock"):
        names = [name for name in ONLINE_FILES if present(legacy / name)]
        if not present(target):
            stage = Path(tempfile.mkdtemp(prefix=".online-migration-", dir=target.parent))
            try:
                for name in names:
                    write_new(stage / name, read_regular(legacy / name))
                sync_dir(stage)
                os.rename(stage, target)
                sync_dir(target.parent)
            finally:
                if stage.exists():
                    shutil.rmtree(stage)
        else:
            owned_dir(target, 0o700)
            # Never combine a different credential identity and replay journal.
            # Only a byte-identical interrupted migration can be resumed.
            for name in names:
                if not present(target / name) or read_regular(legacy / name) != read_regular(target / name):
                    raise RuntimeError("Conflicting Online state; migration stopped without replacing pairing")
                (target / name).chmod(0o600)
            sync_dir(target)
        for name in names:
            (legacy / name).unlink()
        for name in ("status.json",):
            (legacy / name).unlink(missing_ok=True)
    (legacy / "controller.lock").unlink(missing_ok=True)
    # Do not remove any unknown legacy user files during an update.
    try:
        legacy.rmdir()
    except OSError:
        pass


def legacy_config_dirs(media, config):
    # The old touchscreen API used the plugin's sibling media/config, while
    # the admin page already respected FPP's configDirectory.
    fallback = media / "config"
    return [config, fallback] if config.resolve() != fallback.resolve() and fallback.is_dir() else [config]


class StatisticsMigrationConflict(RuntimeError):
    pass


def migrate_legacy_statistics(sources, data):
    """Move the old Enhanced Statistics database as one logical file group.

    Both old and new playback locks are held, and the v2 ready marker has
    not been published. A partial copy can resume only if bytes match.
    """
    groups = [
        directory for directory in sources
        if any(present(directory / name) for name in LEGACY_STATS_FILES)
    ]
    if not groups:
        return
    if len(groups) != 1 or not present(groups[0] / LEGACY_STATS_FILES[0]):
        raise StatisticsMigrationConflict("Conflicting or incomplete legacy statistics databases")
    directory = groups[0]
    files = [(directory / name, data / ("stats.sqlite" + suffix))
             for name, suffix in zip(LEGACY_STATS_FILES, STATS_SUFFIXES)
             if present(directory / name)]
    # Preflight every existing destination before publishing any new copy.
    for source, target in files:
        if present(target) and read_regular(target) != read_regular(source):
            raise StatisticsMigrationConflict("Conflicting statistics databases")
    # A journal/WAL belongs to its matching database. Copy all before deleting
    # any source; remove the primary file last so an interruption can resume.
    for source, target in files:
        write_new(target, read_regular(source))
    for source, _ in reversed(files):
        source.unlink()
        sync_dir(source.parent)


def migrate(media, config, ram, legacy, old_lock, example):
    data = media / "plugindata" / NAME
    owned_dir(data, 0o700)
    owned_dir(ram, 0o755)
    ready = data / "storage-v2.ready"
    with lock_file(ram / "playback.lock"):
        if present(ready):
            # No repeated legacy import: old files cannot resurrect settings.
            if read_regular(ready) != b"2\n":
                raise RuntimeError("Invalid Jukebox storage version")
            # An older Enhanced Statistics trial may coexist with newer
            # JSON counters. Do not silently prefer or merge either history.
            if any(present(directory / name)
                   for directory in legacy_config_dirs(media, config)
                   for name in LEGACY_STATS_FILES):
                raise StatisticsMigrationConflict("Legacy SQLite history conflicts with existing GC2 storage")
            # The storage layout has not changed. Convert only the active
            # settings file, even on machines already migrated to v2.
            migrate_settings(config, [config], example)
            owned_dir(data / "online", 0o700)
            return
        # Coordinate with the previous API only when there is legacy state.
        # Never create a loose /tmp lock on a fresh installation.
        sources = legacy_config_dirs(media, config)
        has_legacy = present(old_lock) or any(
            present(directory / name) for directory in sources for name in (SETTINGS_NAME, *OLD_CONFIG_FILES))
        with (lock_file(old_lock) if has_legacy else nullcontext()):
            migrate_legacy_statistics(sources, data)
            migrate_settings(config, sources, example)
            for old, new in (
                (CONFIG_NAME + "-stats.json", data / "stats.json"),
                (CONFIG_NAME + "-queue", data / "queue.json"),
                (CONFIG_NAME + "-advance.json", data / "advance.json"),
                (CONFIG_NAME + "-lockout.json", ram / "lockout.json"),
            ):
                for directory in sources:
                    move_file(directory / old, new)
            if not present(data / "stats.json"):
                write_new(data / "stats.json", b'{"totalPlays":0,"sequences":[],"daily":[]}\n')
            migrate_online(legacy, data / "online")
            write_new(ready, b"2\n")
        if has_legacy:
            old_lock.unlink(missing_ok=True)


def remove_owned_dir(path):
    if path.is_symlink():
        raise RuntimeError("Refusing to traverse a symlink during uninstall")
    if path.exists():
        if not path.is_dir() or path.stat().st_uid != os.geteuid():
            raise RuntimeError("Unsafe plugin removal directory")
        shutil.rmtree(path)


def uninstall(media, config, ram, legacy, old_lock, reinstall):
    if reinstall:
        # Keep the complete durable state and the live playback lock on FPP's
        # recognised reinstall path. The local service key is recreated.
        if ram.is_dir() and not ram.is_symlink():
            (ram / "online-status.json").unlink(missing_ok=True)
        return
    data = media / "plugindata" / NAME
    owned_dir(ram, 0o755)
    with lock_file(ram / "playback.lock"):
        # Marker disappears before deletion, refusing new API mutations.
        if data.is_dir() and not data.is_symlink():
            (data / "storage-v2.ready").unlink(missing_ok=True)
        remove_owned_dir(data)
        for directory in legacy_config_dirs(media, config):
            for name in (SETTINGS_NAME, *OLD_CONFIG_FILES):
                (directory / name).unlink(missing_ok=True)
        remove_owned_dir(legacy)
        old_lock.unlink(missing_ok=True)
        remove_owned_dir(ram)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("action", choices=("migrate", "uninstall"))
    parser.add_argument("media", type=Path)
    parser.add_argument("config", type=Path)
    parser.add_argument("ram", type=Path)
    parser.add_argument("--legacy-online", type=Path, default=Path.home() / ".fpp-jukebox-online")
    parser.add_argument("--old-lock", type=Path, default=Path("/tmp/fpp-jukebox-playback.lock"))
    parser.add_argument("--example", type=Path)
    parser.add_argument("--reinstall", action="store_true")
    args = parser.parse_args()
    try:
        if args.action == "migrate":
            migrate(args.media, args.config, args.ram, args.legacy_online, args.old_lock, args.example)
        else:
            uninstall(args.media, args.config, args.ram, args.legacy_online, args.old_lock, args.reinstall)
    except StatisticsMigrationConflict:
        parser.exit(1, "Conflicting or incomplete Jukebox statistics history; all existing copies were retained. Back up and reconcile the SQLite/JSON history before retrying.\n")
    except (OSError, ValueError, RuntimeError) as exc:
        # No paths, JSON content or credential values in the install output.
        parser.exit(1, "Jukebox storage operation failed: " + type(exc).__name__ + ". Check storage, permissions and existing data before retrying.\n")


if __name__ == "__main__":
    main()
