import importlib
import json
import os
from pathlib import Path
import tempfile
import unittest

from support import ROOT
from backup_archive import Entry, create, inspect_archive
from update_manifest import UpdateError, canonical_bytes


class RestoreTest(unittest.TestCase):
    def test_rescue_configuration_is_network_data_not_web_or_station_role(self):
        from backup_restore import file_group
        self.assertEqual('network', file_group('etc/default/cmprovision-rescue-wifi.json'))

    def test_restore_requires_local_consent_for_serving_time(self):
        from backup_restore import file_group
        name = 'etc/cmprovision/stand-ntp.json'
        self.assertEqual('role', file_group(name))
        value = {'version': 1, 'station': 'c'*32, 'role': 'secondary'}
        with inspect_archive(self.archive([Entry('system/'+name, data=canonical_bytes(value))]),
                             'a sufficiently long password', self.root) as archive:
            for mode, groups in [('migrate', ['role']), ('same-station', ['time'])]:
                self.assertNotIn(name, self.module.plan_restore(archive, self.context, mode=mode, groups=groups)['system'])
            self.assertIn(name, self.module.plan_restore(archive, self.context, mode='same-station', groups=['role'])['system'])

    def setUp(self):
        self.module = importlib.import_module('backup_restore')
        self.temp = tempfile.TemporaryDirectory(); self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.metadata = {'station_id': 'a'*32, 'version': '2.28.0', 'source_commit': 'd918911',
            'os': {'id': 'raspbian', 'version': '13', 'architecture': 'arm64'}, 'options': {'images': False, 'packages': False},
            'software': [{'package': 'cmprovision4', 'version': '2.28.0', 'archive': 'software/cmprovision4_2.28.0_all.deb', 'provenance': 'local-snapshot'},
                         {'component': 'utility-os', 'selector': 'bundled-modern', 'provenance': 'local-snapshot', 'covered_by': 'cmprovision4'}],
            'utility_selector': 'bundled-modern', 'absent': []}
        self.context = {'cmprovision': '2.28.0', 'fpms_version': None, 'os': self.metadata['os'], 'verified_packages': {'cmprovision4': True},
            'utility_selector': 'bundled-modern', 'utility_os_version': '2026.10',
            'accounts': [{'name': 'root', 'uid': 0, 'gid': 0}], 'groups': {'root': 0, 'sudo': 27},
            'interfaces': {'eth0': '00:11:22:33:44:55', 'wlan0':'02:00:00:00:00:01', 'wlan1':'02:00:00:00:00:02'}}
        self.mapping = {'eth0':'eth0', '12:00:00:00:00:01':'wlan0', '12:00:00:00:00:02':'wlan1'}
        self.account = {'name': 'operator', 'uid': 1000, 'gid': 1000, 'primary_group': 'operator', 'groups': ['sudo'],
            'home': '/home/operator', 'shell': '/bin/bash', 'gecos': 'Operator', 'password_hash': '$y$fixture',
            'aging': ['20000', '0', '99999', '7', '', '', ''], 'authorized_keys': ''}
        self.time_settings = {'timezone': 'UTC', 'enabled': 'enabled', 'active': 'active'}

    def archive(self, extra_entries=()):
        entries = [Entry('application/.env', data=b'APP_KEY=fixture'), Entry('application/database.sqlite', data=b'database fixture'),
            Entry('application/etc/dnsmasq.conf', data=b'fixture'), Entry('software/cmprovision4_2.28.0_all.deb', data=b'package fixture'),
            Entry('system/accounts.json', data=canonical_bytes([self.account])),
            Entry('system/backup-config.json', data=canonical_bytes({'schema': 1, 'profiles': {}, 'schedule': {'enabled': False,
                'frequency': 'daily', 'time': '03:00', 'weekday': 0, 'profile': None, 'keep': 7, 'images': False, 'packages': False}})),
            Entry('system/service-state.json', data=b'{}'), Entry('system/time.json', data=canonical_bytes(self.time_settings)),
            Entry('system/payloads.json', data=b'{"schema":1,"references":[]}'),
            Entry('system/etc/hostname', data=b'source-station'), Entry('system/etc/ssh/sshd_config', data=b'PasswordAuthentication yes'),
            Entry('system/etc/default/cmprovision-stand-interface', data=b'eth0'),
            Entry('system/etc/default/cmprovision-rescue-wifi.json', data=canonical_bytes(dict(__import__('rescue_wifi_policy').DEFAULTS,
                password='secret-rescue-fixture', enabled=True, ssid='Source rescue', subnet='192.168.240.0/24',
                ap_mac='12:00:00:00:00:01', client_mac='12:00:00:00:00:02'))),
            Entry('system/etc/NetworkManager/system-connections/cmprovision-rescue.nmconnection',
                data=b'[connection]\nid=cmprovision-rescue\n[wifi]\nmac-address=12:00:00:00:00:01\n'),
            Entry('system/etc/NetworkManager/system-connections/stand.nmconnection',
                data=b'[connection]\ninterface-name=eth0\n[ethernet]\nmac-address=AA:BB:CC:DD:EE:FF\n')]
        path = self.root/'copy.cmpbackup'
        create([*entries, *extra_entries], path, 'a sufficiently long password', self.metadata)
        return path

    def test_migration_preserves_destination_network_ssh_accounts_host_and_role_by_default(self):
        with inspect_archive(self.archive(), 'a sufficiently long password', self.root) as archive:
            plan = self.module.plan_restore(archive, self.context)
        self.assertEqual([], plan['accounts'])
        self.assertFalse(any(path.startswith(('etc/ssh/', 'etc/NetworkManager/')) or path in ('etc/hostname', 'etc/default/cmprovision-stand-interface') for path in plan['system']))
        self.assertEqual([], plan['install'])
        self.assertFalse(plan['restore_role'])
        self.assertNotIn('$y$fixture', json.dumps(plan['preview']))

    def test_encrypted_ap_credentials_require_explicit_network_restore_and_stay_out_of_preview(self):
        path = self.archive()
        self.assertNotIn(b'secret-rescue-fixture', path.read_bytes())
        with inspect_archive(path, 'a sufficiently long password', self.root) as archive:
            default = self.module.plan_restore(archive, self.context)
            explicit = self.module.plan_restore(archive, self.context, groups=['network'], interfaces=self.mapping)
        config = 'etc/default/cmprovision-rescue-wifi.json'
        profile = 'etc/NetworkManager/system-connections/cmprovision-rescue.nmconnection'
        self.assertNotIn(config, default['system'])
        self.assertNotIn(profile, default['system'])
        self.assertIn(config, explicit['system'])
        self.assertIn(profile, explicit['system'])
        self.assertNotIn('secret-rescue-fixture', json.dumps(explicit['preview']))
        restored = json.loads(explicit['rewritten'][config])
        self.assertEqual('02:00:00:00:00:01', restored['ap_mac'])
        self.assertEqual('02:00:00:00:00:02', restored['client_mac'])
        self.assertEqual('secret-rescue-fixture', restored['password'])
        self.assertIn(b'mac-address=02:00:00:00:00:01', explicit['rewritten'][profile])

    def test_network_restore_needs_explicit_mapping_for_source_mac_binding(self):
        with inspect_archive(self.archive(), 'a sufficiently long password', self.root) as archive:
            with self.assertRaises(UpdateError): self.module.plan_restore(archive, self.context, groups=['network'])
            plan = self.module.plan_restore(archive, self.context, groups=['network'], interfaces=self.mapping)
            profile = plan['rewritten']['etc/NetworkManager/system-connections/stand.nmconnection']
            self.assertIn(b'mac-address=00:11:22:33:44:55', profile)

    def test_clean_station_restores_a_saved_vlan_before_its_interface_exists(self):
        name = 'etc/NetworkManager/system-connections/management.nmconnection'
        keyfile = (b'[connection]\nid=management\ntype=vlan\ninterface-name=cv9c32a815\n'
                   b'[vlan]\nid=15\nparent=eth0\n[ipv4]\nmethod=manual\naddress1=198.18.15.2/24\n')
        source = self.archive([Entry('system/'+name, data=keyfile)])
        self.context['interfaces'] = {'eth0':'aa:bb:cc:dd:ee:ff', 'wlan0':'12:00:00:00:00:01', 'wlan1':'12:00:00:00:00:02'}
        self.context['vlan_parents'] = {'eth0': self.context['interfaces']['eth0']}
        with inspect_archive(source, 'a sufficiently long password', self.root) as archive:
            for preview in (True, False):
                plan = self.module.plan_restore(archive, self.context, mode='same-station', groups=['network'], preview=preview)
                self.assertEqual(keyfile, plan['rewritten'][name])
            self.assertNotIn('cv9c32a815', self.context['interfaces'])
            self.assertNotIn(name, self.module.plan_restore(archive, self.context)['system'])
            with self.assertRaises(UpdateError):
                self.module.plan_restore(archive, self.context, mode='migrate', groups=['network'])

    def test_missing_hardware_or_invalid_vlan_is_rejected_before_restore(self):
        name = 'system/etc/NetworkManager/system-connections/management.nmconnection'
        self.context['interfaces'] = {'eth0':'aa:bb:cc:dd:ee:ff', 'wlan0':'12:00:00:00:00:01', 'wlan1':'12:00:00:00:00:02'}
        self.context['interfaces']['lo'] = '00:00:00:00:00:00'
        self.context['vlan_parents'] = {'eth0': self.context['interfaces']['eth0']}
        for kind, vlan in [('ethernet', 'parent=eth0\nid=15'), ('vlan', 'parent=absent0\nid=15'),
                           ('vlan', 'parent=lo\nid=15'),
                           ('vlan', 'parent=eth0\nid=4095'), ('vlan', 'parent=eth0\nid=bad'),
                           ('vlan', 'parent=eth0\nid=15\n[ethernet]\nmac-address=12:00:00:00:00:02')]:
            with self.subTest(kind=kind, vlan=vlan):
                profile = ('[connection]\ntype='+kind+'\ninterface-name=cv9c32a815\n[vlan]\n'+vlan+'\n').encode()
                path = self.archive([Entry(name, data=profile)])
                try:
                    with inspect_archive(path, 'a sufficiently long password', self.root) as archive, self.assertRaises(UpdateError):
                        self.module.plan_restore(archive, self.context, mode='same-station', groups=['network'])
                finally:
                    path.unlink()

    def test_account_selection_rejects_emergency_or_service_uid_collision(self):
        with inspect_archive(self.archive(), 'a sufficiently long password', self.root) as archive:
            self.context['accounts'].append({'name': 'service-existing', 'uid': 1000, 'gid': 1000})
            with self.assertRaises(UpdateError): self.module.plan_restore(archive, self.context, selected_accounts=['operator'])
            self.context['accounts'].pop()
            with self.assertRaises(UpdateError): self.module.plan_restore(archive, self.context, selected_accounts=['operator'], emergency='operator')
            plan = self.module.plan_restore(archive, self.context, selected_accounts=['operator'])
            self.assertEqual('operator', plan['accounts'][0]['name'])

    def test_snapshot_software_requires_explicit_root_opt_in_when_not_reusing_installed_version(self):
        self.context['cmprovision'] = '2.27.0'
        with inspect_archive(self.archive(), 'a sufficiently long password', self.root) as archive:
            with self.assertRaises(UpdateError): self.module.plan_restore(archive, self.context)
            plan = self.module.plan_restore(archive, self.context, allow_snapshot=True)
            self.assertEqual(['software/cmprovision4_2.28.0_all.deb'], plan['install'])

    def test_atomic_writer_refuses_parent_and_leaf_symlinks(self):
        destination = self.root/'destination'; destination.mkdir()
        outside = self.root/'outside'; outside.mkdir(); (outside/'value').write_bytes(b'unchanged')
        (destination/'etc').symlink_to(outside)
        with self.assertRaises(UpdateError): self.module.write_file(destination, 'etc/value', b'new', 0o600)
        (destination/'etc').unlink(); (destination/'etc').mkdir(); (destination/'etc/value').symlink_to(outside/'value')
        with self.assertRaises(UpdateError): self.module.write_file(destination, 'etc/value', b'new', 0o600)
        self.assertEqual(b'unchanged', (outside/'value').read_bytes())

    def test_unsupported_time_provider_fails_before_preview_or_freezing_the_station(self):
        from unittest.mock import Mock, patch
        from backup_restore_system import LinuxRestoreSystem
        from backup_store import BackupStore
        store = BackupStore(self.root/'state', self.root/'run', owner=os.getuid())
        system = LinuxRestoreSystem.__new__(LinuxRestoreSystem)
        system.root, system.store = self.root, store
        self.context['verified_packages']['cmprovision4'] = False
        system.restore_context = Mock(return_value=self.context)
        system.freeze_restore = Mock()
        system.platform = Mock()
        system.platform.check_time_support.side_effect = UpdateError('Incompatible time provider')
        source = self.archive()
        with patch('stand_time.managed_chrony', return_value=True):
            for apply in (False, True):
                with self.assertRaisesRegex(UpdateError, 'Incompatible time provider'):
                    self.module.Restorer(store, system).run(source, 'a sufficiently long password', apply=apply, allow_snapshot=True)
        system.freeze_restore.assert_not_called()
        self.assertIsNone(store.status()['pending'])

    def test_corrupt_archive_or_failed_recovery_snapshot_never_changes_destination(self):
        from backup_store import BackupStore
        store = BackupStore(self.root/'state', self.root/'run', owner=os.getuid())
        calls = []
        class Effects:
            def restore_context(inner, recovery=False): return self.context
            def validate_restore_payloads(inner, archive, plan): pass
            def freeze_restore(inner, job): calls.append('freeze'); store.mark_pending(job['id'], {})
            def recovery_snapshot(inner, archive, job, password): calls.append('recovery'); raise UpdateError('No recovery space.')
            def release_restore(inner, job): calls.append('release'); store.clear_pending(job['id'])
            def apply_restore(inner, archive, plan, directory): calls.append('mutate')
        path = self.archive()
        controller = self.module.Restorer(store, Effects())
        with self.assertRaises(UpdateError): controller.run(path, 'wrong password', apply=True)
        self.assertEqual([], calls)
        with self.assertRaises(UpdateError): controller.run(path, 'a sufficiently long password', apply=True)
        self.assertEqual(['freeze', 'recovery', 'release'], calls)
        self.assertIsNone(store.status()['pending'])

    def test_removing_absent_setting_and_database_sidecars_is_idempotent(self):
        from backup_store import BackupStore
        module = importlib.import_module('backup_restore_system')
        store = BackupStore(self.root/'state', self.root/'run', owner=os.getuid())
        system = module.LinuxRestoreSystem(store, root=self.root)
        system._remove('etc/missing/value')
        (self.root/'etc').mkdir(exist_ok=True)
        (self.root/'etc/value').write_bytes(b'old')
        system._remove('etc/value'); system._remove('etc/value')
        self.assertFalse((self.root/'etc/value').exists())

    def test_restore_reuses_only_verified_updater_links_and_does_not_overwrite_recovery_data(self):
        from unittest.mock import patch
        name = 'var/lib/cmprovision/public/uploads/'+'a'*40+'.gz'
        path = self.root/name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_bytes(b'old image')
        source = self.root/'archive-image'
        source.write_bytes(b'old image')
        operation = self.root/'var/lib/cmprovision-updates/private/recovery'/('a'*32)
        operation.mkdir(parents=True, mode=0o700)
        pin = operation/('pin-'+path.name)
        unrelated = self.root/'another-link'
        unrelated.hardlink_to(path)
        with patch('update_system.IMAGE_OWNER', os.getuid()), source.open('rb') as stream:
            with self.assertRaises(UpdateError):
                self.module.write_file(self.root, name, stream)
            unrelated.unlink()
            pin.hardlink_to(path)
            self.module.write_file(self.root, name, stream)
            self.assertTrue(path.samefile(pin))
        source.write_bytes(b'new image')
        with patch('update_system.IMAGE_OWNER', os.getuid()), source.open('rb') as stream:
            self.module.write_file(self.root, name, stream)
        self.assertEqual(path.read_bytes(), b'new image')
        self.assertEqual(pin.read_bytes(), b'old image')

    def test_application_restore_replaces_storage_and_checks_sqlite_as_www_data(self):
        import sqlite3
        import subprocess
        from backup_store import BackupStore
        module = importlib.import_module('backup_restore_system')
        store = BackupStore(self.root/'state', self.root/'run', owner=os.getuid())
        calls = []
        def run(argv, **options):
            calls.append(argv)
            return subprocess.CompletedProcess(argv, 0, stdout='ok', stderr='')
        system = module.LinuxRestoreSystem(store, root=self.root, runner=run)
        stage = self.root/'stage'; source = stage/'application'
        (source/'storage/app').mkdir(parents=True); (source/'storage/app/restored').write_bytes(b'new')
        (source/'etc').mkdir(); (source/'etc/dnsmasq.conf').write_bytes(b'fixture'); (source/'.env').write_bytes(b'key')
        database = sqlite3.connect(':memory:'); database.execute('CREATE TABLE settings(key TEXT)')
        (source/'database.sqlite').write_bytes(database.serialize()); database.close()
        old = self.root/'var/lib/cmprovision/storage/app'; old.mkdir(parents=True); (old/'old-secret').write_bytes(b'old')
        (self.root/'var/lib/cmprovision/database').mkdir(); (self.root/'var/lib/cmprovision/database/database.sqlite-wal').write_bytes(b'old')
        system._application(stage, None)
        self.assertFalse((old/'old-secret').exists())
        self.assertEqual(b'new', (old/'restored').read_bytes())
        public = old/'public'
        self.assertTrue(public.is_dir(), 'The package-owned runtime directory must survive empty archives')
        self.assertEqual((33, 33, 0o755), (public.stat().st_uid, public.stat().st_gid, public.stat().st_mode & 0o777))
        self.assertTrue(any(argv[:4] == ['/usr/sbin/runuser', '-u', 'www-data', '--'] and '/usr/bin/sqlite3' in argv for argv in calls))

    def test_recovery_can_inspect_without_bootstrapping_a_broken_application(self):
        import subprocess
        from unittest.mock import patch
        from backup_store import BackupStore
        module = importlib.import_module('backup_restore_system')
        store = BackupStore(self.root/'state', self.root/'run', owner=os.getuid())
        (self.root/'etc').mkdir(); (self.root/'etc/os-release').write_text('ID=debian\nVERSION_ID="13"\n')
        (self.root/'etc/passwd').write_text('root:x:0:0:root:/root:/bin/bash\n'); (self.root/'etc/group').write_text('root:x:0:\n')
        def run(argv, **options):
            text = '[]' if 'link' in argv else '8.4.27' if argv[0].endswith('/php') else 'amd64' if '--print-architecture' in argv else 'installed\t2.29.0~dev1'
            return subprocess.CompletedProcess(argv, 0, stdout=text, stderr='')
        system = module.LinuxRestoreSystem(store, root=self.root, runner=run)
        with patch.object(system, 'context', side_effect=UpdateError('Application cannot boot.')):
            with self.assertRaises(UpdateError): system.restore_context()
            context = system.restore_context(recovery=True)
        self.assertEqual('0', context['cmprovision'])
        self.assertEqual('13', context['os']['version'])
        self.assertIsNone(context['utility_selector'])

    def test_saved_schedule_runtime_boundary_does_not_break_repeated_backup_restore(self):
        from backup_store import BackupStore
        store = BackupStore(self.root/'state', self.root/'run', owner=os.getuid(), clock=lambda: 100)
        store.save_schedule({'enabled': False, 'frequency': 'daily', 'time': '03:00', 'weekday': 0,
            'profile': None, 'keep': 7, 'images': False, 'packages': False})
        restored = self.module.restore_backup_configuration(store.export_configuration(), now=200)
        self.assertFalse(restored['schedule']['enabled'])
        self.assertEqual(200, restored['schedule']['not_before'])

    def test_absent_source_ntp_provider_preserves_destination_ntp_configuration(self):
        self.time_settings = {'timezone': 'UTC', 'enabled': 'not-found', 'active': 'inactive'}
        self.metadata['absent'] = ['etc/systemd/timesyncd.conf']
        with inspect_archive(self.archive(), 'a sufficiently long password', self.root) as archive:
            plan = self.module.plan_restore(archive, self.context)
        self.assertFalse(plan['time']['restore_ntp'])
        self.assertNotIn('etc/systemd/timesyncd.conf', plan['remove'])

    def test_matching_snapshot_database_is_in_place_before_package_configuration(self):
        import subprocess
        from backup_store import BackupStore
        module = importlib.import_module('backup_restore_system')
        store = BackupStore(self.root/'state', self.root/'run', owner=os.getuid())
        job, _ = store.begin('c'*64, 'download', {'images': False, 'packages': False}, action='restore')
        store.mark_pending(job['id'], {'nginx.service': {'active': True, 'enabled': 'enabled'}})
        calls = []
        def runner(argv, **options):
            calls.append('configure' if '--fix-broken' in argv else 'unpack' if '--unpack' in argv else 'command')
            return subprocess.CompletedProcess(argv, 0, stdout='', stderr='')
        class Effects(module.LinuxRestoreSystem):
            def stage_restore(inner, archive, plan, directory): return self.root
            def package_plan(inner, paths, archive): return [{'package': 'cmprovision4', 'version': '2.28.0'}]
            def _application(inner, stage, archive): calls.append('database')
            def restore_accounts(inner, rows): pass
            def www(inner, *args): return {'ok': True}
            def _restore_utility(inner, archive, plan, stage): pass
        system = Effects(store, root=self.root, runner=runner)
        self.context['cmprovision'] = '2.27.0'
        with inspect_archive(self.archive(), 'a sufficiently long password', self.root) as archive:
            plan = self.module.plan_restore(archive, self.context, groups=[], allow_snapshot=True)
            system.apply_restore(archive, plan, self.root)
        self.assertLess(calls.index('unpack'), calls.index('database'))
        self.assertLess(calls.index('database'), calls.index('configure'))

    def apply_staged_settings(self, stage, names):
        import subprocess
        from types import SimpleNamespace
        from backup_store import BackupStore
        from backup_restore_system import LinuxRestoreSystem
        store = BackupStore(self.root/'state', self.root/'run', owner=os.getuid())
        job, _ = store.begin('e'*64, 'download', {'images': False, 'packages': False}, action='restore')
        store.mark_pending(job['id'], {})
        class Effects(LinuxRestoreSystem):
            def stage_restore(inner, archive, plan, directory): return stage
            def _application(inner, stage, archive): pass
            def restore_accounts(inner, rows): pass
            def www(inner, *args): return {'ok': True}
            def _restore_utility(inner, archive, plan, stage): pass
        system = Effects(store, root=self.root, runner=lambda argv, **options: subprocess.CompletedProcess(argv, 0, stdout='', stderr=''))
        plan = {'install': [], 'system': names, 'remove': [], 'accounts': [], 'groups': []}
        system.apply_restore(SimpleNamespace(manifest={'options': {'images': False, 'packages': False}}), plan, stage)

    def test_wifi_profile_and_restored_certificate_set_retain_private_permissions(self):
        stage = self.root/'stage'
        directory = Path('etc/NetworkManager/certs/cmprovision/profile-test')
        names = ['etc/NetworkManager/system-connections/eap.nmconnection']
        names.extend(str(directory/name) for name in ('ca.pem', 'client.pem', 'client.key'))
        for name in names:
            path = stage/'system'/name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes(b'fixture')
        self.apply_staged_settings(stage, names)
        for folder in (directory.parent, directory):
            self.assertEqual(0o700, (self.root/folder).stat().st_mode & 0o777)
        for name in names:
            self.assertEqual(0o600, (self.root/name).stat().st_mode & 0o777)

    def test_restored_public_display_and_ntp_settings_are_readable_but_secrets_stay_private(self):
        public = ['etc/default/cmprovision-fpms.json', 'etc/default/cmprovision-wallboard.json',
                  'etc/systemd/timesyncd.conf', 'etc/systemd/timesyncd.conf.d/90-cmprovision.conf']
        private = ['etc/NetworkManager/system-connections/stand.nmconnection', 'etc/ssh/ssh_host_ed25519_key',
                   'etc/cmprovision-updates/publisher.json']
        stage = self.root/'stage'
        for name in public + private:
            path = stage/'system'/name; path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes(b'fixture'); path.chmod(0o777)
        self.apply_staged_settings(stage, public + private)
        for name in public:
            self.assertEqual(0o644, (self.root/name).stat().st_mode & 0o777, name)
        for name in private:
            self.assertEqual(0o600, (self.root/name).stat().st_mode & 0o777, name)

    def test_device_vault_restore_copies_only_ciphertext_and_drops_station_approval(self):
        import os
        import pwd
        from unittest.mock import patch
        from backup_policy import VAULT_FILE, valid_member
        from device_vault import Vault
        self.assertTrue(valid_member('system/'+VAULT_FILE))
        self.assertFalse(valid_member('system/var/lib/cmprovision-device-vault/station-binding'))
        stage = self.root/'stage'
        src = Vault((stage/'system'/VAULT_FILE).parent)
        src.initialize('backup integration test passphrase')
        pid = src.save_profile(None, 'Bench', 'reader', 'fixture-device-password', True)
        src.enroll('1', '172.20.1.1', 22, 'SHA256:'+'A'*43, pid, '')
        src.lock()
        target = Vault((self.root/VAULT_FILE).parent)
        target.directory.mkdir(parents=True)
        target.binding_path.write_bytes(src.binding_path.read_bytes())
        owner = pwd.getpwuid(os.getuid())
        with patch('backup_restore_system.pwd.getpwnam', return_value=owner):
            self.apply_staged_settings(stage, [VAULT_FILE])
        self.assertFalse(target.binding_path.exists())
        self.assertEqual(target.path.read_bytes(), src.path.read_bytes())
        self.assertEqual(target.status()['state'], 'locked')
        self.addCleanup(target.lock)
        target.unlock('backup integration test passphrase')
        self.assertFalse(target.status()['targets'][0]['approved'])
        self.assertEqual(target.path.stat().st_mode & 0o777, 0o600)

    def test_full_restore_waits_for_the_inventory_reader_after_pausing_the_timer(self):
        from unittest.mock import Mock, patch
        from backup_restore_system import INVENTORY_JOB, LinuxRestoreSystem
        from backup_system import LinuxBackupSystem
        system = object.__new__(LinuxRestoreSystem)
        system.root = self.root
        unit = self.root/'usr/lib/systemd/system'/INVENTORY_JOB
        unit.parent.mkdir(parents=True)
        unit.touch()
        calls = Mock()
        system.command = calls.command
        states = {'cmprovision-switch-inventory.timer': {'enabled': 'enabled', 'active': True}}
        with patch.object(LinuxBackupSystem, 'quiesce_restore', calls.pause):
            system.quiesce_restore(states)
        self.assertEqual([call[0] for call in calls.mock_calls], ['pause', 'command'])
        calls.pause.assert_called_once_with(states)
        calls.command.assert_called_once_with(['/usr/bin/systemctl', 'stop', INVENTORY_JOB])

    def test_restore_detects_an_active_socket_with_a_masked_daemon_before_changing_services(self):
        from unittest.mock import Mock
        from backup_restore_system import LinuxRestoreSystem
        system = object.__new__(LinuxRestoreSystem)
        system.platform, system.command = Mock(), Mock()
        for mask in ('masked', 'masked-runtime'):
            with self.subTest(mask=mask):
                system.platform.service_states.return_value = {
                    'cmprovision-device-vault.socket': {'enabled': 'enabled', 'active': True},
                    'cmprovision-device-vault.service': {'enabled': mask, 'active': False},
                }
                with self.assertRaisesRegex(UpdateError, 'Stop cmprovision-device-vault.socket'):
                    system.capture_services()
        system.command.assert_not_called()

    def test_vault_socket_mask_and_inactive_service_survive_restore(self):
        from unittest.mock import Mock, patch
        from backup_restore_system import LinuxRestoreSystem, VAULT_UNITS
        from backup_system import LinuxBackupSystem
        system = object.__new__(LinuxRestoreSystem)
        system.root, system.platform = self.root, Mock()
        system.command = Mock()
        units = self.root/'usr/lib/systemd/system'
        units.mkdir(parents=True)
        for unit in VAULT_UNITS:
            (units/unit).touch()
        states = {'cmprovision-switch-inventory.timer': {'enabled': 'disabled', 'active': False},
                  VAULT_UNITS[1]: {'enabled': 'static', 'active': False},
                  VAULT_UNITS[0]: {'enabled': 'masked', 'active': False}}
        with patch.object(LinuxBackupSystem, 'resume'):
            system.resume(states)
        self.assertEqual([c.args[0] for c in system.platform.resume.call_args_list],
                         [{unit: states[unit]} for unit in VAULT_UNITS])

    def test_finish_restore_starts_socket_before_service_and_checks_only_installed_units(self):
        from contextlib import nullcontext
        from types import SimpleNamespace
        from unittest.mock import Mock, patch
        from backup_restore_system import LinuxRestoreSystem, VAULT_UNITS
        system = object.__new__(LinuxRestoreSystem)
        system.root, system.platform, system.store = self.root, Mock(), Mock()
        deferred = Mock()
        system.command = deferred.command
        deferred.attach_mock(system.platform.resume, 'resume')
        system.context = lambda: {'utility_selector': 'bundled-modern'}
        system.admission_lock = nullcontext
        states = {'cmprovision-switch-inventory.timer': {'enabled': 'enabled', 'active': True},
                  VAULT_UNITS[1]: {'enabled': 'static', 'active': True},
                  VAULT_UNITS[0]: {'enabled': 'enabled', 'active': True}}
        system.store.configuration.return_value = {'pending': {'services': states}}
        units = self.root/'usr/lib/systemd/system'
        units.mkdir(parents=True)
        with patch('backup_restore_system.json_member'), patch('backup_restore_system.restore_backup_configuration', return_value={}), patch('backup_retention.prune_restore_snapshots'):
            for present in (False, True):
                if present:
                    for unit in VAULT_UNITS: (units/unit).touch()
                system.platform.reset_mock()
                deferred.reset_mock()
                system.finish_restore(SimpleNamespace(manifest={'version':'2.30.21'}), {'mode':'same-station', 'restore_role':False}, {'id':'test'})
                calls = [next(iter(c.args[0])) for c in system.platform.resume.call_args_list if c.args[0]]
                self.assertEqual(calls, list(VAULT_UNITS) if present else [])
                self.assertEqual(system.platform.health.call_args.args[1], states if present else {})
                if present:
                    self.assertEqual(deferred.mock_calls[0].args[0],
                                     ['/usr/bin/systemctl', 'unmask', '--runtime', 'cmprovision-device-vault.service'])
                    self.assertIn('cmprovision-device-vault.socket', deferred.mock_calls[1].args[0])

    def test_remote_backup_ownership_follows_the_local_station_identity_on_restore(self):
        from contextlib import nullcontext
        from unittest.mock import Mock
        from backup_restore_system import LinuxRestoreSystem
        from backup_store import BackupStore

        for mode in ('same-station', 'migrate'):
            with self.subTest(mode=mode):
                root = self.root/mode
                root.mkdir()
                store = BackupStore(root/'store', root/'runtime', owner=os.getuid())
                station = store.configuration()['station_id']
                receipt = {'id': 'a'*32, 'station_id': station, 'namespace': 'b'*64,
                           'name': 'previous.cmpbackup', 'size': 100, 'sha256': 'c'*64}
                store.mutate(lambda state: state['remote_copies'].append(receipt))
                config = store.export_configuration()
                config['remote_copies'] = [dict(receipt, id='d'*32)]
                archive = Mock(manifest={'version': '2.30.28'})
                archive.read.return_value = canonical_bytes(config)
                job, _ = store.begin('e'*64, 'download', {'images': False, 'packages': False}, action='restore')
                store.mark_pending(job['id'], {})
                system = Mock(root=root, store=store, admission_lock=nullcontext)
                system.context.return_value = {'utility_selector': 'bundled-modern'}
                system.resume.return_value = {}
                LinuxRestoreSystem.finish_restore(system, archive, {'mode': mode, 'restore_role': False}, job)

                state = store.configuration()
                self.assertEqual([receipt] if mode == 'same-station' else [], state['remote_copies'])
                self.assertEqual(mode == 'same-station', state['station_id'] == station)

    def test_www_data_verifies_signed_managed_utility_with_restored_publisher_key(self):
        import shutil
        import subprocess
        import sys
        from update_store import UpdateStore
        from update_utility import ManagedUtility
        from updates.support import signed_utility_archive

        if os.geteuid() != 0:
            self.skipTest('the www-data validator requires root to switch users')
        self.root.chmod(0o755)
        archive, envelope, public = signed_utility_archive(self.root)
        # minisign accepts an operator's own comment and trailing blank lines.
        public.write_bytes(b'Local station publisher\r\n'+public.read_bytes().splitlines()[1]+b'\r\n\r\n')
        managed = self.root/'managed'
        updates = UpdateStore(self.root/'updates', self.root/'updates-run')
        selector = ManagedUtility(updates, managed, public).prepare(envelope, archive)

        name = 'etc/cmprovision-updates/publisher.pub'
        stage = self.root/'stage'
        archived_key = stage/'system'/name
        archived_key.parent.mkdir(parents=True)
        shutil.copyfile(public, archived_key)
        key = self.root/name
        key.parent.mkdir(parents=True)  # This directory is installed by the package.
        old_umask = os.umask(0o077)  # cmprovision-full-restore protects its staging files.
        try:
            self.apply_staged_settings(stage, [name])
        finally:
            os.umask(old_umask)

        self.assertEqual('2026.11.1', ManagedUtility(root=managed, key=key).validate(selector)['version'])
        tools = self.root/'lib'
        tools.mkdir()
        for module in ('update_utility.py', 'update_manifest.py'):
            shutil.copyfile(ROOT/'tools'/module, tools/module)
        check = subprocess.run(['/usr/sbin/runuser', '-u', 'www-data', '--', sys.executable, '-I', '-B', '-c',
            'import sys; sys.path.insert(0, sys.argv[1]); from update_utility import ManagedUtility; '
            'print(ManagedUtility(root=sys.argv[2], key=sys.argv[3]).validate(sys.argv[4])["version"])',
            str(tools), str(managed), str(key), selector], capture_output=True, text=True)
        self.assertEqual(0, check.returncode, check.stderr)
        self.assertEqual('2026.11.1', check.stdout.strip())
        self.assertEqual((0, 0, 0o644), (key.stat().st_uid, key.stat().st_gid, key.stat().st_mode & 0o777))

    def test_restore_keeps_a_private_key_misfiled_as_publisher_pub_private(self):
        from updates.support import keypair
        _, private = keypair(self.root/'signing')
        name = 'etc/cmprovision-updates/publisher.pub'
        stage = self.root/'stage'
        archived_key = stage/'system'/name
        archived_key.parent.mkdir(parents=True)
        archived_key.write_bytes(private.read_bytes())
        self.apply_staged_settings(stage, [name])
        self.assertEqual(private.read_bytes(), (self.root/name).read_bytes())
        self.assertEqual(0o600, (self.root/name).stat().st_mode & 0o777)

    def test_recovery_repairs_only_its_interrupted_station_packages(self):
        import subprocess
        from types import SimpleNamespace
        from backup_store import BackupStore
        module = importlib.import_module('backup_restore_system')
        store = BackupStore(self.root/'state', self.root/'run', owner=os.getuid())
        broken = ['cmprovision4']
        def runner(argv, **options):
            if '--audit' in argv: text = 'An interrupted package exists.'
            elif argv[0].endswith('/dpkg-deb'): text = 'Package: cmprovision4\nVersion: 2.28.0\nArchitecture: all'
            elif argv[0].endswith('/dpkg-query'): text = '\n'.join(name+'\tiU ' for name in broken)
            else: text = 'Inst cmprovision4 (2.28.0 local [all])'
            return subprocess.CompletedProcess(argv, 0, stdout=text, stderr='')
        system = module.LinuxRestoreSystem(store, root=self.root, runner=runner); system.recovering = True
        result = system.package_plan([self.root/'fixture.deb'], SimpleNamespace(manifest={'version': '2.28.0'}))
        self.assertEqual([{'package': 'cmprovision4', 'version': '2.28.0'}], result)
        broken.append('unrelated-package')
        with self.assertRaises(UpdateError): system.package_plan([self.root/'fixture.deb'], SimpleNamespace(manifest={'version': '2.28.0'}))

    def test_cli_group_selection_remains_explicit_during_emergency_recovery(self):
        self.assertEqual(['time', 'web'], self.module.selected_groups('time,web', recovery=True))
        self.assertIn('role', self.module.selected_groups(None, recovery=True))
        self.assertNotIn('role', self.module.selected_groups(None, recovery=False))

    def test_same_version_recovery_reinstalls_damaged_software(self):
        self.context.update(recovering=True, verified_packages={'cmprovision4': False})
        with inspect_archive(self.archive(), 'a sufficiently long password', self.root) as archive:
            plan = self.module.plan_restore(archive, self.context, allow_snapshot=True)
        self.assertIn('software/cmprovision4_2.28.0_all.deb', plan['install'])

    def test_preview_can_disclose_snapshot_software_without_authorizing_its_execution(self):
        from backup_store import BackupStore
        store = BackupStore(self.root/'state', self.root/'run', owner=os.getuid())
        self.context.update(recovering=True, verified_packages={})
        class Effects:
            def restore_context(inner, recovery=False): return self.context
            def validate_restore_payloads(inner, archive, plan): pass
        preview = self.module.Restorer(store, Effects()).run(self.archive(), 'a sufficiently long password')
        self.assertEqual(['software/cmprovision4_2.28.0_all.deb'], preview['install'])
        self.assertFalse(preview['snapshot_software_opt_in'])
        self.assertTrue(preview['requires_snapshot_software_opt_in'])
        self.assertIsNone(store.configuration()['pending'])

    def test_old_32_bit_backup_uses_installed_bundle_without_copying_the_retired_files(self):
        from types import SimpleNamespace
        from unittest.mock import Mock
        from backup_store import BackupStore
        from backup_restore_system import LinuxRestoreSystem
        system = LinuxRestoreSystem(BackupStore(self.root/'state', self.root/'run', owner=os.getuid()), root=self.root)
        system.platform.activate_utility = Mock()
        archive = SimpleNamespace(manifest={'utility_selector': 'legacy', 'software': [{'component': 'utility-os'}]})
        system._restore_utility(archive, {'evidence': {}}, self.root/'stage')
        system.platform.activate_utility.assert_called_once_with('bundled-modern')
        self.assertFalse((system.app/'scriptexecute').exists())

    def test_utility_replacement_is_exact_for_unsigned_managed_and_bundled_recovery(self):
        import hashlib
        from types import SimpleNamespace
        from unittest.mock import Mock
        from backup_store import BackupStore
        from backup_restore_system import LinuxRestoreSystem
        from update_utility import REQUIRED, verify_tree
        store = BackupStore(self.root/'state', self.root/'run', owner=os.getuid())
        system = LinuxRestoreSystem(store, root=self.root)
        system.context = lambda: {'utility_selector': 'bundled-modern'}
        system.platform.activate_utility = Mock()
        target = system.app/'scriptexecute64'; target.mkdir(parents=True)
        (target/'obsolete.dtb').write_bytes(b'old')
        for selector, label in (('managed:2026.11.1', 'managed-2026.11.1'), ('bundled-modern', 'bundled-modern')):
            stage = self.root/label; base = stage/'utility-os'/label; base.mkdir(parents=True)
            lines = ['version=2026.11.1', 'bits=64', 'kernel=6.18.50']
            for name in sorted(REQUIRED):
                path = base/name; path.parent.mkdir(exist_ok=True, parents=True); path.write_bytes(label.encode()); path.chmod(0o600)
                lines.append('file='+hashlib.sha256(path.read_bytes()).hexdigest()+' '+str(path.stat().st_size)+' '+name)
            (base/'MANIFEST').write_text('\n'.join(lines)+'\n'); (base/'MANIFEST').chmod(0o600)
            if selector.startswith('managed:'): (base/'receipt.json').write_text('{}')
            archive = SimpleNamespace(manifest={'utility_selector': selector, 'software': [{'component': 'utility-os'}]})
            system._restore_utility(archive, {'evidence': {}}, stage)
            verify_tree(target, owner=os.getuid())
            self.assertFalse((target/'obsolete.dtb').exists())
            self.assertEqual(label.encode(), (target/'kernel8.img').read_bytes())
            system.platform.activate_utility.assert_called_with('bundled-modern')


if __name__ == '__main__': unittest.main()
