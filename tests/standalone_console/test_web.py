import re
from pathlib import Path
import sys
import tempfile
import unittest
from unittest.mock import patch

from jinja2 import ChoiceLoader, DictLoader

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "packaging/serial-console/web"))

from app import create_app
from auth import Accounts


ORIGIN = "https://localhost:8443"
PASSWORD = "test account password"


class FirstAccessTest(unittest.TestCase):
    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        path = Path(folder.name) / "accounts.sqlite"
        self.accounts = Accounts(path)
        self.messages = []
        self.address = {"interface": "eth0", "address": "192.0.2.20"}
        self.status = {"revision": "r1", "addresses": [self.address], "active": False,
                       "binding": {"state": "unset", "pair": None}, "config": None,
                       "web": {"revision": "w1", "pair": None}}
        app = create_app(path, self.broker, self.control)
        terminal = (ROOT / "resources/views/partials/serial-terminal.blade.php").read_text(encoding="utf-8")
        app.jinja_loader = ChoiceLoader([app.jinja_loader, DictLoader({"terminal.html": terminal})])
        app.testing = True
        self.client = app.test_client()

    def broker(self, data):
        self.messages.append(data)
        if data["op"] == "ports":
            return {"ok": True, "ports": [{"id": "by-id/huawei", "generation": "1", "wake_scope": "fake",
                                           "hostname": "test-switch", "device_serial": "4E23TEST8387",
                                           "seen_at": "2026-12-01T10:00:00+00:00"}]}
        return {"ok": True, "session": "lease"}

    def control(self, data):
        if data["action"] == "save":
            self.status["config"] = data["config"]
        if data["action"] == "set-binding":
            self.status["binding"] = {"state": "selected", "pair": data["choice"]}
            self.status["revision"] = "r2"
        return {"ok": True, "result": self.status}

    def get(self, url):
        return self.client.get(url, base_url=ORIGIN)

    def csrf(self, url):
        body = self.get(url).get_data(as_text=True)
        return re.search(r'name="csrf-token" content="([^"]+)"', body)[1]

    def post(self, url, fields, csrf):
        return self.client.post(url, base_url=ORIGIN, data={"csrf": csrf, **fields})

    def register(self):
        return self.post("/login", {"name": "admin", "password": PASSWORD,
                                    "code": self.accounts.bootstrap()["code"]}, self.csrf("/login"))

    def test_setup_and_choose_eth0_then_open_terminal_without_prompt(self):
        self.assertEqual(302, self.get("/console").status_code)
        self.assertEqual(302, self.register().status_code)
        console = self.get("/console")
        for asset in (b'/assets/css/app.css', b'/assets/js/appearance.js', b'/assets/favicon.svg'):
            self.assertTrue(asset in console.data, f"Missing shared appearance asset {asset!r}")
        self.assertIn(b'Management address', console.data)
        self.assertIn(b'eth0|192.0.2.20', console.data)
        self.assertIn(b'id="sc-screen"', console.data)
        self.assertEqual(302, self.post("/console/remote-access",
                                        {"revision": "r1", "action": "set-binding", "choice": "eth0|192.0.2.20"},
                                        self.csrf("/console")).status_code)
        self.assertNotIn(b'Management address', self.get("/console").data)
        self.assertIn(b'SSH and Raw TCP ports', self.get("/console/remote-access").data)
        self.assertRaises(ValueError, self.accounts.bootstrap)

    def test_expired_code_and_missing_csrf_are_rejected(self):
        with patch("auth.time.time", return_value=0):
            code = self.accounts.bootstrap()["code"]
        details = {"name": "admin", "password": PASSWORD, "code": code}
        self.assertEqual(403, self.post("/login", details, "wrong").status_code)
        self.assertEqual(422, self.post("/login", details, self.csrf("/login")).status_code)

    def test_remote_form_round_trips_mixed_ipv4_rules(self):
        self.register()
        self.status["binding"] = {"state": "selected", "pair": self.address}
        url = "/console/remote-access"
        form = {"action": "save", "revision": "r1", "bind": "eth0|192.0.2.20", "port": "17701",
                "adapter": "by-id/huawei", "baud": "9600", "frame": "8n1", "protocol": "raw",
                "idle_timeout_minutes": "30", "clients": "192.0.2.10,\n192.0.2.50 - 192.0.2.59 198.51.100.0/24"}
        self.assertEqual(302, self.post(url, form, self.csrf(url)).status_code)
        rules = ["192.0.2.10", "192.0.2.50-192.0.2.59", "198.51.100.0/24"]
        self.assertEqual(rules, self.status["config"]["clients"])
        self.assertIn(", ".join(rules), self.get(url).get_data(as_text=True))
        form["clients"] = " " * 2048 + "192.0.2.1"
        self.assertIn(b"2048 characters", self.post(url, form, self.csrf(url)).data)
        self.assertEqual(rules, self.status["config"]["clients"])

    def test_temporary_https_can_be_kept_only_with_the_rendered_revision(self):
        self.register()
        self.status["web"].update(pair=self.address, temporary=True)
        csrf = self.csrf("/console")
        self.assertIn(b"Keep HTTPS on 192.0.2.20", self.get("/console").data)
        self.status["web"]["revision"] = "w2"
        form = {"action": "publish-web", "revision": "r1", "web_revision": "w1",
                "return_to": "console", "bind": "eth0|192.0.2.20"}
        self.assertIn(b"The web listener settings changed.",
                      self.post("/console/remote-access", form, csrf).data)
        form["web_revision"] = "w2"
        self.assertEqual(302, self.post("/console/remote-access", form, csrf).status_code)

    def test_operator_can_open_terminal_and_cannot_modify_listeners(self):
        self.register()
        self.accounts.put_user("operator", PASSWORD, "operator")
        self.post("/logout", {}, self.csrf("/console"))
        self.post("/login", {"name": "operator", "password": PASSWORD}, self.csrf("/login"))
        port, = self.get("/console/ports").get_json()["ports"]
        self.assertEqual((port["hostname"], port["device_serial"]), ("test-switch", "4E23TEST8387"))
        self.assertIn(b'id="sc-read-serial"', self.get("/console").data)
        self.assertEqual(403, self.get("/console/remote-access").status_code)
        csrf = self.csrf("/console")
        self.assertEqual(403, self.post("/console/remote-access",
                                        {"action": "disable", "revision": "r1"}, csrf).status_code)
        connection = self.client.post("/console/session/open", base_url=ORIGIN,
                                      json={"op": "close_owner", "owner": "forged"}, headers={"X-CSRF-TOKEN": csrf})
        self.assertEqual(200, connection.status_code)
        self.assertEqual("open", self.messages[-1]["op"])
        self.assertNotEqual("forged", self.messages[-1]["owner"])
        self.post("/logout", {}, csrf)
        self.assertEqual("close_owner", self.messages[-1]["op"])
        self.assertEqual(self.messages[-2]["owner"], self.messages[-1]["owner"])
        self.assertEqual(401, self.get("/console/ports").status_code)
