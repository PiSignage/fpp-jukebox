"""Durable at-most-once execution and acknowledgement recovery."""
import json
import os
import stat
import sqlite3
import time
import uuid
import urllib.error

RETENTION_SECONDS = 86400
ACK_GRACE_SECONDS = 300
MAX_REQUEST_LIFETIME = 86400

def execute(db, item, play, now=time.time):
    ident, sequence, expires = item.get("id"), item.get("sequence"), item.get("expires_at")
    try:
        if str(uuid.UUID(ident)) != ident: return
    except (ValueError, TypeError, AttributeError):
        return
    if not isinstance(sequence,str) or not sequence or type(expires) is not int:
        return
    current = now()
    if not current < expires <= current + MAX_REQUEST_LIFETIME:
        return
    with db:
        reserved=db.execute("INSERT OR IGNORE INTO requests(id,expires) VALUES (?,?)",(ident,expires)).rowcount
    if not reserved or expires <= now(): return
    result=None
    try:
        response=play(sequence)
        if response.get("success") is True:
            if response.get("queued") is True:
                position=response.get("position")
                if type(position) is int and 1<=position<=500:
                    result={"status":"queued","position":position}
            else:
                result={"status":"started"}
    except urllib.error.HTTPError as exc:
        if exc.code == 400:
            try:
                message=json.loads(exc.read(8192)).get("message","")
                reason=None
                if message=="The jukebox queue is full.": reason="full"
                elif message.endswith(" is already in the queue."): reason="duplicate"
                elif message.startswith("Please wait "): reason="lockout"
                elif message in ("The jukebox is currently disabled.","The jukebox is currently outside its scheduled hours."): reason="unavailable"
                elif message in ("Sequence is not available.","Invalid sequence filename."): reason="unknown"
                if reason: result={"status":"rejected","reason":reason}
            except (ValueError,AttributeError): pass
    except (OSError,ValueError): pass
    if result:
        with db:
            db.execute("UPDATE requests SET result=? WHERE id=?",(json.dumps(result),ident))

def journal(path):
    # SQLite may otherwise create a world-readable database in a CLI session.
    fd = os.open(path, os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
    try:
        info = os.fstat(fd)
        if not stat.S_ISREG(info.st_mode):
            raise ValueError("Invalid request journal")
        if stat.S_IMODE(info.st_mode) != 0o600:
            os.fchmod(fd, 0o600)
    finally:
        os.close(fd)
    db=sqlite3.connect(path)
    db.execute("PRAGMA synchronous=FULL")
    db.execute("PRAGMA secure_delete=ON")
    db.execute("CREATE TABLE IF NOT EXISTS requests(id TEXT PRIMARY KEY, expires INTEGER NOT NULL, result TEXT, sent INTEGER DEFAULT 0)")
    db.commit()
    return db

def cycle(cloud,path,play):
    db=journal(path)
    try:
        now=int(time.time())
        prune(db, now)
        flush(cloud,db,now)
        item=cloud.call("POST","/requests/claim",{}).get("request")
        if item:
            execute(db,item,play)
            flush(cloud,db,int(time.time()))
    finally:
        db.close()

def prune(db, now, *, manual=False):
    # Manual removal is limited to expired records outside the acknowledgement
    # retry window. Never erase an active reservation or an eligible ACK.
    retention = ACK_GRACE_SECONDS if manual else RETENTION_SECONDS
    with db:
        return db.execute("DELETE FROM requests WHERE expires<?", (now - retention,)).rowcount


def prune_journal(path, *, manual=False, now=None):
    # An unpaired/unused installation must not create a journal just to purge.
    if not path.exists() and not path.is_symlink():
        return 0
    db = journal(path)
    try:
        return prune(db, int(time.time()) if now is None else now, manual=manual)
    finally:
        db.close()


def flush(cloud,db,now):
    for ident,result in db.execute(
            "SELECT id,result FROM requests WHERE sent=0 AND result IS NOT NULL AND expires+?>=?",
            (ACK_GRACE_SECONDS, now)).fetchall():
        try:
            cloud.call("POST","/requests/"+ident+"/ack",json.loads(result))
        except urllib.error.HTTPError as exc:
            if exc.code not in (404,409,422): raise
        with db:
            db.execute("UPDATE requests SET sent=1 WHERE id=?",(ident,))
