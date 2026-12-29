import tempfile
import unittest
from pathlib import Path
from remote_requests import journal, execute, flush

class RemoteTests(unittest.TestCase):
    def test_journal_mode_is_private_and_legacy_mode_is_repaired(self):
        with tempfile.TemporaryDirectory() as directory:
            path=Path(directory)/"requests.sqlite3"
            journal(path).close()
            self.assertEqual(path.stat().st_mode & 0o777, 0o600)
            path.chmod(0o644)
            journal(path).close()
            self.assertEqual(path.stat().st_mode & 0o777, 0o600)

    def test_restart_does_not_replay(self):
        with tempfile.TemporaryDirectory() as directory:
            path=Path(directory)/"requests.sqlite3"
            item={"id":"12345678-1234-1234-1234-123456789012","sequence":"a","expires_at":100}
            calls=[]
            def play(sequence):
                calls.append(sequence)
                return {"success":True,"queued":True,"position":2}
            db=journal(path)
            execute(db,item,play,lambda:90)
            db.close()
            db=journal(path)
            execute(db,item,play,lambda:91)
            self.assertEqual(calls,["a"])
            self.assertIn('"queued"',db.execute("SELECT result FROM requests").fetchone()[0])
            db.close()

    def test_expired_and_uncertain(self):
        with tempfile.TemporaryDirectory() as directory:
            db=journal(Path(directory)/"requests.sqlite3")
            item={"id":"12345678-1234-1234-1234-123456789012","sequence":"a","expires_at":100}
            calls=[]
            def play(sequence):
                calls.append(sequence)
                raise TimeoutError()
            execute(db,item,play,lambda:100)
            execute(db,item,play,lambda:90)
            execute(db,item,play,lambda:91)
            self.assertEqual(calls,["a"])
            self.assertIsNone(db.execute("SELECT result FROM requests").fetchone()[0])
            db.close()

    def test_ack_retry_does_not_repeat_playback(self):
        with tempfile.TemporaryDirectory() as directory:
            db=journal(Path(directory)/"requests.sqlite3")
            item={"id":"12345678-1234-1234-1234-123456789012","sequence":"a","expires_at":100}
            calls=[]
            def play(sequence):
                calls.append(sequence)
                return {"success":True}
            class Cloud:
                attempts=0
                def call(self,*args):
                    self.attempts+=1
                    if self.attempts==1: raise TimeoutError()
            cloud=Cloud()
            execute(db,item,play,lambda:90)
            with self.assertRaises(TimeoutError): flush(cloud,db,91)
            execute(db,item,play,lambda:92)
            flush(cloud,db,92)
            flush(cloud,db,93)
            self.assertEqual(calls,["a"])
            self.assertEqual(cloud.attempts,2)
            db.close()
