"""Render a systemd service using the installed, potentially relocated paths."""
from pathlib import Path
import re
import sys


def systemd_escape(value, *, exec_arg=False):
    if not value.startswith("/") or any(ord(char) < 32 or ord(char) == 127 for char in value):
        raise ValueError("Invalid absolute service path")
    escaped = value.replace("\\", "\\\\").replace('"', '\\"').replace("%", "%%")
    return escaped.replace("$", "$$") if exec_arg else escaped


def render(template, base, data, log):
    values = {"@DATA@": systemd_escape(data), "@LOG@": systemd_escape(log), "@BASE@": systemd_escape(base, exec_arg=True)}
    return re.sub(r"@DATA@|@BASE@|@LOG@", lambda match: values[match.group()], template)


if __name__ == "__main__":
    base, data, log, destination = sys.argv[1:]
    template = (Path(base) / "fpp-jukebox-online-manager.service").read_text()
    Path(destination).write_text(render(template, base, data, log))
