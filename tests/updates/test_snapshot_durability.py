import errno
import os
import shutil
import subprocess
import tarfile
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

from support import TOOLS
from test_system import write_snapshot
from update_manifest import UpdateError
from update_store import UpdateStore
from update_system import LinuxSystem


class SnapshotDurabilityTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        root = Path(temp.name)
        self.store = UpdateStore(root/'updates', root/'run', owner=os.getuid())
        op, _ = self.store.begin({'action': 'check', 'nonce': 'a'*64, 'components': ['application']})
        self.identity = op['id']
        self.store.update(self.identity, previous={'cmprovision': '2.30.0', 'fpms_installed': False})
        self.operation = self.store.private/'recovery'/self.identity
        self.snapshot = self.operation/'20261118-120000-2.30.0'
        fixture = root/'archive'
        write_snapshot(fixture)
        for name in ('boot-services.saved', 'time-settings.saved', 'packages.txt'):
            (fixture/name).write_text('fixture\n')
        self.files = [self.snapshot/path.name for path in fixture.iterdir()]
        self.restore = self.operation/'restore.sh'
        self.dirs = [self.snapshot, self.operation, self.operation.parent,
                     self.store.private, self.store.root, self.store.root.parent]

        self.system = LinuxSystem(self.store)
        self.system.package = lambda name: None
        self.enterContext(patch('update_system.RESTORE_HELPER', TOOLS/'restore.sh'))
        read_only = self.system.command
        def command(argv, **options):
            if argv[0] == '/usr/sbin/cmprovision-backup':
                shutil.copytree(fixture, self.snapshot)
                return ''
            if argv[0] in ('/usr/bin/dpkg-deb', '/usr/bin/tar'):
                return read_only(argv, **options)
            self.fail(f'Unexpected system command: {argv[0]}')
        self.system.command = command

    def local_image(self):
        app = self.operation.parents[2]/'app'
        self.enterContext(patch('update_system.APP', app))
        self.enterContext(patch('update_system.IMAGE_OWNER', os.getuid()))
        uploads = app/'public/uploads'
        uploads.mkdir(parents=True)
        path = uploads/('a'*40+'.gz')
        path.write_bytes(b'local image')
        return path

    def test_rollback_to_a_legacy_reader_keeps_the_safety_archive_self_contained(self):
        path = self.local_image()
        selected = 'b'*32
        self.store.update(self.identity, request={'action':'rollback', 'operation':selected})
        lookup = self.store.operation
        def operation(key):
            if key == selected:
                return {'previous': {'cmprovision':'2.31.7'}, 'backup':{'hashes':{'app.tar.gz':'a'*64}}}
            return lookup(key)
        with patch.object(self.store, 'operation', side_effect=operation):
            receipt = self.system.backup(self.identity)
        self.assertNotIn('images.json', receipt['hashes'])
        self.assertEqual([], list(self.operation.glob('pin-*')))
        self.assertEqual(1, path.stat().st_nlink)
        self.assertTrue(self.system.validate_backup(receipt))

    def test_bind_mount_uses_tar_even_if_device_number_matches(self):
        path = self.local_image()
        with patch('update_retention.mount_points', return_value={path.parent}):
            receipt = self.system.backup(self.identity)
        self.assertNotIn('images.json', receipt['hashes'])
        self.assertEqual(1, path.stat().st_nlink)

    def test_local_image_is_shared_and_recovered_without_network(self):
        path = self.local_image()
        (path.parent/('b'*40+'.gz')).symlink_to(path)
        (path.parent/'upload.gz.part').write_bytes(b'partial')
        receipt = self.system.backup(self.identity)
        self.assertIn('images.json', receipt['hashes'])
        self.assertTrue(path.samefile(self.operation/('pin-'+path.name)))
        self.assertEqual(len(list(self.operation.glob('pin-*'))), 1)
        verified = self.system.validate_backup(receipt)
        # A safety snapshot can acquire another reference after preflight.
        os.link(path, self.operation/'safety-link')
        path.unlink()
        with patch.object(self.system, 'command', return_value=''), patch('update_recovery.restore_trust'), \
                patch.object(self.system, 'activate_utility'):
            self.system.recover(receipt, verified=verified)
        self.assertEqual(path.read_bytes(), b'local image')
        self.assertTrue(path.samefile(self.operation/'safety-link'))

    def test_damaged_or_missing_link_stops_before_package_changes(self):
        path = self.local_image()
        receipt = self.system.backup(self.identity)
        path.write_bytes(b'wrong image')
        with self.assertRaises(UpdateError):
            self.system.validate_backup(receipt)
        (self.operation/('pin-'+path.name)).unlink()
        with self.assertRaises(UpdateError):
            self.system.validate_backup(receipt)

    def test_replaced_live_image_blocks_rollback_before_mutation(self):
        image = self.local_image()
        receipt = self.system.backup(self.identity)
        verified = self.system.validate_backup(receipt)
        image.unlink()
        image.write_bytes(b'other image')
        with self.assertRaisesRegex(UpdateError, 'occupies'):
            self.system.validate_backup(receipt)
        with self.assertRaisesRegex(UpdateError, 'occupies'):
            self.system.recover(receipt, verified=verified)
        self.assertEqual(image.read_bytes(), b'other image')

    def test_changed_shared_image_prevents_snapshot_publication(self):
        path = self.local_image()
        command = self.system.command
        def mutate(argv, **kwargs):
            if argv[0] == '/usr/sbin/cmprovision-backup':
                path.write_bytes(b'changed during snapshot')
            return command(argv, **kwargs)
        self.system.command = mutate
        with self.assertRaisesRegex(UpdateError, 'shared image changed'):
            self.system.backup(self.identity)

    def test_only_the_local_updater_omits_pinned_files_from_the_real_tar_command(self):
        image = self.local_image()
        package = image.parent/'packages'
        package.mkdir()
        (package/'file.deb').write_bytes(b'package')
        (image.parent/'other.gz.part').write_bytes(b'partial')
        self.system.backup(self.identity)
        source = (TOOLS/'backup.sh').read_text()
        fragment = source[source.index('EXCLUDE="--exclude=$APP/public/uploads"'):]
        fragment = fragment.split('\nfi\n', 1)[0] + '\nfi\n'
        for strict in ('1', '0'):
            subprocess.run(['sh', '-ec', 'flush_snapshot_output() { :; }\n'+fragment], check=True,
                           env=dict(os.environ, APP=str(image.parents[2]), DEST=str(self.operation),
                                    OUT=str(self.operation), STRICT=strict, WITH_UPLOADS='1'), capture_output=True)
            with tarfile.open(self.operation/'app.tar.gz') as archive:
                names = {Path(item).name for item in archive.getnames()}
                self.assertEqual(image.name in names, strict == '0')
                self.assertTrue({'file.deb','other.gz.part'} <= names)

    def test_invalid_identity_cannot_create_a_recovery_directory(self):
        with self.assertRaises(UpdateError):
            self.system.backup('other')
        self.assertFalse((self.operation.parent/'other').exists())

    def test_the_updater_opts_in_only_its_two_snapshot_scripts_and_retains_the_old_argv(self):
        run = LinuxSystem(self.store).command
        create = self.system.command
        env = ['/usr/bin/printenv', 'CMPROVISION_UPDATE_SNAPSHOT']
        self.assertNotEqual(0, run(env, check=False).returncode)
        def intercept(argv, **options):
            if argv[0] == '/usr/sbin/cmprovision-backup':
                self.assertEqual('1', run(env, **options))
            elif argv[0] == '/usr/bin/dpkg':
                return ''
            elif argv[0] == '/bin/sh':
                self.assertEqual(['/bin/sh', self.restore, '--force', self.operation/'restore-data'], argv)
                self.assertEqual('1', run(env, **options))
                raise UpdateError('Reached retained restore helper')
            return create(argv, **options)
        self.system.command = intercept
        receipt = self.system.backup(self.identity)
        with self.assertRaisesRegex(UpdateError, 'Reached retained restore helper'):
            self.system.recover(receipt)

    def test_backup_publishes_writing_and_verifying_at_the_real_archive_steps(self):
        phases = []
        self.store.mark_pending(self.identity)
        hint = self.store.runtime/'snapshot-phase.txt'
        command = self.system.command
        verify = self.system._check_snapshot_contents

        def observe_command(argv, **options):
            if argv[0] == '/usr/sbin/cmprovision-backup':
                phases.append(self.store.snapshot()['operation']['state'])
                self.assertEqual('Writing the recovery snapshot.', hint.read_text())
            return command(argv, **options)

        def observe_verify(*args):
            phases.append(self.store.snapshot()['operation']['state'])
            self.assertEqual('Verifying the recovery snapshot.', hint.read_text())
            return verify(*args)

        with patch.object(self.system, 'command', side_effect=observe_command), \
                patch.object(self.system, '_check_snapshot_contents', side_effect=observe_verify):
            self.system.backup(self.identity)

        self.assertEqual(['snapshot-writing', 'snapshot-verifying'], phases)
        self.store.update(self.identity, state='applying')
        self.assertFalse(hint.exists())

    def test_every_receipted_file_and_linking_directory_is_flushed_before_return(self):
        flushed = []
        fsync = os.fsync
        def trace(fd):
            fsync(fd)
            flushed.append(Path(os.readlink(f'/proc/self/fd/{fd}')))
        with patch('os.fsync', side_effect=trace), patch('os.sync', side_effect=AssertionError('global sync')):
            receipt = self.system.backup(self.identity)
        self.system.validate_backup(receipt)
        self.assertEqual({path.name for path in self.files}, set(receipt['hashes']))
        for path in [*self.files, self.restore, *self.dirs]:
            self.assertIn(path, flushed)
        # Stage publication also writes the journal. Check the final flush of each path.
        last_flush = {path: index for index, path in enumerate(flushed)}
        for path in [*self.files, self.restore, *self.dirs[:-1]]:
            self.assertLess(last_flush[path], last_flush[path.parent], path)

    def test_each_failed_file_or_directory_flush_rejects_and_discards_the_attempt(self):
        fsync = os.fsync
        for index, target in enumerate([*self.files, self.restore, *self.dirs]):
            number = errno.EIO if index % 2 == 0 else errno.ENOSPC
            def fail_target(fd):
                if Path(os.readlink(f'/proc/self/fd/{fd}')) == target:
                    raise OSError(number, os.strerror(number))
                fsync(fd)
            with self.subTest(path=target), patch('os.fsync', side_effect=fail_target):
                try:
                    with self.assertRaises((UpdateError, OSError)) as caught:
                        self.system.backup(self.identity)
                    error = caught.exception
                    while error.__cause__ is not None:
                        error = error.__cause__
                    self.assertEqual(number, getattr(error, 'errno', None))
                    self.assertFalse(self.operation.exists(), 'an unpublished copy still occupies space')
                finally:
                    if self.operation.exists():
                        shutil.rmtree(self.operation)

    def test_earlier_contents_are_never_removed_or_overwritten_by_a_failed_retry(self):
        self.store._directory(self.operation, 0o700)
        self.restore.write_bytes(b'previously retained helper')
        with self.assertRaises(UpdateError):
            self.system.backup(self.identity)
        self.assertEqual(b'previously retained helper', self.restore.read_bytes())
        self.assertFalse(self.snapshot.exists())
