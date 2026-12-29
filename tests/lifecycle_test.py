"""Exercise lifecycle hooks in a sandbox without touching host systemd or /etc."""
import os
import json
from pathlib import Path
import shutil
import shlex
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parent.parent
SOCKET = "fpp-jukebox-online-manager.socket"
SERVICE = "fpp-jukebox-online-manager.service"
LEGACY = "fpp-jukebox-online.service"

class LifecycleTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.etc = self.root / "etc"
        self.units = self.etc / "systemd/system"
        self.units.mkdir(parents=True)
        self.bin = self.root / "bin"
        self.bin.mkdir()
        self.online = self.root / "online"
        self.online.mkdir()
        self.fpp_home = self.root / "home/fpp"
        self.fpp_home.mkdir(parents=True)
        self.media = self.root / "relocated media %"
        self.logs = self.root / "custom logs %"
        self.config = self.root / "custom config"
        self.config.mkdir()
        self.ram = self.root / "ram"
        self.ram.mkdir()
        self.data = self.media / "plugindata/fpp-jukebox"
        self.home = self.data / "online"
        self.home.mkdir(parents=True)
        (self.home / "manager.json").write_text("{}")
        (self.home / "enabled.json").write_text('{"enabled":true}')
        (self.data / "storage-v2.ready").write_text("2\n")
        (self.config / "plugin.fpp-jukebox.json").write_text('{"title":"Jukebox"}\n')
        self.fppdir = self.root / "fpp"
        (self.fppdir / "scripts").mkdir(parents=True)
        (self.fppdir / "scripts/common").write_text(
            "MEDIADIR="+shlex.quote(str(self.media))+"\nCFGDIR="+shlex.quote(str(self.config))+"\nLOGDIR="+shlex.quote(str(self.logs))+"\n")
        for name in (SOCKET, SERVICE):
            shutil.copyfile(ROOT / "online" / name, self.online / name)
        self.script("scripts/paths.sh")
        self.script("scripts/logging.sh")
        self.script("online/check-dependencies.py")
        self.script("scripts/storage.py")
        self.script("online/render-service.py")
        self.script("online/stop-manager.sh")
        self.script("online/remove-manager.sh")
        self.trace = self.root / "trace"
        self.trace.touch()
        self.env = dict(os.environ, PATH=str(self.bin)+":"+os.environ["PATH"],
                        TRACE=str(self.trace), UNITS=str(self.units), FPP_ACTIVE="1",
                        HOME=str(self.fpp_home), FPPDIR=str(self.fppdir))
        self.mock("id", 'echo 0')
        self.mock("runuser", r'''shift 3
if [[ "$1" == /usr/bin/python3 && "$2" == */check-dependencies.py ]]; then
    if [[ -n "$DEPS_MISSING" && ( "$DEPS_MISSING" == all || "$DEPS_MISSING" == "$3" || -z "$3" ) ]]; then
        test -f "$TRACE.installed"
        exit $?
    fi
    exit 0
fi
exec "$@"''')
        self.mock("apt-get", r'''echo "apt-get $*" >> "$TRACE"
test "$APT_FAIL" != 1 || exit 1
if [[ "$*" == *" install "* ]]; then touch "$TRACE.installed"; fi''')
        self.mock("systemctl", r'''
echo "$*" >> "$TRACE"
case "$1" in
    cat) test -f "$UNITS/$2";;
    is-active) test "$FPP_ACTIVE" = 1;;
    is-enabled)
        if [[ "$2" == "fpp-jukebox-online.service" ]]; then
            echo "${LEGACY_STATE:-enabled}"
        elif [[ "$2" == "fpp-jukebox-online-manager.socket" ]]; then
            echo "${SOCKET_STATE:-static}"
        else
            echo "${MANAGER_STATE:-static}"
        fi
        # Some systemd versions return nonzero for non-enabled units.
        exit 1;;
    disable)
        # Disable only actual enablement, not the static manager/socket.
        if [[ "$2" == "--runtime" ]]; then
            test "$3" = fpp-jukebox-online-manager.socket
        else
            case "$2" in
                fpp-jukebox-online.service) test "${LEGACY_STATE:-enabled}" = enabled;;
                fpp-jukebox-online-manager.service) test "$MANAGER_STATE" = enabled;;
                fpp-jukebox-online-manager.socket) test "$SOCKET_STATE" = enabled;;
                *) exit 1;;
            esac
        fi;;
    *) exit 0;;
esac
''')

    def mock(self, name, body):
        path = self.bin / name
        path.write_text("#!/bin/bash\n"+body+"\n")
        path.chmod(0o755)

    def script(self, name):
        source = ROOT / name
        directory = self.root / source.parent.name
        directory.mkdir(exist_ok=True)
        target = directory / source.name
        # Adapt only the sandbox copy's absolute host paths, as in ApiSandbox.
        target.write_text(source.read_text().replace("/etc/", str(self.etc)+"/")
                          .replace("/home/fpp/", str(self.fpp_home)+"/")
                          .replace("/dev/shm/fpp-jukebox", str(self.ram))
                          .replace("/tmp/fpp-jukebox-playback.lock", str(self.root / "old.lock")))
        return target

    def run_script(self, name, **env):
        subprocess.run(["bash", str(self.script(name))], check=True,
                       env=dict(self.env, **env), capture_output=True, text=True)

    def calls(self):
        return self.trace.read_text().splitlines()

    def test_full_installer_initialises_relocated_storage_before_online_setup(self):
        shutil.rmtree(self.data)
        (self.config / "plugin.fpp-jukebox.json").unlink()
        bundled = self.root / "config"
        bundled.mkdir()
        shutil.copyfile(ROOT / "config/fpp-jukebox.json.example", bundled / "fpp-jukebox.json.example")
        self.mock("chown", "exit 0")
        # Stub the optional dependency/provisioning phase (tested separately).
        # The actual installer and storage migration still run.
        (self.online / "setup-production.sh").write_text(
            '#!/bin/bash\ntest -f '+shlex.quote(str(self.data / "storage-v2.ready"))+'\n')
        self.run_script("scripts/fpp_install.sh")
        self.assertTrue((self.data / "storage-v2.ready").exists())
        self.assertTrue((self.data / "stats.json").exists())
        self.assertEqual(json.loads((self.config / "plugin.fpp-jukebox.json").read_text()),
                         json.loads((bundled / "fpp-jukebox.json.example").read_text()))
        self.assertFalse((self.config / "plugin.fpp-jukebox").exists())
        self.assertFalse((self.root / "old.lock").exists())
        logfile = self.logs / "plugin-fpp-jukebox.log"
        self.assertIn("Jukebox install complete", logfile.read_text())
        self.run_script("scripts/fpp_uninstall.sh", FPP_PLUGIN_REINSTALL="1")
        self.assertIn("Jukebox install complete", logfile.read_text())
        self.assertIn("Jukebox uninstall complete", logfile.read_text())
        self.assertFalse((self.media / "logs").exists())

    def test_full_installer_converts_gc2c_settings_on_upgrade(self):
        (self.config / "plugin.fpp-jukebox.json").unlink()
        native = self.config / "plugin.fpp-jukebox"
        native.write_text('jukeboxConfig = {"title":"Retained","queueEnabled":true}\n')
        (self.data / "stats.json").write_text('{"totalPlays":51}')
        (self.data / "queue.json").write_text('[{"sequence":"song"}]')
        (self.home / "credentials.json").write_text('{"token":"test-placeholder"}')
        self.mock("chown", "exit 0")
        (self.online / "setup-production.sh").write_text(
            '#!/bin/bash\ntest -f '+shlex.quote(str(self.config / "plugin.fpp-jukebox.json"))+'\n')
        self.run_script("scripts/fpp_install.sh")
        self.assertFalse(native.exists())
        self.assertEqual(json.loads((self.config / "plugin.fpp-jukebox.json").read_text()),
                         {"title": "Retained", "queueEnabled": True})
        self.assertEqual((self.data / "stats.json").read_text(), '{"totalPlays":51}')
        self.assertEqual((self.data / "queue.json").read_text(), '[{"sequence":"song"}]')
        self.assertEqual((self.home / "credentials.json").read_text(), '{"token":"test-placeholder"}')
        self.assertEqual((self.home / "enabled.json").read_text(), '{"enabled":true}')

    def test_fresh_install_only_starts_when_fpp_running(self):
        self.run_script("online/install-manager.sh", FPP_ACTIVE="0")
        self.assertNotIn(f"start {SOCKET} {SERVICE}", self.calls())
        self.assertTrue((self.units / SERVICE).exists())
        self.assertTrue((self.units / SOCKET).exists())
        self.assertFalse(any(line.startswith("enable ") for line in self.calls()))
        self.run_script("online/install-manager.sh")
        self.assertIn(f"start {SOCKET} {SERVICE}", self.calls())

    def test_upgrade_stops_old_services_and_retains_enabled_state(self):
        for name in (SOCKET, SERVICE, LEGACY):
            (self.units / name).touch()
        self.run_script("online/install-manager.sh")
        calls = self.calls()
        self.assertLess(calls.index(f"stop {SOCKET} {SERVICE} {LEGACY}"),
                        calls.index("daemon-reload"))
        self.assertLess(calls.index("daemon-reload"), calls.index(f"start {SOCKET} {SERVICE}"))
        self.assertFalse((self.units / LEGACY).exists())
        self.assertIn(f"disable {LEGACY}", calls)
        self.assertNotIn(f"disable {SOCKET}", calls)
        self.assertNotIn(f"disable {SERVICE}", calls)
        self.assertEqual((self.home / "enabled.json").read_text(), '{"enabled":true}')
        self.assertFalse(any(line.startswith("enable ") for line in calls))

    def test_static_units_are_stopped_without_disable_warning(self):
        for name in (SOCKET, SERVICE):
            (self.units / name).touch()
        self.run_script("online/stop-manager.sh")
        calls = self.calls()
        self.assertIn(f"stop {SOCKET} {SERVICE}", calls)
        self.assertIn(f"is-enabled {SOCKET}", calls)
        self.assertIn(f"is-enabled {SERVICE}", calls)
        self.assertFalse(any(line.startswith("disable ") for line in calls))

    def test_older_independently_enabled_manager_and_socket_are_disabled(self):
        for name in (SOCKET, SERVICE):
            (self.units / name).touch()
        self.run_script("online/stop-manager.sh", SOCKET_STATE="enabled",
                        MANAGER_STATE="enabled")
        self.assertEqual([f"disable {SOCKET}", f"disable {SERVICE}"],
                         [line for line in self.calls() if line.startswith("disable ")])

    def test_runtime_enablement_is_removed_but_disabled_unit_is_skipped(self):
        for name in (SOCKET, SERVICE, LEGACY):
            (self.units / name).touch()
        self.run_script("online/stop-manager.sh", SOCKET_STATE="enabled-runtime",
                        MANAGER_STATE="static", LEGACY_STATE="disabled")
        calls = self.calls()
        self.assertEqual([f"disable --runtime {SOCKET}"],
                         [line for line in calls if line.startswith("disable ")])

    def test_failed_upgrade_removes_old_units_instead_of_leaving_old_manager(self):
        for name in (SOCKET, SERVICE):
            (self.units / name).touch()
        self.script("online/prepare-dependencies.sh")
        with self.assertRaises(subprocess.CalledProcessError):
            self.run_script("online/setup-production.sh", DEPS_MISSING="all", APT_FAIL="1")
        self.assertFalse((self.units / SOCKET).exists())
        self.assertFalse((self.units / SERVICE).exists())
        self.assertEqual((self.home / "enabled.json").read_text(), '{"enabled":true}')
        calls = self.calls()
        self.assertIn(f"stop {SOCKET} {SERVICE}", calls)
        self.assertNotIn(f"start {SOCKET} {SERVICE}", calls)

    def test_hooks_are_nonblocking_and_absent_units_are_noop(self):
        self.run_script("scripts/postStart.sh")
        self.run_script("scripts/preStop.sh")
        self.assertEqual([], self.calls())
        for name in (SOCKET, SERVICE):
            (self.units / name).touch()
        self.run_script("scripts/postStart.sh")
        self.run_script("scripts/preStop.sh")
        self.assertEqual([f"--no-block start {SOCKET} {SERVICE}",
                          f"--no-block stop {SOCKET} {SERVICE}"], self.calls())

    def test_uninstall_removes_partial_install_and_is_repeatable(self):
        (self.units / SOCKET).touch()
        key_dir = self.etc / "fpp-jukebox-online"
        key_dir.mkdir()
        (key_dir / "admin.key").touch()
        self.run_script("online/remove-manager.sh")
        self.run_script("online/remove-manager.sh")
        self.assertFalse((self.units / SOCKET).exists())
        self.assertFalse(key_dir.exists())
        self.assertIn(f"stop {SOCKET}", self.calls())
        self.assertEqual(self.calls().count(f"stop {SOCKET}"), 1)

    def test_reinstall_retains_enabled_state_but_ordinary_uninstall_removes_it(self):
        self.run_script("scripts/fpp_uninstall.sh", FPP_PLUGIN_REINSTALL="1")
        self.assertEqual((self.home / "enabled.json").read_text(), '{"enabled":true}')
        self.assertTrue((self.config / "plugin.fpp-jukebox.json").exists())
        self.run_script("scripts/fpp_uninstall.sh", FPP_PLUGIN_REINSTALL="0")
        self.assertFalse(self.data.exists())
        self.assertFalse(self.ram.exists())
        self.assertFalse((self.config / "plugin.fpp-jukebox.json").exists())
        self.home.mkdir(parents=True)
        (self.home / "enabled.json").write_text('{"enabled":true}')
        self.run_script("scripts/fpp_uninstall.sh", FPP_PLUGIN_REINSTALL="")
        self.assertFalse(self.data.exists())

    def test_relocated_systemd_paths_are_rendered(self):
        self.run_script("online/install-manager.sh")
        unit = (self.units / SERVICE).read_text()
        escaped_data = str(self.data).replace("%", "%%")
        self.assertIn('Environment="FPP_JUKEBOX_DATA_DIR='+escaped_data+'"', unit)
        self.assertIn('ExecStart=/usr/bin/python3 "'+str(self.online)+'/manager.py"', unit)
        self.assertIn('Environment="FPP_JUKEBOX_LOG_DIR='+str(self.logs).replace("%", "%%")+'"', unit)
        self.assertIn("StandardOutput=null", unit)
        self.assertIn("StandardError=null", unit)
        self.assertNotIn(".venv", unit)
        self.assertNotIn("@LOG@", unit)
        self.assertNotIn("@DATA@", unit)
        self.assertNotIn("@BASE@", unit)

    def test_declared_dependencies_do_not_trigger_apt_when_present(self):
        self.run_script("online/prepare-dependencies.sh")
        self.assertEqual([], self.calls())

    def test_legacy_dependency_fallback_installs_only_missing_package(self):
        self.run_script("online/prepare-dependencies.sh", DEPS_MISSING="python3-pil")
        self.assertEqual(["apt-get update",
                          "apt-get -y --no-install-recommends install python3-pil"], self.calls())
        self.run_script("online/prepare-dependencies.sh")
        self.assertEqual(2, len(self.calls()))

    def test_units_are_not_independently_enabled_and_follow_fpp(self):
        for name in (SOCKET, SERVICE):
            source = (ROOT / "online" / name).read_text()
            self.assertIn("PartOf=fppd.service", source)
            self.assertNotIn("WantedBy=", source)


if __name__ == "__main__":
    unittest.main()
