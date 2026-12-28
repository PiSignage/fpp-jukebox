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
