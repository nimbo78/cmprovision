import base64
from contextlib import closing, contextmanager
import hashlib
import importlib.util
import io
import json
import os
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

from support import ROOT
import backup_s3 as s3
from backup_remote import Remote, validate_profile
from update_manifest import UpdateError, canonical_bytes

NAME = '20260101T010203Z-'+'b'*32+'.cmpbackup'
PROFILE = {'type': 's3', 'name': 'Fixture destination', 'bucket': 'backup-fixture', 'path': '/test/archive',
           'access_key': 'fixture-access', 'secret_key': 'fixture-secret'}


class PowerLoss(BaseException):
    """Drop all process-local state without transport cleanup."""


@unittest.skipUnless(importlib.util.find_spec('moto'), 'python3-moto required for the in-memory S3 endpoint')
class ResumeTest(unittest.TestCase):
    def setUp(self):
        from moto import mock_aws
        self.enterContext(mock_aws())
        self.root = Path(self.enterContext(tempfile.TemporaryDirectory()))
        self.path = self.root/'sealed'
        self.saved = self.root/'multipart.json'
        self.profile = validate_profile(PROFILE)
        remote = self.remote()
        self.client = self.enterContext(closing(s3._client(remote, 1)))
        self.client.create_bucket(Bucket=PROFILE['bucket'])
        self.key = remote.object(NAME).split('/', 1)[1]
        self.target = dict(Bucket=PROFILE['bucket'], Key=self.key)
        self.payload(b'sealed ciphertext fixture')

    def remote(self):
        return Remote(self.profile, 'a'*32, self.root)

    def payload(self, data):
        self.path.write_bytes(data)
        self.sealed = {'size': len(data), 'sha256': hashlib.sha256(data).hexdigest()}

    def multipart_payload(self):
        self.payload(b'a'*(8*s3.MIB) + b'b'*(8*s3.MIB) + b'c'*151)

    def checkpoint(self):
        return json.loads(self.saved.read_bytes()) if self.saved.exists() else None

    def run_upload(self, canceled=lambda: False, progress=None, validate_source=None):
        return s3.upload(self.remote(), NAME, self.path, self.sealed, self.checkpoint(),
            lambda checkpoint: self.saved.write_bytes(canonical_bytes(checkpoint)), canceled, progress, validate_source)

    def keys(self):
        return {item['Key'] for item in self.client.list_objects_v2(Bucket=PROFILE['bucket']).get('Contents', [])}

    def active(self):
        return self.client.list_multipart_uploads(Bucket=PROFILE['bucket']).get('Uploads', [])

    @contextmanager
    def intercept(self, **operations):
        # Every restarted worker constructs fresh clients against the same backing store.
        original = s3._client
        def client(remote, attempts):
            instance = original(remote, attempts)
            for operation, hook in operations.items():
                perform = getattr(instance, operation)
                def wrapped(*args, perform=perform, hook=hook, **kwargs):
                    return hook(perform, *args, **kwargs)
                setattr(instance, operation, wrapped)
            return instance
        with patch.object(s3, '_client', client):
            yield

    def lose_part(self, number, exception, history):
        def accepted(perform, **request):
            result = perform(**request)
            history.append(request['PartNumber'])
            if request['PartNumber'] == number:
                raise exception
            return result
        with patch.object(s3, 'PARALLEL_PARTS', 1), self.intercept(upload_part=accepted):
            with self.assertRaises(PowerLoss if isinstance(exception, PowerLoss) else s3.RetryUpload):
                self.run_upload()

    def test_lost_part_ack_reuses_only_accepted_bytes_and_reads_every_listing_page(self):
        from botocore.exceptions import ReadTimeoutError
        self.multipart_payload()
        history, pages = [], []
        self.lose_part(2, ReadTimeoutError(endpoint_url='https://fixture.invalid'), history)
        self.assertEqual(self.checkpoint()['upload_id'], self.active()[0]['UploadId'])

        def list_page(perform, **request):
            pages.append(request.get('PartNumberMarker'))
            return perform(**dict(request, MaxParts=1))
        def send(perform, **request):
            history.append(request['PartNumber'])
            self.assertEqual(base64.b64encode(hashlib.md5(b'c'*151).digest()).decode(), request['ContentMD5'])
            return perform(**request)
        with self.intercept(upload_part=send, list_parts=list_page):
            receipt = self.run_upload()
        self.assertEqual([1, 2, 3], history)
        self.assertEqual([None, 1], pages)
        self.assertEqual((151, 16*s3.MIB), (receipt['sent_bytes'], receipt['reused_bytes']))
        marker_key = self.key+'.complete.json'
        self.assertEqual({self.key, marker_key}, self.keys())
        with closing(self.client.get_object(**dict(self.target, Key=marker_key))['Body']) as body:
            marker = json.load(body)
        self.assertEqual({'archive': NAME, 'format': 'cmprovision-full-backup', 'schema': 1,
                          'station_id': 'a'*32, **self.sealed}, marker)

    def test_interruption_after_one_part_then_new_clients_never_send_it_again(self):
        self.multipart_payload()
        history = []
        self.lose_part(1, PowerLoss(), history)
        self.assertEqual([], list(self.keys()))
        def send(perform, **request):
            history.append(request['PartNumber'])
            return perform(**request)
        with self.intercept(upload_part=send):
            receipt = self.run_upload()
        self.assertCountEqual([1, 2, 3], history)
        self.assertEqual(8*s3.MIB, receipt['reused_bytes'])
        self.assertEqual(self.sealed['size']-8*s3.MIB, receipt['sent_bytes'])

    def test_complete_ack_loss_resumes_with_full_readback_and_zero_upload_bytes(self):
        from botocore.exceptions import ConnectionClosedError
        def dropped(perform, **request):
            self.assertTrue(self.checkpoint()['completing'])
            self.assertFalse(self.checkpoint()['publishing'])
            perform(**request)
            raise ConnectionClosedError(endpoint_url='https://fixture.invalid')
        with self.intercept(complete_multipart_upload=dropped), self.assertRaises(s3.RetryUpload):
            self.run_upload()
        self.assertEqual({self.key}, self.keys())
        self.path.unlink()
        phases = []
        with self.intercept(upload_part=lambda *a, **k: self.fail('unexpected retransmission')):
            result = self.run_upload(progress=lambda *p: phases.append(p),
                                     validate_source=lambda: self.fail('unnecessary local verification'))
        self.assertEqual(0, result['sent_bytes'])
        self.assertIn(('verifying', result['size'], result['size']), phases)

    def test_all_parts_acknowledged_can_be_completed_after_loss_of_local_file(self):
        self.lose_part(1, PowerLoss(), [])
        self.path.unlink()
        self.assertEqual(set(), self.keys())
        result = self.run_upload(validate_source=lambda: self.fail('unnecessary local verification'))
        self.assertEqual((0, self.sealed['size']), (result['sent_bytes'], result['reused_bytes']))
        self.assertEqual({self.key, self.key+'.complete.json'}, self.keys())

    def test_missing_parts_require_source_verification_before_sending(self):
        self.multipart_payload()
        self.lose_part(1, PowerLoss(), [])
        def damaged():
            raise UpdateError('The local sealed file checksum changed.')
        with self.intercept(upload_part=lambda *a, **k: self.fail('sent unverified bytes')):
            with self.assertRaisesRegex(UpdateError, 'checksum changed'):
                self.run_upload(validate_source=damaged)
        self.assertEqual([], self.active())
        self.assertEqual(set(), self.keys())

    def test_tls_eof_during_readback_retries_without_publishing_or_reuploading(self):
        import ssl
        from urllib3.exceptions import SSLError
        class DroppedBody(io.BytesIO):
            def read(self, size=-1):
                raise SSLError(ssl.SSLEOFError(8, 'EOF occurred in violation of protocol'))
        def disconnected(perform, **request):
            result = perform(**request)
            if request['Key'] == self.key:
                result['Body'].close()
                result['Body'] = DroppedBody()
            return result
        with self.intercept(get_object=disconnected), self.assertRaises(s3.RetryUpload):
            self.run_upload()
        self.assertEqual({self.key}, self.keys())
        self.assertTrue(self.checkpoint()['completing'])
        self.assertFalse(self.checkpoint()['publishing'])
        self.assertEqual(0, self.run_upload()['sent_bytes'])

    def test_published_marker_wins_over_cancel_and_missing_local_ciphertext(self):
        def power_loss(perform, **request):
            self.assertTrue(self.checkpoint()['publishing'])
            perform(**request)
            raise PowerLoss()
        with self.intercept(put_object=power_loss), self.assertRaises(PowerLoss):
            self.run_upload()
        self.path.unlink()
        for result in (self.run_upload(canceled=lambda: True),
                       s3.discard(self.remote(), NAME, self.sealed, self.checkpoint())):
            self.assertEqual((0, self.sealed['size']), (result['sent_bytes'], result['reused_bytes']))
        self.assertEqual({self.key, self.key+'.complete.json'}, self.keys())

    def test_wrong_remote_bytes_are_never_published_and_previous_copy_survives(self):
        previous = self.key.replace('b'*32, 'f'*32)
        for key in (previous, previous+'.complete.json'):
            self.client.put_object(**dict(self.target, Key=key), Body=b'older')
        def wrong_bytes(perform, **request):
            result = perform(**request)
            if request['Key'] == self.key:
                result['Body'].close()
                result['Body'] = io.BytesIO(b'x'*result['ContentLength'])
            return result
        with self.intercept(get_object=wrong_bytes), self.assertRaisesRegex(UpdateError, 'SHA256'):
            self.run_upload()
        self.assertEqual({previous, previous+'.complete.json'}, self.keys())
        self.assertEqual([], self.active())

    def test_cancel_before_complete_aborts_the_exact_upload(self):
        self.multipart_payload()
        other = self.client.create_multipart_upload(**dict(self.target, Key=self.key+'.other'))
        self.lose_part(1, PowerLoss(), [])
        self.assertFalse(self.checkpoint()['completing'])
        self.assertFalse(self.checkpoint()['publishing'])
        with self.assertRaisesRegex(UpdateError, 'canceled'):
            self.run_upload(canceled=lambda: True)
        self.assertEqual([other['UploadId']], [item['UploadId'] for item in self.active()])
        self.assertEqual(set(), self.keys())

    def test_deferred_abort_is_scoped_idempotent_and_never_touches_objects(self):
        self.lose_part(1, PowerLoss(), [])
        checkpoint = self.checkpoint()
        other = self.client.create_multipart_upload(**self.target)
        self.client.put_object(**self.target, Body=b'other copy')
        with self.assertRaisesRegex(UpdateError, 'checkpoint does not match'):
            s3.abort_parts(self.remote(), NAME, self.sealed, dict(checkpoint, key='a-different-key'))
        for attempt in range(2):
            s3.abort_parts(self.remote(), NAME, self.sealed, checkpoint)
        self.assertEqual([other['UploadId']], [item['UploadId'] for item in self.active()])
        self.assertEqual({self.key}, self.keys())

    def test_cancel_after_complete_before_marker_removes_our_unpublished_object(self):
        def power_loss(perform, **request):
            perform(**request)
            raise PowerLoss()
        with self.intercept(complete_multipart_upload=power_loss), self.assertRaises(PowerLoss):
            self.run_upload()
        self.assertEqual({self.key}, self.keys())
        with self.assertRaisesRegex(UpdateError, 'canceled'):
            self.run_upload(canceled=lambda: True)
        self.assertEqual(set(), self.keys())

    def test_cancel_after_marker_request_finishes_publication_even_if_marker_is_still_absent(self):
        from botocore.exceptions import ClientError, ReadTimeoutError
        marker = self.key+'.complete.json'
        delayed = {}

        def delay_marker(_perform, **request):
            delayed.update(request)
            raise ReadTimeoutError(endpoint_url='https://fixture.invalid')

        with self.intercept(put_object=delay_marker), self.assertRaises(s3.RetryUpload):
            self.run_upload()
        self.assertTrue(self.checkpoint()['publishing'])
        self.assertEqual({self.key}, self.keys())
        self.path.unlink()

        def conflict(_perform, **request):
            raise ClientError({'Error': {'Code': 'ConditionalRequestConflict'},
                               'ResponseMetadata': {'HTTPStatusCode': 409}}, 'PutObject')

        with self.intercept(put_object=conflict), self.assertRaises(s3.RetryUpload):
            self.run_upload(canceled=lambda: True)
        self.assertEqual({self.key}, self.keys())

        def first_request_finishes(perform, **request):
            self.client.put_object(**delayed)
            return perform(**request)

        with self.intercept(put_object=first_request_finishes):
            result = self.run_upload(canceled=lambda: True)
        self.assertEqual(self.sealed['sha256'], result['sha256'])
        self.assertEqual({self.key, marker}, self.keys())
        self.assertEqual(0, result['sent_bytes'])

    def test_legacy_completion_intent_keeps_the_archive_for_publication(self):
        def stopped(_perform, **request):
            raise PowerLoss()

        with self.intercept(put_object=stopped), self.assertRaises(PowerLoss):
            self.run_upload()
        checkpoint = self.checkpoint()
        del checkpoint['publishing']
        self.saved.write_bytes(canonical_bytes(checkpoint))
        self.assertIsNone(s3.discard(self.remote(), NAME, self.sealed, checkpoint))
        self.assertEqual({self.key}, self.keys())
        self.assertEqual(0, self.run_upload(canceled=lambda: True)['sent_bytes'])
        self.assertEqual({self.key, self.key+'.complete.json'}, self.keys())

    def test_missing_upload_reports_expiration_without_starting_another(self):
        self.lose_part(1, PowerLoss(), [])
        self.client.abort_multipart_upload(**self.target, UploadId=self.checkpoint()['upload_id'])
        with self.intercept(create_multipart_upload=lambda *a, **k: self.fail('started a new upload')):
            with self.assertRaisesRegex(UpdateError, 'no longer exists') as failure:
                self.run_upload()
        self.assertNotIsInstance(failure.exception, s3.RetryUpload)

    def test_transient_service_failure_preserves_checkpoint_then_denial_aborts(self):
        from botocore.exceptions import ClientError
        def rejected(code, status):
            def reject(perform, **request):
                raise ClientError({'Error': {'Code': code, 'Message': 'PRIVATE-SERVICE-DETAIL'},
                    'ResponseMetadata': {'HTTPStatusCode': status}}, 'UploadPart')
            return reject
        with self.intercept(upload_part=rejected('SlowDown', 503)), self.assertRaises(s3.RetryUpload):
            self.run_upload()
        self.assertEqual(self.checkpoint()['upload_id'], self.active()[0]['UploadId'])
        with self.intercept(upload_part=rejected('AccessDenied', 403)), self.assertRaisesRegex(UpdateError, 'permission') as failure:
            self.run_upload()
        self.assertNotIsInstance(failure.exception, s3.RetryUpload)
        self.assertNotIn('PRIVATE-SERVICE-DETAIL', str(failure.exception))
        self.assertEqual([], self.active())

    def test_invalid_remote_part_size_aborts_without_publishing(self):
        self.lose_part(1, PowerLoss(), [])
        self.client.upload_part(**self.target, UploadId=self.checkpoint()['upload_id'], PartNumber=1, Body=b'x')
        with self.assertRaisesRegex(UpdateError, 'listing conflicts'):
            self.run_upload()
        self.assertEqual([], self.active())
        self.assertEqual(set(), self.keys())

    def test_changed_checkpoint_or_foreign_object_is_never_deleted(self):
        self.lose_part(1, PowerLoss(), [])
        checkpoint = self.checkpoint()
        self.saved.write_bytes(canonical_bytes(dict(checkpoint, key='some-other-key')))
        with self.assertRaisesRegex(UpdateError, 'checkpoint does not match'):
            self.run_upload()
        self.assertEqual([checkpoint['upload_id']], [item['UploadId'] for item in self.active()])
        self.saved.write_bytes(canonical_bytes(checkpoint))
        self.client.put_object(**self.target, Body=b'an independent object', Metadata={'sha256': self.sealed['sha256']})
        with self.assertRaisesRegex(UpdateError, 'outside this backup'):
            self.run_upload()
        with closing(self.client.get_object(**self.target)['Body']) as body:
            self.assertEqual(b'an independent object', body.read())


class ClientConfigTest(unittest.TestCase):
    @unittest.skipUnless(importlib.util.find_spec('botocore'), 'python3-botocore required')
    def test_interrupted_tls_is_retryable_and_certificate_errors_are_terminal(self):
        import ssl
        from botocore.exceptions import SSLError
        from urllib3.exceptions import SSLError as WrappedTLS

        nested = WrappedTLS('TLS handshake failed')
        nested.__cause__ = ConnectionResetError('connection reset by peer')
        for reason in (WrappedTLS(ssl.SSLEOFError(8, 'EOF occurred in violation of protocol')), nested,
                       WrappedTLS('TLS/SSL connection has been closed'), WrappedTLS(TimeoutError())):
            for error in (reason, SSLError(endpoint_url='https://fixture.invalid', error=reason)):
                with self.subTest(reason=repr(reason), wrapper=type(error)), self.assertRaises(s3.RetryUpload):
                    with s3._errors(): raise error
        for reason in (WrappedTLS(ssl.SSLCertVerificationError(1, 'certificate rejected')),
                       WrappedTLS('CERTIFICATE_VERIFY_FAILED while connecting to timeout.example.test'),
                       WrappedTLS('TLSV1_ALERT_UNKNOWN_CA'), WrappedTLS('WRONG_VERSION_NUMBER')):
            for error in (reason, SSLError(endpoint_url='https://fixture.invalid', error=reason)):
                with self.subTest(reason=repr(reason), wrapper=type(error)), self.assertRaises(UpdateError) as failure:
                    with s3._errors(): raise error
                self.assertNotIsInstance(failure.exception, s3.RetryUpload)
                self.assertNotIn('fixture.invalid', str(failure.exception))

    def test_large_archive_stays_inside_multipart_limits(self):
        self.assertEqual(8*s3.MIB, s3._part_size(8*s3.MIB*s3.MAX_PARTS))
        for size in (8*s3.MIB*s3.MAX_PARTS+1, 1024**4):
            part = s3._part_size(size)
            self.assertLessEqual((size+part-1)//part, s3.MAX_PARTS)
            self.assertEqual(0, part % s3.MIB)

    @unittest.skipUnless(importlib.util.find_spec('botocore'), 'python3-botocore required')
    def test_credentials_ca_addressing_and_retry_limits_come_from_saved_profile(self):
        with tempfile.TemporaryDirectory() as root:
            profile = validate_profile(dict(PROFILE, session_token='fixture-token', region='test-region',
                endpoint='https://s3.example.test', path_style=False, ca_pem='-----BEGIN CERTIFICATE-----\nfixture\n'))
            with Remote(profile, 'e'*32, root) as remote, patch('botocore.session.get_session') as session:
                with patch.dict(os.environ, {'AWS_ACCESS_KEY_ID': 'ambient-id', 'AWS_SECRET_ACCESS_KEY': 'ambient-secret'}):
                    s3._client(remote, 1)
                options = session.return_value.create_client.call_args.kwargs
                self.assertEqual(('fixture-access', 'fixture-secret', 'fixture-token'),
                    tuple(options[k] for k in ('aws_access_key_id', 'aws_secret_access_key', 'aws_session_token')))
                self.assertEqual('https://s3.example.test', options['endpoint_url'])
                self.assertEqual('test-region', options['region_name'])
                self.assertEqual(profile['ca_pem'], Path(options['verify']).read_text())
                config = options['config']
                self.assertEqual('virtual', config.s3['addressing_style'])
                self.assertEqual('when_required', config.request_checksum_calculation)
                self.assertEqual('when_required', config.response_checksum_validation)
                self.assertTrue(config.ignore_configured_endpoint_urls)
                self.assertEqual({'mode': 'standard', 'total_max_attempts': 1}, config.retries)

    @unittest.skipUnless(importlib.util.find_spec('botocore'), 'python3-botocore required')
    def test_real_sdk_clients_open_and_close_without_network(self):
        with tempfile.TemporaryDirectory() as root:
            profile = validate_profile(dict(PROFILE, endpoint='https://s3.example.test'))
            with Remote(profile, 'e'*32, root) as remote:
                with s3._transfer(remote, NAME, {'size': 1, 'sha256': '1'*64}, None) as transfer:
                    self.assertEqual(3, transfer.reader.meta.config.retries['total_max_attempts'])
                    self.assertEqual(1, transfer.writer.meta.config.retries['total_max_attempts'])
                    self.assertEqual('https://s3.example.test', transfer.writer.meta.endpoint_url)


@unittest.skipUnless(os.environ.get('CMPROVISION_REMOTE_ACCEPTANCE') == '1', 'opt-in loopback endpoint acceptance')
class ProcessRestartTest(unittest.TestCase):
    def test_sigkill_after_one_accepted_part_resumes_from_disk_over_https(self):
        import multiprocessing
        import signal
        import sys
        from test_remote_integration import RemoteIntegrationTest

        if not importlib.util.find_spec('moto'): self.skipTest('python3-moto required')
        fixture = RemoteIntegrationTest()
        self.addCleanup(fixture.doCleanups)
        fixture.setUp()
        fixture.launch([sys.executable, '-c',
            'from moto.server import DomainDispatcherApplication, create_backend_app\n'
            'from werkzeug.serving import make_server\nimport sys\n'
            'make_server("127.0.0.1", int(sys.argv[1]), DomainDispatcherApplication(create_backend_app), '
            'ssl_context=tuple(sys.argv[2:]), threaded=True).serve_forever()',
            str(fixture.port), str(fixture.cert), str(fixture.key)])
        profile = validate_profile(dict(PROFILE, endpoint='https://127.0.0.1:'+str(fixture.port),
            ca_pem=fixture.cert.read_text(), region='us-east-1'))
        root = fixture.root
        saved, accepted, receipt = root/'checkpoint.json', root/'sent', root/'receipt.json'
        path, data = root/'sealed', b'a'*(8*s3.MIB)+b'b'*139
        path.write_bytes(data)
        sealed = {'size': len(data), 'sha256': hashlib.sha256(data).hexdigest()}
        with Remote(profile, 'a'*32, root) as remote, closing(s3._client(remote, 1)) as observer:
            observer.create_bucket(Bucket=PROFILE['bucket'])

        def worker(cut_power):
            original = s3._client
            def client(remote, attempts):
                instance = original(remote, attempts)
                send = instance.upload_part
                def part(**request):
                    result = send(**request)
                    with accepted.open('a') as log:
                        log.write(str(request['PartNumber'])+'\n')
                    if cut_power:
                        os.kill(os.getpid(), signal.SIGKILL)
                    return result
                instance.upload_part = part
                return instance
            with Remote(profile, 'a'*32, root) as remote, patch.object(s3, '_client', client), patch.object(s3, 'PARALLEL_PARTS', 1):
                value = s3.upload(remote, NAME, path, sealed, json.loads(saved.read_bytes()) if saved.exists() else None,
                    lambda checkpoint: saved.write_bytes(canonical_bytes(checkpoint)), lambda: False, None)
                receipt.write_bytes(canonical_bytes(value))

        for cut_power, expected_exit in ((True, -signal.SIGKILL), (False, 0)):
            process = multiprocessing.get_context('fork').Process(target=worker, args=(cut_power,))
            process.start()
            process.join(timeout=60)
            if process.is_alive():
                process.kill()
                process.join()
                self.fail('The isolated multipart worker timed out.')
            self.assertEqual(expected_exit, process.exitcode)
        self.assertEqual(['1', '2'], accepted.read_text().splitlines())
        result = json.loads(receipt.read_bytes())
        self.assertEqual((139, 8*s3.MIB), (result['sent_bytes'], result['reused_bytes']))
        self.assertEqual(sealed['sha256'], result['sha256'])


if __name__ == '__main__': unittest.main()
