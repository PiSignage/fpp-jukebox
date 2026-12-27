import unittest
import urllib.error
from controller import safe_error

class SafeErrorTest(unittest.TestCase):
    def test_http_status_without_sensitive_details(self):
        exc = urllib.error.HTTPError("https://example.invalid/private?token=secret", 500, "secret", {}, None)
        self.assertEqual(safe_error(exc), "HTTP 500")

    def test_other_error_without_message(self):
        self.assertEqual(safe_error(ValueError("secret")), "ValueError")
