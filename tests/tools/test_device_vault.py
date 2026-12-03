import json
from pathlib import Path
import sys
import tempfile
import unittest
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "tools"))
from device_vault import Vault, VaultError


class DeviceVaultTest(unittest.TestCase):
    phrase = "a separate master phrase used only for testing"
    password = "test-only-switch-password"

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.v = Vault(Path(self.tmp.name))
        self.addCleanup(self.v.lock)
        self.v.initialize(self.phrase)
        self.pid = self.v.save_profile(None, "Bench", "inventory", self.password, True)

    def test_locked_restart_wrong_master_and_tamper(self):
        image = self.v.path.read_bytes()
        self.assertNotIn(self.password.encode(), image)
        self.assertNotIn(self.phrase.encode(), image)
        fresh = Vault(Path(self.tmp.name))
        self.addCleanup(fresh.lock)
        self.assertEqual(fresh.status()["state"], "locked")
        with self.assertRaises(VaultError):
            fresh.unlock("incorrect master passphrase")
        fresh.unlock(self.phrase)
        self.assertEqual(fresh.status()["default"], self.pid)
        self.assertNotIn(self.password, json.dumps(fresh.status()))
        fresh.lock()
        data = json.loads(image)
        blob = data["catalog"]
        data["catalog"] = ("A" if blob[0] != "A" else "B") + blob[1:]
        self.v.path.write_text(json.dumps(data))
        with self.assertRaises(VaultError):
            fresh.unlock(self.phrase)
        self.assertEqual(fresh.status()["state"], "locked")

    def test_ticket_is_bound_single_use_and_lost_on_lock(self):
        binding = dict(owner="a"*64, session="b"*64, challenge="c"*64)
        ticket = self.v.authorize_usb(self.pid, binding)
        with self.assertRaises(VaultError):
            self.v.redeem_usb(ticket, dict(binding, session="d"*64))
        ticket = self.v.authorize_usb(self.pid, binding)
        self.assertEqual(self.v.redeem_usb(ticket, binding)["password"], self.password)
        with self.assertRaises(VaultError):
            self.v.redeem_usb(ticket, binding)
        ticket = self.v.authorize_usb(self.pid, binding)
        self.v.lock()
        with self.assertRaises(VaultError):
            self.v.redeem_usb(ticket, binding)

    def test_interrupted_save_preserves_previous_profile_and_on_disk_copy(self):
        before = self.v.path.read_bytes()
        with patch("device_vault.os.replace", side_effect=OSError("interrupted")):
            with self.assertRaises(OSError):
                self.v.save_profile(self.pid, "Changed", "other", "different", True)
        self.assertEqual(self.v.path.read_bytes(), before)
        self.assertEqual(self.v.status()["profiles"][0]["label"], "Bench")
