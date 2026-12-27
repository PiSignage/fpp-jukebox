import tempfile
import unittest
from pathlib import Path
from controller import artwork_signature

class ArtworkChangeTest(unittest.TestCase):
    def test_replacement_and_removal(self):
        with tempfile.TemporaryDirectory() as directory:
            root=Path(directory)
            file=root/"song.jpg"
            songs=[{"id":"song","artwork":"/api/file/images/song.jpg"}]
            file.write_bytes(b"old")
            before=artwork_signature(songs,root)
            self.assertEqual(before,artwork_signature(songs,root))
            file.write_bytes(b"new image")
            self.assertNotEqual(before,artwork_signature(songs,root))
            file.unlink()
            self.assertIsNone(artwork_signature(songs,root)[0][2])

    def test_path_escape(self):
        with tempfile.TemporaryDirectory() as directory:
            songs=[{"id":"song","artwork":"/api/file/images/../secret"}]
            self.assertIsNone(artwork_signature(songs,Path(directory))[0][2])
