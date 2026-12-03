import base64
import hashlib
from pathlib import Path
import sys
import tempfile
import unittest
from unittest.mock import Mock

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "tools"))
from device_vault import Vault
from device_inventory import Poller
import paramiko


class InventoryTest(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.v = Vault(directory.name)
        self.addCleanup(self.v.lock)
        self.v.initialize("separate inventory test passphrase")
        self.pid = self.v.save_profile(None, "Rack", "ops", "test-only-device-secret", True)
        self.pin = "SHA256:" + base64.b64encode(hashlib.sha256(b"checked out of band").digest()).decode().rstrip("=")
        self.transport = Mock()
        self.transport.get_remote_server_key.return_value.asbytes.return_value = b"checked out of band"
        self.connect = Mock(return_value=self.transport)
        self.reader = Mock(return_value={"hostname": "test-switch", "device_serial": "TEST001"})
        self.worker = Poller(self.v, self.connect, self.reader)
        self.hosts = {"1": "172.20.1.1", "2": "172.20.1.2"}
        for sid, ip in self.hosts.items():
            self.v.enroll(sid, ip, 22, self.pin, self.pid, "")

    def test_changed_key_never_releases_credential_and_requires_new_enrolment(self):
        self.transport.get_remote_server_key.return_value.asbytes.return_value = b"replacement"
        self.worker.poll(self.hosts)
        self.transport.auth_password.assert_not_called()
        self.assertEqual(self.v.status()["targets"][0]["result"], "key_changed")
        self.worker.poll(self.hosts)
        self.assertEqual(self.connect.call_count, 2)

    def test_rejection_pauses_shared_account_including_other_switches(self):
        self.transport.auth_password.side_effect = paramiko.AuthenticationException()
        self.worker.poll(self.hosts)
        self.worker.poll(self.hosts)
        self.transport.auth_password.assert_called_once_with("ops", "test-only-device-secret", fallback=False)
        self.assertTrue(self.v.status()["profiles"][0]["paused"])

    def test_registered_address_pin_lock_cadence_and_restored_binding(self):
        self.worker.poll({"3": "172.20.1.3", "1": "172.20.9.9"})
        self.connect.assert_not_called()
        self.worker.poll(self.hosts)
        self.worker.poll(self.hosts)
        self.assertEqual(self.transport.auth_password.call_count, 2)
        target = self.v.status()["targets"][0]
        self.assertEqual(target["observation"]["device_serial"], "TEST001")
        self.v.lock()
        self.worker.poll(self.hosts)
        self.v.binding_path.unlink()
        self.v.unlock("separate inventory test passphrase")
        self.assertFalse(self.v.status()["targets"][0]["approved"])
        self.worker.poll(self.hosts)
        self.assertEqual(self.transport.auth_password.call_count, 2)
