"""Optional Jukebox Online synchronisation and remote requests."""
import argparse
import asyncio
import base64
import getpass
import fcntl
import signal
import stat
import sys
from remote_requests import cycle
import hashlib
import ipaddress
import json
import os
from pathlib import Path
import re
import time
import tempfile
import urllib.request
import urllib.error
from urllib.parse import urlsplit, unquote, quote
from io import BytesIO
from PIL import Image
from websocket_client import connect_without_redirect
from plugin_log import LOG, configure, failure, safe_error

LOCAL = "http://127.0.0.1/api/plugin/fpp-jukebox"
def default_data_directory():
    # A developer checkout may not be under FPP's plugins directory. The
    # installed service always receives the actual media-derived directory.
    plugin = Path(__file__).resolve().parent.parent
    media = plugin.parent.parent if plugin.parent.name == "plugins" else Path.home() / "media"
    return media / "plugindata" / "fpp-jukebox"

STATE = Path(os.environ.get("FPP_JUKEBOX_DATA_DIR", str(default_data_directory()))) / "online"
MAX_IMAGE = 512 * 1024
PUBLIC_STATUS = Path('/dev/shm/fpp-jukebox/online-status.json')

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None

OPENER = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect())

def private_ipv4(host):
    try:
        ip = ipaddress.IPv4Address(host)
        return any(ip in ipaddress.IPv4Network(net) for net in ("10.0.0.0/8","172.16.0.0/12","192.168.0.0/16"))
    except ValueError:
        return False

def url(value, development=False):
    p = urlsplit(value)
    if not p.hostname or p.username is not None or p.password is not None or p.query or p.fragment or p.path not in ("", "/"):
        raise ValueError("Invalid server origin")
    if p.port is not None and not 1 <= p.port <= 65535:
        raise ValueError("Invalid port")
    if p.scheme != "https" and not (development is True and p.scheme == "http" and private_ipv4(p.hostname)):
        raise ValueError("HTTPS required unless private IPv4 development mode is explicitly enabled")
    return value.rstrip("/")

def websocket_target(origin, ws, development=False):
    host = ws["host"]
    port = int(ws["port"])
    if not 1 <= port <= 65535 or not re.fullmatch(r"[a-zA-Z0-9.-]+", host):
        raise ValueError("Invalid WebSocket address")
    if ws["scheme"] == "https":
        scheme = "wss"
    elif ws["scheme"] == "http" and development is True and urlsplit(origin).scheme == "http" and private_ipv4(host) and host == urlsplit(origin).hostname:
        scheme = "ws"
    else:
        raise ValueError("WSS required")
    return f"{scheme}://{host}:{port}/app/{quote(ws['key'],safe='')}?protocol=7&client=python&version=1.0"

def ensure_directory(path, mode):
    path.mkdir(mode=mode, parents=True, exist_ok=True)
    info = path.lstat()
    if not stat.S_ISDIR(info.st_mode) or info.st_uid != os.geteuid():
        raise RuntimeError("Unsafe Jukebox directory")
    path.chmod(mode)

def save(name, data):
    ensure_directory(STATE, 0o700)
    fd, filename = tempfile.mkstemp(prefix="."+name+".", dir=STATE)
    tmp = Path(filename)
    try:
        with os.fdopen(fd, "w") as stream:
            json.dump(data, stream)
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(tmp, STATE / name)
    finally:
        tmp.unlink(missing_ok=True)

def publish_status(status):
    safe = {k: status[k] for k in ("state","websocket","last_sync","error","song_count","artwork_errors","sync_done","sync_total","sync_phase") if k in status}
    safe["updated_at"] = int(time.time())
    ensure_directory(PUBLIC_STATUS.parent, 0o755)
    with tempfile.NamedTemporaryFile(mode="w", dir=PUBLIC_STATUS.parent, delete=False) as stream:
        tmp = Path(stream.name)
        json.dump(safe, stream)
    try:
        tmp.chmod(0o644)
        os.replace(tmp, PUBLIC_STATUS)
    finally:
        tmp.unlink(missing_ok=True)

def load(name):
    return json.loads((STATE / name).read_text())

def request(target, method="GET", data=None, token=None, raw=None, content_type=None, limit=2*1024*1024):
    headers = {"Accept": "application/json"}
    if token:
        headers["Authorization"] = "Bearer " + token
    if data is not None:
        raw = json.dumps(data).encode()
        content_type = "application/json"
    if content_type:
        headers["Content-Type"] = content_type
    with OPENER.open(urllib.request.Request(target, data=raw, headers=headers, method=method), timeout=5) as response:
        body = response.read(limit+1)
    if len(body)>limit:
        raise ValueError("Response too large")
    return json.loads(body)

class Cloud:
    def __init__(self, credentials):
        self.development = credentials.get("development") is True
        self.origin = url(credentials["url"], self.development)
        self.base = self.origin + "/api/v1/controller"
        self.token = credentials["token"]
        self.controller_id = credentials["controller_id"]
        if not re.fullmatch(r"[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}", self.controller_id):
            raise ValueError("Invalid controller identity")
        if not re.fullmatch("[a-f0-9]{64}", self.token):
            raise ValueError("Invalid token")
    def call(self, method, path, data=None, **kwargs):
        return request(self.base+path, method, data, self.token, **kwargs)

def local(path):
    data = request(LOCAL + path)
    if data.get("success") is not True:
        raise ValueError("Local API unavailable")
    return data

FESTIVE_LIGHTS = {"background":"#0f1f1d","cardBackground":"#234640","text":"#f6f1e4",
                  "accent":"#ffbe3d","accentText":"#0f1f1d","playingBorder":"#ffbe3d",
                  "queuedBorder":"#a9c2ba"}

def compatible_configuration(payload):
    # Older websites only accept grid/list and do not know the lights preset.
    # Never alter the actual local configuration.
    payload = dict(payload, ui=dict(payload["ui"]), theme=dict(payload["theme"]))
    if payload["ui"]["layout"] == "split":
        payload["ui"]["layout"] = "list"
    if payload["theme"].get("preset") == "lights":
        payload["theme"] = dict(FESTIVE_LIGHTS, preset="custom")
    return payload

def configuration(config, status, split_supported=False):
    ui = config.get("ui", {})
    theme = config.get("theme", {})
    qr = config.get("qrcode", {})
    result = {"title": (config.get("title") or "Jukebox")[:120], "enabled": bool(config.get("enabled")),
              "available": status.get("available") is True, "clockFormat": str(config.get("clockFormat", "24")),
              "ui": {"layout": ui.get("layout", "grid")}, "theme": {},
              "queueEnabled": bool(config.get("queueEnabled")), "queueLimit": max(1,min(500,int(config.get("queueLimit",5)))),
              "lockoutSeconds": max(0,min(3600,int(config.get("lockoutSeconds",30)))), "showSongProgress": bool(config.get("showSongProgress",True))}
    for k in ("hideClock","hideAttractScreen","highlightPlaying","highlightQueued","showQueuePositions","showMostPopular"):
        if k in ui: result["ui"][k] = bool(ui[k])
    for k in ("background","cardBackground","panelBackground","text","accent","accentText","playingBorder","queuedBorder"):
        if re.fullmatch(r"#[0-9a-fA-F]{6}", str(theme.get(k,""))): result["theme"][k] = theme[k]
    if theme.get("preset"): result["theme"]["preset"] = str(theme["preset"])[:40]
    if not result["theme"]: result["theme"]["preset"] = "default"
    q = {"enabled": bool(qr.get("enabled"))}
    for k in ("buttonText","title","message"):
        if qr.get(k): q[k] = str(qr[k])[:250]
    address = qr.get("url","")
    if address and urlsplit(address).scheme in ("http","https") and urlsplit(address).hostname:
        q["url"] = address[:1000]
    else: q["enabled"] = False
    result["qrcode"] = q
    return result if split_supported else compatible_configuration(result)

def sync_configuration(cloud, payload):
    try:
        result = cloud.call("PUT", "/configuration", payload)
    except urllib.error.HTTPError as exc:
        # A website may have been rolled back after capability discovery.
        # Retry only when the newer Split layout was actually sent.
        if exc.code != 422 or payload["ui"]["layout"] != "split":
            raise
        payload = compatible_configuration(payload)
        result = cloud.call("PUT", "/configuration", payload)
    return payload, result.get("splitLayout") is True

def catalogue_payload(response):
    """A single atomic catalogue/category snapshot, compatible with old websites.

    Categories are an optional top-level field: legacy versions validate only
    the unchanged sequence/title records. Derive memberships from the public
    /sequences response, never from the private settings or statistics file.
    """
    songs = response["sequences"]
    payload = {"songs": [{"sequence": song["id"], "title": song["title"] or song["id"]} for song in songs]}
    categories = response.get("categories")
    if not isinstance(categories, dict):
        return payload

    enabled = categories.get("enabled") is True
    items = [{"id": item["id"], "name": item["name"]} for item in categories.get("items", [])]
    valid_ids = {item["id"] for item in items}
    display = {"alignment": "left", "style": "rounded", "colourMode": "theme",
               "background": "#222222", "text": "#ffffff", "activeBackground": "#ffffff",
               "activeText": "#000000", "sticky": False, "remember": True, "resetAfterSeconds": 60}
    automatic = dict.fromkeys(("mostPopular", "trendingToday", "recentlyAdded", "notPlayedToday"), False)
    for options, source in ((display, categories.get("display") or {}),
                            (automatic, categories.get("automatic") or {})):
        for key in options:
            if key in source:
                options[key] = source[key]
    assignments = []
    if enabled:
        for song in songs:
            ids = list(dict.fromkeys(ident for ident in song.get("categoryIds", []) if ident in valid_ids))
            if ids:
                assignments.append({"sequence": song["id"], "categoryIds": ids})
    payload["categories"] = {"enabled": enabled, "showCounts": categories.get("showCounts") is True,
                             "items": items, "display": display, "automatic": automatic,
                             "assignments": assignments}
    return payload


def playback(config, status, songs, queue, split_supported=False):
    ids = [s["id"] for s in songs]
    current = None
    if status.get("playing") and not status.get("backgroundPlaying"):
        filename = status.get("contentFilename")
        if filename in ids: current = filename
        elif filename and config.get("contentType") != "video":
            matches = [s for s in ids if re.sub(r"\.fseq$","",s,flags=re.I)==re.sub(r"\.fseq$","",filename,flags=re.I)]
            if len(matches)==1: current=matches[0]
    elapsed = max(0,min(86400,int(status.get("milliseconds_elapsed") or 0)//1000)) if current else 0
    duration = min(86400,elapsed+max(0,int(status.get("seconds_remaining") or 0))) if current else 0
    result = {"current":current,"elapsed":elapsed,"duration":duration,
            "queue":[q["sequence"] for q in queue if q.get("sequence") in ids][:500],
            "lockoutRemaining":max(0,min(3600,int(status.get("lockoutRemaining") or 0))),
            "mostPopular":next((s["id"] for s in songs if s.get("mostPopular")),None)}
    # Background information is present only for an opted-in Split layout,
    # and only for a known catalogue item. It is NOT a guest request.
    if split_supported and config.get("ui", {}).get("layout") == "split":
        background = None
        if status.get("playing") and status.get("backgroundPlaying") is True:
            filename = status.get("currentFilename")
            match = filename if filename in ids else None
            if not match and filename and config.get("contentType") != "video":
                matches = [s for s in ids if re.sub(r"\.fseq$","",s,flags=re.I)==re.sub(r"\.fseq$","",filename,flags=re.I)]
                if len(matches) == 1:
                    match = matches[0]
            if match:
                background_elapsed = max(0,min(86400,int(status.get("milliseconds_elapsed") or 0)//1000))
                background_duration = min(86400,background_elapsed+max(0,int(status.get("seconds_remaining") or 0)))
                background = {"sequence":match,"elapsed":background_elapsed,"duration":background_duration}
        result["background"] = background
    return result

def artwork_signature(songs, root=None):
    root = (root or Path.home() / "media" / "images").resolve()
    result = []
    for song in songs:
        address = song.get("artwork")
        stamp = None
        if address:
            try:
                p = urlsplit(address)
                prefix = "/api/file/images/"
                decoded = unquote(p.path)
                if p.scheme or p.netloc or p.query or p.fragment or not decoded.startswith(prefix) or "\\" in decoded or any(part in (".","..") for part in decoded.split("/")):
                    raise ValueError("Invalid artwork path")
                file = (root / decoded[len(prefix):]).resolve()
                if not file.is_relative_to(root):
                    raise ValueError("Invalid artwork path")
                st = file.stat()
                stamp = (st.st_size, st.st_mtime_ns, st.st_ctime_ns, st.st_ino)
            except (OSError, ValueError, RuntimeError):
                pass
        result.append((song["id"], address, stamp))
    return result

def artwork_bytes(path):
    # Only local artwork URLs under the FPP images directory are accepted.
    p = urlsplit(path)
    decoded = unquote(p.path)
    if p.scheme or p.netloc or p.query or p.fragment or not decoded.startswith("/api/file/images/") or any(x in (".","..") for x in decoded.split("/")) or "\\" in decoded:
        raise ValueError("Invalid artwork path")
    with OPENER.open("http://127.0.0.1"+quote(decoded,safe="/"),timeout=5) as response:
        raw = response.read(16*1024*1024+1)
    if len(raw)>16*1024*1024: raise ValueError("Artwork too large")
    with Image.open(BytesIO(raw)) as image:
        image.thumbnail((1024,1024))
        image = image.convert("RGB")
        for quality in (85,70,50,30):
            out=BytesIO()
            image.save(out,format="JPEG",quality=quality)
            if len(out.getvalue())<=MAX_IMAGE: return out.getvalue()
    raise ValueError("Artwork exceeds upload limit")

def sync_artwork(cloud, songs, hashes, progress=lambda done,total: None):
    errors = 0
    for index,song in enumerate(songs):
        progress(index,len(songs))
        ident=song["id"]
        try:
            if not song.get("artwork"):
                if hashes.get(ident): cloud.call("DELETE","/artwork",{"sequence":ident})
                continue
            raw=artwork_bytes(song["artwork"])
            if hashlib.sha256(raw).hexdigest()==hashes.get(ident): continue
            boundary=os.urandom(16).hex()
            body=(f"--{boundary}\r\nContent-Disposition: form-data; name=\"sequence\"\r\n\r\n{ident}\r\n--{boundary}\r\nContent-Disposition: form-data; name=\"artwork\"; filename=\"artwork.jpg\"\r\nContent-Type: image/jpeg\r\n\r\n").encode()+raw+f"\r\n--{boundary}--\r\n".encode()
            cloud.call("POST","/artwork",raw=body,content_type="multipart/form-data; boundary="+boundary)
        except (OSError,ValueError) as exc:
            if isinstance(exc, urllib.error.HTTPError) and exc.code == 401: raise
            errors += 1
            failure("Artwork sync failed", exc)
    progress(len(songs),len(songs))
    return errors

async def websocket(cloud, status, wake):
    while True:
        try:
            ws=await asyncio.to_thread(cloud.call,"GET","/websocket")
            status["split_layout_supported"] = ws.get("splitLayout") is True
            target=websocket_target(cloud.origin, ws, cloud.development)
            async with connect_without_redirect(target,open_timeout=10,close_timeout=2,ping_interval=20,ping_timeout=20,max_size=65536) as socket:
                async for raw in socket:
                    event=json.loads(raw)
                    name=event.get("event")
                    if name=="pusher:connection_established":
                        data=json.loads(event["data"])
                        auth=await asyncio.to_thread(cloud.call,"POST","/websocket/auth",{"socket_id":data["socket_id"],"channel_name":ws["channel"]})
                        await socket.send(json.dumps({"event":"pusher:subscribe","data":{"channel":ws["channel"],"auth":auth["auth"]}}))
                    elif name=="pusher_internal:subscription_succeeded" and event.get("channel")==ws["channel"]:
                        if status["websocket"] != "subscribed":
                            LOG.info("WebSocket subscribed")
                        status["websocket"]="subscribed"
                        wake.set()
                    elif name=="pusher:ping":
                        await socket.send(json.dumps({"event":"pusher:pong","data":{}}))
                    elif name=="pusher:error": raise ValueError("Reverb error")
                    elif name=="song.requested" and event.get("channel")==ws["channel"]:
                        wake.set()
        except asyncio.CancelledError: raise
        except Exception as exc: failure("WebSocket connection failed", exc)
        finally: status["websocket"]="disconnected"
        await asyncio.sleep(5)

async def remote_worker(cloud,wake,status):
    while True:
        wake.clear()
        try:
            await asyncio.to_thread(cycle,cloud,STATE/"requests.sqlite3",
                                    lambda sequence: request(LOCAL+"/play","POST",{"sequence":sequence}))
        except Exception as exc:
            failure("Remote request cycle failed", exc)
        try:
            await asyncio.wait_for(wake.wait(),timeout=10 if status.get("websocket")=="subscribed" else 2)
        except asyncio.TimeoutError:
            pass

async def queue_worker():
    while True:
        try:
            current=await asyncio.to_thread(local,"/status")
            if current.get("advanceRequired") is True:
                await asyncio.to_thread(request,LOCAL+"/queue/advance","POST",{})
            elif not current.get("pendingInsertion") and (not current.get("playing") or current.get("backgroundPlaying") or not current.get("available")):
                queue=await asyncio.to_thread(local,"/queue")
                if queue.get("queue"):
                    await asyncio.to_thread(request,LOCAL+"/queue/next","POST",{})
        except Exception as exc:
            failure("Queue maintenance failed", exc)
        await asyncio.sleep(1)

async def run():
    cloud=Cloud(load("credentials.json"))
    status={"websocket":"connecting","state":"connecting"}
    wake=asyncio.Event()
    task=asyncio.create_task(websocket(cloud,status,wake))
    worker=asyncio.create_task(remote_worker(cloud,wake,status))
    queue_task=asyncio.create_task(queue_worker())
    previous=None
    last_catalog=0
    last_categories=None
    last_playback=0
    last_signature=None
    last_artwork=None
    force=asyncio.Event()
    asyncio.get_running_loop().add_signal_handler(signal.SIGUSR1,force.set)
    try:
        while True:
            try:
                config=(await asyncio.to_thread(local,"/config"))["config"]
                current=await asyncio.to_thread(local,"/status")
                sequence_response=await asyncio.to_thread(local,"/sequences")
                songs=sequence_response["sequences"]
                queue=(await asyncio.to_thread(local,"/queue"))["queue"]
                manual=force.is_set()
                force.clear()
                payload=configuration(config,current,status.get("split_layout_supported",False))
                if manual or payload!=previous:
                    previous,supported=await asyncio.to_thread(sync_configuration,cloud,payload)
                    status["split_layout_supported"]=supported
                catalogue=catalogue_payload(sequence_response)
                catalog=catalogue["songs"]
                categories=catalogue.get("categories")
                artwork_state=await asyncio.to_thread(artwork_signature,songs)
                full_sync=manual or status.get("catalog")!=catalog or artwork_state!=last_artwork or time.monotonic()-last_catalog>=300
                if full_sync or categories!=last_categories:
                    result=await asyncio.to_thread(cloud.call,"PUT","/songs",catalogue)
                    last_categories=categories
                    status["catalog"]=catalog
                    status["song_count"]=len(catalog)
                    # Membership/appearance changes alone don't require artwork uploads.
                    if full_sync:
                        last_catalog=time.monotonic()
                        last_artwork=artwork_state
                        await asyncio.to_thread(cloud.call,"PUT","/playback",playback(config,current,songs,queue,status.get("split_layout_supported",False)))
                        def progress(done,total):
                            status.update(sync_phase="artwork",sync_done=done,sync_total=total)
                            publish_status(status)
                        status["artwork_errors"]=await asyncio.to_thread(sync_artwork,cloud,songs,result.get("artwork") or {},progress)
                        status["sync_phase"]="complete" if not status["artwork_errors"] else "errors"
                        current=await asyncio.to_thread(local,"/status")
                        queue=(await asyncio.to_thread(local,"/queue"))["queue"]
                state=playback(config,current,songs,queue,status.get("split_layout_supported",False))
                background=state.get("background")
                signature=(state["current"],state["queue"],state["mostPopular"],state["lockoutRemaining"]>0,
                           background["sequence"] if background else None, "background" in state)
                if manual or signature!=last_signature or time.monotonic()-last_playback>=10:
                    await asyncio.to_thread(cloud.call,"PUT","/playback",state)
                    last_signature=signature
                    last_playback=time.monotonic()
                status.update(state="synced",last_sync=int(time.time()))
                status.pop("error",None)
            except urllib.error.HTTPError as exc:
                failure("Online synchronisation failed", exc)
                status.update(state="error",error=f"HTTP {exc.code}")
                if exc.code==401:
                    status["state"]="authentication_failed"
                    break
            except Exception as exc:
                failure("Online synchronisation failed", exc)
                status.update(state="error",error=safe_error(exc))
            publish_status(status)
            try:
                await asyncio.wait_for(force.wait(),timeout=1)
            except asyncio.TimeoutError:
                pass
    finally:
        for job in (task,worker,queue_task): job.cancel()
        await asyncio.gather(task,worker,queue_task,return_exceptions=True)
        if status["state"]!="authentication_failed": status["state"]="stopped"
        publish_status(status)
    if status["state"]=="authentication_failed":
        raise SystemExit(3)

def main():
    parser=argparse.ArgumentParser()
    parser.add_argument("command",choices=["pair","run","status","forget"])
    parser.add_argument("--url")
    parser.add_argument("--development", action="store_true", help="Allow plaintext HTTP/WS to a private IPv4 test server")
    args=parser.parse_args()
    if args.command=="pair":
        origin=url(args.url, args.development)
        if args.development: print("WARNING: Test credentials only; HTTP/WS traffic is unencrypted.")
        code=getpass.getpass("Pairing code: ").strip()
        result=request(origin+"/api/v1/controller/pair","POST",{"code":code})
        credentials = {"url":origin,"development":args.development,"token":result["token"],"controller_id":result["controller_id"]}
        Cloud(credentials)
        save("credentials.json",credentials)
        print("Paired.")
    elif args.command=="run":
        configure(STATE.parent)
        LOG.info("Online controller starting")
        ensure_directory(STATE, 0o700)
        ensure_directory(PUBLIC_STATUS.parent, 0o755)
        fd = os.open(PUBLIC_STATUS.parent / "controller.lock",
                     os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
        with os.fdopen(fd, "a") as lock:
            fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
            asyncio.run(run())
    elif args.command=="status": print(json.dumps(json.loads(PUBLIC_STATUS.read_text()),indent=2))
    elif args.command=="forget": (STATE/"credentials.json").unlink(missing_ok=True)

if __name__=="__main__":
    try: main()
    except KeyboardInterrupt: pass
    except Exception as exc:
        if sys.argv[1:2] == ["run"]:
            failure("Controller failed", exc)
        else:
            print("Controller failed:",safe_error(exc))
        raise SystemExit(1)
