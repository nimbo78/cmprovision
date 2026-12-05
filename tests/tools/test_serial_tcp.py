"""Exercise the transport with real Linux pseudo-terminals and TCP sockets."""
from contextlib import contextmanager, ExitStack, nullcontext
import importlib.util
from ipaddress import IPv4Address, IPv4Network
import json
import os
from pathlib import Path
import select
import socket
import sys
import tempfile
import threading
import time
from types import SimpleNamespace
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
        self.assertTrue(config.allows_client("192.0.2.10"))
        self.assertFalse(config.allows_client("192.0.2.11"))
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

    def test_check_rejects_an_attached_collision_but_start_keeps_the_other_listener(self):
        first = self.document["ports"][0]
        second = dict(first, port=7702, adapter="by-path/rack")
        third = dict(first, port=7703, adapter="by-id/independent")
        raw = json.dumps(dict(self.document, ports=[first, second, third]))
        line = tcp.cli.Line(Path("/dev/ttyUSB0"), 0, "ftdi_sio", "1-2", "00", "FTDI", "1",
                            first["adapter"], second["adapter"])
        independent = tcp.cli.Line(Path("/dev/ttyUSB1"), 1, "ftdi_sio", "1-3", "00", "independent", "1",
                                   third["adapter"], "by-path/other")
        connected = []
        with (patch.object(sys, "argv", ["serial_tcp.py", "--check"]),
              patch.object(tcp, "read_root_text", return_value=raw), patch.object(tcp, "read_timeouts", return_value=""),
              patch.object(tcp, "profile", return_value="station"), patch.object(tcp, "check_management"),
              patch.object(tcp.logging, "basicConfig"), patch("builtins.print"),
              patch.object(tcp.cli, "inventory", side_effect=lambda: list(connected))):
            self.assertEqual(0, tcp.main())
            connected.extend([line, independent])
            with self.assertLogs(tcp.LOG, level="ERROR"):
                self.assertEqual(1, tcp.main())
            with (patch.object(sys, "argv", ["serial_tcp.py"]), patch.object(tcp.signal, "signal"),
                  patch.object(tcp, "watch_binding") as serve):
                self.assertEqual(0, tcp.main())
                config = serve.call_args.args[0]
            with (patch.object(tcp.cli, "operator_lock", return_value=nullcontext()),
                  patch.object(tcp.cli, "claim", return_value=nullcontext(17)), patch.object(tcp.cli, "set_frame"),
                  tcp.open_console(config.ports[2], assigned_adapters={port.adapter for port in config.ports}) as fd):
                self.assertEqual(17, fd)

    def test_client_rules_match_exact_addresses_cidrs_and_inclusive_ranges(self):
        config = tcp.parse_config(dict(self.document, clients=[
            "192.0.2.0/24", "198.51.100.254-198.51.101.2", "203.0.113.11/32",
            "203.0.113.12/31", "203.0.113.17",
        ]))
        for addr in ("192.0.2.1", "192.0.2.254", "198.51.100.254", "198.51.101.0",
                     "198.51.101.2", "203.0.113.11", "203.0.113.12", "203.0.113.13", "203.0.113.17"):
            with self.subTest(addr=addr):
                self.assertTrue(config.allows_client(addr))
        for addr in (config.address, "192.0.3.1", "198.51.100.253", "198.51.101.3",
                     "203.0.113.10", "203.0.113.14", "203.0.113.18"):
            with self.subTest(addr=addr):
                self.assertFalse(config.allows_client(addr))
        self.assertFalse(config.allows_client(IPv4Address(config.address)))

    def test_bind_validation_preserves_caller_supplied_blocked_networks(self):
        extra = [IPv4Network("198.51.100.0/24")]
        self.assertEqual("192.0.2.20", tcp.binding.unicast("192.0.2.20", extra))
        with self.assertRaises(ValueError):
            tcp.binding.unicast("198.51.100.1", extra)

    def test_invalid_or_protected_client_rule_rejects_the_whole_list(self):
        for rule in ("::1/128", "10.0.0.0/33", "10.0.0.1/24", "10.0.0.0/255.255.0.0",
                     "192.0.2.22-192.0.2.21", "192.0.2.1-", "example.org", "192.0.2.*",
                     "192.0.2.20/32", "192.0.2.20-192.0.2.20", "172.20.8.8",
                     "192.168.240.0/24", "192.168.240.1-192.168.240.200", "126.255.255.255-128.0.0.1",
                     "169.253.255.255-169.255.0.1", "224.0.0.0/4", 123):
            with self.subTest(rule=rule), self.assertRaises(ValueError):
                tcp.parse_config(dict(self.document, clients=["192.0.2.10", rule]))

    def test_station_accepts_private_prefixes_and_excludes_only_protected_sources(self):
        config = tcp.parse_config(dict(self.document, address="192.168.25.22", clients=[
            "192.168.25.45", "192.168.0.0/16", "172.16.0.0/12",
        ]))
        for peer in ("192.168.0.1", "192.168.25.45", "192.168.239.255", "192.168.241.0",
                     "192.168.255.254", "172.19.255.255", "172.21.0.0"):
            with self.subTest(peer=peer):
                self.assertTrue(config.allows_client(peer))
        for peer in (config.address, "192.168.240.0", "192.168.240.1", "192.168.240.255",
                     "172.20.0.0", "172.20.255.255", "192.169.0.1"):
            with self.subTest(peer=peer):
                self.assertFalse(config.allows_client(peer))

    def test_custom_rescue_subnet_inside_a_client_range_excludes_only_that_subnet(self):
        config = tcp.parse_config(dict(self.document, clients=["10.10.2.20", "10.10.1.255-10.10.3.1"]))
        addresses = json.dumps([{"addr_info": [{"local": config.address}]}])
        with (patch.object(tcp.cli, "command", return_value=addresses),
              patch.object(tcp, "stand_interface", return_value="eth0"),
              patch.object(tcp, "rescue_status", return_value={"address": "10.10.2.1", "active": False})):
            rescue = tcp.check_management(config)
        for peer in ("10.10.1.255", "10.10.3.0", "10.10.3.1"):
            self.assertTrue(config.allows_client(peer, rescue))
        for peer in ("10.10.2.0", "10.10.2.20", "10.10.2.255", "10.10.3.2"):
            self.assertFalse(config.allows_client(peer, rescue))

    def test_idle_timeouts_default_to_thirty_minutes_and_accept_per_port_values(self):
        first = self.document["ports"][0]
        second = dict(first, port=7702, adapter="by-id/second", idle_timeout_minutes=5)

        config = tcp.parse_config(dict(self.document, ports=[first, second]))

        self.assertEqual([30, 5], [port.idle_timeout_minutes for port in config.ports])
        for value in (0, -1, 1.5, "5", True, None):
            with self.subTest(value=value), self.assertRaisesRegex(ValueError, "idle timeout"):
                tcp.parse_config(dict(self.document, ports=[dict(first, idle_timeout_minutes=value)]))

    def test_refuses_a_provisioning_interface_even_on_a_different_ip(self):
        config = tcp.parse_config(dict(self.document, interface="eth0.62"))
        with patch.object(tcp, "stand_interface", return_value="eth0.62"), self.assertRaises(ValueError):
            tcp.check_management(config)

    def test_standalone_accepts_single_eth0_even_on_the_station_private_range(self):
        document = dict(self.document, interface="eth0", address="172.20.5.6", clients=["172.20.5.7"])
        addresses = json.dumps([{"addr_info": [{"local": document["address"]}]}])
        with (patch.object(tcp, "profile", return_value="standalone"),
              patch.object(tcp.cli, "command", return_value=addresses),
              patch.object(tcp, "stand_interface") as stand):
            config = tcp.parse_config(document)
            self.assertTrue(config.allows_client("172.20.5.7", tcp.check_management(config)))
            stand.assert_not_called()

    def test_missing_address_keeps_service_available_to_reopen_same_binding(self):
        config = tcp.parse_config(self.document)
        stop = threading.Event()
        with (patch.object(tcp, "serve", side_effect=[tcp.BindingUnavailable("IPv4 went away"), None]) as serve,
              patch.object(tcp, "notify_ready"), patch.object(stop, "wait", return_value=False)):
            tcp.watch_binding(config, stop)
        self.assertEqual([config, config], [call.args[0] for call in serve.call_args_list])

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
    def test_raw_idle_timeout_closes_only_the_expired_port(self):
        clock = SimpleNamespace(now=0)
        stop = threading.Event()
        with ExitStack() as stack:
            clients = []
            lines = {}
            for index, minutes in enumerate((1, 2), 1):
                client, accepted = socket.socketpair()
                stack.enter_context(client)
                stack.enter_context(accepted)
                serial, device = socket.socketpair()
                stack.enter_context(serial)
                stack.enter_context(device)
                config = tcp.Endpoint(7700 + index, f"by-id/test-{index}", 9600, "8n1",
                                      idle_timeout_minutes=minutes)
                clients.append((config, client, accepted, device))
                lines[config] = serial.fileno()

            @contextmanager
            def open_console(endpoint):
                yield lines[endpoint]

            threads = []
            with patch.object(tcp, "time", SimpleNamespace(monotonic=lambda: clock.now)):
                try:
                    for endpoint, client, accepted, device in clients:
                        thread = threading.Thread(target=tcp.serve_client,
                                                  args=(accepted, "test", endpoint, stop), kwargs={"open_port": open_console})
                        thread.start()
                        threads.append(thread)
                        client.sendall(b"ready")
                        self.expect_bytes(device.fileno(), b"ready")
                    clock.now = 61
                    first, second = clients
                    first[1].settimeout(3)
                    self.assertEqual(b"", first[1].recv(1))
                    second[3].sendall(b"still active")
                    self.expect_bytes(second[1].fileno(), b"still active")
                finally:
                    stop.set()
                    for thread in threads:
                        thread.join(3)
                        self.assertFalse(thread.is_alive())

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

    def sockets_and_ptys(self, stack, adapters=("by-id/test-0", "by-id/test-1")):
        listeners = {}
        pairs = {}
        for adapter in adapters:
            listener = stack.enter_context(socket.socket())
            listener.bind(("127.0.0.1", 0))
            listener.listen()
            endpoint = tcp.Endpoint(listener.getsockname()[1], adapter, 9600, "8n1")
            master, slave = pty.openpty()
            tty.setraw(slave)
            os.set_blocking(slave, False)
            stack.callback(os.close, slave)
            pairs[endpoint] = [master, slave]
            stack.callback(lambda pair: os.close(pair[0]) if pair[0] is not None else None, pairs[endpoint])
            listeners[endpoint] = listener
        return listeners, pairs

    def test_replug_cannot_open_one_uart_through_two_existing_listeners(self):
        with ExitStack() as stack:
            adapters = ("by-id/cable", "by-path/rack")
            listeners, _ = self.sockets_and_ptys(stack, adapters)
            config = tcp.Config("lo", "127.0.0.1", (tcp.binding.ClientRange.parse("127.0.0.2"),), tuple(listeners))
            ready, stop = threading.Event(), threading.Event()
            connected = []
            stack.enter_context(patch.object(tcp, "check_management", return_value=None))
            stack.enter_context(patch.object(tcp, "open_listener", side_effect=lambda cfg, port: listeners[port]))
            stack.enter_context(patch.object(tcp, "notify_ready", side_effect=ready.set))
            stack.enter_context(patch.object(tcp.cli, "inventory", side_effect=lambda: list(connected)))
            stack.enter_context(patch.object(tcp.cli, "operator_lock", return_value=nullcontext()))
            claim = stack.enter_context(patch.object(tcp.cli, "claim", side_effect=tcp.cli.Unavailable("test UART")))
            server = threading.Thread(target=tcp.serve, args=(config, stop), daemon=True)
            server.start()
            try:
                self.assertTrue(ready.wait(3))
                connected.append(tcp.cli.Line(Path("/dev/ttyUSB0"), 0, "ftdi_sio", "1-2", "00", "FTDI", "1", *adapters))
                for endpoint in config.ports:
                    self.assertEqual(b"", self.tcp_client(endpoint).recv(1))
                claim.assert_not_called()
            finally:
                stop.set()
                server.join(4)

    def test_new_rescue_subnet_disconnects_only_matching_clients(self):
        with ExitStack() as stack:
            listeners, pairs = self.sockets_and_ptys(stack)
            first, second = tuple(listeners)
            config = tcp.Config("lo", "127.0.0.1", (tcp.binding.ClientRange.parse("127.0.0.2/31"),), (first, second))
            ready, stop, changed = threading.Event(), threading.Event(), threading.Event()
            stack.enter_context(patch.object(tcp, "check_management",
                                             side_effect=lambda _: IPv4Network("127.0.0.2/32") if changed.is_set() else None))
            stack.enter_context(patch.object(tcp, "open_listener", side_effect=lambda cfg, port: listeners[port]))
            stack.enter_context(patch.object(tcp, "open_console", side_effect=lambda port, **_: nullcontext(pairs[port][1])))
            stack.enter_context(patch.object(tcp, "notify_ready", side_effect=ready.set))
            stack.enter_context(patch.object(tcp, "NETWORK_CHECK_SECONDS", 0.05))
            server = threading.Thread(target=tcp.serve, args=(config, stop), daemon=True)
            server.start()
            try:
                self.assertTrue(ready.wait(3))
                a = self.tcp_client(first, "127.0.0.2")
                b = self.tcp_client(second, "127.0.0.3")
                for client, port in ((a, first), (b, second)):
                    client.sendall(b"ready")
                    self.expect_bytes(pairs[port][0], b"ready")
                changed.set()
                self.assertEqual(b"", a.recv(1))
                self.assertEqual(b"", self.tcp_client(first, "127.0.0.2").recv(1))
                b.sendall(b"still connected")
                self.expect_bytes(pairs[second][0], b"still connected")
            finally:
                stop.set()
                server.join(4)
            self.assertFalse(server.is_alive())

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
            def line(endpoint, **_):
                opened.append(endpoint)
                try:
                    yield pairs[endpoint][1]
                finally:
                    if endpoint == first:
                        finished.set()

            clients = (tcp.binding.ClientRange.parse("127.0.0.2-127.0.0.3"),)
            config = tcp.Config("lo", "127.0.0.1", clients, (first, second))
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
                denied = self.tcp_client(first, "127.0.0.4")
                self.assertEqual(b"", denied.recv(1))
                self.assertEqual([], opened)
                a = self.tcp_client(first)
                b = self.tcp_client(second, "127.0.0.3")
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
