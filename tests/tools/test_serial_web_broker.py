"""Linux UART lease and Unix RPC tests. All serial traffic goes through a PTY."""
import base64
from contextlib import contextmanager
from dataclasses import replace
import errno
import hashlib
import json
import os
from pathlib import Path
import select
import shutil
import socket
import subprocess
import sys
import tempfile
import threading
import time
import unittest
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "tools"))
import serial_web_broker as web


class BrokerTest(unittest.TestCase):
    owner = "a" * 64

    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        self.enterContext(patch.object(web.cli, "CACHE", self.root / "cache"))
        self.master, slave = os.openpty()
        self.addCleanup(self.close_master)
        self.line = web.cli.Line(Path(os.ttyname(slave)), os.fstat(slave).st_rdev, "pl2303",
                                 "/sys/devices/usb1/1-2", "00", "cable", "4",
                                 "by-id/usb-cable", "by-path/platform-test")
        os.close(slave)
        self.ports = [self.line]
        (self.root / "proc").mkdir()
        self.attr = self.root / "dev"
        self.attr.write_text(f"{os.major(self.line.rdev)}:{os.minor(self.line.rdev)}")
        self.claims = 0

        @contextmanager
        def claim(line, refresh, writable):
            self.claims += 1
            with web.cli.operator_lock(line, self.attr), web.cli.claim(
                    line, refresh, policies=lambda _: None, proc=self.root / "proc",
                    locks=self.root, runtime=self.root / "guard", writable=writable) as fd:
                yield fd

        self.server = web.Broker(inventory=lambda: self.ports, claim=claim,
                                 busy=lambda line: False)
        self.addCleanup(self.server.shutdown)

    def close_master(self):
        if self.master is not None:
            os.close(self.master)
            self.master = None

    def request(self, op, **body):
        return self.server.request(dict({"op": op, "owner": self.owner}, **body))

    def open(self, **overrides):
        port, = self.request("ports")["ports"]
        fields = dict(port=port["id"], generation=port["generation"],
                      mode="connect", baud=9600, frame="8n1")
        return self.request("open", **(fields | overrides))

    def until(self, session, state):
        end = time.monotonic() + 3
        while time.monotonic() < end:
            reply = self.request("poll", session=session, cursor=0)
            if reply.get("state") == state:
                return reply
            time.sleep(.015)
        self.fail(f"expected {state}, got {reply}")

    def read_peer(self, length):
        data = b""
        while len(data) < length and select.select([self.master], [], [], 1)[0]:
            data += os.read(self.master, length - len(data))
        return data

    def test_passive_inventory_stale_selection_and_cli_lock(self):
        port, = self.request("ports")["ports"]
        self.assertEqual((port["id"], self.claims), (self.line.by_id, 0))
        self.assertEqual(port.get("aliases"), [self.line.by_id, self.line.by_path])
        self.assertEqual(self.open(generation="0" * 64)["error"], "unavailable")
        self.assertEqual(self.open(port="/dev/null")["error"], "unavailable")
        with web.cli.operator_lock(self.line, self.attr):
            lease = self.open()["session"]
            self.until(lease, "busy")
        self.assertEqual(self.claims, 1)

    def reset_port(self, **overrides):
        return self.request("reset", **(dict(port=self.line.by_id, generation=web.generation(self.line)) | overrides))

    def test_reset_requires_a_current_free_port_and_excludes_connect_and_second_reset(self):
        with patch.object(web.cli, "can_reset", return_value=True), patch.object(web, "reset_adapter") as reset:
            self.assertTrue(self.request("ports")["ports"][0]["resettable"])
            self.assertEqual(self.reset_port(generation="f"*64)["error"], "conflict")
            self.assertEqual(self.reset_port(path="/dev/zero")["error"], "invalid")
            with patch.object(self.server, "busy", return_value=True):
                self.assertEqual(self.reset_port()["error"], "busy")
            reset.assert_not_called()

            def during_reset(line):
                self.assertEqual(line, self.line)
                self.assertTrue(self.request("ports")["ports"][0]["busy"])
                self.assertEqual(self.open()["error"], "busy")
                self.assertEqual(self.reset_port()["error"], "busy")

            reset.side_effect = during_reset
            self.assertTrue(self.reset_port()["ok"])
            reset.assert_called_once()
            self.assertEqual(self.claims, 0)
            session = self.open()["session"]
            self.assertEqual(self.reset_port()["error"], "busy")
            self.request("close", session=session)
            reset.assert_called_once()

    def test_reset_failure_and_logout_do_not_leave_a_reservation(self):
        with patch.object(web.cli, "can_reset", return_value=True), patch.object(web, "reset_adapter", side_effect=OSError) as reset:
            self.assertEqual(self.reset_port()["error"], "unavailable")
            self.assertFalse(self.request("ports")["ports"][0]["busy"])
            self.request("close_owner")
            self.assertEqual(self.reset_port()["error"], "expired")
            reset.assert_called_once()

    def test_reverse_telnet_line_is_exclusive_and_never_uses_usb_or_saved_passwords(self):
        telnet = web.reverse_telnet
        server = self.enterContext(socket.socket(socket.AF_UNIX))
        server.settimeout(3)
        path = self.root / (telnet.PREFIX + "rack-a.sock")
        server.bind(str(path))
        server.listen(1)
        path.chmod(0o666)
        self.assertFalse(list(telnet.inventory(web.cli.Line, self.root, os.getuid())))
        path.chmod(0o600)
        self.ports = list(telnet.inventory(web.cli.Line, self.root, os.getuid()))
        port, = self.request("ports")["ports"]
        self.assertEqual(port["id"], "telnet/rack-a")
        self.assertFalse(port["resettable"])
        self.assertEqual(self.reset_port(port=port["id"], generation=port["generation"])["error"], "invalid")
        self.assertIsNone(port["wake_scope"])
        opts = dict(baud="auto", frame="auto")
        self.assertEqual(self.open(**opts, wake=True)["error"], "invalid")
        self.assertEqual(self.open(**opts, mode="identify")["error"], "invalid")
        self.assertEqual(self.open()["error"], "invalid")
        lease = self.open(**opts)["session"]
        relay = self.enterContext(server.accept()[0])
        relay.settimeout(3)
        peer, switch = socket.socketpair()
        self.enterContext(peer)
        self.enterContext(switch)
        switch.settimeout(3)
        worker = threading.Thread(target=telnet.bridge, args=(relay, peer), daemon=True)
        worker.start()
        self.until(lease, "connected")
        self.assertEqual(self.open(**opts)["error"], "busy")
        self.assertEqual(self.claims, 0)
        switch.sendall(b"\xff\xfb\x01Password:")
        self.assertEqual(switch.recv(3), b"\xff\xfd\x01")
        for _ in range(80):
            data = self.request("poll", session=lease, cursor=0)
            if data["data"]: break
            time.sleep(.015)
        self.assertEqual(base64.b64decode(data["data"]), b"Password:")
        self.assertIsNone(data["saved_offer"])
        raw = base64.b64encode(b"\xff\r").decode()
        self.assertTrue(self.request("write", session=lease, seq=1, data=raw)["ok"])
        self.assertEqual(switch.recv(4), b"\xff\xff\r\x00")
        self.assertTrue(self.request("close", session=lease)["ok"])
        worker.join(timeout=3)
        self.assertFalse(worker.is_alive())

    def test_reverse_telnet_framing_survives_fragmented_suboptions(self):
        telnet = web.reverse_telnet
        self.assertEqual(telnet.endpoint('{"address":"192.0.2.9","line":33}'), ("192.0.2.9", 2033))
        for bad in (dict(address="example.test", line=4), dict(address="192.0.2.9", line=True),
                    dict(address="192.0.2.9", line=1000), dict(address="192.0.2.9", port=22)):
            with self.assertRaises(ValueError):
                telnet.endpoint(json.dumps(bad))
        protocol = telnet.Telnet()
        self.assertEqual(protocol.receive(b"hi\xff\xfa\x18\xff"), (b"hi", b""))
        self.assertEqual(protocol.receive(b"\xff\xe9\xff\xf0\r"), (b"\r", b""))
        self.assertEqual(protocol.receive(b"\x00\xff\xff\xff\xfd"), (b"\xff", b""))
        self.assertEqual(protocol.receive(b"\x18\xff\xfd\x00"), (b"", b"\xff\xfc\x18\xff\xfb\x00"))
        self.assertEqual(protocol.encode(b"\r\xff"), b"\r\xff\xff")

    def test_real_duplex_bytes_exclusion_cursor_sequence_and_owner(self):
        lease = self.open()["session"]
        self.until(lease, "connected")
        self.assertEqual(self.open()["error"], "busy")
        with self.assertRaises(web.cli.Busy), web.cli.operator_lock(self.line, self.attr):
            self.fail("second CLI accepted")
        self.assertEqual(self.request("poll", session=lease, owner="b" * 64, cursor=0)["error"], "expired")
        self.assertEqual(self.request("write", session=lease, seq=1, data="!")["seq_consumed"], True)
        keys = b"\x03\x00\xff\r\n"
        tx = dict(session=lease, seq=2, data=base64.b64encode(keys).decode())
        self.assertTrue(self.request("write", **tx)["ok"])
        replay = self.request("write", **tx)
        self.assertEqual((replay["error"], replay["seq_consumed"]), ("conflict", False))
        self.assertEqual(self.read_peer(len(keys)), keys)
        os.write(self.master, keys)
        for _ in range(100):
            reply = self.request("poll", session=lease, cursor=0)
            if reply["next_cursor"] == len(keys):
                break
            time.sleep(.01)
        self.assertEqual(base64.b64decode(reply["data"]), keys)
        self.assertEqual(self.request("poll", session=lease, cursor=len(keys))["data"], "")
        self.assertTrue(self.request("close", session=lease)["ok"])
        self.assertTrue(self.request("close", session=lease)["ok"])

    def test_manager_login_pty_keeps_device_echo_private_and_updates_only_this_cable(self):
        proof, ticket = "d"*64, "e"*64
        lease = self.open(proof=proof)["session"]
        self.until(lease, "connected")
        os.write(self.master, b"Password:")
        for _ in range(100):
            offer = self.request("poll", session=lease, cursor=0)["saved_offer"]
            if offer:
                break
            time.sleep(.01)
        body = dict(session=lease, challenge=offer["challenge"], ticket=ticket)
        with patch.object(web, "protect_process"), patch.object(web, "vault_request", return_value={"username": "", "password": "sim-only-token"}) as redeem:
            self.assertFalse(self.request("saved_start", **body, proof="f"*64)["ok"])
            self.assertFalse(self.request("saved_start", **body, proof=proof, owner="b"*64)["ok"])
            redeem.assert_not_called()
            self.assertTrue(self.request("saved_start", **body, proof=proof)["ok"])
            self.assertEqual(self.read_peer(15), b"sim-only-token\r")
            os.write(self.master, b"sim-only-")
            time.sleep(.05)
            self.assertEqual(base64.b64decode(self.request("poll", session=lease, cursor=0)["data"]), b"Password:")
            os.write(self.master, b"token\r\nswitch-a#")
            self.assertEqual(self.read_peer(13), b"show version\r")
            os.write(self.master, b"show version\r\nCisco IOS Software, Version 15.2(7)E\r\n"
                     b"Model number : WS-C2960CX-8PC-L\r\nSystem serial number : TEST001\r\nswitch-a#")
            end = self.until(lease, "identified")
            self.assertEqual(end["inventory"]["device_serial"], "TEST001")
            self.assertNotIn("sim-only-token", str(end))
            self.assertEqual(self.request("ports")["ports"][0]["device_serial"], "TEST001")
            self.assertFalse(self.request("saved_start", **body, proof=proof)["ok"])
            redeem.assert_called_once()
            os.write(self.master, b"sim-only-token\r\n")
            with self.assertRaises(web.cli.Busy), web.cli.operator_lock(self.line, self.attr):
                self.fail("physical line released during protected drain")
            self.assertTrue(self.server.leases[lease][1].released.wait(4))
            second = self.open()["session"]
            state = self.until(second, "connected")
            self.assertNotIn(b"sim-only-token", base64.b64decode(state["data"]))

    def test_inventory_after_manual_login_does_not_consult_the_vault(self):
        lease = self.open()["session"]
        self.until(lease, "connected")
        command = b"fixture-login\r"
        self.request("write", session=lease, seq=1, data=base64.b64encode(command).decode())
        self.assertEqual(self.read_peer(len(command)), command)
        os.write(self.master, b"\r\n<test-switch>")
        for _ in range(120):
            if self.request("poll", session=lease, cursor=0)["read_inventory_ready"]:
                break
            time.sleep(.015)
        with patch.object(web, "vault_request") as vault:
            self.assertTrue(self.request("inventory_start", session=lease, family="huawei")["ok"])
            self.assertEqual(self.read_peer(16), b"display version\r")
            vault.assert_not_called()

    def test_reconnect_and_partial_inventory_preserve_the_last_confirmed_serial_and_time(self):
        self.server.observe(self.line, "switch-a", "earlier", 9600, "8n1", "TEST001")
        session = self.open()["session"]
        self.until(session, "connected")
        os.write(self.master, b"\r\nswitch-a#")
        for _ in range(120):
            if self.request("poll", session=session, cursor=0)["read_inventory_ready"]:
                break
            time.sleep(.015)
        self.assertTrue(self.request("inventory_start", session=session, family="ios")["ok"])
        self.assertEqual(self.read_peer(13), b"show version\r")
        os.write(self.master, b"show version\r\nCisco IOS Software, Version 15.2(7)E\r\n"
                 b"Model number : WS-C2960CX-8PC-L\r\nswitch-a#")
        result = self.until(session, "identified")
        self.assertIsNone(result["inventory"]["device_serial"])
        self.assertTrue(self.server.leases[session][1].released.wait(3))
        port, = self.request("ports")["ports"]
        self.assertEqual((port["hostname"], port["device_serial"], port["seen_at"]),
                         ("switch-a", "TEST001", "earlier"))

    def test_partial_usb_inventory_drops_previous_device_serial_after_cable_move(self):
        self.server.observe(self.line, "first", "older", 9600, "8n1", "TEST001")
        self.server.observe(self.line, "first", "recent", 9600, "8n1", partial=True)
        port, = self.request("ports")["ports"]
        self.assertEqual((port["hostname"], port["device_serial"], port["seen_at"]), ("first", "TEST001", "older"))
        self.server.observe(self.line, "second", "recent", 9600, "8n1", partial=True)
        port, = self.request("ports")["ports"]
        self.assertEqual((port["hostname"], port["device_serial"]), ("second", None))

    def test_disconnect_before_password_response_retains_physical_lock_for_late_echo(self):
        proof = "d"*64
        session = self.open(proof=proof)["session"]
        lease = self.server.leases[session][1]
        self.until(session, "connected")
        os.write(self.master, b"Password:")
        for _ in range(120):
            offer = self.request("poll", session=session, cursor=0)["saved_offer"]
            if offer: break
            time.sleep(.015)
        with patch.object(web, "protect_process"), patch.object(web, "vault_request", return_value={"password":"fixture-secret"}):
            self.assertTrue(self.request("saved_start", session=session, challenge=offer["challenge"],
                                         ticket="e"*64, proof=proof)["ok"])
            self.assertEqual(self.read_peer(15), b"fixture-secret\r")
            with lease.lock:
                # Shorten the hardware timeout for this PTY test.
                lease.saved_login.expires = time.monotonic() + 3
            self.request("close", session=session)
            time.sleep(.85)
            self.assertEqual(self.open()["error"], "busy")
            os.write(self.master, b"fixture-secret\r\n")
            self.assertTrue(lease.released.wait(5))
            second = self.open()["session"]
            state = self.until(second, "connected")
            self.assertNotIn(b"fixture-secret", base64.b64decode(state["data"]))

    def test_wake_sends_one_cr_and_leaves_a_quiet_auto_console_interactive(self):
        lease = self.open(baud="auto", frame="auto", wake=True)["session"]
        self.until(lease, "listening")
        self.assertFalse(select.select([self.master], [], [], .15)[0])
        reply = self.until(lease, "connected")
        self.assertEqual((reply["baud"], reply["frame"]), (9600, "8n1"))
        self.assertEqual(self.read_peer(1), b"\r")
        self.assertTrue(self.request("write", session=lease, seq=1, data="eA==")["ok"])
        self.assertEqual(self.read_peer(1), b"x")
        self.assertFalse(select.select([self.master], [], [], .15)[0])

    def test_speaking_console_is_preserved_and_only_a_login_invitation_allows_enter(self):
        for received, wake in (
            (b"Erase settings? [confirm]", False), (b"Username:", False),
            (b"Press Enter to confirm", False), (b"Boot menu\r\nPlease Press ENTER.", False),
            (b"Please Press ENTER.", False),
            (b"\r\nUser interface con0 is available\r\n\r\nPlease Press ENTER.", True),
            (b"Press RETURN to get started!", True),
        ):
            with self.subTest(received=received):
                lease = self.open(wake=True)["session"]
                self.until(lease, "listening")
                os.write(self.master, received[:5])
                time.sleep(.03)
                os.write(self.master, received[5:])
                reply = self.until(lease, "connected")
                self.assertEqual(base64.b64decode(reply["data"]), received)
                if wake:
                    self.assertEqual(self.read_peer(1), b"\r")
                self.assertFalse(select.select([self.master], [], [], .08)[0])
                self.assertTrue(self.request("close", session=lease)["ok"])

    def test_normal_connect_without_wake_opens_quiet_auto_and_uses_confirmed_settings(self):
        previous = self.open(baud=19200, frame="8n2")["session"]
        self.until(previous, "connected")
        os.write(self.master, b"\r\nswitch-test#")
        until = time.monotonic() + 2
        while self.request("poll", session=previous, cursor=0).get("hostname") != "switch-test":
            self.assertLess(time.monotonic(), until)
            time.sleep(.02)
        self.assertTrue(self.request("close", session=previous)["ok"])
        self.server = web.Broker(inventory=lambda: self.ports, claim=self.server.claim, busy=lambda _: False)
        self.addCleanup(self.server.shutdown)
        lease = self.open(baud="auto", frame="auto", wake=False)["session"]
        reply = self.until(lease, "connected")
        self.assertEqual((reply["baud"], reply["frame"]), (19200, "8n2"))
        self.assertIsNone(reply["hostname"])
        self.assertFalse(select.select([self.master], [], [], .1)[0])

    def test_wake_requires_attached_browser_and_is_cancelled_on_close(self):
        lease = self.open(wake=True)["session"]
        self.until(lease, "listening")
        self.assertTrue(self.request("close", session=lease)["ok"])
        lease = self.open(wake=True)["session"]
        time.sleep(1.4)
        self.until(lease, "connected")
        self.assertFalse(select.select([self.master], [], [], .15)[0])

    def test_identify_rejects_an_active_wake_request(self):
        self.assertEqual(self.open(mode="identify", wake=True).get("error"), "invalid")
        self.assertEqual(self.claims, 0)

    def test_browser_lost_after_first_poll_never_wakes_and_late_rx_cancels_wake(self):
        for late in (b"", b"Delete file? [confirm]"):
            with self.subTest(late=late):
                lease = self.open(wake=True)["session"]
                self.until(lease, "listening")
                time.sleep(1.15)
                self.assertFalse(select.select([self.master], [], [], .05)[0])
                if late:
                    os.write(self.master, late)
                    self.until(lease, "connected")
                    self.assertFalse(select.select([self.master], [], [], .1)[0])
                self.assertTrue(self.request("close", session=lease)["ok"])

    def test_only_the_broker_records_duplicate_serials_for_later_scans(self):
        tcp = web.cli.RemoteInventory()
        broker = self.server.remote_ids
        control = web.cli.RemoteInventory()
        clone = replace(self.line, usb_path="/sys/devices/usb1/1-3", by_path="by-path/other")
        pair = [self.line, clone]
        self.assertEqual([None, None], [line.by_id for line in tcp.resolve(pair)])
        for inventory in (tcp, broker, control):
            self.assertEqual([self.line.by_id, self.line.by_path], inventory.resolve([self.line])[0].aliases)
        broker.resolve(pair)
        for inventory in (tcp, broker, control):
            self.assertEqual([self.line.by_path], inventory.resolve([self.line])[0].aliases)

    def test_a_known_duplicate_usb_serial_cannot_recover_the_other_cables_wake_identity(self):
        other = replace(self.line, by_path="by-path/other", usb_path="/sys/devices/usb1/1-3", generation="5")
        self.ports.append(other)
        ports = self.request("ports")["ports"]
        self.assertEqual([p["id"] for p in ports], [self.line.by_path, other.by_path])
        self.assertEqual([p.get("aliases") for p in ports], [[self.line.by_path], [other.by_path]])
        self.ports[:] = [other]
        self.server = web.Broker(inventory=lambda: self.ports, claim=self.server.claim, busy=lambda _: False)
        self.addCleanup(self.server.shutdown)
        remaining, = self.request("ports")["ports"]
        self.assertEqual(remaining["id"], other.by_path)
        self.assertEqual(remaining.get("aliases"), [other.by_path])
        self.assertFalse(self.open(port=self.line.by_id, wake=True)["ok"])

    def test_noise_rescan_displays_winning_sample_and_remembers_frame_without_arming_a_transfer(self):
        sample = b"\r\nknown-switch#"
        with patch.object(web.Lease, "settings", return_value=(19200, "8n2", sample)):
            lease = self.open(baud="auto", frame="auto", wake=True)["session"]
            self.until(lease, "listening")
            os.write(self.master, b"\xff\x00\xaa\x9c")
            reply = self.until(lease, "connected")
        self.assertIn(sample, base64.b64decode(reply["data"]))
        self.assertFalse(reply["ready"])
        self.assertIsNone(reply["hostname"])
        self.assertEqual(self.server.line_hint(self.line), (19200, "8n2"))
        self.assertFalse(select.select([self.master], [], [], .1)[0])

    def test_cable_wake_permission_survives_a_service_restart_but_not_a_clean_restore(self):
        scope = self.request("ports")["ports"][0]["wake_scope"]
        def restart():
            broker = web.Broker(inventory=lambda: self.ports, busy=lambda _: False)
            return broker.list_ports()["ports"][0]["wake_scope"]
        self.assertEqual(scope, restart())
        with patch.object(web.cli, "CACHE", self.root / "new-install"):
            self.assertNotEqual(scope, restart())

    def test_identify_is_read_only_and_releases_after_matching_prompt(self):
        lease = self.open(mode="identify")["session"]
        for _ in range(100):
            if self.claims and self.request("poll", session=lease, cursor=0)["state"] == "waiting":
                break
            time.sleep(.01)
        self.assertEqual(self.request("write", session=lease, seq=1, data="eA==")["error"], "conflict")
        os.write(self.master, b"\r\nswitch-test#")
        self.assertEqual(self.until(lease, "identified")["hostname"], "switch-test")
        if select.select([self.master], [], [], 0)[0]:
            with self.assertRaises(OSError) as error:
                os.read(self.master, 128)
            self.assertEqual(error.exception.errno, errno.EIO)

    def test_replug_removal_cannot_reuse_lease_or_send_to_new_generation(self):
        lease = self.open()["session"]
        self.until(lease, "connected")
        self.ports[:] = [replace(self.line, generation="5")]
        self.assertEqual(self.request("write", session=lease, seq=1, data="eA==")["error"], "expired")
        self.until(lease, "closed")
        self.server.leases[lease][1].released.wait(1)
        new = self.open()["session"]
        self.until(new, "connected")
        self.close_master()
        self.until(new, "closed")

    def test_logout_revokes_pending_opens_and_idle_closes(self):
        with patch.object(web, "IDLE_SECONDS", .12):
            lease = self.open()["session"]
            self.until(lease, "connected")
            time.sleep(.3)
            self.until(lease, "closed")
        another = self.open()["session"]
        self.until(another, "connected")
        self.assertTrue(self.request("close_owner")["ok"])
        self.assertEqual(self.open()["error"], "expired")
        self.until(another, "closed")

    def test_partial_writes_preserve_bytes_and_close_discards_unsent_data(self):
        lease = self.open()["session"]
        self.until(lease, "connected")
        write = os.write
        def fragment(fd, data):
            return write(fd, data[:3])
        raw = b"manual input\r"
        with patch.object(web.os, "write", side_effect=fragment):
            self.assertTrue(self.request("write", session=lease, seq=1, data=base64.b64encode(raw).decode())["ok"])
            self.assertEqual(self.read_peer(len(raw)), raw)
        with patch.object(web.os, "write", side_effect=BlockingIOError):
            self.assertTrue(self.request("write", session=lease, seq=2, data="eA==")["ok"])
            self.assertTrue(self.request("close", session=lease)["ok"])
        self.assertFalse(self.server.leases[lease][1].pending)

    def test_unread_overflow_closes_instead_of_dropping_transcript(self):
        lease = self.open()["session"]
        self.until(lease, "connected")
        with patch.object(web, "RX_LIMIT", 32):
            os.write(self.master, b"x" * 33)
            reply = self.until(lease, "closed")
        self.assertEqual(reply["data"], "")
        self.assertIn("unread", reply["message"])

    def test_bulk_copy_completes_over_a_tty_with_one_start_and_no_browser_answers(self):
        lease = self.open()["session"]
        self.until(lease, "connected")
        os.write(self.master, b"\r\nrack#")
        for _ in range(100):
            if self.request("poll", session=lease, cursor=0)["ready"]:
                break
            time.sleep(.01)
        cmd = b"copy running-config startup-config"
        self.assertTrue(self.request("file_preview", session=lease, seq=1, filename="save.cfg", text=cmd.decode())["ok"])
        self.assertTrue(self.request("file_action", session=lease, seq=2, action="start", mode="bulk")["ok"])
        self.assertEqual(self.read_peer(len(cmd)), cmd)
        os.write(self.master, cmd)
        self.assertEqual(self.read_peer(1), b"\r")
        for prompt, reply in ((b"Destination filename [startup-config]?", b"\r"),
                              (b"Overwrite? [y/n]:", b"y")):
            os.write(self.master, b"\r\n" + prompt)
            self.assertEqual(self.read_peer(1), reply)
        os.write(self.master, b"y\r\n[OK]\r\nrack#")
        for _ in range(100):
            job = self.request("poll", session=lease, cursor=0)["transfer"]
            if job["stage"] == "done":
                break
            time.sleep(.01)
        self.assertEqual((job["stage"], job["done"], job["auto_answers"]), ("done", 1, 2))
        self.assertFalse(select.select([self.master], [], [], .1)[0], "extra Enter after a single-key answer")

    def test_real_file_exchange_heartbeats_pause_until_operator_resumes(self):
        lease = self.open()["session"]
        self.until(lease, "connected")
        os.write(self.master, b"\r\nswitch-test#")
        for _ in range(100):
            reply = self.request("poll", session=lease, cursor=0)
            if reply["ready"]:
                break
            time.sleep(.01)
        self.assertEqual(reply["version_command"], "show version")
        first, second = b"show clock", b"show version"
        self.assertTrue(self.request("file_preview", session=lease, seq=1, filename="show.txt",
                                     text=(first + b"\n" + second).decode())["ok"])
        self.assertEqual(self.request("file_page", session=lease, page=0)["rows"][1]["num"], 2)
        with patch.object(web, "HEARTBEAT_SECONDS", .08):
            self.assertTrue(self.request("file_action", session=lease, seq=2, action="start", mode="bulk")["ok"])
            self.assertEqual(self.read_peer(len(first)), first)
            os.write(self.master, first)
            self.assertEqual(self.read_peer(1), b"\r")
            time.sleep(.1)
            os.write(self.master, b"\r\n12:00\r\nswitch-test#")
            self.assertFalse(select.select([self.master], [], [], .25)[0])
        transfer = self.request("poll", session=lease, cursor=0)["transfer"]
        self.assertEqual((transfer["stage"], transfer["done"], transfer["hold"]), ("between", 1, True))
        self.assertTrue(self.request("file_action", session=lease, seq=3, action="next")["ok"])
        self.assertEqual(self.read_peer(len(second)), second)
        self.assertTrue(self.request("file_action", session=lease, seq=4, action="stop")["ok"])
        os.write(self.master, second)
        self.assertFalse(select.select([self.master], [], [], .15)[0])

    def test_close_during_scan_releases_tty_before_immediate_reopen(self):
        reading = threading.Event()
        def sample(*args):
            reading.set()
            time.sleep(.15)
            return b""
        with patch.object(web.cli, "read_window", side_effect=sample):
            lease = self.open(baud="auto")["session"]
            self.assertTrue(reading.wait(1))
            self.assertTrue(self.request("close", session=lease)["ok"])
            new = self.open()["session"]
            self.until(new, "connected")

    def test_unplug_retains_only_confirmed_and_unfinished_source_line_numbers(self):
        lease = self.open()["session"]
        self.until(lease, "connected")
        os.write(self.master, b"\r\nswitch-test#")
        for _ in range(100):
            if self.request("poll", session=lease, cursor=0)["ready"]:
                break
            time.sleep(.01)
        first, second = b"show clock", b"show version"
        self.assertTrue(self.request("file_preview", session=lease, seq=1, filename="private.txt",
                                     text="! comment\nshow clock\n\nshow version")["ok"])
        self.assertTrue(self.request("file_action", session=lease, seq=2, action="start", mode="step")["ok"])
        self.assertEqual(self.read_peer(len(first)), first)
        os.write(self.master, first)
        self.assertEqual(self.read_peer(1), b"\r")
        os.write(self.master, b"\r\n12:00\r\nswitch-test#")
        for _ in range(100):
            if self.request("poll", session=lease, cursor=0)["transfer"]["stage"] == "between":
                break
            time.sleep(.01)
        self.assertTrue(self.request("file_action", session=lease, seq=3, action="next")["ok"])
        self.assertEqual(self.read_peer(len(second)), second)
        self.close_master()
        reply = self.until(lease, "closed")
        self.assertEqual(reply["final_progress"], {"last_done_line": 2, "uncertain_line": 4})
        self.assertIsNone(reply["transfer"])
        self.assertEqual(reply["data"], "")

    def test_same_host_fresh_prompt_advances_seen_time_and_idle_preserves_it(self):
        lease = self.open()["session"]
        self.until(lease, "connected")
        previous = None
        for _ in range(2):
            os.write(self.master, b"\r\nswitch-test#")
            for _ in range(100):
                port, = self.request("ports")["ports"]
                if port["seen_at"] and port["seen_at"] != previous:
                    break
                time.sleep(.01)
            self.assertEqual(port["hostname"], "switch-test")
            self.assertNotEqual(previous, port["seen_at"])
            previous = port["seen_at"]
            time.sleep(.08)
            self.assertEqual(self.request("ports")["ports"][0]["seen_at"], previous)
        self.request("close", session=lease)
        with patch.object(web, "RETAIN_SECONDS", 0):
            self.assertEqual(self.request("ports")["ports"][0]["seen_at"], previous)
        self.ports[:] = [replace(self.line, generation="5")]
        self.assertIsNone(self.request("ports")["ports"][0]["seen_at"])

    def test_last_seen_pairs_serial_with_the_device_that_returned_it(self):
        lease = self.open()["session"]
        self.until(lease, "connected")
        os.write(self.master, b"\r\n<switch-test>")
        for _ in range(100):
            if self.request("poll", session=lease, cursor=0)["ready"]:
                break
            time.sleep(.01)
        command = b"display device elabel brief\r"
        self.assertTrue(self.request("write", session=lease, seq=1,
                                     data=base64.b64encode(command).decode())["ok"])
        self.assertEqual(self.read_peer(len(command)), command)
        os.write(self.master, command + b"\nEquipment SN(ESN): 4E23TEST8387\r\n<switch-test>")
        for _ in range(100):
            port, = self.request("ports")["ports"]
            if port.get("device_serial"):
                break
            time.sleep(.01)
        self.assertEqual((port["hostname"], port.get("device_serial")), ("switch-test", "4E23TEST8387"))
        self.request("close", session=lease)
        self.assertEqual(self.request("ports")["ports"][0]["device_serial"], "4E23TEST8387")
        self.ports[:] = [replace(self.line, generation="5")]
        self.assertIsNone(self.request("ports")["ports"][0]["device_serial"])

    def test_audit_correlates_hardware_transitions_without_session_or_terminal_data(self):
        with self.assertLogs("cmprovision.serial", level="INFO") as log:
            key = self.open()["session"]
            self.until(key, "connected")
            self.assertTrue(self.request("write", session=key, seq=1, data="c2VjcmV0")["ok"])
            self.assertEqual(self.read_peer(6), b"secret")
            self.assertTrue(self.request("close", session=key)["ok"])
            identify = self.open(mode="identify")["session"]
            self.until(identify, "waiting")
            os.write(self.master, b"\r\nprivate-host#")
            self.until(identify, "identified")
            self.request("close", session=identify)
            with patch.object(web, "IDLE_SECONDS", .12):
                idle = self.open()["session"]
                self.until(idle, "connected")
                time.sleep(.3)
                self.until(idle, "closed")
            last = self.open()["session"]
            self.until(last, "connected")
            self.close_master()
            self.until(last, "closed")
        events = []
        for lease, mode, states in ((key, "connect", ("connected", "closed")),
                                    (identify, "identify", ("identifying", "identified")),
                                    (idle, "connect", ("connected", "expired")),
                                    (last, "connect", ("connected", "disconnected"))):
            ref = hashlib.sha256(lease.encode("ascii")).hexdigest()[:24]
            events.extend({"event": event, "connection": ref, "mode": mode} for event in states)
        self.assertEqual([json.loads(row.getMessage()) for row in log.records], events)

    def test_manual_baud_auto_frame_identify_keeps_only_confirmed_sample(self):
        seen = []
        def sample(fd, rate, frame, end):
            seen.append((rate, frame))
            return b"<identified-switch>\r\n" if frame == "8n1" else b""
        with patch.object(web.cli, "read_window", side_effect=sample):
            lease = self.open(mode="identify", frame="auto")["session"]
            reply = self.until(lease, "identified")
        self.assertEqual((reply["hostname"], reply["baud"], reply["frame"]),
                         ("identified-switch", 9600, "8n1"))
        self.assertEqual({rate for rate, _ in seen}, {9600})
        self.assertEqual(seen.count((9600, "8n1")), 2)

    def test_unix_rpc_is_single_bounded_json_line(self):
        client, server = socket.socketpair()
        self.addCleanup(client.close)
        worker = threading.Thread(target=web.serve_client, args=(server, self.server))
        worker.start()
        client.sendall(b'{"op":"ports"}\n')
        self.assertIn(b'"ports"', client.recv(16384))
        worker.join(2)
        self.assertFalse(worker.is_alive())

    def test_packaged_isolated_python_serves_inherited_socket_and_ignores_cwd(self):
        lib = self.root / "usr/lib/cmprovision/serial-web"
        commands = self.root / "usr/bin"
        lib.mkdir(parents=True)
        commands.mkdir(parents=True)
        src = Path(web.__file__).parent
        shutil.copyfile(src / "serial-console.py", commands / "cmprovision-console")
        (lib / "serial-console.py").symlink_to("../../../bin/cmprovision-console")
        for name in ("serial_web_broker.py", "serial_transfer.py", "serial_saved_login.py", "reverse_telnet.py",
                     "switch_inventory_reader.py", "vault_socket.py", "vault_memory.py"):
            shutil.copyfile(src / name, lib / name)
        (self.root / "serial_transfer.py").write_text("raise RuntimeError('unexpected import')")
        path = str(self.root / "activation.sock")
        with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as listener:
            listener.bind(path)
            listener.listen(2)
            # Like systemd, pass a listening descriptor (3) and validate its
            # actual Unix address. A private tmpdir substitutes for /run here.
            boot = ("import os,runpy,sys; os.dup2(int(sys.argv[2]),3); "
                    "os.environ.update(LISTEN_PID=str(os.getpid()),LISTEN_FDS='1'); "
                    "runpy.run_path(sys.argv[1])['main'](sys.argv[3])")
            child = subprocess.Popen([sys.executable, "-I", "-B", "-c", boot, str(lib / "serial_web_broker.py"),
                                      str(listener.fileno()), path], pass_fds=(listener.fileno(),),
                                     cwd=self.root, env=dict(os.environ, PYTHONPATH=str(self.root)))
            try:
                with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as client:
                    client.settimeout(3)
                    client.connect(path)
                    client.sendall(b'{"op":"poll"}\n')
                    self.assertEqual(json.loads(client.recv(2048))["error"], "invalid")
            finally:
                child.terminate()
                child.wait(timeout=4)
