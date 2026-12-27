import unittest
from unittest.mock import patch
import manager

class ServiceAuthTest(unittest.TestCase):
    def test_service_key_required(self):
        with patch("manager.service_key", return_value="a"*64):
            self.assertTrue(manager.authorize_service("a"*64))
            for bad in (None, [], "", "b"*64, "a"*65):
                self.assertFalse(manager.authorize_service(bad))
