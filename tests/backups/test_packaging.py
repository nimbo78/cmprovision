import contextlib
import importlib.util
import io
import os
from pathlib import Path
import shutil
import sys
import tempfile
import unittest
from unittest.mock import patch
from support import ROOT


class PackagingTest(unittest.TestCase):
    def test_installed_broker_crypto_and_restore_are_registered_without_wide_sudo(self):
        rules = (ROOT/'debian/rules').read_text()
        for name in ('station-backups', 'station-backups.py', 'backup-crypto.php', 'TransferCipher.php', 'cmprovision-full-restore'):
            self.assertIn(name, rules)
        self.assertIn('tools/backup_*.py', rules)
        self.assertIn('rclone (>= 1.60.1)', (ROOT/'debian/control').read_text())
        self.assertIn('python3-botocore', (ROOT/'debian/control').read_text())
        sudo = (ROOT/'debian/018_cmprovision-backups').read_text()
        self.assertIn('/usr/lib/cmprovision/station-backups ""', sudo)
        self.assertNotIn('*', sudo)
        self.assertNotIn('full-restore', sudo)

    def test_backup_recovery_reestablishes_gate_before_boot_and_does_not_start_in_dpkg(self):
        service = (ROOT/'debian/cmprovision-backups-recover.service').read_text()
        self.assertIn('--recover-boot', service)
        self.assertIn('cmprovision-dnsmasq.service', service)
        self.assertIn('--no-start cmprovision-backups-recover.service', (ROOT/'debian/rules').read_text())
        self.assertIn('station-backups.py --initialize', (ROOT/'debian/postinst').read_text())


@unittest.skipUnless(os.geteuid() == 0, 'package configuration runs as root')
class PublisherConfigureTest(unittest.TestCase):
    def setUp(self):
        from update_store import UpdateStore
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        root = Path(temp.name)
        self.store = UpdateStore(root/'state', root/'run')
        self.config = root/'etc/cmprovision-updates/publisher.json'
        self.config.parent.mkdir(parents=True)
        shutil.copyfile(ROOT/'debian/updates/publisher.json', self.config)
        self.config.chmod(0o600)
        self.key = self.config.with_name('publisher.pub')
        spec = importlib.util.spec_from_file_location('station_updates', ROOT/'tools/station-updates.py')
        self.updater = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(self.updater)

    def configure(self):
        # Exercise the entry point invoked by postinst with a disposable trust directory and update state.
        with patch.object(self.updater, 'Path', return_value=self.config), \
                patch.object(self.updater, 'UpdateStore', return_value=self.store), \
                patch('update_recovery.install_dispatcher'), patch('update_system.LinuxSystem.context', return_value={}), \
                patch.object(sys, 'argv', ['station-updates.py', '--initialize']), \
                contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(io.StringIO()):
            return self.updater.main()

    def test_configure_repairs_the_restored_public_key_and_preserves_its_contents(self):
        from updates.support import keypair
        public, _ = keypair(self.key.parent/'signing')
        shutil.copyfile(public, self.key)
        self.key.chmod(0o600)
        for _ in range(2):
            self.assertEqual(0, self.configure())
            info = self.key.stat()
            self.assertEqual((0, 0, 0o644), (info.st_uid, info.st_gid, info.st_mode & 0o777))
            self.assertEqual(public.read_bytes(), self.key.read_bytes())
            self.assertEqual(0o600, self.config.stat().st_mode & 0o777)

    def test_configure_never_makes_a_link_target_or_a_private_key_public(self):
        from updates.support import keypair
        public, private = keypair(self.key.parent/'signing')
        private.chmod(0o600)
        for link in ('symbolic', 'hard', 'private contents', 'appended private contents'):
            with self.subTest(link=link):
                if link == 'symbolic':
                    self.key.symlink_to(private)
                elif link == 'hard':
                    os.link(private, self.key)
                elif link == 'private contents':
                    shutil.copy(private, self.key)
                else:
                    self.key.write_bytes(public.read_bytes()+private.read_bytes())
                    self.key.chmod(0o600)
                self.configure()
                self.assertEqual(0o600, self.key.stat().st_mode & 0o777)
                self.assertEqual(0o600, private.stat().st_mode & 0o777)
                self.key.unlink()


if __name__ == '__main__': unittest.main()
