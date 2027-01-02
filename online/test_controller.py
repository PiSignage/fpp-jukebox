import unittest
from controller import catalogue_payload, configuration, playback, sync_configuration, url, websocket_target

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

    def test_split_configuration_is_compatible_with_older_website(self):
        config={"ui":{"layout":"split","hideClock":True},"theme":{"preset":"lights"}}
        old=configuration(config,{"available":True})
        self.assertEqual(old["ui"],{"layout":"list","hideClock":True})
        self.assertEqual(old["theme"]["preset"],"custom")
        self.assertEqual(old["theme"]["accent"],"#ffbe3d")
        new=configuration(config,{"available":True},True)
        self.assertEqual(new["ui"]["layout"],"split")
        self.assertEqual(new["theme"]["preset"],"lights")
        self.assertEqual(config["ui"]["layout"],"split")

    def test_website_rollback_retries_with_compatible_layout(self):
        from unittest.mock import Mock
        from urllib.error import HTTPError
        cloud=Mock()
        cloud.call.side_effect=[HTTPError("https://example.test",422,"Invalid",{},None),{"synced":True}]
        payload=configuration({"ui":{"layout":"split"},"theme":{"preset":"lights"}},{"available":True},True)
        sent,supported=sync_configuration(cloud,payload)
        self.assertFalse(supported)
        self.assertEqual(sent["ui"]["layout"],"list")
        self.assertEqual(sent["theme"]["preset"],"custom")
        self.assertEqual(cloud.call.call_count,2)

    def test_split_background_is_separate_from_guest_playback(self):
        config={"ui":{"layout":"split"}}
        status={"playing":True,"backgroundPlaying":True,"currentFilename":"a.fseq","milliseconds_elapsed":12000,"seconds_remaining":18}
        songs=[{"id":"a"},{"id":"b"}]
        queue=[{"sequence":"b"}]
        result=playback(config,status,songs,queue,True)
        self.assertIsNone(result["current"])
        self.assertEqual(result["elapsed"],0)
        self.assertEqual(result["duration"],0)
        self.assertEqual(result["background"],{"sequence":"a","elapsed":12,"duration":30})
        self.assertEqual(result["queue"],["b"])
        self.assertNotIn("background",playback(config,status,songs,queue))
        self.assertNotIn("background",playback({"ui":{"layout":"list"}},status,songs,queue,True))
        self.assertIsNone(playback(config,dict(status,currentFilename="private.fseq"),songs,queue,True)["background"])
        guest=playback(config,dict(status,backgroundPlaying=False,contentFilename="b"),songs,queue,True)
        self.assertEqual(guest["current"],"b")
        self.assertIsNone(guest["background"])
        video=playback(dict(config,contentType="video"),dict(status,currentFilename="a.mp4"),[{"id":"a.mp4"}],[],True)
        self.assertEqual(video["background"]["sequence"],"a.mp4")

    def test_status_is_recreated_in_ram_with_sanitised_data(self):
        import controller
        import tempfile
        import json
        from pathlib import Path
        from unittest.mock import patch
        with tempfile.TemporaryDirectory() as directory:
            status = Path(directory) / "ram" / "online-status.json"
            with patch.object(controller, "PUBLIC_STATUS", status):
                controller.publish_status({"state":"synced", "token":"test-secret"})
                saved = json.loads(status.read_text())
                self.assertEqual(saved["state"], "synced")
                self.assertNotIn("token", saved)
                self.assertEqual(status.stat().st_mode & 0o777, 0o644)
                self.assertEqual(status.parent.stat().st_mode & 0o777, 0o755)

    def test_atomic_private_save_ignores_old_temporary_symlink(self):
        import controller
        import tempfile
        from pathlib import Path
        from unittest.mock import patch
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            state = root / "state"
            state.mkdir()
            target = root / "untouched"
            target.write_text("original")
            (state / "credentials.json.tmp").symlink_to(target)
            with patch.object(controller, "STATE", state):
                controller.save("credentials.json", {"token":"test"})
                self.assertEqual(controller.load("credentials.json"), {"token":"test"})
            self.assertEqual(target.read_text(), "original")
            self.assertEqual((state / "credentials.json").stat().st_mode & 0o777, 0o600)
            self.assertEqual(state.stat().st_mode & 0o777, 0o700)

    def test_legacy_catalogue_has_the_existing_wire_format(self):
        self.assertEqual(catalogue_payload({"sequences":[{"id":"a.fseq","title":"Song A","artwork":"/file","playCount":99}]}),
                         {"songs":[{"sequence":"a.fseq","title":"Song A"}]})

    def test_category_snapshot_contains_only_public_catalogue_and_stable_membership(self):
        songs = [{"id":"a.fseq","title":"Song A","categoryIds":["cat-first","auto-most-popular","cat-first","unknown"],"playCount":10},
                 {"id":"b.mp4","title":"","categoryIds":["cat-first"]}]
        items = [{"id":"cat-first","name":"Family"},{"id":"auto-most-popular","name":"Most Popular"}]
        response = {"sequences":songs,"categories":{"enabled":True,"showCounts":True,"items":items,
                    "display":{"colourMode":"custom","background":"#123456","resetAfterSeconds":0,"extra":"private"},
                    "automatic":{"mostPopular":True},"assignments":[{"sequence":"private.fseq","categoryIds":["cat-first"]}]}}
        payload = catalogue_payload(response)
        self.assertEqual(payload["songs"], [{"sequence":"a.fseq","title":"Song A"},{"sequence":"b.mp4","title":"b.mp4"}])
        snapshot = payload["categories"]
        self.assertEqual(snapshot["items"],items)
        self.assertEqual(snapshot["assignments"],[{"sequence":"a.fseq","categoryIds":["cat-first","auto-most-popular"]},{"sequence":"b.mp4","categoryIds":["cat-first"]}])
        self.assertEqual(snapshot["display"]["background"],"#123456")
        self.assertEqual(snapshot["display"]["resetAfterSeconds"],0)
        self.assertTrue(snapshot["display"]["remember"])
        self.assertTrue(snapshot["automatic"]["mostPopular"])
        self.assertNotIn("extra",snapshot["display"])
        self.assertEqual(payload,catalogue_payload(response))
        # Automatic updates change the category snapshot without changing the song catalogue.
        songs[0]["categoryIds"]=["cat-first"]
        fresh=catalogue_payload(response)
        self.assertEqual(fresh["songs"],payload["songs"])
        self.assertNotEqual(fresh["categories"],snapshot)
        response["categories"]["enabled"]=False
        disabled=catalogue_payload(response)["categories"]
        self.assertFalse(disabled["enabled"])
        self.assertEqual(disabled["assignments"],[])
        self.assertEqual(disabled["items"],items)
