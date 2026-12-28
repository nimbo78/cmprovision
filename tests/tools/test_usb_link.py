import importlib.util
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest
from unittest import mock

ROOT = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location('usb_link', ROOT / 'tools/usb-link.py')
link = importlib.util.module_from_spec(spec)
spec.loader.exec_module(link)
link.TEMPLATE = ROOT / 'debian/nginx/usb-link.conf'
AGENT = ROOT / 'utility-os/board/cmprovision/rootfs-overlay/usr/sbin/cmprovision-diagnostics-agent'


class UsbLinkTest(unittest.TestCase):
    def test_listener_reports_stalled_tx_only_for_this_cable_and_clears_on_progress(self):
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / 'status'
            dev = Path(tmp) / 'dev'
            with link.LinkStatus(path, '1-2.3', '9') as state:
                def sample(tx, errors):
                    dev.write_text('Inter-| Receive | Transmit\n'
                                   'cmpusb70: 1 1 0 0 0 0 0 0 1 2 900 0 0 0 0 0\n'
                                   f'cmpusb7: 512 6 0 0 0 0 0 0 180 {tx} {errors} 8 0 0 0 0\n')
                    state.sample('cmpusb7', dev)
                    return path.read_text().strip()

                self.assertEqual('1-2.3 9 ok', sample(2, 0))
                self.assertEqual('1-2.3 9 stalled', sample(2, 30))
                self.assertEqual('1-2.3 9 stalled', sample(2, 30))
                self.assertEqual('1-2.3 9 ok', sample(8, 30))
                state.sample('cmpusb7', Path(tmp) / 'missing')
                self.assertEqual('1-2.3 9 ok', sample(9, 31))
                self.assertEqual(path.stat().st_mode & 0o777, 0o644)

    def test_missing_telemetry_never_stops_the_listener(self):
        with tempfile.TemporaryDirectory() as tmp:
            with link.LinkStatus(Path(tmp) / 'missing' / 'state', '1-2.3', '9') as state:
                state.sample('cmpusb7')

    def test_never_moves_an_unrelated_network_device(self):
        for name in ['eth0', 'usb0', 'cmpusb42']:
            with mock.patch.object(link.socket, 'if_indextoname', return_value=name), \
                    mock.patch.object(link, 'isolate') as isolate:
                with self.assertRaises(ValueError):
                    link.main(7)
                isolate.assert_not_called()

    def test_serial_injected_into_fastcgi_must_be_a_hardware_serial(self):
        for serial in ['a', '0' * 16, 'a' * 16 + ';\n', 'x' * 16]:
            with self.assertRaises(ValueError):
                link.config(serial)
        self.assertIn('fastcgi_param CMPROVISION_USB_SERIAL 0000000000000001;',
                      link.config('0000000000000001'))

    @unittest.skipUnless(shutil.which('busybox'), 'requires BusyBox sh')
    def test_real_gadget_setup_adds_ecm_to_diagnostics_only_on_an_ordinary_cm4_usb_boot(self):
        for mode, protected, model, expected in [(3, False, '4', True), (2, False, '4', False),
                                                  (3, True, '4', False), (3, False, '5', False)]:
            with self.subTest(mode=mode, protected=protected, model=model), tempfile.TemporaryDirectory() as tmp:
                root = Path(tmp)
                gadget = root / 'sys/kernel/config/usb_gadget/cmprovision'
                for directory in [gadget, root / 'sys/class/udc/controller', root / 'proc/device-tree/chosen/bootloader',
                                  root / 'proc/sys/kernel/random']:
                    directory.mkdir(parents=True)
                (root / 'proc/device-tree/serial-number').write_text('0000000000000001\0')
                (root / 'proc/sys/kernel/random/boot_id').write_text('00000000-0000-4000-8000-000000000001')
                (root / 'proc/device-tree/chosen/bootloader/boot-mode').write_bytes(mode.to_bytes(4, 'big'))
                (root / 'proc/device-tree/model').write_text('Raspberry Pi Compute Module ' + model + ' Rev 1.0\0')
                (root / 'proc/cmdline').write_text('cmprovision.transport=spki-v1' if protected else 'readjumper')
                env = os.environ | {'CMP_DIAG_LIB': str(ROOT / 'resources/shell/module-diagnostics.sh'),
                                    'CMP_DIAG_PROC': str(root / 'proc'), 'CMP_DIAG_SYS': str(root / 'sys'),
                                    'CMP_DIAG_STATE': str(root / 'state'), 'CMP_DIAG_DEVICE': '/dev/null'}
                setup = AGENT.read_text().split('\nwhile :; do\n    if gadget_setup;', 1)
                self.assertEqual(len(setup), 2)
                subprocess.run(['busybox', 'sh', '-c', setup[0] + '\ngadget_setup && gadget_setup'],
                               env=env, check=True, timeout=4)
                self.assertEqual((gadget / 'UDC').read_text().strip(), 'controller')
                self.assertTrue((gadget / 'configs/c.1/acm.usb0').is_symlink())
                self.assertEqual((gadget / 'configs/c.1/ecm.usb0').is_symlink(), expected)


if __name__ == '__main__':
    unittest.main()
