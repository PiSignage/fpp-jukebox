"""Unprivileged management service. Explicit administrator key required."""
import hashlib
import hmac
import json
import os
import re
import socket
import signal
import subprocess
import sys
import time
import getpass
from pathlib import Path
import controller as c
from plugin_log import LOG, configure, failure
from remote_requests import prune_journal

def authorize(key, settings):
    return isinstance(key,str) and len(key)<=256 and hmac.compare_digest(hashlib.sha256(key.encode()).hexdigest(),settings.get("key_hash",""))

PRODUCTION_ORIGIN = "https://jukebox-online.fpp-zettle.co.uk"

def provision_automatic():
    if not (c.STATE/"manager.json").exists():
        c.save("enabled.json",{"enabled":False})
        c.save("manager.json",{"origin":PRODUCTION_ORIGIN,"development":False,"production_setup":True})

def service_key():
    key=Path("/etc/fpp-jukebox-online/admin.key").read_text().strip()
    if not re.fullmatch("[a-f0-9]{64}",key): raise ValueError("Invalid service credential")
    return key

def authorize_service(key):
    return isinstance(key,str) and len(key)==64 and hmac.compare_digest(key,service_key())

def provision_production():
    key=getpass.getpass("New administration key (at least 20 characters): ")
    if not 20<=len(key)<=256: raise ValueError("Invalid key length")
    if (c.STATE/"manager.json").exists(): raise ValueError("Existing provisioning retained; migrate explicitly")
    c.save("manager.json",{"origin":PRODUCTION_ORIGIN,"development":False,"key_hash":hashlib.sha256(key.encode()).hexdigest(),"production_setup":True})

def provision(development=False):
    if development: print("WARNING: HTTP/WS exposes test credentials on the network.")
    origin=c.url(input("Trusted website origin: ").strip(), development)
    key=getpass.getpass("New administration key (at least 20 characters): ")
    if len(key)<20 or len(key)>256: raise ValueError("Invalid key length")
    c.save("manager.json",{"origin":origin,"development":development,"key_hash":hashlib.sha256(key.encode()).hexdigest()})

class Manager:
    def __init__(self):
        self.settings=c.load("manager.json")
        self.child=None
        self.started_at=0
        self.enabled=False
        self.retry_at=0
        self.failures=0
        self.auth_failed=False
        self.next_history_purge=0
        try: self.enabled=c.load("enabled.json").get("enabled") is True
        except FileNotFoundError: pass
    def stop(self):
        if self.child and self.child.poll() is None:
            self.child.terminate()
            try: self.child.wait(timeout=10)
            except subprocess.TimeoutExpired:
                self.child.kill()
                self.child.wait()
        self.child=None
    def set_enabled(self,value):
        c.save("enabled.json",{"enabled":value})
        self.enabled=value
        self.auth_failed=False
    def start(self):
        if self.enabled and time.monotonic()>=self.retry_at and self.child is None and (c.STATE/"credentials.json").is_file():
            self.started_at=time.monotonic()
            self.child=subprocess.Popen([sys.executable,str(Path(c.__file__).resolve()),"run"])
    def handle(self,data):
        if not isinstance(data,dict) or not authorize_service(data.get("key")):
            return {"ok":False,"message":"Administration authentication failed."}
        action=data.get("action")
        if action in ("pair","pair-production"):
            code=data.get("code","")
            if not isinstance(code,str) or not re.fullmatch("[a-fA-F0-9]{16}",code):
                return {"ok":False,"message":"Invalid pairing code."}
            production=action=="pair-production"
            development=not production and self.settings.get("development") is True
            origin=c.url(PRODUCTION_ORIGIN if production else self.settings["origin"], development)
            result=c.request(origin+"/api/v1/controller/pair","POST",{"code":code})
            credentials = {"url":origin,"development":development,"token":result["token"],"controller_id":result["controller_id"]}
            c.Cloud(credentials)
            self.set_enabled(False)
            self.stop()
            c.save("credentials.json",credentials)
            if production:
                self.settings=dict(self.settings,origin=PRODUCTION_ORIGIN,development=False,production_setup=True)
                c.save("manager.json",self.settings)
            if self.settings.get("production_setup") is True and origin==PRODUCTION_ORIGIN and not development:
                self.retry_at=0
                self.failures=0
                self.set_enabled(True)
                self.start()
        elif action=="enable":
            if not (c.STATE/"credentials.json").is_file(): return {"ok":False,"message":"Pair first."}
            self.retry_at=0
            self.failures=0
            self.set_enabled(True)
            self.start()
        elif action=="disable":
            self.set_enabled(False)
            self.stop()
        elif action=="restart":
            if not self.enabled: return {"ok":False,"message":"Enable first."}
            self.stop()
            self.retry_at=0
            self.failures=0
            self.start()
        elif action=="sync":
            if not self.child or self.child.poll() is not None:
                return {"ok":False,"message":"Enable the controller first."}
            if time.monotonic()-self.started_at<3:
                return {"ok":False,"message":"Controller starting. Try again shortly."}
            self.child.send_signal(signal.SIGUSR1)
            return {"ok":True,"message":"Synchronisation requested."}
        elif action=="clear-history":
            prune_journal(c.STATE/"requests.sqlite3", manual=True)
            LOG.info("Expired request history cleared")
            return {"ok":True,"message":"Expired request history cleared. Active requests and recent acknowledgements retained."}
        elif action=="forget":
            self.set_enabled(False)
            self.stop()
            (c.STATE/"credentials.json").unlink(missing_ok=True)
        else: return {"ok":False,"message":"Unknown action."}
        LOG.info("Administration action completed: %s", action)
        return {"ok":True,"message":"Action completed."}
    def status(self):
        if self.child and self.child.poll() is not None:
            code=self.child.returncode
            self.child=None
            if code==3:
                LOG.warning("Controller authentication failed; disabled")
                self.set_enabled(False)
                self.auth_failed=True
            else:
                failure("Controller exited; retry scheduled")
                if time.monotonic()-self.started_at>=60: self.failures=0
                self.failures+=1
                delay=min(60,2**min(self.failures,6))
                self.retry_at=time.monotonic()+delay
                c.publish_status({"state":"recovering","websocket":"disconnected","error":"Controller exited; retry scheduled"})
        # The controller prunes its journal while running. The idle manager
        # also prunes it, even when Online is disconnected or unpaired.
        if self.child is None and time.monotonic() >= self.next_history_purge:
            self.next_history_purge = time.monotonic() + 60
            try:
                prune_journal(c.STATE/"requests.sqlite3")
            except Exception as exc:
                failure("Request history cleanup failed", exc)
        if not self.enabled:
            c.publish_status({"state":"authentication_failed" if self.auth_failed else ("disabled" if (c.STATE/"credentials.json").is_file() else "unpaired"),"websocket":"disconnected"})
        self.start()
    def run(self):
        listener=socket.socket(fileno=3)
        listener.settimeout(1)
        try:
            while True:
                self.status()
                try: conn,_=listener.accept()
                except TimeoutError: continue
                with conn:
                    conn.settimeout(2)
                    try:
                        with conn.makefile("rb") as stream:
                            raw=stream.readline(4097)
                        if len(raw)>4096: raise ValueError("Request too large")
                        result=self.handle(json.loads(raw))
                    except Exception as exc:
                        failure("Administration request failed", exc)
                        result={"ok":False,"message":"Action failed. Check configuration and pairing code."}
                    try: conn.sendall(json.dumps(result).encode()+b"\n")
                    except OSError: pass
        finally: self.stop()

if __name__=="__main__":
    if sys.argv[1:]==["provision"]: provision()
    elif sys.argv[1:]==["provision","--development"]: provision(True)
    elif sys.argv[1:]==["provision-production"]: provision_production()
    elif sys.argv[1:]==["provision-automatic"]: provision_automatic()
    else:
        try:
            configure(c.STATE.parent)
            LOG.info("Online manager starting")
            Manager().run()
        except Exception as exc:
            failure("Online manager failed", exc)
            raise SystemExit(1) from None
