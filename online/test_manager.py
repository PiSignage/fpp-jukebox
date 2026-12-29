import unittest
import hashlib
from manager import authorize

class ManagerTests(unittest.TestCase):
    def test_key(self):
        key="a"*24
        settings={"key_hash":hashlib.sha256(key.encode()).hexdigest()}
        self.assertTrue(authorize(key,settings))
        for bad in (None,[], "wrong", "a"*257):
            self.assertFalse(authorize(bad,settings))

    def test_invalid_pair_response_preserves_local_state(self):
        from manager import Manager
        from unittest.mock import patch, Mock
        manager = Manager.__new__(Manager)
        manager.settings = {"origin":"https://example.org"}
        manager.set_enabled = Mock()
        manager.stop = Mock()
        with patch("manager.authorize_service", return_value=True), patch("manager.c.request", return_value={"token":"bad","controller_id":"bad"}), patch("manager.c.save") as save:
            with self.assertRaises(ValueError):
                manager.handle({"action":"pair","key":"test","code":"a"*16})
            manager.set_enabled.assert_not_called()
            manager.stop.assert_not_called()
            save.assert_not_called()


    def test_clear_expired_history_requires_authorisation_and_preserves_pairing(self):
        from manager import Manager
        from unittest.mock import patch, Mock
        manager = Manager.__new__(Manager)
        manager.set_enabled = Mock()
        manager.stop = Mock()
        with patch("manager.authorize_service", return_value=False), patch("manager.prune_journal") as prune:
            self.assertFalse(manager.handle({"action":"clear-history","key":"invalid"})["ok"])
            prune.assert_not_called()
        with patch("manager.authorize_service", return_value=True), patch("manager.prune_journal") as prune:
            self.assertTrue(manager.handle({"action":"clear-history","key":"valid"})["ok"])
            self.assertTrue(prune.call_args.kwargs["manual"])
            manager.set_enabled.assert_not_called()
            manager.stop.assert_not_called()

    def test_idle_manager_periodically_purges_history_while_disabled(self):
        from manager import Manager
        from unittest.mock import patch, Mock
        manager = Manager.__new__(Manager)
        manager.child = None
        manager.enabled = False
        manager.auth_failed = False
        manager.next_history_purge = 0
        manager.start = Mock()
        with patch("manager.prune_journal") as prune, patch("manager.c.publish_status"), patch("manager.time.monotonic", return_value=100):
            manager.status()
            manager.status()
            prune.assert_called_once()
            self.assertEqual(160, manager.next_history_purge)
