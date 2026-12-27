"""Use a fake USB tree and intercept the reset ioctl. Never touch a real UART."""
from dataclasses import replace
from functools import partial
import os
from pathlib import Path
import stat
import sys
import tempfile
from types import SimpleNamespace
import unittest
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "tools"))
import serial_usb_reset as helper

cli = helper.cli


class UsbResetTest(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        root = Path(tmp.name)
        self.usb = root / "1-3"
        (self.usb / "1-3:1.0/ttyUSB2").mkdir(parents=True)
        for key, value in {"busnum": "1", "dev": "189:3", "bNumInterfaces": "1", "bDeviceClass": "00"}.items():
            (self.usb / key).write_text(value)
        self.devices = root / "devices"
        self.node = self.devices / "001/004"
        self.node.parent.mkdir(parents=True)
        self.node.touch()
        self.line = cli.Line(root / "ttyUSB2", os.makedev(188, 2), "ftdi_sio", str(self.usb), "00.0",
                             "sample", "4", "by-id/sample", "by-path/sample", 42)
        self.key = self.line.fingerprint()
        self.attr = root / "attr"
        self.attr.write_text("188:2")
        self.inventory = self.enterContext(patch.object(cli, "inventory", return_value=[self.line]))
        self.enterContext(patch.object(cli, "operator_lock", partial(cli.operator_lock, attribute=self.attr)))
        self.enterContext(patch.object(cli, "reserve", partial(cli.reserve, policies=lambda _: None,
                                                               locks=root, runtime=root / "guard")))
        self.owners = self.enterContext(patch.object(cli, "check_owners"))
        dev = SimpleNamespace(st_mode=stat.S_IFCHR, st_rdev=os.makedev(189, 3))
        self.enterContext(patch.object(os, "fstat", return_value=dev))
        self.ioctl = self.enterContext(patch.object(helper.fcntl, "ioctl"))

    def test_only_the_selected_usb_descriptor_is_reset_and_released(self):
        helper.reset(self.key, self.devices)
        self.ioctl.assert_called_once()
        fd, operation, value = self.ioctl.call_args.args
        self.assertEqual((operation, value), (0x5514, 0))
        with self.assertRaises(OSError):
            os.read(fd, 1)
        self.assertTrue(cli.can_reset(replace(self.line, driver="pl2303")))
        self.assertFalse(cli.can_reset(replace(self.line, driver="other")))

    def test_busy_port_rejected_before_and_after_opening_the_usb_node(self):
        with cli.operator_lock(self.line), self.assertRaises(cli.Busy):
            helper.reset(self.key, self.devices)
        self.owners.side_effect = [None, cli.Busy()]
        with self.assertRaises(cli.Busy):
            helper.reset(self.key, self.devices)
        self.ioctl.assert_not_called()

    def test_replaced_wrong_or_shared_device_cannot_be_reset(self):
        self.inventory.side_effect = [[self.line], [self.line], [replace(self.line, usb_instance=43)]]
        with self.assertRaises(cli.Unavailable):
            helper.reset(self.key, self.devices)
        self.inventory.side_effect = None
        for name, value in (("dev", "189:4"), ("bDeviceClass", "09"), ("bNumInterfaces", "2")):
            path = self.usb / name
            original = path.read_text()
            path.write_text(value)
            with self.subTest(name=name), self.assertRaises(cli.Unavailable):
                helper.reset(self.key, self.devices)
            path.write_text(original)
        (self.usb / "1-3:1.0/ttyUSB3").mkdir()
        with self.assertRaises(cli.Unavailable):
            helper.reset(self.key, self.devices)
        self.ioctl.assert_not_called()

    def test_failed_reattachment_is_not_reported_as_success_or_retried(self):
        self.ioctl.side_effect = lambda *_: setattr(self.inventory, "return_value", [])
        with patch.object(helper.time, "monotonic", side_effect=[1, 3]), self.assertRaises(cli.Unavailable):
            helper.reset(self.key, self.devices)
        self.ioctl.assert_called_once()
