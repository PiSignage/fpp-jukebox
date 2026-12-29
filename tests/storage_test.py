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
        return json.loads((self.cfg / "plugin.fpp-jukebox").read_text().split("=", 1)[1])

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
        for path in (self.cfg / "plugin.fpp-jukebox", self.data / "stats.json",
                     self.data / "online/credentials.json", self.data / "online/requests.sqlite3",
                     self.ram / "lockout.json"):
            self.assertEqual(stat.S_IMODE(path.stat().st_mode), 0o600, str(path))

    def test_rerun_does_not_replace_current_data_or_restore_old_state(self):
        self.seed_legacy()
        self.migrate()
        (self.data / "stats.json").write_text('{"totalPlays":99}')
        (self.cfg / "plugin.fpp-jukebox.json").write_text('{"title":"stale"}')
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

    def test_conflicting_settings_are_never_overwritten(self):
        self.seed_legacy()
        new = self.cfg / "plugin.fpp-jukebox"
        new.write_text('jukeboxConfig = {"title":"new"}\n')
        with self.assertRaises(RuntimeError):
            self.migrate()
        self.assertEqual(self.settings()["title"], "new")
        self.assertTrue((self.cfg / "plugin.fpp-jukebox.json").exists())
        self.assertFalse((self.data / "storage-v2.ready").exists())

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
        self.uninstall()
        self.uninstall()
        self.assertFalse(self.data.exists())
        self.assertFalse(self.ram.exists())
        self.assertFalse((self.cfg / "plugin.fpp-jukebox").exists())
        self.assertEqual((other / "keep").read_text(), "untouched")
        self.assertEqual((self.cfg / "plugin.other").read_text(), "untouched")
        self.assertEqual((images / "placeholder.jpg").read_text(), "untouched")


if __name__ == "__main__":
    unittest.main()
