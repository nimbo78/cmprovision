"""Exercise the transport with real Linux pseudo-terminals and TCP sockets."""
from contextlib import contextmanager, ExitStack
import importlib.util
import json
import os
from pathlib import Path
import select
import socket
import sys
import tempfile
import threading
import time
import unittest
from unittest.mock import patch

import pty
import tty


spec = importlib.util.spec_from_file_location(
    "cmprovision_serial_tcp", Path(__file__).resolve().parents[2] / "tools/serial_tcp.py",
)
tcp = importlib.util.module_from_spec(spec)
sys.modules[spec.name] = tcp
spec.loader.exec_module(tcp)


class ConfigurationTest(unittest.TestCase):
    def setUp(self):
        self.document = {
            "interface": "wlan1", "address": "192.0.2.20", "clients": ["192.0.2.10"],
            "ports": [{"port": 7701, "adapter": "by-id/usb-console-if00", "baud": 9600, "frame": "8n1"}],
        }

    def test_requires_an_explicit_bind_address_client_and_stable_usb_id(self):
        config = tcp.parse_config(self.document)
        self.assertEqual(("wlan1", "192.0.2.20"), (config.interface, config.address))
        self.assertEqual(frozenset({"192.0.2.10"}), config.clients)
        self.assertEqual(tcp.Endpoint(7701, "by-id/usb-console-if00", 9600, "8n1"), config.ports[0])
        for field, value in [
            ("address", "0.0.0.0"), ("address", "127.0.0.1"), ("address", "172.20.0.1"),
            ("address", "192.168.240.1"), ("interface", "eth 0"), ("clients", []),
            ("clients", ["0.0.0.0/0"]), ("clients", ["192.0.2.20"]), ("ports", []),
        ]:
            with self.subTest(field=field, value=value), self.assertRaises(ValueError):
                tcp.parse_config(dict(self.document, **{field: value}))
        for field, value in [("adapter", "ttyUSB0"), ("port", True), ("port", 22),
                             ("baud", 4800), ("frame", "9n1")]:
            with self.subTest(field=field, value=value), self.assertRaises(ValueError):
                tcp.parse_config(dict(self.document, ports=[dict(self.document["ports"][0], **{field: value})]))

    def test_rejects_duplicate_tcp_ports_and_duplicate_adapters(self):
        entry = self.document["ports"][0]
        for other in (dict(entry, port=7702), dict(entry, adapter="by-path/different")):
            with self.subTest(other=other), self.assertRaises(ValueError):
                tcp.parse_config(dict(self.document, ports=[entry, other]))

    def test_refuses_a_provisioning_interface_even_on_a_different_ip(self):
        config = tcp.parse_config(dict(self.document, interface="eth0.62"))
        with patch.object(tcp, "stand_interface", return_value="eth0.62"), self.assertRaises(ValueError):
            tcp.check_management(config)

    def test_rejects_a_stand_alias_and_either_form_of_rescue_access(self):
        config = tcp.parse_config(self.document)
        for extra, rescue in [
            ("172.20.0.2", {}),
            ("10.77.242.20", {"address": "10.77.242.1", "active": False}),
            (None, {"address": "10.77.242.1", "active": True, "device": config.interface}),
        ]:
            addresses = [config.address] + ([extra] if extra else [])
            ip_result = json.dumps([{"addr_info": [{"local": addr} for addr in addresses]}])
            with (self.subTest(extra=extra, rescue=rescue),
                  patch.object(tcp, "stand_interface", return_value="eth0"),
                  patch.object(tcp, "rescue_status", return_value=rescue),
                  patch.object(tcp.cli, "command", return_value=ip_result),
                  self.assertRaises(ValueError)):
                tcp.check_management(config)


class RelayTest(unittest.TestCase):
    def test_tcp_respects_the_same_operator_reservation_as_the_web_broker(self):
        with tempfile.TemporaryDirectory() as folder:
            endpoint = tcp.Endpoint(7701, "by-id/test-operator", 9600, "8n1")
            line = tcp.cli.Line(Path("/dev/ttyUSB0"), os.makedev(188, 0), "ftdi_sio",
                                "1-2", "00", "SERIAL", "1", endpoint.adapter, None)
            attribute = Path(folder) / "dev"
            attribute.write_text("188:0\n")
            lock = tcp.cli.operator_lock
            with (lock(line, attribute),
                  patch.object(tcp.cli, "operator_lock", side_effect=lambda selected: lock(selected, attribute)),
                  patch.object(tcp.cli, "inventory", return_value=[line]),
                  patch.object(tcp.cli, "claim") as claim):
                with self.assertRaises(tcp.cli.Busy), tcp.open_console(endpoint):
                    self.fail("TCP acquired a reserved cable")
                claim.assert_not_called()

    def tcp_client(self, endpoint, source="127.0.0.2"):
        client = socket.create_connection(("127.0.0.1", endpoint.port), timeout=3, source_address=(source, 0))
        self.addCleanup(client.close)
        return client

    def expect_bytes(self, fd, expected):
        data = bytearray()
        deadline = time.monotonic() + 3
        while len(data) < len(expected):
            self.assertTrue(select.select([fd], [], [], max(0, deadline - time.monotonic()))[0])
            chunk = os.read(fd, len(expected) - len(data))
            self.assertTrue(chunk)
            data.extend(chunk)
        self.assertEqual(expected, data)

    def sockets_and_ptys(self, stack):
        listeners = {}
        pairs = {}
        for index in range(2):
            listener = stack.enter_context(socket.socket())
            listener.bind(("127.0.0.1", 0))
            listener.listen()
            endpoint = tcp.Endpoint(listener.getsockname()[1], f"by-id/test-{index}", 9600, "8n1")
            master, slave = pty.openpty()
            tty.setraw(slave)
            os.set_blocking(slave, False)
            stack.callback(os.close, slave)
            pairs[endpoint] = [master, slave]
            stack.callback(lambda pair: os.close(pair[0]) if pair[0] is not None else None, pairs[endpoint])
            listeners[endpoint] = listener
        return listeners, pairs

    def test_two_independent_ports_check_allowlist_and_release_the_cable(self):
        with ExitStack() as stack:
            listeners, pairs = self.sockets_and_ptys(stack)
            first, second = tuple(listeners)
            stop = threading.Event()
            changed_network = threading.Event()
            opened = []
            errors = []
            finished = threading.Event()

            @contextmanager
            def line(endpoint):
                opened.append(endpoint)
                try:
                    yield pairs[endpoint][1]
                finally:
                    if endpoint == first:
                        finished.set()

            config = tcp.Config("lo", "127.0.0.1", frozenset({"127.0.0.2"}), (first, second))
            stack.enter_context(patch.object(tcp, "open_listener", side_effect=lambda cfg, port: listeners[port]))

            def verify_network(_config):
                if changed_network.is_set():
                    raise ValueError("management interface changed")

            def run():
                try:
                    tcp.serve(config, stop)
                except ValueError as error:
                    errors.append(str(error))

            stack.enter_context(patch.object(tcp, "check_management", side_effect=verify_network))
            stack.enter_context(patch.object(tcp, "open_console", side_effect=line))
            thread = threading.Thread(target=run, daemon=True)
            thread.start()
            try:
                denied = self.tcp_client(first, "127.0.0.1")
                self.assertEqual(b"", denied.recv(1))
                self.assertEqual([], opened)
                a = self.tcp_client(first)
                b = self.tcp_client(second)
                for client, endpoint, data in [(a, first, b"first\x00\xff"), (b, second, b"second\r\n")]:
                    client.sendall(data)
                    self.expect_bytes(pairs[endpoint][0], data)
                    os.write(pairs[endpoint][0], data.upper())
                    self.expect_bytes(client.fileno(), data.upper())
                busy = self.tcp_client(first)
                self.assertEqual(b"", busy.recv(1))
                self.assertCountEqual([first, second], opened)

                a.sendall(b"tail")
                a.shutdown(socket.SHUT_WR)
                self.expect_bytes(pairs[first][0], b"tail")
                os.write(pairs[first][0], b"reply after FIN")
                self.expect_bytes(a.fileno(), b"reply after FIN")
                self.assertTrue(finished.wait(4))
                self.assertEqual(b"", a.recv(1))
                a.close()
                fresh = self.tcp_client(first)
                fresh.sendall(b"reopened")
                self.expect_bytes(pairs[first][0], b"reopened")

                os.close(pairs[second][0])
                pairs[second][0] = None
                self.assertEqual(b"", b.recv(1))
                fresh.sendall(b"still first")
                self.expect_bytes(pairs[first][0], b"still first")
                payload = bytes(range(256)) * 512
                fresh.sendall(payload)
                self.expect_bytes(pairs[first][0], payload)
                changed_network.set()
                self.assertEqual(b"", fresh.recv(1))
            finally:
                stop.set()
                thread.join(4)
                self.assertFalse(thread.is_alive())
            self.assertEqual(["management interface changed"], errors)
