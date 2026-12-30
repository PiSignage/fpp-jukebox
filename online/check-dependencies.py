"""Check the system interpreter without importing or running the controller."""
import sys

if len(sys.argv) == 1 or sys.argv[1] == "python3-pil":
    from PIL import Image
if len(sys.argv) == 1 or sys.argv[1] == "python3-websockets":
    from websocket_client import connect_without_redirect
