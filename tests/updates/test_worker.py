import base64
import copy
from contextlib import contextmanager
from datetime import datetime, timezone
import errno
import hashlib
import os
from pathlib import Path
import shutil
import tempfile
import unittest
from unittest.mock import patch

from support import CONTEXT, REPOSITORY, manifest, signed
from update_broker import Broker
from update_manifest import UpdateError
from update_store import UpdateStore
from update_worker import Worker


class Source:
    def __init__(self, envelope, key, payloads):
        self.envelope, self.key, self.payloads = envelope, key, payloads
        self.repository = REPOSITORY
        self.calls = []

    def check(self, component, context):
        self.calls.append(('check', component))
        return copy.deepcopy(self.envelope) if component == 'application' else None

    def release(self, tag, component, context):
        self.calls.append(('release', tag))
        return copy.deepcopy(self.envelope)

    def fetch(self, tag, asset, destination, progress):
        self.calls.append(('fetch', asset['name']))
        if progress(0, asset['size']) is False: raise UpdateError('canceled')
        destination.write_bytes(self.payloads[asset['name']])
        progress(asset['size'], asset['size'])


class System:
    def __init__(self, root):
        self.root, self.calls = root, []
        self.current = dict(CONTEXT, fpms_version='2.27.0~dev1', utility_os_version='2026.10.2',
                            utility_selector='bundled-modern', source_commit='abcdef0')
        self.original = copy.deepcopy(self.current)
        self.snapshots = {}
        self.active, self.reserved, self.conflict = [], 0, False
        self.fail_backup = self.fail_install = self.fail_health = self.fail_recovery = False
        self.extra_dependency = False
        self.fail_space = False
        self.services = {'cmprovision-dnsmasq.service': {'enabled': 'masked', 'active': False},
                         'cmprovision-rpiboot.service': {'enabled': 'masked', 'active': False},
                         'cmprovision-queue': {'enabled': 'enabled', 'active': True}}

    def context(self): return copy.deepcopy(self.current)
    def admission(self):
        return {'active': self.active, 'reserved_jobs': self.reserved, 'usb_prep': getattr(self, 'usb_prep', False)}
    def conflicts(self):
        if self.conflict: raise UpdateError('A network or power operation is pending.')
    def download_space(self, size):
        if self.fail_space: raise UpdateError('Not enough free space for the download and reserve.')
    @contextmanager
    def admission_lock(self): yield
    def capture_services(self): return copy.deepcopy(self.services)
    def prune(self, before_snapshot=False):
        if before_snapshot: self.calls.append(('retire',))
    def plan_snapshot_space(self, selected=None):
        self.calls.append(('size', selected))
        return {'selected': selected}
    def require_snapshot_space(self, plan, *, reclaimable=False):
        self.calls.append(('estimate-space' if reclaimable else 'check-space',))
    def retain_runner(self, identity): return {'directory': str(self.root/'runner'/identity), 'hashes': {}}
    def ensure_boot_guard(self): self.calls.append(('boot-guard',))
    def check_boot_services(self, services, *, role_only=False):
        if any(self.services.get(name, {}).get('enabled') != state['enabled']
               for name, state in services.items() if 'dnsmasq' in name or 'rpiboot' in name):
            raise UpdateError('The station boot-service role differs from the snapshot.')
    def pause(self, services): self.calls.append(('pause', copy.deepcopy(services)))
    def resume(self, services, boot=True):
        self.calls.append(('resume', copy.deepcopy(services), boot))
    def plan_install(self, paths, value, *, fpms_only=False):
        self.calls.append(('plan', len(paths)))
        if fpms_only:
            return [{'package': 'fpms-lite', 'version': value['version']}]
        result = [{'package': 'cmprovision4', 'version': value['version']}]
        if self.current['fpms_installed']: result.append({'package': 'fpms-lite', 'version': value['version']})
        if self.extra_dependency: result.append({'package': 'unexpected', 'version': '1.0'})
        return result
    def prefetch(self, paths, plan): self.calls.append(('prefetch', plan))
    def backup(self, identity):
        self.calls.append(('backup', identity))
        if self.fail_backup: raise UpdateError('Snapshot unavailable.')
        self.snapshots[identity] = self.context()
        return {'directory': str(self.root/'snapshot'), 'identity': identity}
    def validate_backup(self, backup):
        if backup['identity'] not in self.snapshots:
            raise UpdateError('Unreadable recovery snapshot.')
        return backup['identity']
    def install(self, paths, plan, value, *, before_mutation=None):
        if before_mutation: before_mutation()
        self.calls.append(('install', value['version']))
        self.current['cmprovision'] = value['version']
        self.current['fpms_version'] = value['version']
        self.current['source_commit'] = value['source_sha'][:7]
        if self.fail_install: raise UpdateError('Package installation failed.')
    def health(self, expected, services):
        self.calls.append(('health', expected.get('version', expected.get('cmprovision'))))
        if self.fail_health and self.current['cmprovision'] != self.original['cmprovision']:
            raise UpdateError('Target health check failed.')
    def recover(self, backup, *, verified=None, before_mutation=None, safety=None):
        self.validate_backup(backup)
        if before_mutation: before_mutation()
        self.calls.append(('recover', backup['identity']))
        if self.fail_recovery: raise UpdateError('Snapshot recovery failed.')
        self.current = copy.deepcopy(self.snapshots[backup['identity']])


class WorkerTest(unittest.TestCase):
    def setUp(self):
        if not shutil.which('minisign'): self.skipTest('minisign required')
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.store = UpdateStore(self.root/'store', self.root/'runtime', owner=os.getuid())
        value = manifest()
        payloads = {}
        for asset in value['assets']:
            data = ('contents of '+asset['name']).encode()
            payloads[asset['name']] = data
            asset.update(size=len(data), sha256=hashlib.sha256(data).hexdigest())
        raw, signature, key = signed(self.root/'signing', value)
        self.envelope = {'id': hashlib.sha256(raw).hexdigest(), 'manifest': value,
                         'raw': base64.b64encode(raw).decode(), 'signature': base64.b64encode(signature).decode(),
                         'incompatible': None}
        self.source, self.system = Source(self.envelope, key, payloads), System(self.root)
        self.worker = Worker(self.store, self.source, self.system)
        self.number = 0

    def run_operation(self, action, **arguments):
        self.number += 1
        operation, _ = self.store.begin({'action': action, 'nonce': f'{self.number:064x}', **arguments})
        self.worker.run(operation['id'])
        return self.store.operation(operation['id'])

    def schedule(self, parts=('application', 'utility-os')):
        self.store.clock = lambda: datetime(2026, 1, 6, 0, 10, tzinfo=timezone.utc).timestamp()
        broker = Broker(self.store, launcher=self.worker.run)
        station = patch('update_system.LinuxSystem', return_value=self.system)
        station.start()
        self.addCleanup(station.stop)
        broker.request({'action': 'schedule', 'revision': self.store.snapshot().get('schedule_revision'), 'policy': {
            'components': list(parts), 'days': [1], 'start': '23:00', 'end': '01:00', 'zone': 'UTC'}})
        return lambda: broker.request({'action': 'tick'})

    def test_stale_schedule_cannot_reenable_installations(self):
        self.schedule()
        before = self.store.snapshot()
        self.store.set_schedule(None, before['schedule_revision'])
        with self.assertRaisesRegex(UpdateError, 'schedule changed'):
            self.store.set_schedule(before['schedule'], before['schedule_revision'])
        self.assertIsNone(self.store.snapshot()['schedule'])

    def test_cancel_during_remote_check_stops_scheduled_download(self):
        tick = self.schedule(('application',))
        check = self.source.check
        def cancel_check(*args):
            self.store.cancel(self.store.snapshot()['operation']['id'])
            return check(*args)
        with patch.object(self.source, 'check', side_effect=cancel_check):
            self.assertEqual('canceled', tick()['operation']['state'])
        self.assertEqual({}, tick())

    def test_cancel_during_package_simulation_keeps_stand_online(self):
        tick = self.schedule(('application',))
        tick()
        tick()
        plan = self.system.plan_install
        def cancel_plan(*args):
            self.store.cancel(self.store.snapshot()['operation']['id'])
            return plan(*args)
        with patch.object(self.system, 'plan_install', side_effect=cancel_plan):
            self.assertEqual('canceled', tick()['operation']['state'])
        self.assertEqual({}, tick())
        self.assertFalse(any(c[0] in ('retire', 'pause', 'backup', 'install') for c in self.system.calls))

    def test_automatic_install_keeps_old_recovery_when_even_reclaimable_space_is_insufficient(self):
        tick = self.schedule(('application',))
        tick()
        tick()
        with patch.object(self.system, 'require_snapshot_space', side_effect=UpdateError('Insufficient space on temporary storage.')) as space:
            self.assertEqual('failed', tick()['operation']['state'])
        self.assertTrue(space.call_args.kwargs['reclaimable'])
        self.assertFalse(any(c[0] in ('retire', 'pause', 'backup', 'install') for c in self.system.calls))

    def test_schedule_serializes_work_across_midnight_and_installs_once(self):
        self.assertIsNone(self.store.scheduled_request())
        tick = self.schedule()
        for action in ('check', 'download', 'apply', 'check'):
            status = tick()
            self.assertEqual(status['operation']['action'], action)
            self.assertTrue(status['operation']['scheduled'])
            self.assertIn(status['operation']['state'], ('succeeded', 'ready'), status['operation'])
        self.assertEqual(self.system.current['cmprovision'], '2.28.0')
        self.assertEqual(tick(), {})
        self.assertEqual([x for x in self.source.calls if x[0] == 'check'],
                         [('check', 'application'), ('check', 'utility-os')])

    def test_the_same_window_can_install_both_releases_when_utility_needs_the_new_application(self):
        tick = self.schedule()
        for _ in range(3):
            tick()
        self.assertEqual(self.system.current['cmprovision'], '2.28.0')
        value = manifest('utility-os')
        value['compatibility']['min_cmprovision'] = '2.28.0'
        asset = value['assets'][0]
        payload = b'test boot archive'
        self.source.payloads[asset['name']] = payload
        asset.update(size=len(payload), sha256=hashlib.sha256(payload).hexdigest())
        raw, signature, self.source.key = signed(self.root/'utility-signing', value)
        envelope = dict(id=hashlib.sha256(raw).hexdigest(), manifest=value,
                        raw=base64.b64encode(raw).decode(), signature=base64.b64encode(signature).decode(),
                        incompatible=None)
        self.source.envelope = envelope
        self.system.prepare_utility = lambda release, archive, store: {'selector': 'test-utility', 'files': [archive.name]}
        def activate(selector):
            self.system.current.update(utility_os_version=value['version'], utility_selector=selector)
        self.system.activate_utility = activate
        self.system.utility_health = lambda selector: self.assertEqual('test-utility', selector)
        with patch.object(self.source, 'check', return_value=envelope) as check:
            for state in ('succeeded', 'ready', 'succeeded'):
                op = tick()['operation']
                self.assertEqual(op['state'], state, op.get('message'))
            check.assert_called_once()
            self.assertEqual(check.call_args.args[1]['cmprovision'], '2.28.0')
        self.assertEqual(self.system.current['utility_os_version'], value['version'])
        self.assertEqual(tick(), {})
        points = self.store.snapshot()['recoveries']
        self.assertEqual(['utility-os', 'application'], [row['component'] for row in points])
        self.assertTrue(all(row['scheduled'] for row in points))
        self.assertIn(points[1]['id'], self.system.snapshots)

    def test_schedule_waits_for_usb_prep_boards_and_jobs_and_respects_component_selection(self):
        tick = self.schedule(('utility-os',))
        for key, value in [('active', [1]), ('reserved', 1), ('usb_prep', True), ('usb_prep', None)]:
            with patch.object(self.system, key, value, create=True):
                self.assertEqual(tick(), {'waiting': True})
        self.assertEqual(self.source.calls, [])
        self.assertEqual(tick()['operation']['state'], 'succeeded')
        self.assertEqual(tick(), {})
        self.assertEqual(self.source.calls, [('check', 'utility-os')])

    def test_queued_install_loses_approval_after_window_closes(self):
        tick = self.schedule()
        tick()
        tick()
        task = self.store.scheduled_request()
        op, _ = self.store.begin(task[0], schedule=task)
        self.assertEqual(op['action'], 'apply')
        self.store.clock = lambda: datetime(2026, 1, 6, 1, 0, tzinfo=timezone.utc).timestamp()
        self.worker.run(op['id'])
        self.assertIn('window', self.store.operation(op['id'])['message'])
        self.assertNotIn(('retire',), self.system.calls)
        self.assertEqual(tick(), {})

    def test_failed_automatic_check_does_not_apply_a_cached_download(self):
        self.download()
        tick = self.schedule(('application',))
        with patch.object(self.source, 'check', side_effect=UpdateError('offline')):
            self.assertEqual(tick()['operation']['state'], 'failed')
        self.assertEqual(tick(), {})
        self.assertEqual(self.system.current, self.system.original)

    def test_auto_recovery_turns_off_scheduled_installs(self):
        tick = self.schedule()
        tick()
        tick()
        self.system.fail_health = True
        self.assertEqual(tick()['operation']['state'], 'rolled-back')
        self.assertIsNone(self.store.snapshot()['schedule'])
        self.assertEqual(tick(), {})

    def download(self):
        operation = self.run_operation('download', component='application', tag='v2.28.0')
        self.assertEqual('ready', operation['state'], operation.get('message'))
        return self.store.snapshot()['ready'][0]

    def test_optional_fpms_installs_only_the_panel_from_the_current_signed_release(self):
        self.system.current.update(cmprovision='2.28.0', fpms_installed=False, fpms_version=None)
        def install(path, version, plan):
            self.assertEqual(b'contents of fpms-lite_2.28.0_all.deb', path.read_bytes())
            self.assertEqual([{'package': 'fpms-lite', 'version': '2.28.0'}], plan)
            self.system.current.update(fpms_installed=True, fpms_version=version)
        self.system.install_fpms = install
        result = self.run_operation('install-fpms')
        self.assertEqual('succeeded', result['state'], result.get('message'))
        self.assertEqual([('release', 'v2.28.0'), ('fetch', 'fpms-lite_2.28.0_all.deb')], self.source.calls)
        self.assertEqual('2.28.0', self.store.snapshot()['installed']['fpms'])
        self.assertFalse(any(call[0] in ('backup', 'pause', 'install') for call in self.system.calls))
        again = self.run_operation('install-fpms')
        self.assertEqual('succeeded', again['state'])
        self.assertEqual(2, len(self.source.calls))

    def test_optional_fpms_rejects_an_unpublished_version_busy_stand_and_corrupt_asset(self):
        self.system.current.update(fpms_installed=False, fpms_version=None)
        result = self.run_operation('install-fpms')
        self.assertEqual('failed', result['state'])
        self.assertIn('stable', result['message'])
        self.system.current['cmprovision'] = '2.28.0'
        self.system.active = ['busy']
        self.assertEqual('failed', self.run_operation('install-fpms')['state'])
        self.assertEqual([], self.source.calls)
        self.system.active = []
        self.source.payloads['fpms-lite_2.28.0_all.deb'] = b'bad'
        self.system.install_fpms = lambda *_: self.fail('Attempted to install damaged package')
        result = self.run_operation('install-fpms')
        self.assertEqual('failed', result['state'])
        self.assertIn('size', result['message'])

    def test_optional_fpms_rejects_version_or_path_arguments(self):
        for extra in ({'tag': 'v2.28.0'}, {'path': '/tmp/display.deb'}):
            with self.assertRaises(UpdateError):
                self.run_operation('install-fpms', **extra)

    def test_accepted_cancel_at_display_install_boundary_prevents_package_changes(self):
        self.system.current.update(cmprovision='2.28.0', fpms_installed=False, fpms_version=None)
        installers = []
        self.system.install_fpms = lambda *args: installers.append(args)
        update = self.store.update
        def cancel_before_transition(identity, **fields):
            if fields.get('state') == 'applying':
                self.store.cancel(identity)
            return update(identity, **fields)
        with patch.object(self.store, 'update', side_effect=cancel_before_transition):
            result = self.run_operation('install-fpms')
        self.assertEqual([], installers)
        self.assertEqual('canceled', result['state'])

    def test_a_board_arriving_during_display_download_keeps_the_package_uninstalled(self):
        self.system.current.update(cmprovision='2.28.0', fpms_installed=False, fpms_version=None)
        self.system.install_fpms = lambda *_: self.fail('Installed during active provisioning')
        self.system.prefetch = lambda *_: self.system.active.append('new-board')
        result = self.run_operation('install-fpms')
        self.assertEqual('failed', result['state'])
        self.assertIn('provisioning', result['message'])

    def test_backup_gate_defers_check_without_pruning_its_source_assets(self):
        marker = self.store.runtime.with_name('cmprovision-backups')/'pending.json'
        marker.parent.mkdir(); marker.write_text('{}')
        with patch.object(self.system, 'prune') as prune:
            operation = self.run_operation('check', components=['application'])
        self.assertEqual('queued', operation['state'])
        self.assertEqual([], self.source.calls)
        prune.assert_not_called()

    def test_offline_check_keeps_the_last_verified_release_and_its_date(self):
        self.store.clock = lambda: 100
        self.run_operation('check', components=['application', 'utility-os'])
        self.store.clock = lambda: 200
        with patch.object(self.source, 'check', side_effect=UpdateError('Publisher is offline')):
            self.run_operation('check', components=['application'])
        checks = self.store.snapshot()['checks']
        self.assertEqual(self.envelope['id'], checks['application']['id'])
        self.assertEqual('2.28.0', checks['application']['release']['version'])
        self.assertEqual((100, 200, 'Publisher is offline'),
            tuple(checks['application'][k] for k in ('verified_at', 'checked_at', 'error')))
        self.assertEqual(100, checks['utility-os']['checked_at'])

    def test_current_release_and_stale_receipt_do_not_offer_another_install(self):
        self.run_operation('check', components=['application'])
        self.download()
        for version, eligible in [('2.28.0~dev2', True), ('2.28.0', False), ('2.28.1', False)]:
            with self.subTest(version=version):
                self.store.metadata(dict(self.system.current, cmprovision=version), {})
                status = self.store.snapshot()
                self.assertEqual(eligible, bool(status['ready']))
                self.assertEqual(eligible, bool(status['checks']['application']['release']))

    def test_unexpected_check_failure_has_safe_correlated_diagnostics(self):
        with patch.object(self.source, 'check', side_effect=RuntimeError('secret=private-check-value')):
            result = self.run_operation('check', components=['application'])
        self.assertEqual('failed', result['state'])
        self.assertIn('diagnostic', result)
        self.assertEqual(result['id'], result['diagnostic']['reference'])
        self.assertEqual('checking', result['diagnostic']['phase'])
        self.assertNotIn('private-check-value', str(self.store.snapshot()))

    def test_expected_check_failure_keeps_diagnostics_and_checks_other_component(self):
        def check(component, context):
            if component == 'application':
                try:
                    raise TimeoutError('secret=private-network-output')
                except TimeoutError as cause:
                    raise UpdateError('Release check timed out.') from cause
            return None
        with patch.object(self.source, 'check', side_effect=check) as source:
            result = self.run_operation('check', components=['application', 'utility-os'])
        self.assertEqual('failed', result['state'])
        self.assertEqual('Release check timed out.', result['message'])
        self.assertEqual(['application', 'utility-os'], [call.args[0] for call in source.call_args_list])
        self.assertIn('diagnostic', result)
        import update_diagnostics
        report = update_diagnostics.read(self.store, result['id'])
        self.assertEqual('TimeoutError', report['failures'][0]['error']['cause']['type'])
        self.assertNotIn('private-network-output', str(report) + str(self.store.snapshot()))
        self.assertIsNone(self.store.snapshot()['pending'])
        self.assertEqual([], self.system.calls)

    def test_unexpected_install_and_failed_recovery_keep_distinct_diagnostics(self):
        ready = self.download()
        def fail_during_install(*args, before_mutation):
            before_mutation()
            raise RuntimeError('private install output')
        with patch.object(self.system, 'install', side_effect=fail_during_install):
            with patch.object(self.system, 'recover', side_effect=RuntimeError('private restore output')):
                result = self.apply(ready)
        self.assertEqual('recovery-required', result['state'])
        self.assertIn('diagnostic', result)
        import update_diagnostics
        report = update_diagnostics.read(self.store, result['id'])
        self.assertEqual('recovery', report['failures'][-1]['phase'])
        self.assertEqual(2, len(report['failures']))

    def apply(self, ready): return self.run_operation('apply', candidate=ready['id'], receipt=ready['receipt'])

    def test_insufficient_snapshot_space_finishes_before_maintenance(self):
        ready = self.download()
        with patch.object(self.system, 'require_snapshot_space', side_effect=UpdateError('Free 86 MiB for the recovery snapshot.')), \
             patch.object(self.store, 'mark_pending', wraps=self.store.mark_pending) as pending:
            result = self.apply(ready)
        self.assertEqual('failed', result['state'])
        self.assertIn('86 MiB', result['message'])
        self.assertNotIn(('retire',), self.system.calls)
        pending.assert_not_called()
        self.assertFalse(any(c[0] in ('pause', 'resume', 'backup', 'install') for c in self.system.calls))

    def test_sizing_and_retirement_are_online_and_free_space_is_rechecked_at_admission(self):
        ready = self.download()
        events = []
        @contextmanager
        def admission():
            events.append('lock')
            try: yield
            finally: events.append('unlock')
        def measure(plan, *, reclaimable=False):
            events.append('forecast' if reclaimable else 'measure')
            if 'lock' in events: raise UpdateError('Space filled during preparation.')
        with patch.object(self.system, 'admission_lock', admission), \
             patch.object(self.system, 'plan_snapshot_space', side_effect=lambda selected: events.append('size') or {}), \
             patch.object(self.system, 'prune', side_effect=lambda before_snapshot=False: events.append('retire') if before_snapshot else None), \
             patch.object(self.system, 'require_snapshot_space', side_effect=measure):
            result = self.apply(ready)
        self.assertEqual('failed', result['state'])
        self.assertEqual(['size', 'forecast', 'retire', 'measure', 'lock', 'measure', 'unlock'], events)
        self.assertFalse(any(c[0] in ('pause', 'backup', 'install') for c in self.system.calls))
        self.assertIsNone(self.store.snapshot()['pending'])

    def test_new_board_or_conflicting_backup_during_estimate_keeps_station_online(self):
        for conflict in ('board', 'backup'):
            with self.subTest(conflict=conflict):
                self.system.conflict = False
                self.system.active = []
                ready = self.download()
                self.system.calls.clear()
                def new_work(selected):
                    if conflict == 'board': self.system.active = [{'phase': 'write'}]
                    else: self.system.conflict = True
                    return {}
                with patch.object(self.system, 'plan_snapshot_space', side_effect=new_work):
                    result = self.apply(ready)
                self.assertEqual('failed', result['state'])
                self.assertFalse(any(c[0] in ('retire', 'pause', 'backup', 'install') for c in self.system.calls))
                self.assertIsNone(self.store.snapshot()['pending'])

    def test_rollback_sizes_the_insurance_copy_while_protecting_selected_source(self):
        installed = self.apply(self.download())
        self.system.calls.clear()
        with patch.object(self.system, 'require_snapshot_space', side_effect=UpdateError('Insufficient space for both snapshots.')):
            result = self.run_operation('rollback', operation=installed['id'])
        self.assertEqual('failed', result['state'])
        self.assertIn(('size', installed['id']), self.system.calls)
        self.assertIn(installed['id'], self.system.snapshots)
        self.assertFalse(any(c[0] in ('pause', 'backup', 'recover') for c in self.system.calls))

    def test_late_enospc_can_still_record_failure_and_reopen_admission(self):
        ready = self.download()
        exhausted = False
        reserve = self.store.private/'journal.reserve'
        def no_space(identity):
            nonlocal exhausted
            exhausted = True
            self.assertGreaterEqual(reserve.stat().st_blocks*512, 4*1024**2)
            raise UpdateError('Cannot finish writing the snapshot: no space left.')
        atomic = self.store._atomic
        def write(path, value, mode):
            if exhausted and path == self.store.state_file and reserve.exists():
                raise OSError(errno.ENOSPC, 'Test journal volume is full')
            return atomic(path, value, mode)
        with patch.object(self.system, 'backup', side_effect=no_space), patch.object(self.store, '_atomic', side_effect=write):
            result = self.apply(ready)
        self.assertEqual('failed', result['state'])
        self.assertIn('no space left', result['message'])
        self.assertFalse(reserve.exists())
        self.assertIsNone(self.store.snapshot()['pending'])
        self.assertTrue(any(c[0] == 'resume' for c in self.system.calls))
        self.assertFalse(any(c[0] in ('install', 'recover') for c in self.system.calls))

    def test_journal_reserve_is_counted_once_and_must_fit_before_pausing(self):
        ready = self.download()
        def at_estimated_limit(plan, *, reclaimable=False):
            if (self.store.private/'journal.reserve').exists():
                raise UpdateError('Journal reserve counted twice.')
        with patch.object(self.system, 'require_snapshot_space', side_effect=at_estimated_limit), \
             patch('os.posix_fallocate', side_effect=OSError(errno.ENOSPC, 'quota reached')):
            result = self.apply(ready)
        self.assertEqual('failed', result['state'])
        self.assertIn('Not enough free space for the updater journal', result['message'])
        self.assertIsNone(self.store.snapshot()['pending'])
        self.assertFalse(any(c[0] in ('pause', 'install', 'recover') for c in self.system.calls))
        self.assertFalse((self.store.private/'journal.reserve').exists())
        with patch.object(self.system, 'require_snapshot_space', side_effect=at_estimated_limit):
            result = self.apply(ready)
        self.assertEqual('succeeded', result['state'], result.get('message'))

    def test_download_can_run_while_flashing_but_apply_cannot_interrupt_it(self):
        self.system.active = [{'serial': '10000000feedface', 'phase': 'write'}]
        ready = self.download()
        self.assertFalse(any(item[0] in ('pause', 'backup', 'install') for item in self.system.calls))
        result = self.apply(ready)
        self.assertEqual('failed', result['state'])
        self.assertIsNone(self.store.snapshot()['pending'])
        self.assertFalse(any(item[0] == 'install' for item in self.system.calls))

    def test_manual_install_keeps_an_open_usb_batch_fingerprint_intact(self):
        self.system.usb_prep = True
        ready = self.download()
        result = self.apply(ready)
        self.assertEqual('failed', result['state'])
        self.assertIn('USB Prep', result['message'])
        self.assertFalse(any(item[0] in ('pause', 'backup', 'install') for item in self.system.calls))
        self.assertIsNone(self.store.snapshot()['pending'])

    def test_insufficient_download_space_is_rejected_before_fetching_assets(self):
        self.system.fail_space = True
        result = self.run_operation('download', component='application', tag='v2.28.0')
        self.assertEqual('failed', result['state'])
        self.assertFalse(any(item[0] == 'fetch' for item in self.source.calls))

    def test_successful_install_is_durable_and_replay_never_installs_twice(self):
        ready = self.download()
        result = self.apply(ready)
        self.assertEqual('succeeded', result['state'], result.get('message'))
        self.assertEqual('2.28.0', self.system.current['cmprovision'])
        self.assertIsNone(self.store.snapshot()['pending'])
        self.assertEqual(self.system.services, [item for item in self.system.calls if item[0] == 'resume'][-1][1])
        self.worker.run(result['id'])
        self.assertEqual(1, sum(item[0] == 'install' for item in self.system.calls))

    def test_projection_context_failure_after_commit_never_demotes_or_restores_install(self):
        ready = self.download()
        read_context = self.system.context

        def inspect():
            if self.system.current['cmprovision'] == '2.28.0':
                raise UpdateError('context unavailable')
            return read_context()

        with patch.object(self.system, 'context', side_effect=inspect):
            result = self.apply(ready)
        self.assertEqual('succeeded', result['state'])
        self.assertIsNone(self.store.snapshot()['installed']['application'])
        self.assertIsNone(self.store.snapshot()['installed']['fpms'])
        self.assertFalse(any(item[0] == 'recover' for item in self.system.calls))

    def test_interrupted_install_recovers_once_instead_of_reinstalling(self):
        ready = self.download()
        operation, _ = self.store.begin({'action': 'apply', 'candidate': ready['id'],
            'receipt': ready['receipt'], 'nonce': 'e'*64})
        self.store.update(operation['id'], component='application', services=self.system.services,
            previous=self.system.original, backup=self.system.backup(operation['id']), state='applying')
        self.store.mark_pending(operation['id'])
        self.system.current['cmprovision'] = '2.28.0'
        self.worker.recover_pending()
        self.worker.recover_pending()
        self.assertEqual('rolled-back', self.store.operation(operation['id'])['state'])
        self.assertEqual(1, sum(item[0] == 'recover' for item in self.system.calls))
        self.assertFalse(any(item[0] == 'install' for item in self.system.calls))

    def test_utility_rollback_never_substitutes_a_different_package_bundle(self):
        bundled = self.system.original['utility_os_version']
        managed = 'managed:2026.11.1'
        def validate(selector):
            return {'version': bundled if selector == 'bundled-modern' else '2026.11.1'}
        def activate(selector):
            self.system.calls.append(('activate', selector))
            self.system.current.update(utility_selector=selector, utility_os_version=validate(selector)['version'])
        self.system.validate_utility = validate
        self.system.activate_utility = activate
        self.system.utility_health = lambda choice: self.assertEqual(choice, self.system.current['utility_selector'])
        selected = self.run_operation('activate', selector=managed)
        self.assertEqual('succeeded', selected['state'])
        installed = self.apply(self.download())
        self.assertEqual('succeeded', installed['state'])
        points = self.store.snapshot()['recoveries']
        self.assertEqual([installed['id'], selected['id']], [row['id'] for row in points])
        self.assertTrue(points[1]['previous_bundled'])
        self.system.calls.clear()
        bundled = '2026.12.1'
        result = self.run_operation('rollback', operation=selected['id'])
        self.assertEqual('failed', result['state'], result.get('message'))
        self.assertIn('bundled Utility OS', result['message'])
        self.assertFalse(any(call[0] in ('pause', 'activate') for call in self.system.calls))
        self.assertEqual(managed, self.system.current['utility_selector'])
        self.assertEqual(points, self.store.snapshot()['recoveries'])
        self.assertIsNone(self.store.snapshot()['pending'])
        bundled = self.system.original['utility_os_version']
        result = self.run_operation('rollback', operation=selected['id'])
        self.assertEqual('succeeded', result['state'], result.get('message'))
        self.assertEqual(bundled, self.system.current['utility_os_version'])

    def test_rollback_rejects_an_expired_point_before_housekeeping(self):
        installed = self.apply(self.download())
        self.store.clock = lambda: installed['recovery_expires_at']
        self.assertEqual(installed['id'], self.store.snapshot()['recoveries'][0]['id'])
        with self.assertRaisesRegex(UpdateError, 'expired'):
            self.run_operation('rollback', operation=installed['id'])
        self.assertEqual(installed['id'], self.store.snapshot()['operation']['id'])

    def test_old_utility_rollback_selects_the_verified_bundle_and_never_activates_legacy(self):
        calls = []
        self.system.current['utility_selector'] = 'legacy'
        self.system.validate_utility = lambda choice: calls.append(('validate', choice))
        self.system.activate_utility = lambda choice: self.system.current.update(utility_selector=choice)
        self.system.utility_health = lambda choice: self.assertEqual(choice, self.system.current['utility_selector'])
        selected = self.run_operation('activate', selector='managed:2026.11.1')
        self.assertEqual('succeeded', selected['state'], selected.get('message'))
        result = self.run_operation('rollback', operation=selected['id'])
        self.assertEqual('succeeded', result['state'], result.get('message'))
        self.assertEqual('bundled-modern', self.system.current['utility_selector'])
        self.assertIn(('validate', 'bundled-modern'), calls)
        self.assertNotIn(('validate', 'legacy'), calls)
        with self.assertRaises(UpdateError):
            self.run_operation('activate', selector='legacy')

    def test_invalid_manual_rollback_keeps_station_online_and_preserves_current_version(self):
        installed = self.apply(self.download())
        self.system.snapshots.pop(installed['id'])
        self.system.calls.clear()
        result = self.run_operation('rollback', operation=installed['id'])
        self.assertEqual('failed', result['state'])
        self.assertEqual([], self.system.calls)
        self.assertEqual('2.28.0', self.system.current['cmprovision'])
        self.assertIsNone(self.store.snapshot()['pending'])

    def test_rollback_does_not_use_another_operations_valid_backup(self):
        installed = self.apply(self.download())
        other = 'a'*32
        self.store.update(installed['id'], backup=self.system.backup(other))
        self.system.calls.clear()
        result = self.run_operation('rollback', operation=installed['id'])
        self.assertEqual('failed', result['state'])
        self.assertEqual([], self.system.calls)
        self.assertIsNone(self.store.snapshot()['pending'])

    def test_rollback_source_lost_after_preflight_does_not_reinstall_current_packages(self):
        installed = self.apply(self.download())
        self.system.calls.clear()
        backup = self.system.backup
        def capture(identity):
            self.system.snapshots.pop(installed['id'])
            return backup(identity)
        with patch.object(self.system, 'backup', side_effect=capture):
            result = self.run_operation('rollback', operation=installed['id'])
        self.assertEqual('failed', result['state'])
        self.assertFalse(any(call[0] in ('recover', 'install') for call in self.system.calls))
        self.assertTrue(any(call[0] == 'resume' for call in self.system.calls))
        self.assertIsNone(self.store.snapshot()['pending'])

    def test_restart_between_safety_snapshot_and_first_mutation_only_resumes_services(self):
        installed = self.apply(self.download())
        self.system.calls.clear()
        class Interruption(BaseException): pass
        with patch.object(self.system, 'recover', side_effect=Interruption), self.assertRaises(Interruption):
            self.run_operation('rollback', operation=installed['id'])
        identity = self.store.snapshot()['pending']['id']
        self.assertIn('backup', self.store.operation(identity))
        Worker(self.store, self.source, self.system).recover_pending()
        self.assertEqual('failed', self.store.operation(identity)['state'])
        self.assertFalse(any(call[0] in ('recover', 'install') for call in self.system.calls))
        self.assertEqual('2.28.0', self.system.current['cmprovision'])
        self.assertIsNone(self.store.snapshot()['pending'])

    def test_interrupt_after_rollback_mutation_restores_current_version_from_safety_copy(self):
        installed = self.apply(self.download())
        class Interruption(BaseException): pass
        recover = self.system.recover
        def interrupt(backup, **options):
            recover(backup, **options)
            raise Interruption()
        with patch.object(self.system, 'recover', side_effect=interrupt), self.assertRaises(Interruption):
            self.run_operation('rollback', operation=installed['id'])
        identity = self.store.snapshot()['pending']['id']
        self.assertEqual(self.system.original, self.system.current)
        Worker(self.store, self.source, self.system).recover_pending()
        self.assertEqual('rolled-back', self.store.operation(identity)['state'])
        self.assertEqual('2.28.0', self.system.current['cmprovision'])
        self.assertIsNone(self.store.snapshot()['pending'])

    def test_success_is_published_only_with_current_versions_and_no_maintenance(self):
        ready = self.download()
        status_file = self.store.public/'status.json'
        projections = []
        atomic = self.store._atomic

        def observe(path, value, mode):
            atomic(path, value, mode)
            if path == status_file:
                projections.append(value)

        with patch.object(self.store, '_atomic', side_effect=observe):
            result = self.apply(ready)

        self.assertEqual('succeeded', result['state'])
        completed = [value for value in projections if value['operation']['state'] == 'succeeded']
        self.assertTrue(completed)
        for value in completed:
            self.assertIsNone(value['pending'])
            self.assertEqual('2.28.0', value['installed']['application'])
            self.assertEqual('2.28.0', value['installed']['fpms'])
        maintenance = [value for value in projections if value['operation']['state'] == 'finalizing']
        self.assertTrue(maintenance)
        self.assertTrue(all(value['pending']['id'] == result['id'] for value in maintenance))
        self.assertTrue(all(value['history'][0]['state'] == 'finalizing' for value in maintenance))

    def test_committed_cleanup_failure_never_reinstalls_or_rolls_back(self):
        ready = self.download()
        with patch.object(self.store, 'clear_pending', side_effect=UpdateError('cleanup failed')):
            result = self.apply(ready)
        self.assertEqual('recovery-required', result['state'])
        self.assertTrue(self.store.snapshot()['pending'])
        self.assertFalse(any(item[0] == 'recover' for item in self.system.calls))
        self.assertEqual({'cmprovision-dnsmasq.service', 'cmprovision-rpiboot.service'},
            {next(iter(c[1])) for c in self.system.calls if c[0] == 'pause' and len(c[1]) == 1})
        self.worker.recover_pending()
        self.assertEqual('succeeded', self.store.operation(result['id'])['state'])
        self.assertIsNone(self.store.snapshot()['pending'])
        self.assertEqual(1, sum(item[0] == 'install' for item in self.system.calls))

    def test_changed_role_rejects_a_manual_rollback_while_the_station_is_online(self):
        previous = self.apply(self.download())
        self.system.services['cmprovision-rpiboot.service'] = {'enabled': 'enabled', 'active': True}
        self.system.calls.clear()
        result = self.run_operation('rollback', operation=previous['id'])
        self.assertEqual('failed', result['state'])
        self.assertIn('role', result['message'])
        self.assertFalse(any(call[0] in ('pause', 'retire', 'backup', 'install', 'recover') for call in self.system.calls))

    def test_role_changed_before_admission_is_the_role_resumed_after_installation(self):
        service = 'cmprovision-dnsmasq.service'
        ready = self.download()
        def change_role():
            self.system.services[service] = {'enabled': 'enabled', 'active': True}
        with patch.object(self.system, 'ensure_boot_guard', side_effect=change_role):
            result = self.apply(ready)
        self.assertEqual('succeeded', result['state'])
        resumed = [call[1] for call in self.system.calls if call[0] == 'resume']
        self.assertEqual({'enabled': 'enabled', 'active': True}, resumed[-1][service])

    def assert_rollback_preserves_display_package_set(self, saved_fpms):
        self.system.current['fpms_installed'] = saved_fpms
        installed = self.apply(self.download())
        self.assertEqual('succeeded', installed['state'])
        self.system.current['fpms_installed'] = not saved_fpms
        self.system.calls.clear()
        rejected = self.run_operation('rollback', operation=installed['id'])
        self.assertEqual('failed', rejected['state'])
        self.assertIn('FPMS', rejected['message'])
        self.assertFalse(any(c[0] in ('retire', 'pause', 'backup', 'recover') for c in self.system.calls))

    def test_manual_rollback_rejects_a_removed_display_package_before_maintenance(self):
        self.assert_rollback_preserves_display_package_set(True)

    def test_manual_rollback_rejects_an_added_display_package_before_maintenance(self):
        self.assert_rollback_preserves_display_package_set(False)

    def test_reboot_cleanup_closes_both_boot_servers_if_one_restart_fails(self):
        ready = self.download()
        class PowerLoss(BaseException): pass
        with patch.object(self.system, 'check_boot_services', side_effect=PowerLoss), self.assertRaises(PowerLoss):
            self.apply(ready)
        identity = self.store.snapshot()['pending']['id']
        self.assertTrue(self.store.operation(identity)['committed'])
        self.system.calls.clear()
        with patch.object(self.system, 'check_boot_services', side_effect=UpdateError('USB boot failed')):
            self.worker.recover_pending()
        self.assertEqual('recovery-required', self.store.operation(identity)['state'])
        self.assertEqual(identity, self.store.snapshot()['pending']['id'])
        self.assertEqual({'cmprovision-dnsmasq.service', 'cmprovision-rpiboot.service'},
                         {next(iter(c[1])) for c in self.system.calls if c[0] == 'pause' and len(c[1]) == 1})
        self.assertFalse(any(c[0] in ('install', 'recover') for c in self.system.calls))

    def test_changed_receipt_or_dependency_plan_requires_new_confirmation(self):
        ready = self.download()
        receipt = self.store.receipt(ready['id'])
        receipt['plan'] = [{'package': 'new-dependency', 'version': '1.0'}]
        self.store.save_receipt(ready['id'], receipt)
        self.assertEqual('failed', self.apply(ready)['state'])
        ready = self.store.snapshot()['ready'][0]
        self.system.extra_dependency = True
        self.assertEqual('failed', self.apply(ready)['state'])
        self.assertFalse(any(item[0] == 'install' for item in self.system.calls))

    def test_cached_package_or_catalogue_tampering_is_rejected_before_maintenance(self):
        ready = self.download()
        path = self.store.payload_dir(ready['id'])/self.envelope['manifest']['assets'][0]['name']
        path.write_bytes(b'tampered')
        self.assertEqual('failed', self.apply(ready)['state'])
        self.assertFalse(any(item[0] in ('pause', 'install') for item in self.system.calls))

    def test_install_and_health_failures_automatically_restore_previous_working_state(self):
        for failure in ('fail_install', 'fail_health'):
            with self.subTest(failure=failure):
                self.system.calls.clear()
                setattr(self.system, failure, True)
                ready = self.download()
                result = self.apply(ready)
                self.assertEqual('rolled-back', result['state'], result.get('message'))
                self.assertEqual(self.system.original, self.system.current)
                self.assertIsNone(self.store.snapshot()['pending'])
                self.assertTrue(any(item[0] == 'recover' for item in self.system.calls))
                setattr(self.system, failure, False)

    def test_failed_recovery_keeps_maintenance_and_blocks_further_updates(self):
        self.system.fail_install = self.system.fail_recovery = True
        ready = self.download()
        result = self.apply(ready)
        self.assertEqual('recovery-required', result['state'])
        self.assertTrue(self.store.snapshot()['pending'])
        with self.assertRaises(UpdateError): self.store.begin({'action': 'check', 'components': ['application'], 'nonce': 'f'*64})

    def test_backup_failure_does_not_modify_packages_and_restores_services(self):
        self.system.fail_backup = True
        ready = self.download()
        result = self.apply(ready)
        self.assertEqual('failed', result['state'])
        self.assertFalse(any(item[0] == 'install' for item in self.system.calls))
        self.assertIsNone(self.store.snapshot()['pending'])
        self.assertEqual(self.system.services, [item for item in self.system.calls if item[0] == 'resume'][-1][1])

    def test_reserved_jobs_and_power_network_operations_block_apply(self):
        ready = self.download()
        self.system.reserved = 1
        self.assertEqual('failed', self.apply(ready)['state'])
        self.system.reserved, self.system.conflict = 0, True
        self.assertEqual('failed', self.apply(ready)['state'])
        self.assertFalse(any(item[0] in ('backup', 'install') for item in self.system.calls))

    def test_canceled_queued_work_and_duplicate_worker_do_not_start_actions(self):
        operation, _ = self.store.begin({'action': 'download', 'component': 'application', 'tag': 'v2.28.0', 'nonce': 'f'*64})
        self.store.cancel(operation['id'])
        self.worker.run(operation['id'])
        self.assertEqual('canceled', self.store.operation(operation['id'])['state'])
        self.assertEqual([], self.source.calls)
        with self.store.lock('worker', blocking=False): self.worker.run(operation['id'])
        self.assertEqual('canceled', self.store.operation(operation['id'])['state'])


if __name__ == '__main__': unittest.main()
