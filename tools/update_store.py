"""Root-owned durable updater state. Web-visible data is a bounded, read-only projection."""
import base64
from contextlib import contextmanager
from datetime import datetime, timedelta
from zoneinfo import ZoneInfo
import copy
import errno
import fcntl
from functools import lru_cache
import hashlib
import json
import os
from pathlib import Path
import re
import stat
import time
import uuid

from update_manifest import COMPONENTS, DEB_VERSION_RE, SHA_RE, UOS_VERSION_RE, UpdateError, canonical_bytes, newer
from update_recovery import write

SNAPSHOT_MESSAGES = {'snapshot-writing': 'Writing the recovery snapshot.',
                     'snapshot-verifying': 'Verifying the recovery snapshot.'}

STATES = frozenset(('queued', 'checking', 'downloading', 'verifying', 'ready', 'preparing',
                    'snapshot-writing', 'snapshot-verifying', 'applying', 'reconnecting',
                    'succeeded', 'rolled-back', 'failed', 'canceled', 'unknown', 'recovery-required'))
TERMINAL = frozenset(('ready', 'succeeded', 'rolled-back', 'failed', 'canceled'))
RECOVERY_TTL = 7*24*60*60
MAX_STATE = 4*1024*1024
ID_RE = r'[0-9a-f]{32}'
NONCE_RE = r'[0-9a-f]{64}'

# Progress updates repeatedly project the same pair of Debian versions.
_newer = lru_cache(maxsize=64)(newer)


def recovery_expired(operation, now):
    expiry = operation.get('recovery_expires_at')
    if expiry is None:
        completed = operation.get('updated_at')
        if type(completed) is not int or completed < 0: return False
        expiry = completed+RECOVERY_TTL
    return type(expiry) is int and expiry >= 0 and now >= expiry


def recovery_component(operation):
    # Older application snapshots may have no explicit component.
    return operation.get('component', 'application')


def latest_recoveries(recoveries):
    # Sequence is durable even if the clock changes or two completions share a second.
    latest = {recovery_component(row): key for key, row in
              sorted(recoveries.items(), key=lambda item: item[1]['sequence'])}
    return {key: recoveries[key] for key in latest.values()}


def offered_release(envelope, context):
    if not envelope: return None
    release = envelope['manifest']
    installed = context.get('cmprovision' if release['component'] == 'application' else 'utility_os_version')
    if installed is None: return release
    if matches(DEB_VERSION_RE, installed) and _newer(release['version'], installed): return release
    return None


def matches(pattern, value):
    return type(value) is str and re.fullmatch(pattern, value) is not None


def validate_schedule(policy):
    if policy is None: return
    if type(policy) is not dict or set(policy) != {'components', 'days', 'start', 'end', 'zone'}:
        raise UpdateError('Invalid update schedule.')
    parts, days = policy['components'], policy['days']
    if (type(parts) is not list or not 1 <= len(parts) <= 2 or not all(type(p) is str and p in COMPONENTS for p in parts)
            or len(parts) != len(set(parts)) or type(days) is not list or not 1 <= len(days) <= 7
            or not all(type(d) is int and 1 <= d <= 7 for d in days) or len(days) != len(set(days))):
        raise UpdateError('Choose components and weekdays for automatic updates.')
    if not all(matches(r'(?:[01][0-9]|2[0-3]):[0-5][0-9]', policy[k]) for k in ('start', 'end')):
        raise UpdateError('Use 24-hour times for the installation window.')
    def minutes(t): return int(t[:2])*60 + int(t[3:])
    if (minutes(policy['end']) - minutes(policy['start'])) % 1440 < 30:
        raise UpdateError('Allow at least 30 minutes for the installation window.')
    if not matches(r'[A-Za-z0-9_+-]+(?:/[A-Za-z0-9_+-]+){0,3}', policy['zone']):
        raise UpdateError('Invalid station time zone.')
    try: ZoneInfo(policy['zone'])
    except (ValueError, KeyError) as error: raise UpdateError('Unknown station time zone.') from error


def schedule_window(policy, now):
    """Local start date owns an overnight window, including a repeated clock hour."""
    if not policy: return None
    local = datetime.fromtimestamp(now, ZoneInfo(policy['zone']))
    start, end, clock = policy['start'], policy['end'], local.strftime('%H:%M')
    day = local.date()
    if start < end:
        if not start <= clock < end: return None
    elif clock < end: day -= timedelta(days=1)
    elif clock < start: return None
    return day.isoformat() if day.isoweekday() in policy['days'] else None


def safe_text(value, limit=600):
    value = str(value).encode('utf-8', 'replace').decode('utf-8')
    value = re.sub(r'\x1b\[[0-?]*[ -/]*[@-~]', '', value)
    value = re.sub(r'[\x00-\x1f\x7f]', ' ', value)
    value = re.sub(r'(?i)(https?://)[^/\s@]+@', r'\1[redacted]@', value)
    value = re.sub(r'(?i)\b(password|token|secret|authorization|app_key)\s*[=:]\s*\S+', r'\1=[redacted]', value)
    return value[:limit]


def validate_request(request):
    if type(request) is not dict or not matches(NONCE_RE, request.get('nonce')):
        raise UpdateError('Invalid update request nonce.')
    action = request.get('action')
    fields = {
        'check': {'action', 'nonce', 'components'},
        'install-fpms': {'action', 'nonce'},
        'download': {'action', 'nonce', 'component', 'tag'},
        'apply': {'action', 'nonce', 'candidate', 'receipt'},
        'activate': {'action', 'nonce', 'selector'},
        'rollback': {'action', 'nonce', 'operation'},
    }
    if type(action) is not str or action not in fields or set(request) != fields[action]:
        raise UpdateError('Invalid update request fields.')
    if action == 'check':
        items = request['components']
        if (type(items) is not list or not 0 < len(items) <= 2 or not all(type(item) is str for item in items)
                or len(set(items)) != len(items) or not set(items) <= set(COMPONENTS)):
            raise UpdateError('Invalid update components.')
    if action == 'download':
        if request['component'] not in COMPONENTS or not matches(r'(?:v[0-9]+\.[0-9]+\.[0-9]+|utility-os-'+UOS_VERSION_RE+r')', request['tag']):
            raise UpdateError('Invalid update release selection.')
        if request['tag'].startswith('v') != (request['component'] == 'application'):
            raise UpdateError('Update component and tag do not match.')
    if action == 'apply' and (not matches(SHA_RE, request['candidate']) or not matches(SHA_RE, request['receipt'])):
        raise UpdateError('Invalid prepared update identifier.')
    if action == 'rollback' and not matches(ID_RE, request['operation']):
        raise UpdateError('Invalid recovery operation identifier.')
    if action == 'activate' and not (request['selector'] == 'bundled-modern'
                                    or matches(r'managed:'+UOS_VERSION_RE, request['selector'])):
        raise UpdateError('Invalid Utility OS selection.')
    return request


class UpdateStore:
    def __init__(self, root='/var/lib/cmprovision-updates', runtime='/run/cmprovision-updates', owner=0, clock=time.time):
        self.root, self.runtime, self.owner, self.clock = Path(root), Path(runtime), owner, clock
        self.private, self.public = self.root/'private', self.root/'public'
        self.payloads = self.private/'payloads'
        self.projection_error = None
        self.state_file, self.pending_file = self.private/'state.json', self.runtime/'pending.json'
        for path, mode in [(self.root, 0o755), (self.private, 0o700), (self.public, 0o755),
                           (self.payloads, 0o700), (self.runtime, 0o755)]:
            self._directory(path, mode)
        with self.lock('control'):
            if not self.state_file.exists() and not self.state_file.is_symlink():
                if self.pending_file.exists() or self.pending_file.is_symlink():
                    raise UpdateError('Update recovery state is missing during maintenance.')
                self._persist({'schema': 1, 'sequence': 0, 'operations': {}, 'requests': {}, 'current': None,
                               'critical': None, 'checks': {}, 'catalogues': {}, 'ready': {}, 'recoveries': {},
                               'context': {}, 'source': {}})

    def _directory(self, path, mode):
        if not path.is_absolute() or '..' in path.parts:
            raise UpdateError('Updater directories must be absolute trusted paths.')
        for current in [*reversed(path.parents), path]:
            try:
                info = current.lstat()
            except FileNotFoundError:
                try:
                    current.mkdir(mode=mode if current == path else 0o755)
                    current.chmod(mode if current == path else 0o755)
                except FileExistsError:
                    pass # Another trusted broker may have initialized this directory concurrently.
                info = current.lstat()
            shared_tmp = current in (Path('/tmp'), Path('/var/tmp')) and info.st_uid == 0 and info.st_mode & stat.S_ISVTX
            if (not stat.S_ISDIR(info.st_mode) or info.st_uid not in (0, self.owner)
                    or (info.st_mode & 0o022 and not shared_tmp)):
                raise UpdateError('Updater directory ownership or permissions are unsafe.')
            if current == path and (info.st_uid != self.owner or stat.S_IMODE(info.st_mode) != mode):
                raise UpdateError('Updater directory ownership or permissions do not match.')

    def _file(self, path, mode=None):
        info = path.lstat()
        if (not stat.S_ISREG(info.st_mode) or info.st_uid != self.owner or info.st_mode & 0o022
                or (mode is not None and stat.S_IMODE(info.st_mode) != mode)):
            raise UpdateError('Updater state file ownership or permissions are unsafe.')
        return info

    @contextmanager
    def lock(self, name, blocking=True):
        if name not in ('control', 'worker'):
            raise UpdateError('Invalid updater lock.')
        path = self.private/(name+'.lock')
        try:
            fd = os.open(path, os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW | os.O_CLOEXEC, 0o600)
        except OSError as error:
            raise UpdateError('Could not open the updater lock safely.') from error
        try:
            self._file(path, 0o600)
            try:
                fcntl.flock(fd, fcntl.LOCK_EX | (0 if blocking else fcntl.LOCK_NB))
            except BlockingIOError as error:
                raise UpdateError('Another update operation is running.') from error
            yield
        finally:
            fcntl.flock(fd, fcntl.LOCK_UN)
            os.close(fd)

    def _atomic(self, path, value, mode):
        if path.exists() or path.is_symlink(): self._file(path)
        raw = canonical_bytes(value)
        if len(raw) > MAX_STATE: raise UpdateError('Updater state exceeds its size limit.')
        temp = path.parent/('.'+path.stem+'.'+uuid.uuid4().hex+'.tmp')
        try:
            fd = os.open(temp, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW | os.O_CLOEXEC, mode)
            with os.fdopen(fd, 'wb') as stream:
                os.fchmod(stream.fileno(), mode)
                stream.write(raw)
                stream.flush()
                os.fsync(stream.fileno())
            os.replace(temp, path)
            directory = os.open(path.parent, os.O_RDONLY | os.O_DIRECTORY | os.O_CLOEXEC)
            try: os.fsync(directory)
            finally: os.close(directory)
        finally:
            if temp.exists(): temp.unlink()

    def _load(self):
        self._file(self.state_file, 0o600)
        try:
            fd = os.open(self.state_file, os.O_RDONLY | os.O_NOFOLLOW | os.O_CLOEXEC)
            with os.fdopen(fd, 'rb') as stream: raw = stream.read(MAX_STATE+1)
            if len(raw) > MAX_STATE: raise UpdateError('Updater state exceeds its size limit.')
            value = json.loads(raw)
        except (OSError, ValueError, RecursionError) as error:
            raise UpdateError('Updater state is unreadable; recovery is required.') from error
        if (type(value) is not dict or type(value.get('schema')) is not int or value.get('schema') != 1
                or type(value.get('operations')) is not dict
                or type(value.get('requests')) is not dict or type(value.get('checks')) is not dict
                or type(value.get('catalogues')) is not dict or type(value.get('ready')) is not dict
                or type(value.get('recoveries')) is not dict):
            raise UpdateError('Updater state schema is invalid; recovery is required.')
        return value

    def _public_operation(self, operation, history=False):
        keys = {'id', 'action', 'component', 'components', 'version', 'state', 'created_at', 'updated_at',
                'downloaded', 'total', 'message', 'cancel_requested', 'diagnostic', 'recovery_diagnostic', 'recovery_expires_at'}
        if not history: keys |= {'log'}
        result = {key: copy.deepcopy(value) for key, value in operation.items() if key in keys}
        if operation.get('schedule_window'): result['scheduled'] = True
        previous = operation.get('previous', {})
        if previous:
            if operation.get('component') == 'utility-os' and previous.get('utility_selector') == 'bundled-modern':
                result['previous_bundled'] = True
            result['previous_version'] = safe_text(previous.get('cmprovision') if operation.get('component') == 'application'
                else previous.get('utility_os_label', previous.get('utility_os_version', 'previous')))
        return result

    def reserve_journal(self):
        # A full snapshot filesystem must not prevent the next atomic journal write
        # that records failure and reopens admission. Called under the worker lock.
        path = self.private/'journal.reserve'
        try:
            fd = os.open(path, os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW | os.O_CLOEXEC, 0o600)
            with os.fdopen(fd, 'r+b') as stream:
                self._file(path, 0o600)
                if os.fstat(fd).st_nlink != 1: raise UpdateError('The updater journal reserve is unsafe.')
                try:
                    os.posix_fallocate(fd, 0, MAX_STATE)
                except OSError as error:
                    if error.errno not in (errno.EOPNOTSUPP, errno.ENOSYS): raise
                    stream.write(bytes(MAX_STATE))
                    stream.flush()
                os.fsync(fd)
        except OSError as error:
            if error.errno in (errno.ENOSPC, errno.EDQUOT):
                raise UpdateError('Not enough free space for the updater journal in '+str(self.private)+'.') from error
            raise

    def release_journal(self):
        path = self.private/'journal.reserve'
        try: self._file(path, 0o600)
        except FileNotFoundError: return False
        path.unlink()
        return True

    def _projection(self, state, *, reveal_committed=False):
        critical = state['critical']

        def display(operation, history=False):
            result = self._public_operation(operation, history=history)
            # The boot guard needs the committed result before services can resume.
            if (not reveal_committed and critical and critical['id'] == operation['id']
                    and operation['state'] in TERMINAL):
                result.update(state='finalizing', message='Resuming station services and refreshing installed versions.')
            return result

        operations = state['operations']
        current = operations.get(state['current'])
        context = state['context']
        checks = {}
        for component, check in state['checks'].items():
            envelope = state['catalogues'].get(check.get('id'))
            release = offered_release(envelope, context)
            checks[component] = dict(check, release=release,
                incompatible=check.get('incompatible') if release else None)
        ready = []
        for identity, receipt in state['ready'].items():
            envelope = state['catalogues'].get(identity)
            release = offered_release(envelope, context)
            if release:
                ready.append({'id': identity, 'release': release,
                              'receipt': receipt['fingerprint'],
                              'plan': receipt.get('plan', []), 'prepared_at': receipt.get('prepared_at')})
        return {'schema': 1, 'installed': {'application': context.get('cmprovision'),
                 'fpms': context.get('fpms_version'), 'utility-os': context.get('utility_os_label', context.get('utility_os_version')),
                 'utility_selector': context.get('utility_selector')}, 'source': state['source'], 'checks': checks,
                'ready': ready, 'pending': copy.deepcopy(critical), 'schedule': copy.deepcopy(state.get('schedule')),
                'schedule_revision': state.get('schedule_revision'),
                'recoveries': [display(op, history=True) for op in sorted(state['recoveries'].values(),
                    key=lambda item: item['sequence'], reverse=True)],
                'operation': display(current) if current else None,
                'history': [display(op, history=True) for op in sorted(operations.values(),
                    key=lambda item: item['sequence'], reverse=True)[:10]]}

    def _persist(self, state):
        try:
            self._atomic(self.state_file, state, 0o600)
        except OSError as error:
            if error.errno not in (errno.ENOSPC, errno.EDQUOT) or not self.release_journal(): raise
            self._atomic(self.state_file, state, 0o600)
        # A failed UI projection is not a failed durable transaction. In particular, do not repeat or roll back
        # an accepted install just because its status file could not be refreshed. The broker can read private state.
        try:
            projection = self._projection(state)
            self._atomic(self.public/'status.json', projection, 0o644)
            hint = self.runtime/'snapshot-phase.txt'
            operation = projection['operation'] or {}
            message = SNAPSHOT_MESSAGES.get(operation.get('state')) if projection['pending'] else None
            if message:
                write(hint, message.encode(), 0o644)
            else:
                hint.unlink(missing_ok=True)
            self.projection_error = None
        except (OSError, UpdateError):
            self.projection_error = 'The read-only update status projection could not be refreshed.'

    def _mutate(self, action):
        with self.lock('control'):
            state = self._load()
            result = action(state)
            self._persist(state)
            return copy.deepcopy(result)

    def snapshot(self, *, reveal_committed=False):
        with self.lock('control'):
            return self._projection(self._load(), reveal_committed=reveal_committed)

    def operation(self, identity):
        if not matches(ID_RE, identity): raise UpdateError('Invalid update operation identifier.')
        with self.lock('control'):
            state = self._load()
            value = state['operations'].get(identity) or state['recoveries'].get(identity)
            if value is None: raise UpdateError('Update operation was not found.')
            return copy.deepcopy(value)

    def set_schedule(self, policy, revision):
        validate_schedule(policy)
        def action(state):
            if state['critical']: raise UpdateError('Wait for maintenance to finish before changing the schedule.')
            if revision != state.get('schedule_revision'):
                raise UpdateError('The update schedule changed. Review the current schedule before saving again.')
            if policy != state.get('schedule'):
                state['schedule'] = policy
                state['schedule_revision'] = uuid.uuid4().hex
                state['schedule_runs'] = {}
        self._mutate(action)

    def _scheduled(self, state):
        policy = state.get('schedule')
        day = schedule_window(policy, self.clock())
        if not day or state['critical']: return None
        current = state['operations'].get(state['current'])
        if current and current['state'] not in TERMINAL: return None
        for part in ('application', 'utility-os'):
            if part not in policy['components']: continue
            run = state.get('schedule_runs', {}).get(part, {})
            if run.get('day') != day:
                task = {'action': 'check', 'components': [part]}
            else:
                op = state['operations'].get(run['id'])
                if not op or op.get('cancel_requested') or op['state'] not in ('succeeded', 'ready') or op['action'] == 'apply': continue
                check = state['checks'].get(part, {})
                candidate = check.get('id')
                release = offered_release(state['catalogues'].get(candidate), state['context'])
                if not release or check.get('error') or check.get('incompatible'): continue
                if op['action'] == 'check':
                    task = {'action': 'download', 'component': part, 'tag': release['tag']}
                else:
                    receipt = state['ready'].get(candidate)
                    if not receipt or run.get('candidate') != candidate or op['state'] != 'ready': continue
                    task = {'action': 'apply', 'candidate': candidate, 'receipt': receipt['fingerprint']}
            task['nonce'] = hashlib.sha256(':'.join((state['schedule_revision'], day, part, task['action'])).encode()).hexdigest()
            return task, part, day

    def scheduled_request(self):
        with self.lock('control'): return self._scheduled(self._load())

    def _require_window(self, state, operation):
        if operation.get('schedule_window') and (operation['schedule_revision'] != state.get('schedule_revision')
                or schedule_window(state.get('schedule'), self.clock()) != operation['schedule_window']):
            raise UpdateError('The automatic update window ended or the schedule changed.')

    def require_window(self, identity):
        with self.lock('control'):
            state = self._load()
            self._require_window(state, state['operations'][identity])

    def begin(self, request, *, schedule=None):
        validate_request(request)
        digest = hashlib.sha256(canonical_bytes(request)).hexdigest()
        def action(state):
            if schedule and (request != schedule[0] or self._scheduled(state) != schedule):
                raise UpdateError('The scheduled operation changed. Wait for the next timer check.')
            previous = state['requests'].get(request['nonce'])
            if previous:
                if previous['hash'] != digest: raise UpdateError('Update nonce was used for a different request.')
                operation = state['operations'].get(previous['id']) or state['recoveries'].get(previous['id'])
                if operation is None: raise UpdateError('This operation is archived and cannot be repeated.')
                return operation, False
            current = state['operations'].get(state['current'])
            if (state['critical'] or self.pending_file.exists() or self.pending_file.is_symlink()
                    or current and current['state'] not in TERMINAL):
                raise UpdateError('Another update operation is running or needs recovery.')
            # Check expiry at admission, even if housekeeping has not run. An accepted
            # rollback keeps its source through completion, including after a reboot.
            if request['action'] == 'rollback':
                selected = state['recoveries'].get(request['operation'])
                if selected and recovery_expired(selected, self.clock()):
                    raise UpdateError('The selected recovery point has expired.')
            # A terminal result is published before its worker releases cleanup resources.
            # New nonces must not launch a child that would immediately lose that worker lock.
            with self.lock('worker', blocking=False): pass
            state['sequence'] += 1
            identity = uuid.uuid4().hex
            operation = {'id': identity, 'request': request, 'action': request['action'], 'state': 'queued',
                         'created_at': int(self.clock()), 'updated_at': int(self.clock()),
                         'sequence': state['sequence'], 'downloaded': 0, 'total': 0, 'log': [], 'cancel_requested': False}
            for key in ('component', 'components'):
                if key in request: operation[key] = request[key]
            if schedule:
                _, part, day = schedule
                operation.update(component=part, schedule_window=day, schedule_revision=state['schedule_revision'])
                candidate = state['checks'].get(part, {}).get('id')
                if request['action'] == 'download': operation['expected_candidate'] = candidate
                state['schedule_runs'][part] = {'id': identity, 'day': day, 'candidate': candidate}
            state['operations'][identity] = operation
            state['requests'][request['nonce']] = {'hash': digest, 'id': identity, 'sequence': state['sequence']}
            state['current'] = identity
            if len(state['operations']) > 40:
                for old in sorted(state['operations'].values(), key=lambda item: item['sequence'])[:-40]:
                    if old['id'] != identity and old['state'] in TERMINAL:
                        state['operations'].pop(old['id'])
            if len(state['requests']) > 4096:
                state['requests'] = dict(sorted(state['requests'].items(), key=lambda item: item[1]['sequence'])[-4096:])
            return operation, True
        return self._mutate(action)

    def update(self, identity, **changes):
        if not matches(ID_RE, identity): raise UpdateError('Invalid update operation identifier.')
        if 'state' in changes and changes['state'] not in STATES: raise UpdateError('Invalid update operation state.')
        for key in ('downloaded', 'total'):
            if key in changes and (type(changes[key]) is not int or not 0 <= changes[key] <= 2*1024**3):
                raise UpdateError('Invalid update progress.')
        if 'message' in changes: changes['message'] = safe_text(changes['message'])
        if 'log' in changes: changes['log'] = [safe_text(line) for line in changes['log']][-20:]
        def action(state):
            operation = state['operations'].get(identity)
            if operation is None: raise UpdateError('Update operation was not found.')
            # cancel() shares this lock. An accepted request must win the race with
            # completion, scheduled follow-up, and the first non-cancelable step.
            if operation['cancel_requested'] and changes.get('state') in ('ready', 'succeeded', 'preparing', 'applying'):
                raise UpdateError('Update operation canceled.')
            completed = operation.get('updated_at') if operation['state'] == 'succeeded' else int(self.clock())
            operation.update(changes, updated_at=int(self.clock()))
            # Never undo an operator's rollback or retry a rolled-back package every night.
            if state.get('schedule') and (changes.get('state') == 'rolled-back' or
                    (changes.get('state') == 'succeeded' and operation['action'] == 'rollback')):
                state['schedule'] = None
                state['schedule_revision'] = uuid.uuid4().hex
                state['schedule_runs'] = {}
                operation['message'] = safe_text('Automatic installation disabled after rollback. '+operation.get('message', ''))
            if operation['downloaded'] > operation['total']: raise UpdateError('Update progress exceeds its total.')
            if operation['state'] == 'succeeded' and (operation.get('backup') or operation.get('previous')):
                if type(completed) is int and completed >= 0:
                    operation.setdefault('recovery_expires_at', completed+RECOVERY_TTL)
                state['recoveries'][identity] = copy.deepcopy(operation)
                state['recoveries'] = latest_recoveries(state['recoveries'])
            return operation
        return self._mutate(action)

    def cancel(self, identity):
        def action(state):
            operation = state['operations'].get(identity)
            if (not operation or operation['state'] not in ('queued', 'checking', 'downloading', 'verifying')
                    or state['critical']):
                raise UpdateError('This operation can no longer be canceled.')
            operation['cancel_requested'] = True
        return self._mutate(action)

    def mark_pending(self, identity):
        def action(state):
            if identity != state['current'] or identity not in state['operations']:
                raise UpdateError('Only the current update may enter maintenance.')
            if state['critical'] and state['critical']['id'] != identity:
                raise UpdateError('Another update is already in maintenance.')
            # Boot recovery must remain possible after the installation window ends.
            if not state['critical']: self._require_window(state, state['operations'][identity])
            state['critical'] = {'id': identity, 'at': int(self.clock()), 'schema': 1}
            return state['critical']
        pending = self._mutate(action)
        self._atomic(self.pending_file, pending, 0o644)

    def clear_pending(self, identity, *, context=None, source=None):
        with self.lock('control'):
            state = self._load()
            operation = state['operations'].get(identity)
            if not operation or operation['state'] not in TERMINAL:
                raise UpdateError('An unresolved update cannot leave maintenance.')
            if state['critical'] and state['critical']['id'] != identity:
                raise UpdateError('Another update owns maintenance.')
            if self.pending_file.exists() or self.pending_file.is_symlink():
                self._file(self.pending_file, 0o644)
                self.pending_file.unlink()
                fd = os.open(self.runtime, os.O_RDONLY | os.O_DIRECTORY)
                try: os.fsync(fd)
                finally: os.close(fd)
            # A crash before this private commit still has durable maintenance state,
            # so boot recovery can recreate the runtime gate and finish committed cleanup.
            if context is not None: state['context'] = context
            if source is not None: state['source'] = source
            state['critical'] = None
            self._persist(state)

    def metadata(self, context, source):
        return self._mutate(lambda state: state.update(context=context, source=source))

    def catalogue(self, identity):
        if not matches(SHA_RE, identity): raise UpdateError('Invalid update catalogue identifier.')
        with self.lock('control'):
            value = self._load()['catalogues'].get(identity)
            if value is None: raise UpdateError('Verified update catalogue was not found.')
            return copy.deepcopy(value)

    def record_check(self, component, envelope=None, error=None):
        if component not in COMPONENTS: raise UpdateError('Unknown update component.')
        if envelope:
            try:
                raw = base64.b64decode(envelope['raw'], validate=True)
                signature = base64.b64decode(envelope['signature'], validate=True)
            except (ValueError, KeyError) as failure:
                raise UpdateError('Invalid verified update envelope.') from failure
            if hashlib.sha256(raw).hexdigest() != envelope['id'] or not signature:
                raise UpdateError('Verified catalogue identifier does not match.')
        def action(state):
            now = int(self.clock())
            previous = state['checks'].get(component, {})
            if error:
                # Older entries have only checked_at for their last successful check.
                verified_at = previous.get('verified_at', previous.get('checked_at') if not previous.get('error') else None)
                state['checks'][component] = dict(previous, checked_at=now, verified_at=verified_at, error=safe_text(error))
                return
            identity = envelope['id'] if envelope else None
            if envelope: state['catalogues'][identity] = envelope
            state['checks'][component] = {'id': identity, 'checked_at': now, 'verified_at': now,
                'error': None, 'incompatible': envelope.get('incompatible') if envelope else None}
        return self._mutate(action)

    def cache_catalogue(self, envelope):
        try:
            raw = base64.b64decode(envelope['raw'], validate=True)
            valid = matches(SHA_RE, envelope['id']) and hashlib.sha256(raw).hexdigest() == envelope['id']
        except (KeyError, ValueError, TypeError) as error:
            raise UpdateError('Invalid verified update envelope.') from error
        if not valid: raise UpdateError('Verified catalogue identifier does not match.')
        return self._mutate(lambda state: state['catalogues'].update({envelope['id']: envelope}))

    def payload_dir(self, identity):
        if not matches(SHA_RE, identity): raise UpdateError('Invalid download directory identifier.')
        path = self.payloads/identity
        self._directory(path, 0o700)
        return path

    def save_receipt(self, identity, receipt):
        def action(state):
            if identity not in state['catalogues']: raise UpdateError('Prepared update has no verified catalogue.')
            value = {key: copy.deepcopy(value) for key, value in receipt.items() if key != 'fingerprint'}
            value.update(prepared_at=int(self.clock()), manifest_id=identity)
            value['fingerprint'] = hashlib.sha256(canonical_bytes(value)).hexdigest()
            state['ready'] = {key: item for key, item in state['ready'].items()
                              if item.get('component') != value['component'] or key == identity}
            state['ready'][identity] = value
        return self._mutate(action)

    def consume_receipt(self, identity):
        return self._mutate(lambda state: state['ready'].pop(identity, None))

    def receipt(self, identity):
        if not matches(SHA_RE, identity): raise UpdateError('Invalid prepared update identifier.')
        with self.lock('control'):
            value = self._load()['ready'].get(identity)
            if value is None: raise UpdateError('Prepared update was not found; download it first.')
            return copy.deepcopy(value)
