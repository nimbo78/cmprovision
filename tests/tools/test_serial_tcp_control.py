import copy
from contextlib import nullcontext
import importlib.util
import json
from pathlib import Path
import sys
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
        self.binding = Path(directory.name) / "binding.json"
        self.timeouts = Path(directory.name) / "timeouts.json"
        self.original = {
            "interface": "wlan1", "address": "192.0.2.20", "clients": ["192.0.2.10"],
            "ports": [{"port": 17701, "adapter": "by-id/huawei", "baud": 9600, "frame": "8n1"}],
        }
        self.raw = json.dumps(self.original) + "\n"
        self.config.write_text(self.raw)
        self.enterContext(patch.object(control.tcp, "CONFIG", self.config))
        self.enterContext(patch.object(control.tcp, "TIMEOUTS", self.timeouts))
        def read_fixture(path, limit):
            if path not in (self.config, self.binding, self.timeouts):
                raise FileNotFoundError(path)
            return path.read_text()
        self.enterContext(patch.object(control.tcp, "read_root_text", side_effect=read_fixture))
        self.enterContext(patch.object(control, "management_addresses", return_value=[]))
        self.enterContext(patch.object(control.tcp, "check_management"))
        self.enterContext(patch.object(control.tcp.cli, "inventory",
                                       return_value=[SimpleNamespace(by_id="by-id/huawei", by_path=None)]))

    def test_first_binding_requires_no_port_and_preserves_service_state(self):
        self.config.unlink()
        pair = {"interface": "eth0", "address": "192.0.2.20"}
        with (patch.object(control, "BINDING", self.binding),
              patch.object(control, "management_addresses", return_value=[pair]),
              patch.object(control, "service_state", return_value=("inactive", "disabled")),
              patch.object(control, "systemctl") as service):
            before = control.request({"action": "status"})
            self.assertEqual("unset", before["binding"]["state"])
            result = control.request({"action": "set-binding", "revision": before["revision"], "choice": pair})
            self.assertEqual({"state": "selected", "pair": pair}, result["binding"])
            self.assertFalse(self.config.exists())
            with self.assertRaisesRegex(ValueError, "changed"):
                control.request({"action": "set-binding", "revision": before["revision"], "choice": "web_only"})
            result = control.request({"action": "set-binding", "revision": result["revision"], "choice": "web_only"})
            self.assertEqual("web_only", result["binding"]["state"])
            service.assert_not_called()

    def test_password_is_salted_and_never_reported_back_to_the_form(self):
        current = copy.deepcopy(self.original)
        current["ports"][0].update(protocol="ssh", password="integration password", idle_timeout_minutes=45)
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
        self.assertNotIn("idle_timeout_minutes", saved)
        self.assertEqual(45, control.tcp.with_timeouts(self.config.read_text(), self.timeouts.read_text())["ports"][0]["idle_timeout_minutes"])
        self.assertEqual(45, result["config"]["ports"][0]["idle_timeout_minutes"])
        self.assertNotIn("password_hash", json.dumps(result))
        service.assert_any_call("stop", control.UNIT)

    def test_saving_without_a_timeout_preserves_the_existing_value(self):
        stored = copy.deepcopy(self.original)
        stored["ports"][0]["idle_timeout_minutes"] = 12

        updated = control.effective_config(copy.deepcopy(self.original), json.dumps(stored))

        self.assertEqual(12, updated.ports[0].idle_timeout_minutes)

    def test_scoped_port_changes_keep_runtime_and_boot_policy_on_both_packages(self):
        admin_spec = importlib.util.spec_from_file_location("standalone_admin",
            Path(__file__).resolve().parents[2] / "packaging/serial-console/admin.py")
        admin = importlib.util.module_from_spec(admin_spec)
        admin_spec.loader.exec_module(admin)
        ports = [dict(self.original["ports"][0], port=17800)]
        for profile in ("station", "standalone"):
            for active in ("active", "inactive"):
                for boot in ("disabled", "enabled", "enabled-runtime"):
                    state = active, boot
                    with (self.subTest(profile=profile, state=state), patch.object(control.tcp, "profile", return_value=profile),
                          patch.object(control, "service_state", return_value=state),
                          patch.object(control, "systemctl") as service,
                          patch.dict(sys.modules, {"serial_tcp_control": control}),
                          patch.object(control, "locked", return_value=nullcontext()),
                          patch.object(admin, "web_status", return_value={"pair": None})):
                        self.config.write_text(self.raw)
                        action = {"action": "save-ports", "revision": control.revision(self.raw, state), "ports": copy.deepcopy(ports)}
                        result = (control.request if profile == "station" else admin.request)(action)
                        self.assertEqual(17800, result["config"]["ports"][0]["port"])
                        self.assertEqual(["192.0.2.10"], result["config"]["clients"])
                        if active == "active":
                            service.assert_called_once_with("try-restart", control.UNIT)
                        else:
                            service.assert_not_called()

    def test_failed_live_port_change_recovers_without_touching_boot_policy(self):
        state = ("active", "enabled-runtime")
        def fail_restart(action, *args, **kwargs):
            if action == "try-restart":
                raise ValueError("occupied port")
        with (patch.object(control, "systemctl", side_effect=fail_restart) as service,
              patch.object(control, "service_state", return_value=state)):
            with self.assertRaisesRegex(ValueError, "Previous console settings were restored"):
                control.request({"action": "save-ports", "revision": control.revision(self.raw, state),
                                 "ports": [dict(self.original["ports"][0], port=17800)]})
        self.assertEqual(self.raw, self.config.read_text())
        self.assertEqual(["try-restart", "stop", "reset-failed", "start"], [call.args[0] for call in service.call_args_list])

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

    def test_invalid_client_range_preserves_running_service_and_config(self):
        candidate = dict(self.original, clients=["192.0.2.10", "192.168.240.10-192.168.240.200"])
        with patch.object(control, "systemctl") as service:
            with self.assertRaisesRegex(ValueError, r"protected network 192\.168\.240\.0/24"):
                control.change(True, candidate, self.raw, ("active", "enabled"))
            service.assert_not_called()
        self.assertEqual(self.raw, self.config.read_text())

    def test_saves_broad_prefix_alongside_existing_client_and_retains_port_config(self):
        expected = json.loads(self.raw)
        expected["clients"].append("192.168.0.0/16")
        with patch.object(control, "systemctl"):
            control.change(True, copy.deepcopy(expected), self.raw, ("active", "enabled"))
        saved = json.loads(self.config.read_text())
        self.assertEqual(expected, saved)
        config = control.tcp.parse_config(saved)
        self.assertTrue(config.allows_client("192.168.239.255"))
        self.assertFalse(config.allows_client("192.168.240.1"))

    def test_stale_form_cannot_change_existing_configuration(self):
        with (patch.object(control, "service_state", return_value=("active", "disabled")),
              patch.object(control, "systemctl") as service):
            with self.assertRaisesRegex(ValueError, "changed"):
                control.request({"action": "disable", "revision": "stale"})
            service.assert_not_called()
        self.assertEqual(self.raw, self.config.read_text())
