"""Secure WebSocket connection on both supported distribution APIs."""
import inspect
import logging

from websockets.exceptions import SecurityError

try:
    from websockets.asyncio.client import connect as modern_connect
except ImportError:
    modern_connect = None

# Older distribution packages expose the legacy API. Never follow a redirect,
# and disable the newer API's automatic proxy discovery explicitly.
if (modern_connect is not None and hasattr(modern_connect, "process_redirect")
        and "proxy" in inspect.signature(modern_connect).parameters):
    class NoRedirectConnect(modern_connect):
        def process_redirect(self, exc):
            return exc

    USE_MODERN = True
else:
    from websockets.legacy.client import connect as legacy_connect

    if not hasattr(legacy_connect, "handle_redirect"):
        raise ImportError("Unsupported legacy WebSocket API")

    class NoRedirectConnect(legacy_connect):
        def handle_redirect(self, uri):
            raise SecurityError("WebSocket redirect refused")

    USE_MODERN = False

# Handshake messages and library debug logs can include protocol data.
WIRE_LOG = logging.getLogger("fpp-jukebox.wire")
WIRE_LOG.addHandler(logging.NullHandler())
WIRE_LOG.propagate = False


def connect_without_redirect(target, **options):
    if USE_MODERN:
        options["proxy"] = None
    return NoRedirectConnect(target, logger=WIRE_LOG, **options)
