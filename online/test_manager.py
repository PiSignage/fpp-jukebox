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
