import unittest
from controller import configuration, playback, url, websocket_target

class ControllerTests(unittest.TestCase):
    def test_https(self):
        self.assertEqual(url("https://jukebox.example/"),"https://jukebox.example")
        for value in ("http://example.org","https://user:pass@example.org","https://example.org/path"):
            with self.assertRaises(ValueError): url(value)
    def test_development(self):
        self.assertEqual(url("http://192.168.1.132:8000", True), "http://192.168.1.132:8000")
        for host in ("example.org","8.8.8.8","127.0.0.1","169.254.1.1","192.168.1.132.example.org"):
            with self.assertRaises(ValueError): url("http://"+host, True)
        with self.assertRaises(ValueError): url("http://192.168.1.132:8000")
    def test_websocket_transport(self):
        ws={"scheme":"http","host":"192.168.1.132","port":8080,"key":"test"}
        origin="http://192.168.1.132:8000"
        self.assertTrue(websocket_target(origin,ws,True).startswith("ws://"))
        with self.assertRaises(ValueError): websocket_target(origin,ws)
        with self.assertRaises(ValueError): websocket_target(origin,dict(ws,host="192.168.1.133"),True)
        with self.assertRaises(ValueError): websocket_target("https://example.org",ws,True)
        self.assertTrue(websocket_target("https://example.org",dict(ws,scheme="https")).startswith("wss://"))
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
