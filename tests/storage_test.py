"""Exercise real storage migration using only isolated temporary files."""
import importlib.util
import json
import sqlite3
import stat
import tempfile
from pathlib import Path
import unittest

ROOT = Path(__file__).resolve().parent.parent
spec = importlib.util.spec_from_file_location("jukebox_storage", ROOT / "scripts/storage.py")
storage = importlib.util.module_from_spec(spec)
spec.loader.exec_module(storage)


class StorageTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.media = self.root / "relocated media"
        self.cfg = self.root / "relocated config"
        self.ram = self.root / "ram"
        self.legacy = self.root / "old home"
        self.lock = self.root / "old-playback.lock"
        self.cfg.mkdir()
        self.media.mkdir()
        self.data = self.media / "plugindata/fpp-jukebox"
        self.example = ROOT / "config/fpp-jukebox.json.example"

    def migrate(self):
        storage.migrate(self.media, self.cfg, self.ram, self.legacy, self.lock, self.example)

    def uninstall(self, reinstall=False):
        storage.uninstall(self.media, self.cfg, self.ram, self.legacy, self.lock, reinstall)

    def settings(self):
        return json.loads((self.cfg / "plugin.fpp-jukebox.json").read_text())

    def seed_legacy(self):
        (self.cfg / "plugin.fpp-jukebox.json").write_text(json.dumps({
            "title": "Light \"Show\" ☃", "enabled": False, "queueEnabled": True,
            "qrcode": {"url": "https://example.test"}, "futureSetting": {"nested": [1, 2]}
        }))
        (self.cfg / "plugin.fpp-jukebox-stats.json").write_text('{"totalPlays":37}')
        (self.cfg / "plugin.fpp-jukebox-queue").write_text('[{"sequence":"song"}]')
        (self.cfg / "plugin.fpp-jukebox-advance.json").write_text('{"phase":"pending"}')
        (self.cfg / "plugin.fpp-jukebox-lockout.json").write_text('{"expiresAt":12345}')
        self.legacy.mkdir()
        (self.legacy / "credentials.json").write_text('{"token":"test-placeholder"}')
        (self.legacy / "manager.json").write_text('{"production_setup":true}')
        (self.legacy / "enabled.json").write_text('{"enabled":true}')
        with sqlite3.connect(self.legacy / "requests.sqlite3") as db:
            db.execute("CREATE TABLE requests(id TEXT PRIMARY KEY, result TEXT)")
            db.execute("INSERT INTO requests VALUES (?, ?)", ("reserved-example", "started"))
        db.close()

    def test_fresh_install_uses_exact_bundled_settings(self):
        self.migrate()
        self.assertEqual(self.settings(), json.loads(self.example.read_text()))
        self.assertTrue((self.data / "online").is_dir())
        self.assertEqual((self.data / "storage-v2.ready").read_text(), "2\n")
        self.assertEqual(json.loads((self.data / "stats.json").read_text())["totalPlays"], 0)
        self.assertFalse(self.lock.exists())

    def test_migrate_preserves_all_settings_queue_journal_and_pairing(self):
        self.seed_legacy()
        self.migrate()
        self.assertEqual(self.settings()["title"], "Light \"Show\" ☃")
        self.assertFalse(self.settings()["enabled"])
        self.assertEqual(self.settings()["futureSetting"], {"nested": [1, 2]})
        self.assertEqual(json.loads((self.data / "stats.json").read_text())["totalPlays"], 37)
        self.assertEqual(json.loads((self.data / "queue.json").read_text()), [{"sequence":"song"}])
        self.assertEqual(json.loads((self.data / "advance.json").read_text())["phase"], "pending")
        self.assertEqual(json.loads((self.ram / "lockout.json").read_text())["expiresAt"], 12345)
        self.assertEqual(json.loads((self.data / "online/enabled.json").read_text()), {"enabled": True})
        self.assertEqual(json.loads((self.data / "online/credentials.json").read_text()), {"token":"test-placeholder"})
        with sqlite3.connect(self.data / "online/requests.sqlite3") as db:
            self.assertEqual(db.execute("SELECT * FROM requests").fetchone(), ("reserved-example", "started"))
        db.close()
        self.assertFalse(self.legacy.exists())
        self.assertFalse(self.lock.exists())
        self.assertFalse(any((self.cfg / name).exists() for name in storage.OLD_CONFIG_FILES))
        self.assertEqual(stat.S_IMODE(self.data.stat().st_mode), 0o700)
        self.assertEqual(stat.S_IMODE((self.data / "online").stat().st_mode), 0o700)
        for path in (self.cfg / "plugin.fpp-jukebox.json", self.data / "stats.json",
                     self.data / "online/credentials.json", self.data / "online/requests.sqlite3",
                     self.ram / "lockout.json"):
            self.assertEqual(stat.S_IMODE(path.stat().st_mode), 0o600, str(path))

    def test_rerun_does_not_replace_current_data_or_restore_old_state(self):
        self.seed_legacy()
        self.migrate()
        (self.data / "stats.json").write_text('{"totalPlays":99}')
        stale = self.media / "config"
        stale.mkdir()
        (stale / "plugin.fpp-jukebox.json").write_text('{"title":"stale"}')
        (stale / "plugin.fpp-jukebox-stats.json").write_text('{"totalPlays":1}')
        (self.ram / "lockout.json").unlink()
        # RAM reset does not restore old lockout or lose durable queue.
        self.migrate()
        self.assertEqual(json.loads((self.data / "stats.json").read_text())["totalPlays"], 99)
        self.assertEqual(self.settings()["title"], 'Light "Show" ☃')
        self.assertFalse((self.ram / "lockout.json").exists())
        self.assertTrue((self.data / "queue.json").exists())

    def test_legacy_api_state_in_media_config_is_migrated_when_config_directory_differs(self):
        old_api_config = self.media / "config"
        old_api_config.mkdir()
        (old_api_config / "plugin.fpp-jukebox-stats.json").write_text('{"totalPlays":17}')
        (old_api_config / "plugin.fpp-jukebox-queue").write_text('[{"sequence":"old"}]')
        (self.cfg / "plugin.fpp-jukebox.json").write_text('{"title":"Relocated"}')
        self.migrate()
        self.assertEqual(self.settings()["title"], "Relocated")
        self.assertEqual(json.loads((self.data / "stats.json").read_text())["totalPlays"], 17)
        self.assertEqual(json.loads((self.data / "queue.json").read_text())[0]["sequence"], "old")
        self.assertFalse((old_api_config / "plugin.fpp-jukebox-queue").exists())

    def test_direct_enhanced_statistics_upgrade_preserves_sqlite(self):
        old_cfg = self.media / "config"
        old_cfg.mkdir()
        old_db = old_cfg / "plugin.fpp-jukebox-stats.sqlite"
        with sqlite3.connect(old_db) as db:
            db.execute("CREATE TABLE activity(sequence TEXT)")
            db.execute("INSERT INTO activity VALUES ('Song A')")
            db.execute("PRAGMA user_version = 3")
        db.close()
        self.migrate()
        target = self.data / "stats.sqlite"
        self.assertFalse(old_db.exists())
        with sqlite3.connect(target) as db:
            self.assertEqual(db.execute("SELECT sequence FROM activity").fetchone(), ("Song A",))
        db.close()
        self.assertEqual(stat.S_IMODE(target.stat().st_mode), 0o600)
        saved = target.read_bytes()
        self.migrate()
        self.uninstall(reinstall=True)
        self.assertEqual(target.read_bytes(), saved)
        self.uninstall()
        self.assertFalse(target.exists())

    def test_existing_v2_storage_and_old_database_require_explicit_resolution(self):
        self.migrate()
        current = self.data / "stats.json"
        current.write_text('{"totalPlays":42}')
        old_db = self.cfg / "plugin.fpp-jukebox-stats.sqlite"
        with sqlite3.connect(old_db) as db:
            db.execute("CREATE TABLE activity(sequence TEXT)")
        db.close()
        saved = old_db.read_bytes()
        with self.assertRaises(storage.StatisticsMigrationConflict):
            self.migrate()
        self.assertEqual(old_db.read_bytes(), saved)
        self.assertEqual(current.read_text(), '{"totalPlays":42}')
        self.assertFalse((self.data / "stats.sqlite").exists())

    def test_conflicting_sqlite_copy_is_not_overwritten(self):
        self.data.mkdir(parents=True)
        source = self.cfg / "plugin.fpp-jukebox-stats.sqlite"
        target = self.data / "stats.sqlite"
        source.write_bytes(b"old")
        target.write_bytes(b"current")
        with self.assertRaises(storage.StatisticsMigrationConflict):
            self.migrate()
        self.assertEqual(source.read_bytes(), b"old")
        self.assertEqual(target.read_bytes(), b"current")

    def test_conflicting_settings_are_never_overwritten(self):
        self.seed_legacy()
        new = self.cfg / "plugin.fpp-jukebox"
        new.write_text('jukeboxConfig = {"title":"new"}\n')
        with self.assertRaises(RuntimeError):
            self.migrate()
        self.assertEqual(self.settings()["title"], 'Light "Show" ☃')
        self.assertEqual(new.read_text(), 'jukeboxConfig = {"title":"new"}\n')
        self.assertTrue((self.cfg / "plugin.fpp-jukebox.json").exists())
        self.assertFalse((self.data / "storage-v2.ready").exists())

    def test_converts_gc2c_settings_on_already_migrated_installation(self):
        self.seed_legacy()
        self.migrate()
        target = self.cfg / "plugin.fpp-jukebox.json"
        native = self.cfg / "plugin.fpp-jukebox"
        original = target.read_bytes()
        native.write_bytes(b"jukeboxConfig = " + original.strip() + b"\n")
        target.unlink()
        saved_files = {
            path: path.read_bytes()
            for path in (self.data / "stats.json", self.data / "queue.json",
                         self.data / "advance.json", self.ram / "lockout.json",
                         self.data / "online/credentials.json", self.data / "online/requests.sqlite3",
                         self.data / "online/enabled.json", self.data / "storage-v2.ready")
        }
        self.migrate()
        self.assertEqual(target.read_bytes(), original.strip() + b"\n")
        self.assertFalse(native.exists())
        self.assertEqual(stat.S_IMODE(target.stat().st_mode), 0o600)
        for path, content in saved_files.items():
            self.assertEqual(path.read_bytes(), content)
        self.migrate()
        self.assertEqual(target.read_bytes(), original.strip() + b"\n")

    def test_native_settings_without_storage_marker_are_converted(self):
        native = self.cfg / "plugin.fpp-jukebox"
        native.write_text('jukeboxConfig = "{"title":"Quoted","future":9007199254740993}"\n')
        self.migrate()
        self.assertEqual(self.settings(), {"title": "Quoted", "future": 9007199254740993})
        self.assertFalse(native.exists())

    def test_identical_interrupted_config_conversion_can_resume(self):
        self.migrate()
        target = self.cfg / "plugin.fpp-jukebox.json"
        original = target.read_bytes()
        native = self.cfg / "plugin.fpp-jukebox"
        native.write_bytes(b"jukeboxConfig = " + original)
        self.migrate()
        self.assertFalse(native.exists())
        self.assertEqual(target.read_bytes(), original)

    def test_equivalent_config_with_different_formatting_is_safe_to_resume(self):
        self.seed_legacy()
        self.migrate()
        target = self.cfg / "plugin.fpp-jukebox.json"
        original = target.read_bytes()
        native = self.cfg / "plugin.fpp-jukebox"
        native.write_text("jukeboxConfig = " + json.dumps(self.settings(), sort_keys=True, indent=2))
        self.migrate()
        self.assertFalse(native.exists())
        self.assertEqual(target.read_bytes(), original)

    def test_conflicting_settings_on_migrated_installation_are_both_retained(self):
        self.migrate()
        target = self.cfg / "plugin.fpp-jukebox.json"
        original = target.read_bytes()
        native = self.cfg / "plugin.fpp-jukebox"
        previous = b'jukeboxConfig = {"title":"Conflict"}\n'
        native.write_bytes(previous)
        with self.assertRaises(RuntimeError):
            self.migrate()
        self.assertEqual(target.read_bytes(), original)
        self.assertEqual(native.read_bytes(), previous)

    def test_invalid_native_settings_are_not_replaced_with_defaults(self):
        self.migrate()
        target = self.cfg / "plugin.fpp-jukebox.json"
        target.unlink()
        native = self.cfg / "plugin.fpp-jukebox"
        previous = b'jukeboxConfig = {"title":'
        native.write_bytes(previous)
        with self.assertRaises(ValueError):
            self.migrate()
        self.assertFalse(target.exists())
        self.assertEqual(native.read_bytes(), previous)

    def test_existing_plain_json_format_is_unchanged(self):
        target = self.cfg / "plugin.fpp-jukebox.json"
        original = b'  { "title": "Keep formatting" }  '
        target.write_bytes(original)
        self.migrate()
        self.assertEqual(target.read_bytes(), original)
        self.migrate()
        self.assertEqual(target.read_bytes(), original)

    def test_conflicting_online_identity_is_never_merged(self):
        self.seed_legacy()
        target = self.data / "online"
        target.mkdir(parents=True)
        (target / "credentials.json").write_text('{"token":"new-placeholder"}')
        with self.assertRaises(RuntimeError):
            self.migrate()
        self.assertEqual((target / "credentials.json").read_text(), '{"token":"new-placeholder"}')
        self.assertTrue((self.legacy / "credentials.json").exists())
        self.assertTrue((self.legacy / "requests.sqlite3").exists())
        self.assertFalse((self.data / "storage-v2.ready").exists())

    def test_identical_interrupted_migration_is_safe_to_resume(self):
        self.seed_legacy()
        target = self.data / "online"
        target.mkdir(parents=True)
        for source in self.legacy.iterdir():
            if source.is_file():
                (target / source.name).write_bytes(source.read_bytes())
        self.migrate()
        self.assertTrue((self.data / "storage-v2.ready").exists())
        self.assertFalse(self.legacy.exists())
        self.assertTrue((target / "requests.sqlite3").exists())

    def test_active_legacy_controller_refuses_migration(self):
        self.seed_legacy()
        with storage.lock_file(self.legacy / "controller.lock"):
            with self.assertRaises(BlockingIOError):
                self.migrate()
        self.assertTrue((self.legacy / "credentials.json").exists())
        self.assertFalse((self.data / "storage-v2.ready").exists())
        self.migrate()
        self.assertTrue((self.data / "storage-v2.ready").exists())

    def test_legacy_symlink_does_not_expose_or_delete_target(self):
        target = self.root / "other-config"
        target.write_text('{"title":"untouched"}')
        (self.cfg / "plugin.fpp-jukebox.json").symlink_to(target)
        with self.assertRaises(OSError):
            self.migrate()
        self.assertEqual(target.read_text(), '{"title":"untouched"}')
        self.assertTrue((self.cfg / "plugin.fpp-jukebox.json").is_symlink())
        self.assertFalse((self.data / "storage-v2.ready").exists())

    def test_reinstall_retains_data_and_true_uninstall_removes_only_owned_files(self):
        self.seed_legacy()
        self.migrate()
        other = self.media / "plugindata/other-plugin"
        other.mkdir()
        (other / "keep").write_text("untouched")
        (self.cfg / "plugin.other").write_text("untouched")
        images = self.media / "images"
        images.mkdir()
        (images / "placeholder.jpg").write_text("untouched")
        (self.ram / "online-status.json").write_text("{}")
        self.uninstall(reinstall=True)
        self.assertFalse((self.ram / "online-status.json").exists())
        self.assertTrue((self.data / "online/credentials.json").exists())
        self.assertTrue((self.data / "queue.json").exists())
        self.migrate()
        self.assertEqual(json.loads((self.data / "online/enabled.json").read_text()), {"enabled": True})
        (self.cfg / "plugin.fpp-jukebox").write_text('jukeboxConfig = {}\n')
        self.uninstall()
        self.uninstall()
        self.assertFalse(self.data.exists())
        self.assertFalse(self.ram.exists())
        self.assertFalse((self.cfg / "plugin.fpp-jukebox").exists())
        self.assertFalse((self.cfg / "plugin.fpp-jukebox.json").exists())
        self.assertEqual((other / "keep").read_text(), "untouched")
        self.assertEqual((self.cfg / "plugin.other").read_text(), "untouched")
        self.assertEqual((images / "placeholder.jpg").read_text(), "untouched")


if __name__ == "__main__":
    unittest.main()
