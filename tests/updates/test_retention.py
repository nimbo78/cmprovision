import json
import os
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

from update_broker import Broker
from update_store import RECOVERY_TTL, UpdateStore
from update_retention import prune


class RetentionTest(unittest.TestCase):
    def point(self, root, clock=lambda: 1000):
        store = UpdateStore(root/'updates', root/'run', owner=os.getuid(), clock=clock)
        job, _ = store.begin({'action': 'check', 'nonce': 'a'*64, 'components': ['application']})
        directory = store.private/'recovery'/job['id']
        store._directory(directory, 0o700)
        (directory/'evidence').write_bytes(b'owned recovery')
        os.utime(directory, (clock(), clock()))
        store.update(job['id'], state='succeeded', backup={'directory': str(directory)})
        return store, job, directory

    def utility_point(self, store, version):
        job, _ = store.begin({'action': 'activate', 'nonce': f"{version:064x}", 'selector': 'bundled-modern'})
        runner = store.private/'runners'/job['id']
        store._directory(runner, 0o700)
        os.utime(runner, (store.clock(), store.clock()))
        store.update(job['id'], state='succeeded', component='utility-os',
                     previous={'utility_selector': f'managed:2026.10.{version}'})
        return runner

    def test_expired_image_pin_is_retired_but_not_unlinked_during_a_usb_batch(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            store, job, snapshot = self.point(root)
            live = root/'demo.img.gz'
            live.write_bytes(b'payload')
            (snapshot/'pin-demo.img.gz').hardlink_to(live)
            os.utime(snapshot, (1000, 1000))
            approved = live.stat().st_ctime_ns
            with patch('update_system.LinuxSystem.admission_lock'), patch('update_system.LinuxSystem.admission') as inspect:
                for usb in (True, None, False):
                    inspect.return_value = {'usb_prep': usb}
                    prune(store, managed=None, now=1000+RECOVERY_TTL)
                    self.assertEqual([], store.snapshot()['recoveries'])
                    self.assertEqual(usb is not False, snapshot.exists())
                    if usb is not False: self.assertEqual(approved, live.stat().st_ctime_ns)
            self.assertEqual(1, live.stat().st_nlink)

    def test_component_replacement_and_application_preparation_keep_the_other_point(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            store, job, snapshot = self.point(root)
            first = self.utility_point(store, 1)
            second = self.utility_point(store, 2)
            self.assertEqual([second.name, job['id']], [row['id'] for row in store.snapshot()['recoveries']])
            prune(store, managed=None)
            self.assertFalse(first.exists())
            self.assertTrue(second.exists())
            self.assertTrue(snapshot.exists())
            prune(store, managed=None, before_snapshot=True)
            self.assertFalse(snapshot.exists())
            self.assertTrue(second.exists())
            self.assertEqual([second.name], [row['id'] for row in store.snapshot()['recoveries']])

    def test_idle_status_expires_points_independently_and_keeps_referenced_releases(self):
        with tempfile.TemporaryDirectory() as temp:
            root, now = Path(temp), 10000
            store, _, snapshot = self.point(root, lambda: now)
            now += 60
            runner = self.utility_point(store, 1)
            managed = root/'managed'
            release = managed/'releases/2026.10.1'
            release.mkdir(parents=True)
            os.utime(release, (1, 1))
            prune(store, managed, active_selector='bundled-modern')
            broker = Broker(store)
            with patch('update_retention.prune_idle') as cleanup:
                self.assertEqual(2, len(broker.request({'action': 'status'})['recoveries']))
                cleanup.assert_not_called()
            now += RECOVERY_TTL - 60
            self.assertEqual([runner.name], [row['id'] for row in broker.request({'action': 'status'})['recoveries']])
            self.assertFalse(snapshot.exists())
            self.assertTrue(runner.exists())
            with patch('update_utility.ManagedUtility.validate') as validate:
                prune(store, managed, active_selector='bundled-modern')
                validate.assert_not_called()
                self.assertTrue(release.exists())
                now += 60
                prune(store, managed, active_selector='bundled-modern')
                validate.assert_called_once_with('managed:2026.10.1')
            self.assertFalse(release.exists())
            self.assertFalse(runner.exists())
            self.assertEqual([], store.snapshot()['recoveries'])

    def test_completed_snapshot_expires_at_seven_days_not_before(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            store, job, directory = self.point(root)
            unrelated = directory.parent/'operator-backup'
            unrelated.mkdir(); (unrelated/'keep').touch()
            prune(store, root/'managed', now=1000+604799)
            self.assertTrue(directory.exists())
            prune(store, root/'managed', now=1000+604800)
            self.assertFalse(directory.exists())
            self.assertEqual([], store.snapshot()['recoveries'])
            self.assertEqual('succeeded', store.operation(job['id'])['state'], 'keep outcome/diagnostic history')
            self.assertTrue((unrelated/'keep').exists())

    def test_legacy_snapshot_uses_recorded_completion_time_but_unknown_time_is_protected(self):
        for stamp, expired in ((1000, True), ('unknown', False)):
            with self.subTest(stamp=stamp), tempfile.TemporaryDirectory() as temp:
                root = Path(temp)
                store, job, directory = self.point(root)
                def legacy(state):
                    for row in (state['operations'][job['id']], state['recoveries'][job['id']]):
                        row.pop('recovery_expires_at', None)
                        row['updated_at'] = stamp
                store._mutate(legacy)
                prune(store, root/'managed', now=1000+604800)
                self.assertEqual(not expired, directory.exists())

    def test_expired_selected_rollback_source_survives_pre_snapshot_retirement(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            store, previous, source = self.point(root)
            rollback, _ = store.begin({'action': 'rollback', 'nonce': 'b'*64, 'operation': previous['id']})
            store.update(rollback['id'], state='preparing')
            store.mark_pending(rollback['id'])
            prune(store, root/'managed', now=1000+604800, before_snapshot=True)
            self.assertTrue(source.exists())
            self.assertEqual([previous['id']], [row['id'] for row in store.snapshot()['recoveries']])
            store.update(rollback['id'], state='failed', committed=True)
            store.clear_pending(rollback['id'])
            prune(store, root/'managed', now=1000+604800)
            self.assertFalse(source.exists())

    def test_successful_history_immediately_keeps_only_the_latest_recovery(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            store = UpdateStore(root/'updates', root/'run', owner=os.getuid())
            for number in range(3):
                operation, _ = store.begin({'action': 'check', 'nonce': f'{number:064x}', 'components': ['application']})
                store.update(operation['id'], state='succeeded', previous={'cmprovision': '2.30.0'})
            self.assertEqual([operation['id']], [item['id'] for item in store.snapshot()['recoveries']])

    def test_only_unreferenced_owned_update_artifacts_are_removed(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            store = UpdateStore(root/'updates', root/'run', owner=os.getuid())
            entries = []
            for number in range(7):
                operation, _ = store.begin({'action': 'check', 'nonce': f'{number:064x}', 'components': ['application']})
                identity = operation['id']
                directory = store.private/'recovery'/identity
                store._directory(directory, 0o700)
                (directory/'evidence').write_text('old snapshot')
                os.utime(directory, (1, 1))
                store.update(identity, state='succeeded', backup={'directory': str(directory)},
                    previous={'utility_selector': 'managed:2026.10.1'})
                entries.append(directory)
            unrelated = store.private/'recovery'/'operator-backup'
            unrelated.mkdir()
            (unrelated/'keep').write_text('unrelated')
            orphan = store.payload_dir('a'*64)
            (orphan/'partial.deb').write_bytes(b'old')
            os.utime(orphan, (1, 1))
            managed = root/'managed/releases'
            managed.mkdir(parents=True)
            incomplete = managed/'.prepare-owned-crash'
            incomplete.mkdir()
            os.utime(incomplete, (1, 1))
            prune(store, root/'managed', now=10000)
            self.assertTrue(all(not path.exists() for path in entries[:-1]))
            self.assertTrue(entries[-1].exists())
            self.assertEqual([entries[-1].name], [item['id'] for item in store.snapshot()['recoveries']])
            self.assertTrue(unrelated.exists())
            self.assertFalse(orphan.exists())
            self.assertFalse(incomplete.exists())

    def test_prune_migrates_a_legacy_multi_snapshot_history_to_the_latest_one(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            store = UpdateStore(root/'updates', root/'run', owner=os.getuid())
            legacy = {}
            for number in range(3):
                operation, _ = store.begin({'action': 'check', 'nonce': f'{number:064x}', 'components': ['application']})
                identity = operation['id']
                directory = store.private/'recovery'/identity
                store._directory(directory, 0o700)
                (directory/'evidence').write_text('owned')
                store.update(identity, state='succeeded', backup={'directory': str(directory)})
                legacy[identity] = store.operation(identity)
            store._mutate(lambda state: state.update(recoveries=legacy))
            prune(store, root/'managed')
            self.assertEqual([identity], [item['id'] for item in store.snapshot()['recoveries']])
            self.assertEqual([identity], sorted(path.name for path in (store.private/'recovery').iterdir()))

    def test_active_recovery_is_protected_and_completed_failed_attempt_is_reclaimed(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            store = UpdateStore(root/'updates', root/'run', owner=os.getuid())
            previous, _ = store.begin({'action': 'check', 'nonce': 'a'*64, 'components': ['application']})
            old = store.private/'recovery'/previous['id']
            store._directory(old, 0o700)
            store.update(previous['id'], state='succeeded', backup={'directory': str(old)})
            current, _ = store.begin({'action': 'check', 'nonce': 'b'*64, 'components': ['application']})
            live = store.private/'recovery'/current['id']
            store._directory(live, 0o700)
            store.update(current['id'], state='preparing', backup={'directory': str(live)})
            store.mark_pending(current['id'])
            prune(store, root/'managed')
            self.assertTrue(old.exists())
            self.assertTrue(live.exists())
            store.update(current['id'], state='recovery-required')
            prune(store, root/'managed')
            self.assertTrue(live.exists())
            store.update(current['id'], state='failed', committed=True)
            store.clear_pending(current['id'])
            prune(store, root/'managed')
            self.assertTrue(old.exists())
            self.assertFalse(live.exists(), 'a resolved failed attempt is not another retained backup')

    def test_an_active_rollback_source_survives_legacy_history_pruning(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            store = UpdateStore(root/'updates', root/'run', owner=os.getuid())
            legacy, directories = {}, []
            for number in range(2):
                operation, _ = store.begin({'action': 'check', 'nonce': f'{number:064x}', 'components': ['application']})
                path = store.private/'recovery'/operation['id']
                store._directory(path, 0o700)
                store.update(operation['id'], state='succeeded', backup={'directory': str(path)})
                legacy[operation['id']] = store.operation(operation['id'])
                directories.append(path)
            store._mutate(lambda state: state.update(recoveries=legacy))
            rollback, _ = store.begin({'action': 'rollback', 'nonce': 'a'*64, 'operation': directories[0].name})
            store.update(rollback['id'], state='preparing')
            store.mark_pending(rollback['id'])
            prune(store, root/'managed')
            self.assertTrue(all(path.exists() for path in directories))
            self.assertIn(directories[0].name, {item['id'] for item in store.snapshot()['recoveries']})
            store.update(rollback['id'], state='failed', committed=True)
            store.clear_pending(rollback['id'])
            prune(store, root/'managed')
            self.assertFalse(directories[0].exists())
            self.assertTrue(directories[1].exists())


    def test_retirement_preserves_an_operation_with_a_nested_or_root_mount(self):
        for suffix in ('', 'usb'):
            with self.subTest(suffix=suffix), tempfile.TemporaryDirectory() as temp:
                root = Path(temp)
                store, _, directory = self.point(root)
                mounted = directory/suffix
                mounted.mkdir(exist_ok=True)
                keep = mounted/'external-backup'
                keep.write_bytes(b'operator data')
                os.utime(directory, (1, 1))
                with patch('update_retention.mount_points', create=True, return_value={mounted}):
                    prune(store, root/'managed', now=2000, before_snapshot=True)
                self.assertTrue(keep.is_file())
                self.assertEqual(b'operator data', keep.read_bytes())


if __name__ == '__main__': unittest.main()
