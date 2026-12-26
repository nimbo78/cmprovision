"""Bounded root broker. No caller-supplied commands, environment, repository or paths."""
import json
import os
import subprocess
import time

from update_manifest import UpdateError
from update_store import ID_RE, matches, recovery_component, recovery_expired, validate_request, validate_schedule


def decode_request(raw):
    def unique(pairs):
        result = {}
        for key, value in pairs:
            if key in result: raise UpdateError('Duplicate request fields are not allowed.')
            result[key] = value
        return result
    try:
        value = json.loads(raw, object_pairs_hook=unique) if len(raw) <= 8192 else None
    except (ValueError, RecursionError) as error: raise UpdateError('Invalid update request JSON.') from error
    if type(value) is not dict: raise UpdateError('Expected a bounded update request object.')
    if value.get('action') == 'status' and set(value) == {'action'}: return value
    if value.get('action') == 'tick' and set(value) == {'action'}: return value
    if value.get('action') == 'schedule' and set(value) == {'action', 'policy', 'revision'}:
        if value['revision'] is not None and not matches(ID_RE, value['revision']):
            raise UpdateError('Invalid update schedule revision.')
        validate_schedule(value['policy'])
        return value
    if value.get('action') == 'space':
        if value == {'action': 'space', 'component': 'application'}: return value
        if ((set(value) == {'action', 'candidate'} and matches(r'[0-9a-f]{64}', value['candidate']))
                or (set(value) == {'action', 'operation'} and matches(ID_RE, value['operation']))):
            return value
        raise UpdateError('Select a prepared application update or a retained application recovery point.')
    if value.get('action') in ('cancel', 'diagnostics'):
        if set(value) != {'action', 'id'} or not matches(ID_RE, value.get('id')):
            raise UpdateError('Invalid canceled operation identifier.')
        return value
    return validate_request(value)


def launch(identity):
    command = ['/usr/bin/systemd-run', '--quiet', '--collect', '--unit=cmprovision-update-'+identity,
        '--property=Type=exec', '--property=Nice=10', '--property=IOSchedulingClass=idle',
        '--property=TimeoutStopSec=30s', '--', '/usr/bin/python3', '-I',
        '/usr/lib/cmprovision/station-updates.py', '--worker', identity]
    try: result = subprocess.run(command, timeout=8, capture_output=True, check=False)
    except (OSError, subprocess.TimeoutExpired) as error:
        raise UpdateError('Worker start is uncertain. Reload status; do not submit another installation.') from error
    if result.returncode: raise UpdateError('Worker start was not confirmed. Inspect the updater service journal.')


def reconcile(store, run=subprocess.run, clock=time.time):
    recover = False
    status = store.snapshot(reveal_committed=True)
    operation = status['operation']
    if not operation or operation['state'] == 'recovery-required':
        return
    finished = operation['state'] in ('ready', 'succeeded', 'rolled-back', 'failed', 'canceled')
    if finished and not status['pending']: return
    if clock()-operation['updated_at'] < 30: return
    try:
        unit = run(['/usr/bin/systemctl', 'is-active', 'cmprovision-update-'+operation['id']],
                   capture_output=True, text=True, timeout=3, check=False)
        if unit.stdout.strip() in ('active', 'activating', 'deactivating'): return
        with store.lock('worker', blocking=False):
            current = store.operation(operation['id'])
            if current['state'] != operation['state']: return
            pending = store.snapshot()['pending']
            if pending and pending['id'] == operation['id']:
                if not current.get('committed'):
                    store.update(operation['id'], state='unknown', message='The interrupted worker is being recovered; no installation will be repeated.')
                recover = True
            elif not pending and not finished:
                store.update(operation['id'], state='failed', message='The noncritical worker was interrupted. Check or download again.')
        if recover:
            # Release the worker lock before starting its retained replacement.
            run(['/usr/bin/python3', '-B', '-I', str(store.root/'recover.py')],
                capture_output=True, timeout=10, check=False)
    except (UpdateError, OSError, subprocess.TimeoutExpired):
        pass # Failure to observe a worker is not permission to repeat an installation.


class Broker:
    def __init__(self, store, launcher=launch): self.store, self.launcher = store, launcher

    def _snapshot_space(self, selected):
        from update_space import estimate, measure
        return measure(estimate(self.store, selected=selected))

    def request(self, request):
        action = request['action']
        if action == 'schedule':
            self.store.set_schedule(request['policy'], request['revision'])
            return self.store.snapshot()
        if action == 'space':
            status = self.store.snapshot()
            if status['pending']: raise UpdateError('Wait for maintenance to finish before reviewing another update.')
            # Storage can preview the next application snapshot before a release is downloaded.
            if request == {'action': 'space', 'component': 'application'}:
                return self._snapshot_space(None)
            if 'candidate' in request:
                if any(row['id'] == request['candidate'] and row['release']['component'] == 'application' for row in status['ready']):
                    return self._snapshot_space(None)
            else:
                if any(row['id'] == request['operation'] and row['component'] == 'application' for row in status['recoveries']):
                    return self._snapshot_space(request['operation'])
            raise UpdateError('This application update or recovery point is no longer available.')
        if action == 'status':
            from update_retention import prune_idle, has_unretained_artifacts
            points = self.store.snapshot()['recoveries']
            orphan = has_unretained_artifacts(self.store, {row['id'] for row in points})
            duplicates = len(points) > len({recovery_component(row) for row in points})
            if duplicates or orphan or any(recovery_expired(row, self.store.clock()) for row in points):
                try: prune_idle(self.store)
                except (UpdateError, OSError): pass # Housekeeping cannot make status/recovery unavailable.
            return self.store.snapshot()
        if action == 'diagnostics':
            from update_diagnostics import read
            return read(self.store, request['id'])
        if action == 'cancel':
            self.store.cancel(request['id'])
            return self.store.snapshot()
        if os.path.lexists(self.store.runtime.with_name('cmprovision-backups')/'pending.json'):
            raise UpdateError('A station backup is being created. Wait for it to finish before checking or changing updates.')
        if action == 'tick':
            task = self.store.scheduled_request()
            if not task: return {}
            from update_system import LinuxSystem
            admission = LinuxSystem(self.store).admission()
            if (admission.get('active') != [] or admission.get('reserved_jobs') != 0
                    or admission.get('usb_prep') is not False):
                return {'waiting': True}
            operation, created = self.store.begin(task[0], schedule=task)
        else:
            operation, created = self.store.begin(request)
        if created:
            try: self.launcher(operation['id'])
            except UpdateError:
                # Keep the allocated ID even when systemd's reply is lost. A second worker
                # or installation is never launched by a replay of this nonce.
                return dict(self.store.snapshot(), id=operation['id'], launch_uncertain=True)
        return dict(self.store.snapshot(), id=operation['id'])
