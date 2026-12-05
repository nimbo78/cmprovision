import base64
import hashlib
import socket
import threading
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
        self.reader = Mock(return_value={"hostname": "test-switch", "device_serial": "TEST001",
                                       "model": "Test switch", "version": "1.0"})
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

    def test_registry_withdrawn_while_connecting_sends_no_password(self):
        def withdraw(target):
            self.worker.set_registry({})
            return self.transport
        self.connect.side_effect = withdraw
        self.worker.poll(self.hosts)
        self.transport.auth_password.assert_not_called()

    def test_equivalent_registered_ipv6_addresses_match_without_resolving_names(self):
        self.v.enroll("1", "2001:db8::1", 22, self.pin, self.pid, "")
        self.worker.poll({"1": "alias.example"})
        self.worker.poll({"1": "2001:db8::1%test"})
        self.connect.assert_not_called()
        self.worker.poll({"1": "2001:0DB8:0:0:0:0:0:1"})
        self.transport.auth_password.assert_called_once()

    def test_partial_read_preserves_previous_complete_observation_and_timestamp(self):
        registered = {"1": self.hosts["1"]}
        self.worker.poll(registered)
        original = self.v.status()["targets"][0]["observation"]
        self.reader.return_value = dict(self.reader.return_value, version="2.0", device_serial=None)
        self.v.catalog["targets"]["1"]["next_check"] = 0
        self.worker.poll(registered)
        target = self.v.status()["targets"][0]
        self.assertEqual(target["result"], "partial")
        self.assertEqual(target["observation"], original)
        self.assertEqual(target["partial"]["version"], "2.0")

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

    def test_encrypted_ssh_session_reads_cisco_inventory(self):
        issues, logins = [], []
        key = paramiko.RSAKey.generate(2048)
        endpoint, peer = socket.socketpair()
        self.addCleanup(endpoint.close)
        self.addCleanup(peer.close)
        started = threading.Event()

        class Switch(paramiko.ServerInterface):
            def check_auth_password(self, username, password):
                logins.append((username, password == "test-only-device-secret"))
                return paramiko.AUTH_SUCCESSFUL

            def check_channel_request(self, kind, chanid):
                return paramiko.OPEN_SUCCEEDED if kind == "session" else paramiko.OPEN_FAILED_ADMINISTRATIVELY_PROHIBITED

            def check_channel_pty_request(self, *args):
                return True

            def check_channel_shell_request(self, channel):
                started.set()
                return True

        def server():
            try:
                with paramiko.Transport(peer) as remote:
                    remote.add_server_key(key)
                    remote.start_server(server=Switch())
                    line = remote.accept(5)
                    if not line or not started.wait(5):
                        raise RuntimeError("Missing test console")
                    line.settimeout(4)
                    line.sendall(b"lab-cisco#")
                    command = b""
                    while b"\r" not in command:
                        chunk = line.recv(32)
                        if not chunk:
                            raise EOFError
                        command += chunk
                    if command != b"show version\r":
                        raise RuntimeError("Unexpected command")
                    line.sendall(b"show version\r\nCisco IOS Software, Version 15.2(7)E\r\n"
                                 b"Model number : WS-C2960CX-8PC-L\r\nSystem serial number : TEST001\r\nlab-cisco#")
                    line.recv(1)
            except Exception as exc:
                issues.append(type(exc).__name__)

        def client(target):
            transport = paramiko.Transport(endpoint)
            transport.start_client(timeout=5)
            return transport

        thread = threading.Thread(target=server, daemon=True)
        thread.start()
        self.v.enroll("1", self.hosts["1"], 22, key.fingerprint, self.pid, "")
        Poller(self.v, client).poll({"1": self.hosts["1"]})
        thread.join(6)
        self.assertFalse(thread.is_alive())
        self.assertEqual(issues, [])
        self.assertEqual(logins, [("ops", True)])
        t = self.v.status()["targets"][0]
        self.assertEqual(t["result"], "ok")
        self.assertEqual(t["observation"]["model"], "WS-C2960CX-8PC-L")
        self.assertEqual(t["observation"]["device_serial"], "TEST001")
