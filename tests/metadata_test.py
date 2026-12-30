"""Offline regression checks for the FPP privacy disclosure and menu."""
import json
import re
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent


class MetadataTests(unittest.TestCase):
    def setUp(self):
        self.meta = json.loads((ROOT / "pluginInfo.json").read_text())
        self.privacy = self.meta["privacy"]

    def test_privacy_structure_and_text_limits(self):
        privacy = self.privacy
        self.assertEqual({"summary", "sends", "collects", "sensors", "remoteAccess",
                          "systemChanges", "closedCode", "other"}, set(privacy))
        self.assertTrue(0 < len(privacy["summary"]) <= 200)
        self.assertTrue(privacy["other"].strip())
        self.assertEqual("none", privacy["remoteAccess"])
        self.assertEqual([], privacy["sensors"])
        self.assertIs(privacy["closedCode"], False)
        for send in privacy["sends"]:
            self.assertEqual({"to", "what", "why", "alwaysOn"}, set(send))
            self.assertTrue(0 < len(send["what"]) <= 100)
            self.assertTrue(0 < len(send["why"]) <= 100)
            self.assertIs(send["alwaysOn"], False)
        for record in privacy["collects"]:
            self.assertEqual({"what", "about", "keptDays", "canDelete", "where"}, set(record))
            self.assertTrue(0 < len(record["what"]) <= 100)
            self.assertTrue(record["where"])
            self.assertIs(record["canDelete"], True)
        for change in privacy["systemChanges"]:
            self.assertEqual({"kind", "what"}, set(change))
            self.assertTrue(0 < len(change["what"]) <= 150)

    def test_production_host_and_private_request_history_disclosed(self):
        manager = (ROOT / "online/manager.py").read_text()
        host = re.search(r'PRODUCTION_ORIGIN = "https://([^"]+)"', manager).group(1)
        self.assertIn(host, self.meta["description"])
        self.assertIn(host, self.privacy["summary"] + self.meta["description"])
        self.assertIn(host, [send["to"] for send in self.privacy["sends"]])
        history = next(record for record in self.privacy["collects"] if "requests.sqlite3" in record["where"])
        self.assertEqual(2, history["keptDays"])
        self.assertTrue(history["canDelete"])
        self.assertIn('value="clear-history"', (ROOT / "online.php").read_text())

    def test_one_menu_entry_per_type_and_online_remains_reachable(self):
        menu = (ROOT / "menu.inc").read_text()
        types = re.findall(r"'type'\s*=>\s*'([^']+)'", menu)
        self.assertEqual(len(types), len(set(types)))
        self.assertIn("page=online.php", (ROOT / "content.php").read_text())
        self.assertIn("page=content.php", (ROOT / "online.php").read_text())


if __name__ == "__main__":
    unittest.main()
