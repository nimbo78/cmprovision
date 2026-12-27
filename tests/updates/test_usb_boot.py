import sys
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / 'tools'))
import usb_boot
import secure_boot_image


class UsbBootTest(unittest.TestCase):
    def setUp(self):
        state = tempfile.TemporaryDirectory()
        self.addCleanup(state.cleanup)
        self.root = Path(state.name)
        self.mode = self.root / 'usb-diag.json'
        self.full = self.root / 'usb-diag-full.json'
        self.enterContext(patch.object(usb_boot, 'STATE', self.root))
        self.exec = self.enterContext(patch.object(usb_boot.os, 'execv'))
        self.prepare = self.enterContext(patch.object(secure_boot_image, 'prepare'))

    def test_normal_boot_uses_existing_usb_tree_only_when_no_guard_exists(self):
        usb_boot.boot()
        self.prepare.assert_not_called()
        self.assertEqual(self.exec.call_args.args[1][-1], '/var/lib/cmprovision/etc/boot/usb')

    def test_each_marker_only_selects_a_fixed_read_only_target(self):
        for marker in (self.mode, self.full):
            marker.write_text('/tmp/not-a-boot-path')
            usb_boot.boot()
            self.assertEqual(self.prepare.call_args.kwargs, {'diagnostics': True, 'compare': marker == self.full})
            self.assertEqual(self.prepare.call_args.args, (secure_boot_image.BUNDLED, usb_boot.DIAGNOSTIC, None, None))
            self.assertEqual(self.exec.call_args.args[1][-1], str(usb_boot.DIAGNOSTIC))
            marker.unlink()

    def test_unsafe_ambiguous_failed_or_changed_mode_never_uses_normal_boot(self):
        self.mode.symlink_to(self.full)
        with self.assertRaises(ValueError):
            usb_boot.boot()
        self.mode.unlink()
        self.mode.touch()
        self.full.touch()
        with self.assertRaises(ValueError):
            usb_boot.boot()
        self.full.unlink()
        self.prepare.side_effect = ValueError('bad ramdisk')
        with self.assertRaises(ValueError):
            usb_boot.boot()
        self.prepare.side_effect = lambda *a, **k: self.mode.unlink()
        with self.assertRaises(ValueError):
            usb_boot.boot()
        self.exec.assert_not_called()
