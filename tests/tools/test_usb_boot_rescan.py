import fcntl
import importlib.util
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch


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
        (self.bt / 'devnum').write_text('3')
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
        return self.root / f'{self.hub.name}:1.0' / f'{self.hub.name}-port{port}' / 'state'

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

    def add_console(self):
        self.diag = self.root / 'boot.img'
        self.enterContext(patch.object(rescan, 'DIAG_IMAGE', self.diag))
        self.uart = self.root / f'{self.hub.name}.2'
        self.uart_power = self.uart / 'power/control'
        self.uart_power.parent.mkdir(parents=True)
        self.uart_power.write_text('on\n')
        self.state('2').write_text('configured')
        for attr, value in [('idVendor', '0403'), ('idProduct', '6001'), ('devnum', '6'), ('bNumInterfaces', '1')]:
            (self.uart / attr).write_text(value)
        interface = self.root / f'{self.uart.name}:1.0'
        self.guard = interface / 'ttyUSB7/tty/ttyUSB7/dev'
        self.guard.parent.mkdir(parents=True)
        self.guard.write_text('188:7\n')
        (self.root / 'ftdi_sio').mkdir()
        (interface / 'driver').symlink_to(self.root / 'ftdi_sio')
        (interface / 'supports_autosuspend').write_text('1')

    def genesys(self):
        # The radio is on the upstream Terminus, not the external hub.
        self.hub = self.root / '2-7.3'
        (self.hub / 'power').mkdir(parents=True)
        for attr, value in [('idVendor', '05e3'), ('idProduct', '0610'), ('devnum', '5'),
                            ('maxchild', '4'), ('power/control', 'auto'), ('power/runtime_status', 'active')]:
            (self.hub / attr).write_text(value)
        self.cm = self.cm.rename(self.root / f'{self.hub.name}.4')
        for n in '1234':
            self.state(n).parent.mkdir(parents=True)
            self.state(n).write_text('default' if n == '4' else 'not attached')
        self.add_console()

    def test_genesys_retries_once_after_fallback_and_locks_only_its_ftdi(self):
        self.genesys()
        waits = []

        def watch(seconds):
            waits.append(seconds)
            self.assertEqual('on\n', self.control.read_text())
            if seconds == 25:
                self.cm.rename(self.root / 'gone')
            elif seconds == 0.25:
                self.assertEqual('auto', self.uart_power.read_text().strip())
                with self.guard.open() as tty, self.assertRaises(BlockingIOError):
                    fcntl.flock(tty, fcntl.LOCK_EX | fcntl.LOCK_NB)
                (self.hub / 'power/runtime_status').write_text('suspended')
            elif seconds == 3:
                self.assertEqual('on', self.uart_power.read_text().splitlines()[0])
                self.cm.mkdir()
                self.state('4').write_text('configured')

        rescan.recover(self.cm.name, self.root, watch)
        self.assertEqual([25, 65, 0.25, 3], waits)
        self.assertEqual('auto', (self.hub / 'power/control').read_text())

    def test_genesys_leaves_a_standalone_line_detector_alone(self):
        self.genesys()
        locks = self.root / 'detector'
        locks.mkdir()
        with patch.object(rescan, 'DETECT_LOCKS', locks), (locks / '188-7').open('w') as active:
            fcntl.flock(active, fcntl.LOCK_EX | fcntl.LOCK_NB)

            def wait(seconds):
                if seconds == 25:
                    self.cm.rename(self.root / 'gone')
                self.assertIn(seconds, (25, 65))
                self.assertEqual('on', self.uart_power.read_text().strip())

            rescan.recover(self.cm.name, self.root, wait)

    def test_genesys_skips_busy_console_changed_hardware_and_extra_devices(self):
        self.genesys()

        def wait(seconds):
            if seconds == 25:
                self.cm.rename(self.root / 'gone')
            self.assertIn(seconds, (25, 65))

        with self.guard.open() as tty:
            fcntl.flock(tty, fcntl.LOCK_EX | fcntl.LOCK_NB)
            rescan.recover(self.cm.name, self.root, wait)
        for path, value in [(self.state('1'), 'configured'), (self.hub / 'maxchild', '7'),
                            (self.hub / 'idProduct', '0612'), (self.hub / 'devnum', '8'),
                            (self.uart / 'devnum', '9'), (self.uart / 'idProduct', '6010'),
                            (self.uart_power, 'auto'), (self.state('4'), 'not attached')]:
            with self.subTest(path=path):
                (self.root / 'gone').rename(self.cm)
                original = path.read_text()

                def change(seconds):
                    wait(seconds)
                    if seconds == 65:
                        path.write_text(value)

                rescan.recover(self.cm.name, self.root, change)
                self.assertEqual(value, path.read_text())
                path.write_text(original)
        self.assertEqual('on\n', self.uart_power.read_text())

    def test_only_diagnostics_on_terminus_may_resume_with_idle_single_port_ftdi(self):
        self.add_console()
        rescan.recover(self.cm.name, self.root, self.tick)
        self.assertEqual(0, self.requests)
        (self.root / 'gone').rename(self.cm)
        self.diag.touch()

        def watch(seconds):
            self.tick(seconds)
            if seconds == 0.25:
                self.assertEqual('auto', self.uart_power.read_text().strip())
                with self.guard.open() as tty, self.assertRaises(BlockingIOError):
                    fcntl.flock(tty, fcntl.LOCK_EX | fcntl.LOCK_NB)

        rescan.recover(self.cm.name, self.root, watch)
        self.assertEqual(1, self.requests)
        for path in (self.control, self.uart_power):
            self.assertEqual('on', path.read_text().splitlines()[0])
        with self.guard.open() as tty:
            fcntl.flock(tty, fcntl.LOCK_EX | fcntl.LOCK_NB)

    def test_active_console_and_replacement_are_untouched(self):
        self.add_console()
        self.diag.touch()
        with self.guard.open() as tty:
            fcntl.flock(tty, fcntl.LOCK_EX | fcntl.LOCK_NB)
            rescan.recover(self.cm.name, self.root, self.tick)
        (self.root / 'gone').rename(self.cm)

        def replace(seconds):
            self.tick(seconds)
            if seconds == 65:
                (self.uart / 'devnum').write_text('7')

        rescan.recover(self.cm.name, self.root, replace)
        self.assertEqual(0, self.requests)
        self.assertEqual('on\n', self.control.read_text())
        self.assertEqual('on\n', self.uart_power.read_text())

    def test_exit_during_diagnostics_restores_both_policies(self):
        self.add_console()
        self.diag.touch()

        def stop(seconds):
            self.tick(seconds)
            if seconds == 0.25:
                raise SystemExit

        with self.assertRaises(SystemExit):
            rescan.recover(self.cm.name, self.root, stop)
        for path in (self.control, self.uart_power):
            self.assertEqual('on', path.read_text().splitlines()[0])

    def test_skip_when_diagnostic_boot_ends_during_wait_or_uart_is_unsupported(self):
        self.add_console()
        self.diag.touch()

        def finish(seconds):
            self.tick(seconds)
            if seconds == 65:
                self.diag.unlink()

        rescan.recover(self.cm.name, self.root, finish)
        self.diag.touch()
        for path, value in [(self.uart / 'bNumInterfaces', '2'), (self.uart / 'idProduct', '6010'),
                            (self.root / '2-7.2:1.0/supports_autosuspend', '0'), (self.uart_power, 'auto')]:
            with self.subTest(path=path):
                (self.root / 'gone').rename(self.cm)
                previous = path.read_text()
                path.write_text(value)
                rescan.recover(self.cm.name, self.root, self.tick)
                self.assertEqual(value, path.read_text())
                path.write_text(previous)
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
