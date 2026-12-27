import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest


ROOT = Path(__file__).resolve().parents[2]


@unittest.skipUnless(shutil.which("dpkg") and Path("/bin/sh").is_file(), "Debian package tools required")
class SerialPackageTest(unittest.TestCase):
    def test_downgrade_stops_console_units_missing_in_the_target_version(self):
        # Run the installed package's prerm without invoking helpers from the host station.
        script = (ROOT / "debian/prerm").read_text().replace(
            "/usr/lib/cmprovision/", '"$TEST_ROOT"/usr/lib/cmprovision/'
        )
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            log = root / "calls"
            (root / "dpkg").symlink_to(shutil.which("dpkg"))
            for name in ("deb-systemd-invoke", "deb-systemd-helper"):
                helper = root / name
                helper.write_text('#!/bin/sh\nprintf "%s %s\\n" "${0##*/}" "$*" >> "$CALLS"\n')
                helper.chmod(0o755)

            retired = [
                "deb-systemd-invoke stop cmprovision-serial-web.socket",
                "deb-systemd-invoke stop cmprovision-serial-web.service",
                "deb-systemd-helper purge cmprovision-serial-web.socket",
            ]
            env = dict(os.environ, PATH=temp, TEST_ROOT=temp, CALLS=str(log))
            versions = (
                ("2.30.13", retired),
                ("2.30.14~dev3", retired),
                ("2.30.14~rc1", retired),
                ("2.30.14", []),
                ("2.30.15", []),
                ("2.30.16", []),
                ("2.30.17~dev1", []),
            )
            for version, expected in versions:
                with self.subTest(version=version):
                    log.write_text("")
                    subprocess.run(
                        ["/bin/sh", "-s", "upgrade", version],
                        input=script, text=True, env=env, check=True, timeout=5,
                    )
                    calls = [call for call in log.read_text().splitlines() if "serial-web" in call]
                    self.assertEqual(expected, calls)
                    tcp_calls = [call for call in log.read_text().splitlines() if "serial-tcp" in call]
                    tcp_expected = [] if version == "2.30.17~dev1" else [
                        "deb-systemd-invoke stop cmprovision-serial-tcp.service",
                    ]
                    self.assertEqual(tcp_expected, tcp_calls)

    def test_raw_usb_access_is_isolated_from_both_terminal_services(self):
        for kind in ("web", "tcp"):
            service = (ROOT / f"debian/cmprovision-serial-{kind}.service").read_text()
            self.assertIn("DevicePolicy=closed", service)
            self.assertNotIn("char-usb_device", service)
        helper = (ROOT / "debian/cmprovision-serial-reset@.service").read_text()
        self.assertIn("DeviceAllow=char-usb_device rw", helper)
        self.assertNotIn("char-ttyUSB", helper)
        socket = (ROOT / "debian/cmprovision-serial-reset.socket").read_text()
        self.assertIn("SocketMode=0600", socket)
        self.assertIn("Accept=yes", socket)
        self.assertIn("cmprovision-serial-reset.socket", (ROOT / "debian/cmprovision-serial-web.service").read_text())
        runtime = (ROOT / "tools/install-serial-runtime.sh").read_text()
        for item in ("serial_usb_reset.py", "cmprovision-serial-reset.socket", "cmprovision-serial-reset@.service"):
            self.assertIn(item, runtime)

    def test_the_network_listener_requires_a_manual_activation(self):
        unit = "cmprovision-serial-tcp.service"
        rules = (ROOT / "debian/rules").read_text().splitlines()
        installs = [line for line in rules if line.lstrip().startswith("dh_installsystemd")
                    and unit in line.split()]
        self.assertEqual(1, len(installs))
        self.assertIn("--no-enable --no-start", installs[0])
        self.assertIn("--no-stop-on-upgrade", installs[0])
        self.assertIn(f"-X{unit}", "\n".join(rules))
        service = (ROOT / "debian" / unit).read_text()
        self.assertIn("ConditionPathExists=/etc/default/cmprovision-serial-tcp.json", service)
