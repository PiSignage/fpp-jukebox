# Jukebox Online (developer notes)

For normal installation and pairing, use FPP Plugin Manager and follow the
[production guide](PRODUCTION.md). All commands below are for development or
diagnosis on a spare FPP, not the live display.

The installer provisions an unprivileged local manager and Unix administration
socket. FPP starts and stops them using its lifecycle hooks. The manager starts
the controller only when it is paired and enabled. Do not independently enable
the units at boot or run a standalone controller alongside the manager.

## Tests

Run as the unprivileged development user with a separate virtual environment:

```sh
python3 -m venv online/.venv
online/.venv/bin/pip install -r online/requirements.txt
online/.venv/bin/python -m unittest discover -s online
python3 tests/lifecycle_test.py
python3 tests/storage_test.py
```

The lifecycle and storage tests use temporary directories and mocked systemctl,
never the real systemd service manager. To override the media-derived private
data location during isolated development, set FPP_JUKEBOX_DATA_DIR to a
private test directory (never the live controller data). Follow the production guide for verification on a
real spare FPP. Keep pairing credentials private.

## Private LAN development (test credentials only)

The website must normally expose trusted HTTPS and WSS. For isolated testing
with Laravel on port 8000 and Reverb on 8080, set REVERB_HOST to the same private
IPv4 address as the Laravel origin and REVERB_SCHEME=http. The standalone
developer CLI supports explicit development mode:

```sh
online/.venv/bin/python online/controller.py pair --url http://192.168.1.132:8000 --development
online/.venv/bin/python online/controller.py run
```

Stop the manager on the spare FPP before running this CLI. Use a disposable
show and isolated test credentials, and revoke them afterwards. HTTP and WS are
unencrypted; plaintext WebSocket discovery must match the private IPv4 API host.
HTTPS/WSS remain the default, with certificate verification and no redirect
following. Re-pair without development mode for production.
