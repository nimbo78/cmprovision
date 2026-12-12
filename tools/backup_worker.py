"""One serialized, recoverable backup. Copy failures never repeat or interrupt provisioning."""
from datetime import datetime, timezone
import hashlib
import os
import time

import backup_s3
from backup_archive import create, verify_stream
from backup_policy import safe_open
from backup_remote import Remote, discover_host_key
from backup_store import TERMINAL, BackupBusy
from update_diagnostics import journal
from update_manifest import UpdateError


def boot_recovery(store, system):
    pending = store.configuration()['pending']
    if not pending: return
    store._atomic(store.pending_file, {'schema': 1, 'id': pending['id'], 'at': pending['at']}, 0o644)
    job = store.operation(pending['id'])
    (system.quiesce_restore if job['action'] == 'restore' else system.pause)(pending['services'])
    # Never start Before= services while executing their boot ordering barrier.
    system.command(['/usr/bin/systemd-run', '--quiet', '--collect', '--unit=cmprovision-backup-recovery', '--',
        '/usr/bin/python3', '-I', '/usr/lib/cmprovision/station-backups.py', '--recover'], timeout=8)


class Worker:
    def __init__(self, store, system, remote=Remote):
        self.store, self.system, self.remote = store, system, remote
        self.last_progress = 0

    def canceled(self, identity): return self.store.operation(identity)['cancel_requested']

    def progress(self, identity, phase, done, total):
        if time.monotonic()-self.last_progress >= 1 or total and done == total:
            self.last_progress = time.monotonic()
            messages = {'archiving': 'Building and encrypting the station backup.',
                        'uploading': 'Transferring the encrypted backup.',
                        'verifying': 'Verifying the saved encrypted archive.'}
            self.store.update(identity, state=phase, bytes=done, total=total,
                message=messages[phase])

    def _idle(self):
        value = self.system.admission()
        if type(value) is not dict or type(value.get('active')) is not list or type(value.get('reserved_jobs')) is not int:
            raise UpdateError('The station idle state could not be verified.')
        return not value['active'] and value['reserved_jobs'] == 0

    def _freeze(self, identity):
        try: return self._freeze_locked(identity)
        except BackupBusy:
            self.store.update(identity, state='waiting', message='Waiting for another station operation to finish. No services have been paused.')
            return False

    def _freeze_locked(self, identity):
        with self.system.admission_lock():
            try: self.system.conflicts()
            except UpdateError as error:
                self.store.update(identity, state='waiting', message=str(error)+' Waiting without interrupting the station.')
                return False
            if not self._idle():
                self.store.update(identity, state='waiting', message='Waiting for provisioning and image work to finish. The station has not been paused.')
                return False
            services = self.system.capture_services()
            self.store.mark_pending(identity, services)
            self.system.pause(services)
            if not self._idle(): raise UpdateError('Work started before the backup gate closed; no snapshot was taken.')
        return True

    def run(self, identity):
        try:
            lock = self.store.lock('worker', blocking=False); lock.__enter__()
        except UpdateError: return
        try:
            job = self.store.operation(identity)
            if job['state'] in TERMINAL: return
            try:
                if job.get('sealed'):
                    if self.store.clock() < job.get('retry_at', 0): return
                    if job.get('committed'):
                        self._finish(identity, job['outcome'], 'Remote backup verified and committed.')
                    else:
                        self._upload_s3(job)
                    return
                if job['state'] not in ('queued', 'waiting'): return
                if job['action'] == 'restore':
                    self.store.update(identity, state='recovery-required', message='Administrator restore was interrupted. Inspect it over SSH; no backup or restore was repeated.')
                    return
                if job['cancel_requested']:
                    self.store.update(identity, state='canceled', message='Backup canceled before starting.'); return
                if job['action'] == 'host-key':
                    arguments = job['snapshot']['arguments']
                    keys = discover_host_key(arguments['host'], arguments['port'])
                    self.store.update(identity, state='succeeded', host_keys=keys,
                        message='Host keys read. Compare the fingerprint with the server before explicitly accepting a key.'); return
                if job['action'] == 'test':
                    with self.remote(job['snapshot']['profile'], job['snapshot']['station_id'], self.store.job_dir(identity)) as remote:
                        result = remote.test()
                    self.store.update(identity, state='succeeded', message=result['message']); return
                self._backup(job)
            except backup_s3.RetryUpload as error: self._retry_s3(identity, error)
            except Exception as error: self._failed(identity, error)
        finally: lock.__exit__(None, None, None)

    def _backup(self, job):
        identity = job['id']
        if not self._freeze(identity): return
        directory = self.store.job_dir(identity)
        captured_at = int(self.store.clock())
        self.store.update(identity, state='collecting', captured_at=captured_at, message='Collecting consistent application data and station settings.')
        job = self.store.operation(identity)
        entries, metadata = self.system.collect(job, directory)
        password = job['snapshot']['master_password']
        canceled = lambda: self.canceled(identity)
        if canceled(): raise UpdateError('Backup canceled.')
        name = datetime.fromtimestamp(captured_at, timezone.utc).strftime('%Y%m%dT%H%M%SZ')+'-'+identity+'.cmpbackup'
        self.store.update(identity, state='archiving', message='Building and encrypting the station backup.', name=name)
        receipt = None
        s3 = job['target'] != 'download' and job['snapshot']['profile']['type'] == 's3'
        if s3 or job['target'] == 'download':
            path = directory/'backup.cmpbackup'
            # create reads the input in small tar blocks. Poll the control file at
            # most once a second during capture; check cancellation again at commit.
            last_poll, cancel_seen = 0, False
            def capture_canceled():
                nonlocal last_poll, cancel_seen
                now = time.monotonic()
                if now-last_poll >= 1:
                    last_poll, cancel_seen = now, canceled()
                return cancel_seen
            manifest = create(entries, path, password, metadata,
                progress=lambda done, total: self.progress(identity, 'archiving', done, total), canceled=capture_canceled)
            if s3:
                # The encrypted file AND its directory entry must survive reboot
                # before the state points at this exact ciphertext.
                for parent in (directory, directory.parent):
                    fd = os.open(parent, os.O_DIRECTORY | os.O_NOFOLLOW)
                    try: os.fsync(fd)
                    finally: os.close(fd)
                sealed = self._fingerprint(path)
                # Authenticate the bytes whose digest is about to become the rotation reference.
                if verify_stream(path, password, directory, canceled=capture_canceled) != manifest:
                    raise UpdateError('The staged S3 backup does not match the captured manifest.')
                self.store.update(identity, sealed=sealed, seal_authenticated=True, state='uploading', bytes=0, total=sealed['size'],
                    message='Encrypted backup saved. Resuming station services before upload.')
                self._upload_s3(self.store.operation(identity), checked=True)
                return
            self.store.update(identity, state='verifying', bytes=0, total=0, message='Authenticating the encrypted file by streaming read-back.')
            if verify_stream(path, password, directory, canceled=canceled) != manifest: raise UpdateError('Backup read-back manifest does not match.')
            size = path.stat().st_size
            hashed, fingerprint = 0, hashlib.sha256()
            with path.open('rb') as stream:
                while chunk := stream.read(1024**2):
                    if canceled(): raise UpdateError('Backup canceled.')
                    fingerprint.update(chunk); hashed += len(chunk)
                    self.progress(identity, 'verifying', hashed, size)
            digest = fingerprint.hexdigest()
            size, outcome = path.stat().st_size, 'ready'
        else:
            with self.remote(job['snapshot']['profile'], job['snapshot']['station_id'], directory) as remote:
                receipt = remote.upload(name, lambda sink: create(entries, sink, password, metadata, canceled=canceled), canceled,
                    lambda done, total: self.progress(identity, 'verifying' if total else 'uploading', done, total))
                receipt['namespace'] = remote.namespace()
                self.store.record_remote(identity, receipt)
                digest, size, outcome = receipt['sha256'], receipt['size'], 'succeeded'
        # Commit the copy outcome before service cleanup. Recovery never repeats an already usable copy.
        if not receipt:
            if canceled(): raise UpdateError('Backup canceled.')
            self.store.update(identity, committed=True, committed_at=int(self.store.clock()), outcome=outcome, bytes=size, total=size, sha256=digest,
                expires_at=int(self.store.clock())+3600)
        self._finish(identity, outcome, 'Encrypted backup ready to download.' if outcome == 'ready' else 'Remote backup verified and committed.')

    def _fingerprint(self, path):
        info = self.store._file(path, 0o600)
        if info.st_nlink != 1: raise UpdateError('The staged backup has an unexpected hard link.')
        digest, size = hashlib.sha256(), 0
        with safe_open(path.parent, path.name) as source:
            while chunk := source.read(8 * 1024**2):
                digest.update(chunk)
                size += len(chunk)
        if size != info.st_size: raise UpdateError('The staged backup changed while being checked.')
        return {'size': size, 'sha256': digest.hexdigest()}

    def _release_capture(self, identity):
        pending = self.store.configuration()['pending']
        if pending:
            if pending['id'] != identity: raise UpdateError('Another operation holds station maintenance.')
            self.system.resume(pending['services'])
            with self.system.admission_lock(): self.store.clear_pending(identity)

    def _authenticate_legacy_seal(self, job):
        if not job.get('sealed') or job.get('seal_authenticated'):
            return False
        directory = self.store.job_dir(job['id'])
        path = directory/'backup.cmpbackup'
        try:
            if self._fingerprint(path) != job['sealed']:
                raise UpdateError('The staged file differs from its checkpoint.')
            manifest = verify_stream(path, job['snapshot']['master_password'], directory)
            if (manifest.get('station_id') != job['snapshot']['station_id'] or manifest.get('options') != job['options']
                    or ('created_at' in manifest and manifest['created_at'] != job.get('captured_at', job['created_at']))):
                raise UpdateError('The staged file belongs to a different capture.')
        except (OSError, UpdateError) as error:
            # A pre-release receipt can reflect the same damaged bytes as its old seal.
            # Keep ownership records so a later verified backup can retire these copies.
            checkpoint = job.get('multipart')
            cleanup = None
            if checkpoint and not backup_s3.publication_started(checkpoint):
                cleanup = dict(station_id=job['snapshot']['station_id'], sealed=job['sealed'], checkpoint=checkpoint)
            self.store.update(job['id'], committed=False, outcome='failed', deferred_abort=cleanup)
            raise UpdateError('Could not authenticate the older S3 checkpoint. Previous remote copies were retained. Create a fresh backup.') from error
        self.store.update(job['id'], seal_authenticated=True)
        return True

    def _upload_s3(self, job, checked=False):
        identity = job['id']
        directory = self.store.job_dir(identity)
        # Local plaintext, database copies and leftover transport credentials
        # are no longer needed after sealing. Keep just the encrypted archive.
        self.system.cleanup(directory, keep_download=True)
        try: self._release_capture(identity)
        except UpdateError as error:
            raise backup_s3.RetryUpload('Waiting to restore the captured station services.') from error
        checked = self._authenticate_legacy_seal(job) or checked
        path, sealed = directory/'backup.cmpbackup', job['sealed']
        snapshot = job['snapshot']
        def validate_source():
            if not checked and self._fingerprint(path) != sealed:
                raise UpdateError('The staged encrypted backup checksum changed.')
        with self.remote(snapshot['profile'], snapshot['station_id'], directory) as remote:
            receipt = backup_s3.upload(remote, job['name'], path, sealed, job.get('multipart'),
                lambda state: self.store.update(identity, multipart=state),
                lambda: self.canceled(identity),
                lambda phase, done, total: self.progress(identity, phase, done, total),
                validate_source=validate_source)
            receipt['namespace'] = remote.namespace()
            try: self.store.record_remote(identity, receipt)
            except (OSError, UpdateError) as error:
                raise backup_s3.RetryUpload('Waiting to save the verified remote receipt.') from error
        self._finish(identity, 'succeeded', 'Remote backup verified and committed.')

    def _retry_s3(self, identity, error):
        job = self.store.operation(identity)
        checkpoint = job.get('multipart')
        if job['cancel_requested'] and not backup_s3.publication_started(checkpoint):
            if checkpoint:
                # The completion marker cannot exist. Keep ownership of any
                # parts or unpublished object until this destination is reachable.
                self.store.update(identity, deferred_abort={'station_id': job['snapshot']['station_id'],
                    'sealed': job['sealed'], 'checkpoint': checkpoint},
                    warning='Cleanup of the canceled S3 upload will retry after the next successful backup to this destination.')
            self._finish(identity, 'canceled', 'Backup canceled. The previous verified copy was retained.')
            return
        delay = min(900, max(60, job.get('retry_delay', 0)*2))
        journal(error, identity, job['state'], event='cmprovision-backup-retry')
        self.store.update(identity, state='waiting', retry_delay=delay, retry_at=int(self.store.clock())+delay,
            message=str(error)+' Retrying the same backup in '+str(delay)+' seconds.')

    def _abort_old_parts(self, remote):
        for job in self.store.configuration()['operations'].values():
            saved = job.get('deferred_abort')
            if (saved and saved['station_id'] == remote.station
                    and saved['checkpoint'].get('namespace') == remote.namespace()):
                cleanup = backup_s3.discard if saved['checkpoint'].get('completing') else backup_s3.abort_parts
                cleanup(remote, job['name'], saved['sealed'], saved['checkpoint'])
                self.store.update(job['id'], deferred_abort=None, warning='')

    def _finish(self, identity, outcome, message):
        pending = self.store.configuration()['pending']
        if pending and pending['id'] == identity:
            self.system.resume(pending['services'])
        job = self.store.operation(identity)
        # A terminal job has already attempted retention and discarded its destination snapshot.
        # A retry may still need to release the station's maintenance gate.
        if outcome == 'succeeded' and job['target'] != 'download' and 'snapshot' in job:
            self._authenticate_legacy_seal(job)
            try:
                with self.remote(job['snapshot']['profile'], job['snapshot']['station_id'], self.store.job_dir(identity)) as remote:
                    removed = remote.prune(self.store.configuration()['remote_copies'], 1)
                    self.store.forget_remote(removed)
                    if job['snapshot']['profile']['type'] == 's3':
                        try: self._abort_old_parts(remote)
                        except Exception as error:
                            journal(error, identity, 'multipart-abort', event='cmprovision-backup-retry')
                            self.store.update(identity, warning='Backup verified. Previously canceled S3 parts still await cleanup.')
            except Exception as error:
                journal(error, identity, 'retention', event='cmprovision-backup-failure')
                self.store.update(identity, warning='The new backup is safe, but cleanup of older remote copies failed. Check the backup worker journal.')
        self.system.cleanup(self.store.job_dir(identity), keep_download=outcome == 'ready')
        self.store.update(identity, state=outcome, message=message)
        if pending:
            with self.system.admission_lock(): self.store.clear_pending(identity)
        if outcome == 'ready':
            from backup_retention import prune_downloads
            try: prune_downloads(self.store)
            except (UpdateError, OSError):
                self.store.update(identity, warning='The new backup is safe, but cleanup of older downloads failed.')

    def _failed(self, identity, error):
        job = self.store.operation(identity)
        journal(error, identity, job['state'], event='cmprovision-backup-failure')
        message = str(error) if isinstance(error, UpdateError) else 'Unexpected backup failure ('+type(error).__name__+'). Reference: '+identity+'.'
        if job.get('committed'):
            try:
                self._finish(identity, job['outcome'], 'Backup committed; station cleanup recovered.')
                return
            except Exception as recovery:
                journal(recovery, identity, 'recovery', event='cmprovision-backup-failure')
                self.store.update(identity, state='recovery-required', message='The backup is committed, but station services need recovery. Use SSH/local console.')
                return
        pending = self.store.configuration()['pending']
        try:
            if pending and pending['id'] == identity: self.system.resume(pending['services'])
            self.system.cleanup(self.store.job_dir(identity), keep_download=False)
            self.store.update(identity, state='canceled' if job['cancel_requested'] else 'failed', message=message)
            if pending:
                with self.system.admission_lock(): self.store.clear_pending(identity)
        except Exception as recovery:
            journal(recovery, identity, 'recovery', event='cmprovision-backup-failure')
            self.store.update(identity, state='recovery-required', message=message+' Station service recovery did not complete; use SSH/local console.')

    def recover_pending(self):
        with self.store.lock('worker', blocking=False):
            pending = self.store.configuration()['pending']
            if not pending: return
            identity = pending['id']
            self.store._atomic(self.store.pending_file, {'schema': 1, 'id': identity, 'at': pending['at']}, 0o644)
            job = self.store.operation(identity)
            if job['action'] == 'restore':
                self.system.quiesce_restore(pending['services'])
                self.store.update(identity, state='recovery-required', message='An administrator restore was interrupted. Keep provisioning stopped and run cmprovision-full-restore --recover over SSH.')
                return
            if job.get('committed'):
                try: self._finish(identity, job['outcome'], 'Committed backup retained; interrupted station cleanup recovered.')
                except Exception as error: self._failed(identity, error)
            elif job.get('sealed'):
                try:
                    self._release_capture(identity)
                    self.store.update(identity, state='uploading', message='Resuming the staged S3 backup on the next worker check.')
                except UpdateError as error: self._retry_s3(identity, error)
            else:
                self._failed(identity, UpdateError('The backup was interrupted. No upload or snapshot was repeated; create a fresh backup.'))
