"""Curated diagnostics in the FPP-managed log; no protocol payloads."""
import logging
from logging.handlers import WatchedFileHandler
import os
from pathlib import Path
import threading
import time
from urllib.error import HTTPError

LOG = logging.getLogger("fpp-jukebox")
LOG.addHandler(logging.NullHandler())
LOG.propagate = False
LOG.setLevel(logging.INFO)
_last = {}
_lock = threading.Lock()


def configure(data_directory):
    directory = Path(os.environ.get("FPP_JUKEBOX_LOG_DIR") or os.environ.get("LOGDIR") or
                     str(Path(data_directory).parent.parent / "logs"))
    directory.mkdir(parents=True, exist_ok=True)
    handler = WatchedFileHandler(directory / "plugin-fpp-jukebox.log",
                                 mode="a", encoding="utf-8")
    handler.setFormatter(logging.Formatter("[%(asctime)s] %(levelname)s %(message)s",
                                          datefmt="%Y-%m-%d %H:%M:%S"))
    for old in LOG.handlers[:]:
        LOG.removeHandler(old)
        old.close()
    LOG.addHandler(handler)


def safe_error(exc):
    # Never include the exception text: it may contain credentials, URLs or
    # server response bodies.
    if isinstance(exc, HTTPError):
        return "HTTP " + str(exc.code)
    return type(exc).__name__


def failure(category, exc=None):
    """Throttle repeating failures, independently per process and category."""
    with _lock:
        now = time.monotonic()
        if now - _last.get(category, float("-inf")) < 60:
            return
        _last[category] = now
    LOG.warning("%s%s", category, ": " + safe_error(exc) if exc else "")
