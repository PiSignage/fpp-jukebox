import unittest
from controller import configuration, playback, url

class ControllerTests(unittest.TestCase):
    def test_https(self):
        self.assertEqual(url("https://jukebox.example/"),"https://jukebox.example")
        for value in ("http://example.org","https://user:pass@example.org","https://example.org/path"):
            with self.assertRaises(ValueError): url(value)
    def test_config(self):
        result=configuration({"enabled":True,"ui":{"layout":"list"}},{"available":True})
        self.assertTrue(result["available"])
        self.assertEqual(result["ui"]["layout"],"list")
    def test_background(self):
        self.assertIsNone(playback({},{"playing":True,"backgroundPlaying":True,"contentFilename":"a.fseq"},[{"id":"a.fseq"}],[])["current"])
    def test_sequence(self):
        result=playback({},{"playing":True,"contentFilename":"a","milliseconds_elapsed":12000,"seconds_remaining":18},[{"id":"a.fseq","mostPopular":True}],[{"sequence":"a.fseq"}])
        self.assertEqual((result["current"],result["elapsed"],result["duration"],result["queue"],result["mostPopular"]),("a.fseq",12,30,["a.fseq"],"a.fseq"))
    def test_video_exact(self):
        self.assertIsNone(playback({"contentType":"video"},{"playing":True,"contentFilename":"a"},[{"id":"a.fseq"}],[])["current"])
