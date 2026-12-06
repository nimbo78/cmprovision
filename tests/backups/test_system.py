import importlib
import json
import os
from pathlib import Path
import shutil
import sqlite3
import subprocess
import sys
import tempfile
import unittest

from support import ROOT
from backup_store import BackupStore
from update_manifest import UpdateError


class SystemTest(unittest.TestCase):
    def test_artisan_runs_from_the_application_when_restore_has_an_external_working_directory(self):
        from backup_restore_system import LinuxRestoreSystem

        app = self.root/'var/lib/cmprovision'
        app.mkdir(parents=True)
        outside = self.root/'operator-home'
        outside.mkdir()
        (app/'utility-health.json').write_text('{"ok": true, "current": "bundled-modern"}')

        def run_verifier(argv, **options):
            options.setdefault('cwd', outside)
            verifier = 'from pathlib import Path; print(Path("utility-health.json").read_text())'
            return subprocess.run([sys.executable, '-c', verifier], **options)

        system = LinuxRestoreSystem(self.store, root=self.root, runner=run_verifier)
        self.assertEqual({'ok': True, 'current': 'bundled-modern'}, system.platform.validate_utility('bundled-modern'))

    def test_restore_maps_wifi_to_its_permanent_address_instead_of_a_random_scan_address(self):
        from backup_restore_system import LinuxRestoreSystem
        from types import SimpleNamespace
        system = LinuxRestoreSystem(self.store, root=self.root)
        system.context = lambda: {'os':{'id':'debian'}}
        system.platform.context = lambda: {}
        etc = self.root/'etc'; etc.mkdir()
        (etc/'passwd').write_text('root:x:0:0:root:/root:/bin/bash\n')
        (etc/'group').write_text('root:x:0:\n')
        rows = [dict(ifname='wlan0', address='ee:00:00:00:00:01', permaddr='02:00:00:00:00:01', link_type='ether'),
                dict(ifname='lo', address='00:00:00:00:00:00', link_type='loopback')]
        system.command = lambda argv, **kw: json.dumps(rows) if 'link' in argv else SimpleNamespace(returncode=0, stdout='', stderr='')
        context = system.restore_context()
        self.assertEqual('02:00:00:00:00:01', context['interfaces']['wlan0'])
        self.assertNotIn('lo', context['vlan_parents'])

    def test_managed_conffiles_allow_reuse_of_installed_package_and_cached_signed_original(self):
        from backup_restore_system import LinuxRestoreSystem
        confs = ('/etc/nginx/sites-available/cmprovision', '/var/lib/cmprovision/etc/dnsmasq.conf')
        for filename in confs:
            f = self.root/filename[1:]; f.parent.mkdir(parents=True, exist_ok=True); f.write_text('# local settings\n')
        (self.root/'etc/passwd').write_text(''); (self.root/'etc/group').write_text('')
        deviations = ''.join('??5?????? c '+path+'\n' for path in confs)
        def run(argv, **options):
            if '--verify' in argv:
                return subprocess.CompletedProcess(argv, 0, deviations, '')
            if 'link' in argv:
                return subprocess.CompletedProcess(argv, 0, '[]', '')
            self.fail(f'Unexpected package operation: {argv[0]}')
        system = LinuxRestoreSystem(self.store, root=self.root, runner=run)
        system.context = lambda: {'os': {'id':'debian'}}; system.platform.context = lambda: {}
        verified = system.restore_context()['verified_packages']
        self.assertTrue(verified['cmprovision4'])
        self.assertFalse(verified['fpms-lite'])
        system._original = lambda *args: ('private/cmprovision4_2.30.10_all.deb', {'id':'signed-catalogue'})
        entry, evidence = system._package('cmprovision4', '2.30.10', self.root, [])
        self.assertEqual('software/cmprovision4_2.30.10_all.deb', entry.name)
        self.assertEqual('signed-release', evidence['provenance'])

    def test_package_reuse_rejects_other_changes_or_incomplete_checks(self):
        from backup_restore_system import LinuxRestoreSystem
        path = '/etc/nginx/sites-available/cmprovision'
        config = self.root/path[1:]
        config.parent.mkdir(parents=True)
        config.write_text('# local settings\n')
        for output, code, err in [('??5??????   /usr/lib/cmprovision/backup_restore.py\n', 0, ''),
                ('??5?????? c /etc/sudoers.d/other\n', 0, ''), ('missing   c '+path+'\n', 0, ''),
                ('??5?????? c '+path+'\nmissing     /var/lib/cmprovision/storage/app/public\n', 0, ''),
                ('??5?????? c '+path+'\n??5??????   /usr/lib/cmprovision/station-backups\n', 0, ''),
                ('', 1, ''), ('', 0, 'incomplete verification')]:
            with self.subTest(output=output, code=code, err=err):
                result = subprocess.CompletedProcess([], code, output, err)
                system = LinuxRestoreSystem(self.store, root=self.root, runner=lambda *a, **kw: result)
                self.assertFalse(system.package_files_verified('cmprovision4'))
        result = subprocess.CompletedProcess([], 0, '??5?????? c '+path+'\n', '')
        system = LinuxRestoreSystem(self.store, root=self.root, runner=lambda *a, **kw: result)
        config.unlink()
        self.assertFalse(system.package_files_verified('cmprovision4'))
        target = self.root/'other.conf'
        target.write_text('# another configuration\n')
        config.symlink_to(target)
        self.assertFalse(system.package_files_verified('cmprovision4'))

    def setUp(self):
        self.module = importlib.import_module('backup_system')
        self.temporary = tempfile.TemporaryDirectory()
        self.addCleanup(self.temporary.cleanup)
        self.root = Path(self.temporary.name)
        self.store = BackupStore(self.root/'state', self.root/'runtime', owner=os.getuid())

    def test_idle_sweep_retires_superseded_downloads_and_expires_their_links(self):
        self.store.configure_password('a sufficiently long master password')
        copies = []
        for number in range(2):
            job, _ = self.store.begin(f'{number:064x}', 'download', {'images': False, 'packages': False})
            path = self.store.job_dir(job['id'])/'backup.cmpbackup'
            path.write_bytes(b'verified fixture'); path.chmod(0o600)
            self.store.update(job['id'], state='ready', bytes=path.stat().st_size, expires_at=int(self.store.clock())+3600)
            copies.append((job['id'], path))
        unknown = self.store.private/'jobs'/'operator-backup'
        unknown.mkdir(); (unknown/'keep').write_text('operator-owned')
        self.module.LinuxBackupSystem(self.store, root=self.root).sweep()
        self.assertFalse(copies[0][1].exists())
        self.assertTrue(copies[1][1].exists())
        self.assertTrue((unknown/'keep').exists())
        with self.assertRaises(UpdateError): self.store.download_file(copies[0][0])

    def test_idle_sweep_retains_only_the_latest_ledger_proven_pre_restore_copy(self):
        copies = []
        for number in range(2):
            job, _ = self.store.begin(f'{number:064x}', 'download', {'images': False, 'packages': False}, action='restore')
            directory = self.root/'var/backups/cmprovision-full-restore'/job['id']
            directory.mkdir(parents=True, mode=0o700)
            path = directory/'before.cmpbackup'
            path.write_bytes(b'verified recovery'); path.chmod(0o600)
            self.store.update(job['id'], state='succeeded', recovery_file=str(path))
            copies.append(path)
        unknown = copies[0].parents[1]/'operator-backup'
        unknown.mkdir(); (unknown/'keep').write_text('operator-owned')
        self.module.LinuxBackupSystem(self.store, root=self.root).sweep()
        self.assertFalse(copies[0].exists())
        self.assertTrue(copies[1].exists())
        self.assertTrue((unknown/'keep').exists())

    def test_sweep_preserves_expired_source_artifacts_while_restore_is_active(self):
        self.store.configure_password('a sufficiently long master password')
        old, _ = self.store.begin('a'*64, 'download', {'images': False, 'packages': False})
        path = self.store.job_dir(old['id'])/'backup.cmpbackup'
        path.write_bytes(b'active restore source'); path.chmod(0o600)
        self.store.update(old['id'], state='ready', bytes=path.stat().st_size, expires_at=int(self.store.clock())-1)
        current, _ = self.store.begin('b'*64, 'download', {'images': False, 'packages': False}, action='restore')
        self.store.update(current['id'], state='collecting')
        self.store.mark_pending(current['id'], {})
        self.module.LinuxBackupSystem(self.store, root=self.root).sweep()
        self.assertTrue(path.exists())

    def test_pre_restore_ownership_survives_job_history_eviction(self):
        old, _ = self.store.begin('a'*64, 'download', {'images': False, 'packages': False}, action='restore')
        directory = self.root/'var/backups/cmprovision-full-restore'/old['id']
        directory.mkdir(parents=True, mode=0o700)
        previous = directory/'before.cmpbackup'
        previous.write_bytes(b'verified recovery'); previous.chmod(0o600)
        self.store.update(old['id'], state='succeeded', recovery_file=str(previous))
        for number in range(51):
            job, _ = self.store.begin(f'{number:064x}', 'download', {'images': False, 'packages': False}, action='test')
            self.store.update(job['id'], state='succeeded')
        new, _ = self.store.begin('b'*64, 'download', {'images': False, 'packages': False}, action='restore')
        directory = previous.parents[1]/new['id']; directory.mkdir(mode=0o700)
        replacement = directory/'before.cmpbackup'
        replacement.write_bytes(b'new verified recovery'); replacement.chmod(0o600)
        self.store.update(new['id'], state='succeeded', recovery_file=str(replacement))
        self.module.LinuxBackupSystem(self.store, root=self.root).sweep()
        self.assertFalse(previous.exists(), 'owned copies must remain identifiable beyond 50 UI summaries')
        self.assertTrue(replacement.exists())
        self.assertEqual(50, len(self.store.status()['history']))

    def test_download_ownership_survives_job_history_eviction(self):
        self.store.configure_password('a sufficiently long master password')
        old, _ = self.store.begin('a'*64, 'download', {'images': False, 'packages': False})
        previous = self.store.job_dir(old['id'])/'backup.cmpbackup'
        previous.write_bytes(b'verified fixture'); previous.chmod(0o600)
        self.store.update(old['id'], state='ready', bytes=previous.stat().st_size, expires_at=int(self.store.clock())+3600)
        for number in range(51):
            job, _ = self.store.begin(f'{number:064x}', 'download', {'images': False, 'packages': False}, action='test')
            self.store.update(job['id'], state='succeeded')
        new, _ = self.store.begin('b'*64, 'download', {'images': False, 'packages': False})
        replacement = self.store.job_dir(new['id'])/'backup.cmpbackup'
        replacement.write_bytes(b'new verified fixture'); replacement.chmod(0o600)
        self.store.update(new['id'], state='ready', bytes=replacement.stat().st_size, expires_at=int(self.store.clock())+3600)
        self.module.LinuxBackupSystem(self.store, root=self.root).sweep()
        self.assertFalse(previous.exists(), 'download ownership must survive UI history rotation too')
        self.assertTrue(replacement.exists())
        self.assertEqual(50, len(self.store.status()['history']))

    def test_sweep_skips_non_object_ownership_markers_without_touching_their_files(self):
        self.store.configure_password('a sufficiently long master password')
        job, _ = self.store.begin('a'*64, 'download', {'images': False, 'packages': False})
        directory = self.store.job_dir(job['id'])
        path = directory/'backup.cmpbackup'
        path.write_bytes(b'foreign fixture'); path.chmod(0o600)
        (directory/'owner.json').write_text('[]')
        self.store.update(job['id'], state='ready', bytes=path.stat().st_size, expires_at=int(self.store.clock())-1)
        next_job, _ = self.store.begin('b'*64, 'download', {'images': False, 'packages': False}, action='test')
        self.store.update(next_job['id'], state='succeeded')
        self.module.LinuxBackupSystem(self.store, root=self.root).sweep()
        self.assertTrue(path.exists())

    def test_snapshot_uses_www_data_and_clears_only_snapshot_runtime_tables(self):
        if os.geteuid() != 0 or not shutil.which('sqlite3'): self.skipTest('root and sqlite3 for disposable account boundary')
        self.root.chmod(0o755)
        database = self.root/'var/lib/cmprovision/database'
        database.mkdir(parents=True)
        for parent in database.parents:
            if parent == self.root: break
            parent.chmod(0o755)
        database.chmod(0o700); os.chown(database, 33, 33)
        source = database/'database.sqlite'
        subprocess.run(['runuser', '-u', 'www-data', '--', 'sqlite3', str(source),
            'CREATE TABLE jobs(id INTEGER); INSERT INTO jobs VALUES(1); CREATE TABLE sessions(id TEXT); INSERT INTO sessions VALUES("session"); CREATE TABLE projects(id INTEGER); INSERT INTO projects VALUES(78);'], check=True)
        system = self.module.LinuxBackupSystem(self.store, root=self.root)
        stage = self.root/'snapshot'; stage.mkdir(mode=0o700)
        saved = system.snapshot_database(stage)
        memory = sqlite3.connect(':memory:')
        try:
            memory.deserialize(saved.read_bytes())
            self.assertEqual(0, memory.execute('SELECT COUNT(*) FROM jobs').fetchone()[0])
            self.assertEqual(0, memory.execute('SELECT COUNT(*) FROM sessions').fetchone()[0])
            self.assertEqual(78, memory.execute('SELECT id FROM projects').fetchone()[0])
        finally: memory.close()
        original = subprocess.run(['runuser','-u','www-data','--','sqlite3',str(source),'SELECT COUNT(*) FROM jobs;'], capture_output=True, text=True, check=True)
        self.assertEqual('1', original.stdout.strip())
        self.assertEqual(0o600, saved.stat().st_mode & 0o777)

    def test_pause_never_stops_nginx_or_php_and_resume_keeps_masks(self):
        calls = []
        def run(argv, **options):
            calls.append(argv)
            return subprocess.CompletedProcess(argv, 0, stdout='', stderr='')
        system = self.module.LinuxBackupSystem(self.store, root=self.root, runner=run)
        services = {'nginx.service': {'active': True, 'enabled': 'enabled'},
            'php8.4-fpm.service': {'active': True, 'enabled': 'enabled'},
            'cmprovision-dnsmasq.service': {'active': False, 'enabled': 'masked'},
            'cmprovision-queue.service': {'active': True, 'enabled': 'enabled'}}
        system.pause(services)
        self.assertFalse(any('nginx.service' in call or 'php8.4-fpm.service' in call for call in calls))
        self.assertIn(['/usr/bin/systemctl', 'mask', '--runtime', 'cmprovision-queue.service'], calls)
        system.resume(services)
        self.assertTrue(any('mask' in call and 'cmprovision-dnsmasq.service' in call for call in calls))
        self.assertFalse(any('unmask' in call and 'cmprovision-dnsmasq.service' in call for call in calls))

    def test_reboot_reestablishes_restore_masks_before_recovery_is_scheduled(self):
        from backup_worker import boot_recovery
        calls, masked = [], set()
        def run(argv, **options):
            calls.append(argv)
            if 'mask' in argv: masked.add(argv[-1])
            if 'systemd-run' in argv[0]:
                self.assertEqual({'nginx.service', 'cmprovision-dnsmasq.service'}, masked)
            return subprocess.CompletedProcess(argv, 0, stdout='', stderr='')
        system = self.module.LinuxBackupSystem(self.store, root=self.root, runner=run)
        job, _ = self.store.begin('d'*64, 'download', {'images': False, 'packages': False}, action='restore')
        services = {name: {'active': True, 'enabled': 'enabled'} for name in ('nginx.service', 'cmprovision-dnsmasq.service')}
        self.store.mark_pending(job['id'], services)
        self.store.pending_file.unlink() # /run disappeared at reboot; durable state remains.
        boot_recovery(self.store, system)
        self.assertTrue(self.store.pending_file.exists())
        self.assertTrue(any('systemd-run' in argv[0] for argv in calls))
        system.resume(services)
        self.assertTrue(all(['/usr/bin/systemctl', 'unmask', '--runtime', name] in calls for name in services))

    def test_migration_rebinds_only_known_job_owners_and_expiry_removes_plaintext(self):
        system = self.module.LinuxBackupSystem(self.store, root=self.root)
        job, _ = self.store.begin('e'*64, 'download', {'images': False, 'packages': False}, action='restore')
        directory = self.store.job_dir(job['id'])
        (directory/'plaintext').write_text('old station secret')
        unknown = self.store.private/'jobs'/('0'*32); unknown.mkdir(mode=0o700)
        self.store._atomic(unknown/'owner.json', {'schema': 1, 'id': '0'*32, 'station_id': '0'*32, 'created_at': 0}, 0o600)
        recovery = self.root/'var/backups/cmprovision-full-restore'/job['id']
        recovery.mkdir(parents=True); (recovery/'before.cmpbackup').write_bytes(b'encrypted recovery')
        self.store.update(job['id'], state='succeeded')
        self.store.rotate_station_identity()
        queued, _ = self.store.begin('f'*64, 'download', {'images': False, 'packages': False}, action='restore')
        self.store.clock = lambda: job['created_at']+7200
        system.sweep()
        self.assertTrue(directory.exists(), 'housekeeping defers while another restore is queued')
        self.store.update(queued['id'], state='failed')
        system.sweep()
        self.assertFalse(directory.exists())
        self.assertTrue((recovery/'before.cmpbackup').exists())
        self.assertTrue(unknown.exists())

    def test_mutation_lock_exists_readable_but_not_writable_by_web_and_is_first(self):
        system = self.module.LinuxBackupSystem(self.store, root=self.root)
        lock = self.store.runtime/'mutations.lock'
        self.assertEqual(0o644, lock.stat().st_mode & 0o777)
        network = self.root/'run/cmprovision-network'
        network.mkdir(parents=True)
        (network/'provisioning.lock').touch(); (network/'provisioning.lock').chmod(0o644)
        with system.admission_lock():
            import fcntl
            with lock.open('r') as stream, self.assertRaises(BlockingIOError): fcntl.flock(stream, fcntl.LOCK_SH | fcntl.LOCK_NB)

    def test_collection_requires_own_package_and_active_boot_files(self):
        from update_utility import REQUIRED
        for name, data in {'var/lib/cmprovision/.env': 'APP_KEY=fixture', 'var/lib/cmprovision/etc/dnsmasq.conf': 'fixture',
                'etc/passwd': 'root:x:0:0::/root:/bin/bash\n', 'etc/shadow': 'root:!:1:0:99999:7:::\n', 'etc/group': 'root:x:0:\n',
                'etc/os-release': 'ID=debian\nVERSION_ID=13\n'}.items():
            path = self.root/name; path.parent.mkdir(parents=True, exist_ok=True); path.write_text(data)
        boot = self.root/'var/lib/cmprovision/scriptexecute64'
        for name in REQUIRED:
            path = boot/name; path.parent.mkdir(parents=True, exist_ok=True); path.write_bytes(b'boot fixture')
        (self.root/'var/lib/cmprovision/etc/boot').symlink_to('../scriptexecute64')
        calls = []
        def run(argv, **options):
            calls.append(argv)
            text, code = '', 0
            if 'dpkg-query' in argv[0]:
                text, code = ('1024', 0) if any('Installed-Size' in item for item in argv) else (('installed\t2.28.0', 0) if argv[-1] == 'cmprovision4' else ('', 1))
            elif 'dpkg-repack' in argv[0]: (Path(options['cwd'])/'cmprovision4_2.28.0_all.deb').write_bytes(b'package fixture')
            elif 'dpkg-deb' in argv[0]: text = 'Package: cmprovision4\nVersion: 2.28.0\nArchitecture: all\n'
            elif argv[0].endswith('/dpkg'): text = 'arm64'
            elif 'updates:inspect' in argv: text = json.dumps({'utility_selector': 'bundled-modern', 'source_commit': 'd918911'})
            elif 'is-enabled' in argv: text = 'enabled'
            elif 'is-active' in argv: text = 'active'
            return subprocess.CompletedProcess(argv, code, stdout=text, stderr='')
        system = self.module.LinuxBackupSystem(self.store, root=self.root, runner=run)
        self.store.configure_password('a sufficiently long master password')
        job, _ = self.store.begin('a'*64, 'download', {'images': False, 'packages': False})
        self.store.mark_pending(job['id'], {'cmprovision-dnsmasq.service': {'active': False, 'enabled': 'masked'}})
        def snapshot(directory):
            path = directory/'database.sqlite'; path.write_bytes(b'snapshot fixture'); return path
        system.snapshot_database = snapshot
        system.payload_references = lambda path: {'schema': 1, 'references': []}
        directory = self.store.job_dir(job['id'])
        entries, metadata = system.collect(job, directory)
        names = {entry.name for entry in entries}
        self.assertIn('software/cmprovision4_2.28.0_all.deb', names)
        self.assertIn('utility-os/bundled-modern/usb/boot.img', names)
        self.assertIn('application/database.sqlite', names)
        self.assertEqual('d918911', metadata['source_commit'])
        self.assertNotIn('master_password', next(entry.data.decode() for entry in entries if entry.name == 'system/backup-config.json'))
        (boot/'usb/boot.img').unlink()
        retry = directory/'retry'; retry.mkdir()
        with self.assertRaises(UpdateError): system.collect(job, retry)

    def test_active_updater_lock_defers_backup_instead_of_reading_prunable_payloads(self):
        import fcntl
        system = self.module.LinuxBackupSystem(self.store, root=self.root)
        network = self.root/'run/cmprovision-network'; network.mkdir(parents=True)
        (network/'provisioning.lock').touch(); (network/'provisioning.lock').chmod(0o644)
        private = self.root/'var/lib/cmprovision-updates/private'; private.mkdir(parents=True, mode=0o700)
        lock = private/'worker.lock'; lock.touch(); lock.chmod(0o600)
        with lock.open('r') as active:
            fcntl.flock(active, fcntl.LOCK_EX)
            with self.assertRaises(UpdateError):
                with system.admission_lock(): self.fail('must defer while an updater can prune source assets')

    def test_repacking_requires_space_before_creating_an_extra_package(self):
        from unittest.mock import patch
        calls = []
        def run(argv, **options):
            calls.append(argv)
            text = '1024' if any('Installed-Size' in item for item in argv) else ''
            return subprocess.CompletedProcess(argv, 0, stdout=text, stderr='')
        system = self.module.LinuxBackupSystem(self.store, root=self.root, runner=run)
        with patch('backup_system.shutil.disk_usage', return_value=shutil._ntuple_diskusage(10**9, 10**9-268435456, 268435456)):
            with self.assertRaises(UpdateError): system._package('cmprovision4', '2.29.0~dev1', self.root, [])
        self.assertFalse(any('dpkg-repack' in argv[0] for argv in calls))

    def test_package_without_optional_installed_size_uses_only_its_registered_files(self):
        from unittest.mock import patch
        package_root = self.root/'usr/lib/fpms-lite'; package_root.mkdir(parents=True)
        (package_root/'panel.py').write_bytes(b'panel fixture')
        (package_root/'shared.py').symlink_to('panel.py')
        calls = []
        def run(argv, **options):
            calls.append(argv)
            text = ''
            if '--listfiles' in argv: text = '/usr\n/usr/lib\n/usr/lib/fpms-lite\n/usr/lib/fpms-lite/panel.py\n/usr/lib/fpms-lite/shared.py\n'
            elif argv[0].endswith('/dpkg-repack'): (Path(options['cwd'])/'fpms-lite_2.29.0~dev1_all.deb').write_bytes(b'package fixture')
            elif argv[0].endswith('/dpkg-deb'): text = 'Package: fpms-lite\nVersion: 2.29.0~dev1\nArchitecture: all\n'
            return subprocess.CompletedProcess(argv, 0, stdout=text, stderr='')
        system = self.module.LinuxBackupSystem(self.store, root=self.root, runner=run)
        entry, evidence = system._package('fpms-lite', '2.29.0~dev1', self.root, [])
        self.assertEqual('local-snapshot', evidence['provenance'])
        self.assertEqual('software/fpms-lite_2.29.0~dev1_all.deb', entry.name)
        self.assertTrue(any('--listfiles' in argv for argv in calls))
        self.assertTrue(any(argv[0].endswith('/dpkg-repack') for argv in calls))
        retry = self.root/'retry'; retry.mkdir()
        with patch('backup_system.shutil.disk_usage', return_value=shutil._ntuple_diskusage(10**9,10**9-268435456,268435456)):
            with self.assertRaises(UpdateError): system._package('fpms-lite', '2.29.0~dev1', retry, [])


if __name__ == '__main__': unittest.main()
