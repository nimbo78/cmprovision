import hashlib
import json
import os
from pathlib import Path
import tempfile
from types import SimpleNamespace
import unittest
from unittest.mock import Mock, patch

from support import ROOT
from test_worker import System
from backup_archive import RESERVE, create, verify_stream
from backup_broker import reconcile
from backup_remote import Remote
from backup_s3 import RetryUpload
from backup_store import BackupStore
from backup_system import LinuxBackupSystem
from backup_worker import Worker
from update_manifest import UpdateError


class ResumableWorkerTest(unittest.TestCase):
    def setUp(self):
        self.root = Path(self.enterContext(tempfile.TemporaryDirectory()))
        self.now = 1800000000
        self.store = self.open_store()
        self.store.configure_password('fixture archive password')
        self.profile = {'type': 's3', 'name': 'Fixture', 'bucket': 'backup-fixture', 'path': 'archives',
                        'access_key': 'fixture-access', 'secret_key': 'fixture-secret', 'endpoint': 'https://s3.example.test'}
        self.target = self.store.save_profile(self.profile)['profiles'][0]['id']
        self.system = System()
        self.system.cleanup = LinuxBackupSystem(self.store, root=self.root).cleanup
        self.system.command = Mock(return_value=SimpleNamespace(stdout='inactive'))
        self.objects = {}
        self.upload = self.enterContext(patch('backup_s3.upload', side_effect=self.publish))
        self.discard = self.enterContext(patch('backup_s3.discard', return_value=None))
        self.enterContext(patch('backup_worker.journal'))

    def open_store(self):
        return BackupStore(self.root/'store', self.root/'run', owner=os.getuid(), clock=lambda: self.now)

    def worker(self):
        def destination(profile, station, directory):
            remote = Remote(profile, station, directory)
            remote.remove = self.objects.pop
            remote.upload = Mock(side_effect=AssertionError('S3 fell back to streaming upload'))
            return remote
        return Worker(self.store, self.system, remote=destination)

    def new_job(self, nonce, target=None):
        return self.store.begin(nonce*64, target or self.target, {'images': False, 'packages': False})[0]['id']

    def publish(self, remote, name, path, sealed, checkpoint, save_checkpoint, canceled, progress, validate_source=None):
        self.assertIsNone(self.store.status()['pending'])
        if validate_source:
            validate_source()
        data = path.read_bytes()
        self.objects[name] = data
        self.objects[name+'.complete.json'] = sealed.copy()
        reused = len(data)//2 if checkpoint else 0
        return dict(sealed, name=name, station_id=remote.station, sent_bytes=len(data)-reused, reused_bytes=reused)

    def existing_backup(self):
        identity = self.new_job('a')
        self.worker().run(identity)
        job = self.store.operation(identity)
        self.assertEqual('succeeded', job['state'], job['message'])
        return self.objects.copy()

    def reconcile_later(self):
        self.now += 86400
        reconcile(self.store, self.system, launcher=self.worker().run)

    def interrupt_with_checkpoint(self, identity, completing=False, publishing=False):
        def disconnected(remote, name, path, sealed, checkpoint, save_checkpoint, canceled, progress, validate_source=None):
            if not checkpoint:
                checkpoint = dict(sealed, namespace=remote.namespace(), upload_id='fixture-multipart', completing=completing)
                if publishing is not None:
                    checkpoint['publishing'] = publishing
                save_checkpoint(checkpoint)
            raise RetryUpload('Connection interrupted.')

        self.upload.side_effect = disconnected
        self.worker().run(identity)
        return self.store.operation(identity)

    def test_retry_reuses_ciphertext_and_parts_while_provisioning_runs(self):
        previous = self.existing_backup()
        self.system.calls.clear()
        identity = self.new_job('b')
        path = self.store.job_dir(identity)/'backup.cmpbackup'
        first_part = {'upload_id': 'fixture-multipart'}
        attempts = []

        def transfer(remote, name, path, sealed, checkpoint, save_checkpoint, canceled, progress, validate_source=None):
            data = path.read_bytes()
            attempts.append((name, data, checkpoint))
            self.assertEqual({'size': len(data), 'sha256': hashlib.sha256(data).hexdigest()}, sealed)
            self.assertEqual(sealed, self.store.operation(identity)['sealed'])
            self.assertIsNone(self.store.status()['pending'])
            self.assertFalse(self.store.pending_file.exists())
            self.assertFalse((self.store.root/'boot-blocked').exists())
            self.assertEqual([self.system.services], [v for k, v in self.system.calls if k == 'resume'])
            if len(attempts) == 1:
                if validate_source:
                    validate_source()
                save_checkpoint(first_part)
                raise RetryUpload('Connection interrupted.')
            return self.publish(remote, name, path, sealed, checkpoint, save_checkpoint, canceled, progress, validate_source)

        self.upload.side_effect = transfer
        self.worker().run(identity)
        self.assertEqual(first_part, self.store.operation(identity).get('multipart'))
        self.assertEqual(previous, self.objects)
        self.assertEqual(0o600, path.stat().st_mode & 0o777)
        for field in ('sealed', 'multipart'):
            self.assertNotIn(field, self.store.status()['operation'])

        self.store = self.open_store()
        self.system.active = [{'serial': 'fixture', 'phase': 'write'}]
        launcher = Mock()
        reconcile(self.store, self.system, launcher=launcher)
        launcher.assert_not_called()
        self.reconcile_later()
        job = self.store.operation(identity)
        self.assertEqual('succeeded', job['state'], job['message'])
        self.assertEqual(2, len(attempts))
        self.assertEqual(attempts[0][:2], attempts[1][:2])
        self.assertFalse(attempts[0][2])
        self.assertEqual(first_part, attempts[1][2])
        name, data, _ = attempts[1]
        self.assertEqual((len(data)-len(data)//2, len(data)//2), (job['sent_bytes'], job['reused_bytes']))
        self.assertEqual({name, name+'.complete.json'}, set(self.objects))
        self.assertEqual([identity], [item['id'] for item in self.store.configuration()['remote_copies']])
        self.assertFalse(path.exists())
        self.assertEqual(['pause', 'collect', 'resume'], [k for k, _ in self.system.calls])

    def test_timer_relaunches_worker_lost_during_upload(self):
        identity = self.new_job('a')
        self.upload.side_effect = SystemExit('worker stopped')
        with self.assertRaises(SystemExit):
            self.worker().run(identity)
        self.assertIsNone(self.store.status()['pending'])
        self.store = self.open_store()
        self.upload.side_effect = self.publish
        self.reconcile_later()
        self.assertEqual('succeeded', self.store.operation(identity)['state'])
        self.assertEqual(['pause', 'collect', 'resume'], [k for k, _ in self.system.calls])

    def test_recovery_releases_maintenance_if_worker_died_just_after_sealing(self):
        identity = self.new_job('a')
        with patch.object(self.system, 'resume', side_effect=SystemExit), self.assertRaises(SystemExit):
            self.worker().run(identity)
        self.assertTrue(self.store.operation(identity).get('sealed'))
        self.assertIsNotNone(self.store.status()['pending'])
        self.upload.assert_not_called()
        self.store = self.open_store()
        self.worker().recover_pending()
        self.assertIsNone(self.store.status()['pending'])
        self.reconcile_later()
        self.assertEqual('succeeded', self.store.operation(identity)['state'])
        self.assertEqual(['pause', 'collect', 'resume'], [k for k, _ in self.system.calls])
        self.upload.assert_called_once()

    def test_interrupted_capture_requires_a_new_backup(self):
        identity = self.new_job('a')
        with patch.object(self.system, 'collect', side_effect=SystemExit), self.assertRaises(SystemExit):
            self.worker().run(identity)
        self.assertFalse(self.store.operation(identity).get('sealed'))
        self.store = self.open_store()
        self.worker().recover_pending()
        self.reconcile_later()
        self.assertEqual('failed', self.store.operation(identity)['state'])
        self.assertIsNone(self.store.status()['pending'])
        self.assertEqual(['pause', 'resume'], [k for k, _ in self.system.calls])
        self.upload.assert_not_called()

    def test_cancel_between_attempts_aborts_only_the_current_upload(self):
        previous = self.existing_backup()
        identity = self.new_job('b')
        first_part = {'upload_id': 'fixture-multipart'}
        aborted = []

        def interrupted(remote, name, path, sealed, checkpoint, save_checkpoint, canceled, progress, validate_source=None):
            if canceled():
                aborted.append((name, checkpoint))
                raise UpdateError('Canceled.')
            save_checkpoint(first_part)
            raise RetryUpload('Connection interrupted.')

        self.upload.side_effect = interrupted
        self.discard.side_effect = lambda remote, name, sealed, checkpoint: aborted.append((name, checkpoint))
        self.worker().run(identity)
        self.store.cancel(identity)
        self.reconcile_later()
        job = self.store.operation(identity)
        self.assertEqual('canceled', job['state'], job['message'])
        self.assertTrue(aborted)
        self.assertTrue(all(attempt == (job['name'], first_part) for attempt in aborted))
        self.assertEqual(previous, self.objects)
        self.assertFalse((self.store.job_dir(identity)/'backup.cmpbackup').exists())

    def test_offline_cancel_frees_slot_and_defers_abort_until_same_destination_succeeds(self):
        previous = self.existing_backup()
        identity = self.new_job('b')
        transfer = self.interrupt_with_checkpoint(identity)
        self.store.cancel(identity)
        self.reconcile_later()
        job = self.store.operation(identity)
        self.assertEqual('canceled', job['state'], job['message'])
        self.assertTrue(job.get('deferred_abort'))
        self.assertNotIn('fixture-secret', json.dumps(job))
        self.assertNotIn('fixture archive password', json.dumps(job))
        self.assertNotIn('deferred_abort', self.store.status()['operation'])
        self.assertFalse((self.store.job_dir(identity)/'backup.cmpbackup').exists())
        self.assertEqual(previous, self.objects)

        self.store = self.open_store()
        self.upload.side_effect = self.publish
        other = dict(self.profile, id='e'*32, path='another-prefix')
        self.store.save_profile(other)
        with patch('backup_s3.abort_parts') as abort:
            foreign_job = self.new_job('c', other['id'])
            self.worker().run(foreign_job)
            self.assertEqual('succeeded', self.store.operation(foreign_job)['state'])
            abort.assert_not_called()
            self.assertTrue(self.store.operation(identity).get('deferred_abort'))

            next_job = self.new_job('d')
            self.worker().run(next_job)
            self.assertEqual('succeeded', self.store.operation(next_job)['state'])
            abort.assert_called_once()
            remote, name, sealed, checkpoint = abort.call_args.args
            self.assertEqual(transfer['snapshot']['station_id'], remote.station)
            self.assertEqual(transfer['multipart']['namespace'], remote.namespace())
            self.assertEqual((transfer['name'], transfer['sealed'], transfer['multipart']), (name, sealed, checkpoint))
        self.assertFalse(self.store.operation(identity).get('deferred_abort'))

    def test_migrated_station_never_aborts_previous_station_upload_in_same_destination(self):
        identity = self.new_job('a')
        self.interrupt_with_checkpoint(identity)
        self.store.cancel(identity)
        self.reconcile_later()
        self.assertEqual('canceled', self.store.operation(identity)['state'])
        self.store.rotate_station_identity()
        self.upload.side_effect = self.publish
        with patch('backup_s3.abort_parts') as abort:
            next_job = self.new_job('b')
            self.worker().run(next_job)
            self.assertEqual('succeeded', self.store.operation(next_job)['state'])
            abort.assert_not_called()

    def test_offline_cancel_after_multipart_completion_discards_unpublished_object_later(self):
        previous = self.existing_backup()
        identity = self.new_job('b')
        transfer = self.interrupt_with_checkpoint(identity, completing=True)
        path = self.store.job_dir(identity)/'backup.cmpbackup'
        name, sealed, checkpoint = transfer['name'], transfer['sealed'], transfer['multipart']
        self.objects[name] = path.read_bytes()
        self.discard.side_effect = RetryUpload('Connection interrupted.')
        self.store.cancel(identity)
        self.reconcile_later()
        job = self.store.operation(identity)
        self.assertEqual('canceled', job['state'], job['message'])
        self.assertTrue(job.get('deferred_abort'))
        self.assertFalse(path.exists())
        self.assertTrue(previous.keys() <= self.objects.keys())
        self.assertIn(name, self.objects)

        def discard(remote, name, sealed, checkpoint):
            self.objects.pop(name)

        self.discard.reset_mock()
        self.discard.side_effect = discard
        self.upload.side_effect = self.publish
        with patch('backup_s3.abort_parts') as abort:
            next_job = self.new_job('c')
            self.worker().run(next_job)
            self.assertEqual('succeeded', self.store.operation(next_job)['state'])
            self.discard.assert_called_once()
            remote, discarded_name, discarded_seal, discarded_checkpoint = self.discard.call_args.args
            self.assertEqual((checkpoint['namespace'], name, sealed, checkpoint),
                             (remote.namespace(), discarded_name, discarded_seal, discarded_checkpoint))
            abort.assert_not_called()
        self.assertNotIn(name, self.objects)
        self.assertFalse(self.store.operation(identity).get('deferred_abort'))

    def test_offline_cancel_after_marker_request_waits_for_verified_receipt(self):
        self.existing_backup()
        for nonce, publishing in (('b', True), ('d', None)):  # Earlier checkpoints only had the completion flag.
            with self.subTest(publishing=publishing):
                self.check_lost_publication(nonce, publishing)

    def check_lost_publication(self, nonce, publishing):
        previous = self.objects.copy()
        identity = self.new_job(nonce)
        transfer = self.interrupt_with_checkpoint(identity, completing=True, publishing=publishing)
        path = self.store.job_dir(identity)/'backup.cmpbackup'
        name, sealed = transfer['name'], transfer['sealed']
        # The destination published its marker immediately before the connection failed.
        self.objects[name] = path.read_bytes()
        self.objects[name+'.complete.json'] = sealed.copy()
        self.store.cancel(identity)
        self.reconcile_later()
        job = self.store.operation(identity)
        self.assertEqual('waiting', job['state'], job['message'])
        self.assertTrue(job['cancel_requested'])
        self.assertEqual(transfer['multipart'], job['multipart'])
        self.assertFalse(job.get('deferred_abort'))
        self.assertTrue(path.is_file())
        self.assertTrue(previous.keys() <= self.objects.keys())
        with self.assertRaises(UpdateError):
            self.new_job('c')

        path.unlink()  # A verified remote marker still resolves the job after the local file is lost.

        def receipt(remote, name, path, sealed, checkpoint, save_checkpoint, canceled, progress, validate_source=None):
            self.assertTrue(canceled())
            self.assertEqual(sealed, self.objects[name+'.complete.json'])
            self.assertEqual(sealed['sha256'], hashlib.sha256(self.objects[name]).hexdigest())
            return dict(sealed, name=name, station_id=remote.station, sent_bytes=0, reused_bytes=sealed['size'])

        self.upload.side_effect = receipt
        self.reconcile_later()
        self.assertEqual('succeeded', self.store.operation(identity)['state'])
        self.assertEqual({name, name+'.complete.json'}, set(self.objects))
        self.assertFalse(path.exists())

    def test_backoff_stops_at_fifteen_minutes_and_permanent_failure_keeps_previous_copy(self):
        previous = self.existing_backup()
        self.system.calls.clear()
        identity = self.new_job('b')
        self.upload.reset_mock()
        self.upload.side_effect = RetryUpload('Connection interrupted.')
        self.worker().run(identity)
        for attempt, delay in enumerate((60, 120, 240, 480, 900, 900), start=1):
            self.now += delay-1
            reconcile(self.store, self.system, launcher=self.worker().run)
            self.assertEqual(attempt, self.upload.call_count)
            self.now += 1
            reconcile(self.store, self.system, launcher=self.worker().run)
            self.assertEqual(attempt+1, self.upload.call_count)
            self.assertEqual(previous, self.objects)
        self.upload.side_effect = UpdateError('Destination rejected the credentials.')
        self.reconcile_later()
        self.assertEqual('failed', self.store.operation(identity)['state'])
        self.assertEqual(previous, self.objects)
        self.assertEqual(['pause', 'collect', 'resume'], [k for k, _ in self.system.calls])
        self.assertFalse((self.store.job_dir(identity)/'backup.cmpbackup').exists())

    def test_sealing_respects_the_disk_reserve_before_upload(self):
        identity = self.new_job('a')
        with patch('backup_archive.shutil.disk_usage', return_value=SimpleNamespace(free=RESERVE)):
            self.worker().run(identity)
        job = self.store.operation(identity)
        self.assertEqual('failed', job['state'])
        self.assertIn('256 MiB', job['message'])
        self.assertIsNone(self.store.status()['pending'])
        self.assertEqual(['pause', 'collect', 'resume'], [k for k, _ in self.system.calls])
        self.upload.assert_not_called()

    def test_damaged_local_archive_never_replaces_the_verified_copy(self):
        previous = self.existing_backup()
        identity = self.new_job('b')
        self.upload.reset_mock()

        def damaged_after_capture(entries, path, *args, **kwargs):
            manifest = create(entries, path, *args, **kwargs)
            with path.open('r+b') as staged:
                staged.seek(-1, os.SEEK_END)
                last = staged.read(1)
                staged.seek(-1, os.SEEK_END)
                staged.write(bytes([last[0] ^ 1]))
            return manifest

        with patch('backup_worker.create', side_effect=damaged_after_capture):
            self.worker().run(identity)
        self.assertEqual('failed', self.store.operation(identity)['state'])
        self.assertEqual(previous, self.objects)
        self.upload.assert_not_called()
        self.assertIsNone(self.store.status()['pending'])

    def legacy_capture(self):
        previous = self.existing_backup()
        identity = self.new_job('b')
        job = self.interrupt_with_checkpoint(identity, completing=True)
        path = self.store.job_dir(identity)/'backup.cmpbackup'
        self.store.mutate(lambda state: state['operations'][identity].pop('seal_authenticated', None))
        self.upload.side_effect = self.publish
        self.now += 86400
        return previous, identity, job, path

    def test_authenticates_an_older_staged_archive_before_resuming(self):
        _, identity, job, _ = self.legacy_capture()
        with patch('backup_worker.verify_stream', wraps=verify_stream) as authenticate:
            self.worker().run(identity)
        authenticate.assert_called_once()
        self.assertEqual('succeeded', self.store.operation(identity)['state'])
        self.assertEqual({job['name'], job['name']+'.complete.json'}, set(self.objects))

    def test_old_digest_of_corrupt_bytes_cannot_authorize_rotation(self):
        previous, identity, job, path = self.legacy_capture()
        path.write_bytes(b'damaged ciphertext')
        self.store.update(identity, sealed=self.worker()._fingerprint(path))
        self.upload.reset_mock()
        self.worker().run(identity)
        self.assertEqual('failed', self.store.operation(identity)['state'])
        self.upload.assert_not_called()
        self.assertEqual(previous, self.objects)
        self.assertEqual(job['multipart'], self.store.operation(identity)['deferred_abort']['checkpoint'])

    def test_legacy_recorded_receipt_missing_its_file_keeps_previous_copy_on_recovery(self):
        previous, identity, job, path = self.legacy_capture()
        receipt = self.publish(Remote(self.profile, job['snapshot']['station_id'], path.parent),
                               job['name'], path, job['sealed'], None, None, None, None)
        receipt['namespace'] = job['multipart']['namespace']
        self.store.record_remote(identity, receipt)
        self.store.mark_pending(identity, self.system.services)
        path.unlink()
        self.worker().recover_pending()
        self.assertEqual('failed', self.store.operation(identity)['state'])
        self.assertTrue(previous.keys() <= self.objects.keys())
        self.assertIsNone(self.store.status()['pending'])


if __name__ == '__main__': unittest.main()
