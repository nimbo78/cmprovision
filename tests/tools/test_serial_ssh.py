"""Verify encrypted access with real SSH clients, TCP sockets and a Linux PTY."""
from contextlib import contextmanager
import io
from ipaddress import IPv4Network
from itertools import count
import os
import pty
from queue import SimpleQueue
import select
import socket
import threading
import tty
from types import SimpleNamespace
import unittest
from unittest.mock import patch

from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PrivateKey
from cryptography.hazmat.primitives.serialization import Encoding, NoEncryption, PrivateFormat
import paramiko
from test_serial_tcp import tcp


def generate_key():
    private = Ed25519PrivateKey.generate().private_bytes(Encoding.PEM, PrivateFormat.OpenSSH, NoEncryption())
    return paramiko.Ed25519Key(file_obj=io.StringIO(private.decode()))


class SerialSshTest(unittest.TestCase):
    def setUp(self):
        self.module = tcp.ssh_module()
        self.host = generate_key()
        self.client_key = generate_key()
        self.password = "integration password"
        self.opens = 0
        self.master, self.serial = pty.openpty()
        tty.setraw(self.serial)
        self.addCleanup(os.close, self.master)
        self.addCleanup(os.close, self.serial)

    @contextmanager
    def server(self, **settings):
        stop = threading.Event()
        with socket.socket() as listener:
            failures = SimpleQueue()
            listener.bind(("127.0.0.1", 0))
            listener.listen()
            listener.settimeout(8)
            port = listener.getsockname()[1]
            config = tcp.Endpoint(port, "by-id/test", 9600, "8n1", "ssh",
                                  (f"ssh-ed25519 {self.client_key.get_base64()}",),
                                  self.module.hash_password(self.password), **settings)

            @contextmanager
            def open_console(endpoint):
                self.assertEqual(config, endpoint)
                self.opens += 1
                yield self.serial

            handler = self.module.handler(config, self.host, self.module.public_keys(config.ssh_keys),
                                          open_console, tcp.bridge, tcp.cli.Busy, tcp.cli.Unavailable)

            def accept():
                try:
                    client, (peer, _) = listener.accept()
                    handler(client, peer, config, stop)
                except Exception as error:
                    failures.put(error)

            thread = threading.Thread(target=accept)
            thread.start()
            try:
                yield port
            finally:
                stop.set()
                thread.join(12)
                self.assertFalse(thread.is_alive(), "SSH server stopped")
                if not failures.empty():
                    raise failures.get()

    @contextmanager
    def connect(self, port, **auth):
        with paramiko.SSHClient() as client:
            client.get_host_keys().add(f"[127.0.0.1]:{port}", "ssh-ed25519", self.host)
            client.connect("127.0.0.1", port, username="console", timeout=5, auth_timeout=5,
                           allow_agent=False, look_for_keys=False, **auth)
            yield client

    def terminal(self, connection):
        with connection.invoke_shell(term="vt100") as channel:
            channel.settimeout(4)
            channel.sendall(b"display version\r")
            self.assertTrue(select.select([self.master], [], [], 3)[0])
            self.assertEqual(b"display version\r", os.read(self.master, 100))
            channel.shutdown_write()
            os.write(self.master, b"\xffHuawei\r\n")
            with channel.makefile("rb") as output:
                self.assertEqual(b"\xffHuawei\r\n", output.read(9))

    def test_password_connects_to_the_selected_console(self):
        with self.server() as port, self.connect(port, password=self.password) as connection:
            self.terminal(connection)

    def test_listener_applies_client_prefix_before_ssh_authentication(self):
        ready, stop = threading.Event(), threading.Event()
        with socket.socket() as listener:
            listener.bind(("127.0.0.1", 0))
            listener.listen()
            port = listener.getsockname()[1]
            endpoint = tcp.Endpoint(port, "by-id/test", 9600, "8n1", "ssh",
                                    (f"ssh-ed25519 {self.client_key.get_base64()}",))
            config = tcp.Config("lo", "127.0.0.1", (tcp.binding.ClientRange.parse("127.0.0.2/31"),), (endpoint,))
            with (patch.object(tcp, "open_listener", return_value=listener),
                  patch.object(tcp, "check_management", return_value=IPv4Network("127.0.0.2/32")),
                  patch.object(self.module, "host_identity", return_value=self.host),
                  patch.object(tcp, "notify_ready", side_effect=ready.set)):
                server = threading.Thread(target=tcp.serve, args=(config, stop), daemon=True)
                server.start()
                try:
                    self.assertTrue(ready.wait(3))
                    for peer in ("127.0.0.2", "127.0.0.4"):
                        with socket.create_connection(("127.0.0.1", port), timeout=3, source_address=(peer, 0)) as denied:
                            self.assertEqual(b"", denied.recv(1))
                    with (socket.create_connection(("127.0.0.1", port), timeout=3, source_address=("127.0.0.3", 0)) as allowed,
                          self.connect(port, sock=allowed, pkey=self.client_key) as connection):
                        self.assertTrue(connection.get_transport().is_authenticated())
                finally:
                    stop.set()
                    server.join(5)
                self.assertFalse(server.is_alive())

    def test_configured_idle_timeout_closes_the_ssh_channel(self):
        advance = threading.Event()
        clock = count(step=61)
        with (patch.object(tcp, "time", SimpleNamespace(monotonic=lambda: next(clock) if advance.is_set() else 0)),
              self.server(idle_timeout_minutes=1) as port,
              self.connect(port, pkey=self.client_key) as connection):
            channel = connection.invoke_shell()
            channel.settimeout(4)
            channel.sendall(b"ready")
            self.assertTrue(select.select([self.master], [], [], 3)[0])
            self.assertEqual(b"ready", os.read(self.master, 100))

            advance.set()

            self.assertEqual(b"", channel.recv(1))

    def test_public_key_connects_and_forwarding_is_denied(self):
        with self.server() as port, self.connect(port, pkey=self.client_key) as connection:
            with self.assertRaises(paramiko.ChannelException):
                connection.get_transport().open_channel("direct-tcpip", ("127.0.0.1", 22), ("127.0.0.1", 0))
            self.terminal(connection)

    def test_exec_never_opens_the_usb_cable(self):
        with self.server() as port, self.connect(port, pkey=self.client_key) as connection:
            with self.assertRaises(paramiko.SSHException):
                connection.exec_command("id", timeout=3)
            self.assertEqual(0, self.opens)

    def test_invalid_password_cannot_open_a_line(self):
        with self.server() as port, self.assertRaises(paramiko.AuthenticationException):
            with self.connect(port, password="incorrect password"):
                self.fail("unauthenticated connection")
