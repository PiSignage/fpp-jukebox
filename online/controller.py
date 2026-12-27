"""Optional read-only Jukebox Online synchronisation. No playback commands."""
import argparse
import asyncio
import base64
import getpass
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
from websockets.asyncio.client import connect

class NoRedirectConnect(connect):
    def process_redirect(self, exc):
        return exc

LOCAL = "http://127.0.0.1/api/plugin/fpp-jukebox"
STATE = Path.home() / ".fpp-jukebox-online"
MAX_IMAGE = 512 * 1024
PUBLIC_STATUS = Path('/run/fpp-jukebox-online/status.json')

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

def save(name, data):
    STATE.mkdir(mode=0o700, exist_ok=True)
    os.chmod(STATE, 0o700)
    tmp = STATE / (name + ".tmp")
    fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(fd, "w") as stream:
        json.dump(data, stream)
        stream.flush()
        os.fsync(stream.fileno())
    os.replace(tmp, STATE / name)

def publish_status(status):
    safe = {k: status[k] for k in ("state","websocket","last_sync","error","song_count","artwork_errors") if k in status}
    safe["updated_at"] = int(time.time())
    save("status.json", safe)
    if PUBLIC_STATUS.parent.is_dir():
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
        if not re.fullmatch("[a-f0-9]{64}", self.token):
            raise ValueError("Invalid token")
    def call(self, method, path, data=None, **kwargs):
        return request(self.base+path, method, data, self.token, **kwargs)

def local(path):
    data = request(LOCAL + path)
    if data.get("success") is not True:
        raise ValueError("Local API unavailable")
    return data

def configuration(config, status):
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
    return result

def playback(config, status, songs, queue):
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
    return {"current":current,"elapsed":elapsed,"duration":duration,
            "queue":[q["sequence"] for q in queue if q.get("sequence") in ids][:500],
            "lockoutRemaining":max(0,min(3600,int(status.get("lockoutRemaining") or 0))),
            "mostPopular":next((s["id"] for s in songs if s.get("mostPopular")),None)}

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

def sync_artwork(cloud, songs, hashes):
    errors = 0
    for song in songs:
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
            print("Artwork sync failed:",type(exc).__name__,flush=True)
    return errors

async def websocket(cloud, status):
    while True:
        try:
            ws=await asyncio.to_thread(cloud.call,"GET","/websocket")
            target=websocket_target(cloud.origin, ws, cloud.development)
            async with NoRedirectConnect(target,open_timeout=10,close_timeout=2,ping_interval=20,ping_timeout=20,max_size=65536,proxy=None) as socket:
                async for raw in socket:
                    event=json.loads(raw)
                    name=event.get("event")
                    if name=="pusher:connection_established":
                        data=json.loads(event["data"])
                        auth=await asyncio.to_thread(cloud.call,"POST","/websocket/auth",{"socket_id":data["socket_id"],"channel_name":ws["channel"]})
                        await socket.send(json.dumps({"event":"pusher:subscribe","data":{"channel":ws["channel"],"auth":auth["auth"]}}))
                    elif name=="pusher_internal:subscription_succeeded" and event.get("channel")==ws["channel"]:
                        status["websocket"]="subscribed"
                    elif name=="pusher:ping":
                        await socket.send(json.dumps({"event":"pusher:pong","data":{}}))
                    elif name=="pusher:error": raise ValueError("Reverb error")
                    # Stage 7C will handle song.requested; never claim here.
        except asyncio.CancelledError: raise
        except Exception: pass
        finally: status["websocket"]="disconnected"
        await asyncio.sleep(5)

async def run():
    cloud=Cloud(load("credentials.json"))
    status={"websocket":"connecting","state":"connecting"}
    task=asyncio.create_task(websocket(cloud,status))
    previous=None
    last_catalog=0
    try:
        while True:
            try:
                config=(await asyncio.to_thread(local,"/config"))["config"]
                current=await asyncio.to_thread(local,"/status")
                songs=(await asyncio.to_thread(local,"/sequences"))["sequences"]
                queue=(await asyncio.to_thread(local,"/queue"))["queue"]
                payload=configuration(config,current)
                # Read-only preview must not accept public requests before Stage 7C.
                payload["available"]=False
                if payload!=previous:
                    await asyncio.to_thread(cloud.call,"PUT","/configuration",payload)
                    previous=payload
                catalog=[{"sequence":s["id"],"title":s["title"] or s["id"]} for s in songs]
                if time.monotonic()-last_catalog>=60 or status.get("catalog")!=catalog:
                    result=await asyncio.to_thread(cloud.call,"PUT","/songs",{"songs":catalog})
                    status["catalog"]=catalog
                    last_catalog=time.monotonic()
                    status["song_count"]=len(catalog)
                    status["artwork_errors"]=await asyncio.to_thread(sync_artwork,cloud,songs,result.get("artwork") or {})
                await asyncio.to_thread(cloud.call,"PUT","/playback",playback(config,current,songs,queue))
                status.update(state="synced",last_sync=int(time.time()))
                status.pop("error",None)
            except urllib.error.HTTPError as exc:
                status.update(state="error",error=f"HTTP {exc.code}")
                if exc.code==401:
                    status["state"]="authentication_failed"
                    break
            except Exception as exc:
                status.update(state="error",error=type(exc).__name__)
            publish_status(status)
            await asyncio.sleep(5)
    finally:
        task.cancel()
        await asyncio.gather(task,return_exceptions=True)
        if status["state"]!="authentication_failed": status["state"]="stopped"
        publish_status(status)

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
        save("credentials.json",{"url":origin,"development":args.development,"token":result["token"],"controller_id":result["controller_id"]})
        print("Paired. Remote playback is disabled in this stage.")
    elif args.command=="run": asyncio.run(run())
    elif args.command=="status": print(json.dumps(load("status.json"),indent=2))
    elif args.command=="forget": (STATE/"credentials.json").unlink(missing_ok=True)

if __name__=="__main__":
    try: main()
    except KeyboardInterrupt: pass
    except Exception as exc:
        print("Controller failed:",type(exc).__name__)
        raise SystemExit(1)
