import copy
import importlib.util
import json
from pathlib import Path
import tempfile
from types import SimpleNamespace
import unittest
from unittest.mock import patch


spec = importlib.util.spec_from_file_location(
    "cmprovision_serial_tcp_control", Path(__file__).resolve().parents[2] / "tools/serial_tcp_control.py")
control = importlib.util.module_from_spec(spec)
spec.loader.exec_module(control)


class SerialTcpControlTest(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.config = Path(directory.name) / "config.json"
        self.original = {
            "interface": "wlan1", "address": "192.0.2.20", "clients": ["192.0.2.10"],
            "ports": [{"port": 17701, "adapter": "by-id/huawei", "baud": 9600, "frame": "8n1"}],
        }
        self.raw = json.dumps(self.original) + "\n"
        self.config.write_text(self.raw)
        self.enterContext(patch.object(control.tcp, "CONFIG", self.config))
        def read_fixture(path, limit):
            if path != self.config:
                raise FileNotFoundError(path)
            return path.read_text()
        self.enterContext(patch.object(control.tcp, "read_root_text", side_effect=read_fixture))
        self.enterContext(patch.object(control, "management_addresses", return_value=[]))
        self.enterContext(patch.object(control.tcp, "check_management"))
        self.enterContext(patch.object(control.tcp.cli, "inventory",
                                       return_value=[SimpleNamespace(by_id="by-id/huawei", by_path=None)]))

    def test_password_is_salted_and_never_reported_back_to_the_form(self):
        current = copy.deepcopy(self.original)
        current["ports"][0].update(protocol="ssh", password="integration password")
        previous = ("inactive", "disabled")
        with (patch.object(control, "systemctl") as service,
              patch.object(control, "service_state", return_value=previous),
              patch.object(control, "ensure_host_key")):
            result = control.request({"action": "save", "revision": control.revision(self.raw, previous),
                                      "config": current, "enabled": False})
        saved = json.loads(self.config.read_text())["ports"][0]
        self.assertRegex(saved["password_hash"], "^[a-f0-9]{32}:[a-f0-9]{64}$")
        self.assertNotIn("integration password", self.config.read_text())
        self.assertEqual(0o600, self.config.stat().st_mode & 0o777)
        self.assertTrue(result["config"]["ports"][0]["has_password"])
        self.assertNotIn("password_hash", json.dumps(result))
        service.assert_any_call("stop", control.UNIT)

    def test_failed_listener_restart_recovers_previous_raw_service(self):
        candidate = copy.deepcopy(self.original)
        candidate["ports"][0]["port"] = 17702
        previous = ("active", "disabled")

        def systemctl(action, *args, **kwargs):
            if action == "restart":
                self.assertEqual(17702, json.loads(self.config.read_text())["ports"][0]["port"])
                raise ValueError("occupied port")
            return ""

        with patch.object(control, "systemctl", side_effect=systemctl) as service:
            with self.assertRaisesRegex(ValueError, "Previous console settings were restored"):
                control.change(True, candidate, self.raw, previous)
        self.assertEqual(self.raw, self.config.read_text())
        service.assert_any_call("disable", control.UNIT)
        self.assertEqual("start", service.call_args.args[0])

    def test_stale_form_cannot_change_existing_configuration(self):
        with (patch.object(control, "service_state", return_value=("active", "disabled")),
              patch.object(control, "systemctl") as service):
            with self.assertRaisesRegex(ValueError, "changed"):
                control.request({"action": "disable", "revision": "stale"})
            service.assert_not_called()
        self.assertEqual(self.raw, self.config.read_text())
