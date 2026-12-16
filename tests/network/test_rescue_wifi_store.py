"""Root-only state paths must remain safe even with malicious files below them."""
import fcntl
import importlib.util
import io
import json
import os
from pathlib import Path
import stat
import sys
import tempfile
import unittest
from unittest.mock import patch

TOOLS = Path(__file__).resolve().parents[2]/'tools'
sys.path.insert(0, str(TOOLS))


@unittest.skipUnless(os.name == 'posix', 'Linux file ownership/locks')
class StoreTest(unittest.TestCase):
    def setUp(self):
        if not (TOOLS/'rescue_wifi.py').exists():
            self.fail('The root rescue controller/store has not been implemented.')
        from rescue_wifi import Store, RescueError
        self.Store, self.Error = Store, RescueError
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = Path(self.tmp.name)
        self.store = Store(self.root, verify_root=False)
        self.store.initialize()

    def test_private_config_and_public_status_are_separate(self):
        self.store.write(self.store.config, {'password':'private-password'})
        self.store.write(self.store.status, {'state':'waiting'}, public=True)
        self.assertEqual(0o600, stat.S_IMODE(self.store.config.stat().st_mode))
        self.assertEqual(0o644, stat.S_IMODE(self.store.status.stat().st_mode))
        self.assertNotIn('password', self.store.status.read_text())

    def test_config_symlink_is_rejected_without_reading_target(self):
        target = self.root/'target'
        target.write_text('{"password":"secret"}')
        self.store.config.symlink_to(target)
        with self.assertRaises(self.Error):
            self.store.read(self.store.config)
        with self.assertRaises(self.Error):
            self.store.write(self.store.config, {})
        self.assertIn('secret', target.read_text())

    def test_insecure_directory_cannot_be_a_root_output_target(self):
        os.chmod(self.store.status.parent, 0o777)
        with self.assertRaises(self.Error):
            self.store.write(self.store.status, {}, public=True)

    def test_two_workers_cannot_own_radio_mutation_at_once(self):
        other = self.Store(self.root, verify_root=False)
        with self.store.lock():
            with self.assertRaises(self.Error), other.lock():
                self.fail('Second worker acquired an already-held radio lock.')
        with other.lock():
            pass

    def invoke(self, action):
        import rescue_wifi
        with patch.object(rescue_wifi, 'Store', return_value=self.store), \
                patch('rescue_wifi_linux.Linux'), patch.object(os, 'geteuid', return_value=0), \
                patch.object(sys, 'argv', ['rescue-wifi', action]), patch('sys.stdout', new_callable=io.StringIO) as stdout:
            code = rescue_wifi.main()
        return code, json.loads(stdout.getvalue())

    def test_check_defers_only_while_another_worker_owns_the_lock(self):
        path = self.root/'run/cmprovision-network/provisioning.lock'
        path.parent.mkdir()
        self.store.write(self.store.status, {'state':'waiting'}, public=True)
        with path.open('w') as stream:
            fcntl.flock(stream, fcntl.LOCK_EX | fcntl.LOCK_NB)
            self.assertEqual((0, {'deferred':True}), self.invoke('check'))
            self.assertEqual(1, self.invoke('start')[0])
        with self.store.lock():
            self.assertEqual((0, {'deferred':True}), self.invoke('check'))
            self.assertEqual(1, self.invoke('pause')[0])
        self.assertEqual({'state':'waiting'}, self.store.read(self.store.status, public=True))
        self.assertFalse(self.store.state.exists())
        self.assertEqual(0, self.invoke('check')[0])
        self.assertEqual('off', self.store.read(self.store.status, public=True)['state'])

    def test_check_still_fails_for_an_unsafe_lock(self):
        self.store.radio_lock.touch()
        self.store.radio_lock.chmod(0o666)
        code, result = self.invoke('check')
        self.assertEqual(1, code)
        self.assertIn('error', result)

    def test_large_and_non_json_state_fail_closed(self):
        self.store.write(self.store.config, {})
        self.store.config.write_text('[')
        with self.assertRaises(self.Error):
            self.store.read(self.store.config)
        self.store.config.write_text('x'*65537)
        with self.assertRaises(self.Error):
            self.store.read(self.store.config)

    def test_rejected_radio_lock_does_not_leak_file_descriptors(self):
        self.store.radio_lock.write_text('')
        self.store.radio_lock.chmod(0o666)
        before = len(os.listdir('/proc/self/fd'))
        for _ in range(3):
            with self.assertRaises(self.Error), self.store.lock():
                pass
        self.assertEqual(before, len(os.listdir('/proc/self/fd')))


if __name__ == '__main__':
    unittest.main()
