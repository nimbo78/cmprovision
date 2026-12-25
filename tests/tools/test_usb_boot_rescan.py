import importlib.util
import tempfile
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location('rescan', ROOT / 'tools/usb-boot-rescan.py')
rescan = importlib.util.module_from_spec(spec)
spec.loader.exec_module(rescan)


class UsbBootRescanTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        self.hub = self.root / '2-7'
        self.cm = self.root / '2-7.4'
        self.bt = self.root / '2-7.1'
        self.iface = self.root / '2-7.1:1.0'
        self.control = self.bt / 'power/control'
        self.radio = self.iface / 'bluetooth/hci5'
        self.radio.mkdir(parents=True)
        (self.root / 'btusb').mkdir()
        (self.iface / 'driver').symlink_to(self.root / 'btusb')
        for path, vendor, product in [(self.hub, '1a40', '0801'), (self.cm, '0a5c', '2711'), (self.bt, '0489', 'e0e2')]:
            (path / 'power').mkdir(parents=True)
            (path / 'idVendor').write_text(vendor)
            (path / 'idProduct').write_text(product)
        (self.hub / 'devnum').write_text('2')
        (self.hub / 'maxchild').write_text('4')
        (self.hub / 'power/control').write_text('auto')
        (self.hub / 'power/runtime_status').write_text('suspended')
        self.control.write_text('on\n')
        for n in '1234':
            file = self.state(n)
            file.parent.mkdir(parents=True)
            file.write_text('configured' if n == '1' else 'not attached')
        self.state('4').write_text('default')
        self.requests = 0

    def state(self, port):
        return self.root / '2-7:1.0' / ('2-7-port' + port) / 'state'

    def tick(self, secs):
        if secs == 25:
            self.cm.rename(self.root / 'gone')
        if secs == 0.25:
            self.assertEqual('auto', self.control.read_text().strip())
            self.requests += 1

    def test_idle_companion_may_sleep_once_and_is_restored(self):
        waits = []

        def watch(seconds):
            waits.append(seconds)
            self.tick(seconds)

        rescan.recover(self.cm.name, self.root, watch)
        self.assertEqual([25, 65, 0.25, 3], waits)
        self.assertEqual(1, self.requests)
        self.assertEqual('on', self.control.read_text().splitlines()[0])
        self.assertEqual('auto', (self.hub / 'power/control').read_text())

    def test_self_recovery_during_the_ethernet_wait_cancels_the_host_probe(self):
        def connect(seconds):
            self.tick(seconds)
            if seconds == 65:
                self.cm.mkdir()
                self.state('4').write_text('configured')

        rescan.recover(self.cm.name, self.root, connect)
        self.assertEqual(0, self.requests)
        self.assertEqual('on\n', self.control.read_text())

    def test_rejects_other_devices_paths_and_busy_or_changed_hubs(self):
        for name in ['../2-7.4', '2-7.0', 'usb1', '2-7.4/']:
            rescan.recover(name, self.root, lambda _: self.fail('unexpected probe'))
        for path, value in [(self.hub / 'idVendor', 'ffff'), (self.cm / 'idProduct', '0001'),
                            (self.bt / 'idProduct', '0002'), (self.hub / 'power/control', 'on'),
                            (self.state('3'), 'configured'), (self.state('4'), 'not attached'),
                            (self.state('4'), 'configured'), (self.control, 'auto'),
                            (self.hub / 'devnum', '4')]:
            with self.subTest(path=path):
                original = path.read_text()

                def change(seconds):
                    if seconds == 25:
                        path.write_text(value)
                    self.tick(seconds)

                if path.name.startswith('id'):
                    path.write_text(value)
                if path == self.state('3'):
                    (self.root / '2-7.3').mkdir()
                rescan.recover(self.cm.name, self.root, change)
                if path == self.state('3'):
                    (self.root / '2-7.3').rmdir()
                if not self.cm.exists():
                    (self.root / 'gone').rename(self.cm)
                path.write_text(original)
                self.assertEqual(0, self.requests)

    def test_connected_radio_and_normal_enumeration_are_untouched(self):
        rescan.recover(self.cm.name, self.root, lambda _: None)
        (self.radio / 'hci5:123').mkdir()
        rescan.recover(self.cm.name, self.root, self.tick)
        self.assertEqual('on\n', self.control.read_text())

    def test_veto_and_service_exit_restore_original_policy(self):
        (self.hub / 'power/runtime_status').write_text('active')
        rescan.recover(self.cm.name, self.root, self.tick)
        self.assertEqual(24, self.requests)
        self.assertEqual('on', self.control.read_text().splitlines()[0])
        (self.root / 'gone').rename(self.cm)
        self.control.write_text('on\n')

        def stop(seconds):
            self.tick(seconds)
            if seconds == 0.25:
                raise SystemExit

        with self.assertRaises(SystemExit):
            rescan.recover(self.cm.name, self.root, stop)
        self.assertEqual('on', self.control.read_text().splitlines()[0])
