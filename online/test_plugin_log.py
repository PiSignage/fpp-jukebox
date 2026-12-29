import logging
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch
from urllib.error import HTTPError

import plugin_log


class PluginLogTest(unittest.TestCase):
    def test_append_rotation_and_sanitised_rate_limited_failures(self):
        with tempfile.TemporaryDirectory() as tmp:
            directory = Path(tmp) / "relocated logs"
            directory.mkdir()
            log = directory / "plugin-fpp-jukebox.log"
            log.write_text("previous install\n")
            with patch.dict("os.environ", {"FPP_JUKEBOX_LOG_DIR": str(directory)}):
                try:
                    plugin_log.configure(Path(tmp) / "media/plugindata/fpp-jukebox")
                    error = HTTPError("https://example.invalid/?token=SECRET", 503, "PRIVATE BODY", {}, None)
                    plugin_log.failure("Test sync failure", error)
                    plugin_log.failure("Test sync failure", error)
                    original = log.read_text()
                    self.assertIn("previous install", original)
                    self.assertEqual(1, original.count("Test sync failure: HTTP 503"))
                    self.assertNotIn("SECRET", original)
                    self.assertNotIn("PRIVATE BODY", original)
                    old = log.with_suffix(".log.1")
                    log.rename(old)
                    plugin_log.LOG.info("After FPP rotation")
                    self.assertEqual(original, old.read_text())
                    self.assertIn("After FPP rotation", log.read_text())
                finally:
                    for handler in plugin_log.LOG.handlers[:]:
                        plugin_log.LOG.removeHandler(handler)
                        handler.close()
                    plugin_log.LOG.addHandler(logging.NullHandler())
                    plugin_log._last.pop("Test sync failure", None)
