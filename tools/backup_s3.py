"""Resume a sealed station archive at its acknowledged S3 multipart boundaries."""
import base64
from concurrent.futures import ThreadPoolExecutor
from contextlib import closing, contextmanager
import hashlib
from itertools import islice
from pathlib import Path
import posixpath
import re
import ssl
import uuid

from update_manifest import SHA_RE, UpdateError, canonical_bytes

MIB = 1024**2
PARALLEL_PARTS = 2
MAX_PARTS = 10000


class RetryUpload(UpdateError):
    """Keep the sealed file and checkpoint; reconcile with S3 before another write."""


class _MissingObject(UpdateError):
    pass


class _MissingUpload(UpdateError):
    pass


class _ConditionalConflict(UpdateError):
    pass


def publication_started(checkpoint):
    # Older checkpoints recorded only the start of multipart completion.
    return bool(checkpoint and checkpoint.get('publishing', checkpoint.get('completing', False)))


def _interrupted_tls(error):
    # urllib3 may wrap the socket exception or pass OpenSSL's reason as text.
    causes, seen, interrupted = [getattr(error, 'kwargs', {}).get('error', error)], set(), False
    while causes:
        cause = causes.pop()
        if cause is None or id(cause) in seen: continue
        seen.add(id(cause))
        if isinstance(cause, ssl.SSLCertVerificationError): return False
        if isinstance(cause, (ssl.SSLEOFError, ssl.SSLZeroReturnError, TimeoutError,
                              ConnectionResetError, ConnectionAbortedError, BrokenPipeError)):
            interrupted = True
        if isinstance(cause, BaseException):
            causes.extend((*cause.args, cause.__cause__, cause.__context__, getattr(cause, 'reason', None)))
        elif isinstance(cause, str):
            reason = cause.lower().replace('_', ' ')
            if any(word in reason for word in ('certificate', 'unknown ca', 'hostname mismatch', "doesn't match")):
                return False
            if any(word in reason for word in ('eof', 'connection closed', 'connection was closed', 'connection has been closed',
                                               'connection reset', 'connection aborted', 'broken pipe', 'timed out', 'timeout')):
                interrupted = True
    return interrupted


@contextmanager
def _errors():
    try:
        from botocore import exceptions as sdk
        from urllib3.exceptions import SSLError as HTTPTransportTLS
    except ImportError:
        raise UpdateError('Install python3-botocore to send resumable S3 backups.') from None
    try:
        yield
    except sdk.ClientError as error:
        code = error.response.get('Error', {}).get('Code', '')
        status = error.response.get('ResponseMetadata', {}).get('HTTPStatusCode')
        if code == 'NoSuchUpload' or (code == '404' and error.operation_name in
                ('ListParts', 'UploadPart', 'CompleteMultipartUpload', 'AbortMultipartUpload')):
            raise _MissingUpload('The S3 multipart upload no longer exists. Start a new backup.') from None
        if code in ('NoSuchKey', 'NotFound', '404') and error.operation_name in ('GetObject', 'HeadObject'):
            raise _MissingObject('The backup object is missing from S3.') from None
        if status in (408, 429, 500, 502, 503, 504) or code in (
                'RequestTimeout', 'RequestTimeoutException', 'SlowDown', 'Throttling', 'ServiceUnavailable', 'InternalError'):
            raise RetryUpload('The S3 destination is temporarily unavailable.') from None
        if status in (401, 403) or code in ('AccessDenied', 'InvalidAccessKeyId', 'SignatureDoesNotMatch', 'ExpiredToken'):
            raise UpdateError('The S3 destination rejected the credentials or denied permission for this operation.') from None
        if status in (409, 412):
            raise _ConditionalConflict('The S3 destination object changed during this backup.') from None
        if code == 'NoSuchBucket':
            raise UpdateError('The configured S3 bucket does not exist.') from None
        raise UpdateError('The S3 destination rejected the backup request.') from None
    except (sdk.SSLError, HTTPTransportTLS, ssl.SSLError) as error:
        if _interrupted_tls(error):
            raise RetryUpload('The S3 TLS connection was interrupted.') from None
        raise UpdateError('The S3 TLS connection could not be verified. Check the destination and its CA.') from None
    except (sdk.ConnectionError, sdk.HTTPClientError, sdk.IncompleteReadError):
        raise RetryUpload('The S3 connection was interrupted.') from None
    except sdk.BotoCoreError:
        raise UpdateError('The S3 client could not validate the request or response.') from None


def _client(remote, attempts):
    from botocore.config import Config
    from botocore.session import get_session

    p = remote.profile
    if not p['access_key'] or not p['secret_key']:
        raise UpdateError('Configure the access and secret keys for this S3 destination.')
    config = Config(signature_version='s3v4', connect_timeout=15, read_timeout=60,
        s3={'addressing_style': 'path' if p['path_style'] else 'virtual'},
        retries={'mode': 'standard', 'total_max_attempts': attempts}, ignore_configured_endpoint_urls=True,
        request_checksum_calculation='when_required', response_checksum_validation='when_required')
    return get_session().create_client('s3', region_name=p['region'], endpoint_url=p['endpoint'] or None,
        aws_access_key_id=p['access_key'], aws_secret_access_key=p['secret_key'],
        aws_session_token=p['session_token'] or None, verify=str(remote.directory/'ca.pem') if p['ca_pem'] else True,
        config=config)


def _part_size(size):
    size_in_mib = (size + MAX_PARTS*MIB - 1) // (MAX_PARTS*MIB)
    return max(8, size_in_mib)*MIB


def _check_cancel(canceled):
    if canceled and canceled():
        raise UpdateError('Backup canceled.')


class _Part:
    """Seekable slice for signing and HTTP streaming, even when a part is hundreds of MiB."""
    def __init__(self, source, offset, length, canceled):
        self.source, self.offset, self.length, self.canceled = source, offset, length, canceled
        self.seek(0)

    def tell(self):
        return self.source.tell() - self.offset

    def seek(self, position, whence=0):
        if whence == 1: position += self.tell()
        if whence == 2: position += self.length
        if whence not in (0, 1, 2) or not 0 <= position <= self.length:
            raise UpdateError('Invalid offset into the sealed backup.')
        self.next_cancel_check = position
        self.source.seek(self.offset + position)
        return position

    def read(self, size=-1):
        position = self.tell()
        if position >= self.next_cancel_check:
            _check_cancel(self.canceled)
            self.next_cancel_check = position + MIB
        remaining = self.length - position
        count = remaining if size < 0 else min(remaining, size)
        data = self.source.read(count)
        if len(data) != count:
            raise UpdateError('The sealed backup ended before its recorded size.')
        return data


class _Transfer:
    def __init__(self, remote, name, sealed, checkpoint, reader, writer):
        if (remote.profile['type'] != 's3' or not isinstance(name, str)
                or not re.fullmatch(r'[0-9]{8}T[0-9]{6}Z-[0-9a-f]{32}\.cmpbackup', name)
                or not isinstance(sealed, dict) or type(sealed.get('size')) is not int or sealed['size'] <= 0
                or not isinstance(sealed.get('sha256'), str) or not re.fullmatch(SHA_RE, sealed['sha256'])
                or _part_size(sealed['size']) > 5*1024*MIB):
            raise UpdateError('Invalid sealed S3 backup identity or size.')
        bucket, key = remote.object(name).removeprefix('backup:').split('/', 1)
        self.object = {'Bucket': bucket, 'Key': posixpath.normpath(key)}
        self.marker_object = dict(self.object, Key=self.object['Key']+'.complete.json')
        self.reader, self.writer = reader, writer
        self.size = sealed['size']
        self.marker = dict(schema=1, format='cmprovision-full-backup', archive=name, station_id=remote.station,
                           size=self.size, sha256=sealed['sha256'])
        self.scope = dict(schema=1, namespace=remote.namespace(), key=self.object['Key'], size=self.size, sha256=sealed['sha256'])
        self.checkpoint = checkpoint
        self.part_size = _part_size(self.size)
        if checkpoint is not None:
            if (not isinstance(checkpoint, dict) or any(checkpoint.get(k) != v for k, v in self.scope.items())
                    or not isinstance(checkpoint.get('upload_id'), str) or not 0 < len(checkpoint['upload_id']) <= 4096
                    or not isinstance(checkpoint.get('token'), str) or not re.fullmatch(r'[0-9a-f]{32}', checkpoint['token'])
                    or type(checkpoint.get('completing', False)) is not bool
                    or type(checkpoint.get('publishing', False)) is not bool
                    or (checkpoint.get('publishing') and not checkpoint.get('completing'))
                    or type(checkpoint.get('part_size')) is not int or not 5*MIB <= checkpoint['part_size'] <= 5*1024*MIB
                    or self.size > checkpoint['part_size']*MAX_PARTS):
                raise UpdateError('The saved multipart checkpoint does not match this sealed backup and destination.')
            self.part_size = checkpoint['part_size']

    def receipt(self, sent):
        return dict(self.marker, name=self.marker['archive'], sent_bytes=sent, reused_bytes=self.size-sent)

    def verify(self, canceled=None, progress=None):
        response = self.reader.get_object(**self.object)
        total, digest = 0, hashlib.sha256()
        with closing(response['Body']) as body:
            if progress: progress('verifying', 0, self.size)
            if response['ContentLength'] != self.size:
                raise UpdateError('Remote backup read-back size verification failed.')
            while chunk := body.read(MIB):
                _check_cancel(canceled)
                total += len(chunk)
                if total > self.size:
                    raise UpdateError('Remote backup read-back size verification failed.')
                digest.update(chunk)
                if progress: progress('verifying', total, self.size)
        if total < self.size:
            raise RetryUpload('The S3 connection closed before the complete archive could be read.')
        if digest.hexdigest() != self.marker['sha256']:
            raise UpdateError('Remote backup read-back SHA256 verification failed.')

    def committed(self, progress=None):
        try:
            with _errors():
                response = self.reader.get_object(**self.marker_object)
        except _MissingObject:
            return None
        expected = canonical_bytes(self.marker)
        with closing(response['Body']) as body:
            if response['ContentLength'] != len(expected):
                raise UpdateError('The existing S3 completion marker belongs to a different backup.')
            data = body.read(len(expected)+1)
            if len(data) < len(expected):
                raise RetryUpload('The S3 connection closed while reading the completion marker.')
            if data != expected:
                raise UpdateError('The existing S3 completion marker belongs to a different backup.')
        # A published copy takes precedence over late cancellation or loss of the local spool.
        self.verify(progress=progress)
        return self.receipt(0)

    def owned_object(self):
        try:
            with _errors():
                head = self.reader.head_object(**self.object)
        except _MissingObject:
            return None
        metadata = head.get('Metadata', {})
        if (not self.checkpoint or metadata.get('cmprovision-upload') != self.checkpoint['token']
                or metadata.get('sha256') != self.marker['sha256']):
            raise UpdateError('The destination already contains an object outside this backup upload.')
        return head

    def abort_parts(self):
        try:
            with _errors():
                self.writer.abort_multipart_upload(**self.object, UploadId=self.checkpoint['upload_id'])
        except _MissingUpload:
            pass

    def discard(self):
        receipt = self.committed()
        if receipt or not self.checkpoint or publication_started(self.checkpoint):
            return receipt
        self.abort_parts()
        head = self.owned_object()
        if head:
            self.writer.delete_object(**self.object, IfMatch=head['ETag'])
        return None

    def remember(self, checkpoint, save_checkpoint):
        self.checkpoint = checkpoint
        try: save_checkpoint(checkpoint)
        except Exception:
            raise UpdateError('Could not save the S3 multipart checkpoint on the station.') from None

    def parts(self, path, save_checkpoint, canceled, progress, validate_source=None):
        if self.checkpoint is None:
            token = uuid.uuid4().hex
            result = self.writer.create_multipart_upload(**self.object, ContentType='application/octet-stream',
                Metadata={'sha256': self.marker['sha256'], 'cmprovision-upload': token})
            # No payload is sent until the station durably owns this exact multipart session.
            self.remember(dict(self.scope, part_size=self.part_size, upload_id=result['UploadId'], token=token,
                               completing=False, publishing=False), save_checkpoint)
        upload = dict(self.object, UploadId=self.checkpoint['upload_id'])
        count = (self.size + self.part_size-1) // self.part_size
        def length(number):
            return min(self.part_size, self.size - (number-1)*self.part_size)

        accepted = {}
        for page in self.reader.get_paginator('list_parts').paginate(**upload):
            _check_cancel(canceled)
            for part in page.get('Parts', []):
                number, etag = part.get('PartNumber'), part.get('ETag')
                if (type(number) is not int or not 1 <= number <= count or number in accepted
                        or part.get('Size') != length(number) or not isinstance(etag, str) or not etag):
                    raise UpdateError('The S3 multipart listing conflicts with the sealed backup.')
                accepted[number] = etag
        reused = sum(length(number) for number in accepted)
        done = reused
        if progress: progress('uploading', done, self.size)
        if len(accepted) < count and validate_source:
            validate_source()

        def send(number):
            with Path(path).open('rb') as source:
                body = _Part(source, (number-1)*self.part_size, length(number), canceled)
                digest = hashlib.md5(usedforsecurity=False)
                while chunk := body.read(MIB):
                    digest.update(chunk)
                body.seek(0)
                result = self.writer.upload_part(**upload, PartNumber=number, ContentLength=body.length,
                    ContentMD5=base64.b64encode(digest.digest()).decode('ascii'), Body=body)
            return number, result['ETag']

        missing = (number for number in range(1, count+1) if number not in accepted)
        with ThreadPoolExecutor(max_workers=PARALLEL_PARTS) as pool:
            while batch := list(islice(missing, PARALLEL_PARTS)):
                _check_cancel(canceled)
                for number, etag in pool.map(send, batch):
                    accepted[number] = etag
                    done += length(number)
                    if progress: progress('uploading', done, self.size)
        _check_cancel(canceled)
        parts = [{'PartNumber': n, 'ETag': accepted[n]} for n in range(1, count+1)]
        if not self.checkpoint.get('completing'):
            # Before this durable boundary, offline cancellation need only abort uncommitted parts.
            self.remember(dict(self.checkpoint, completing=True), save_checkpoint)
        self.writer.complete_multipart_upload(**upload, MultipartUpload={'Parts': parts}, IfNoneMatch='*')
        return self.size - reused


@contextmanager
def _transfer(remote, name, sealed, checkpoint):
    with _errors():
        # Reads may back off in the SDK. After an ambiguous write, the worker must query
        # S3 before retrying: retransmitting a part whose acknowledgement was lost wastes bandwidth.
        with closing(_client(remote, 3)) as reader, closing(_client(remote, 1)) as writer:
            yield _Transfer(remote, name, sealed, checkpoint, reader, writer)


def discard(remote, name, sealed, checkpoint):
    """Return a verified receipt if already published; otherwise discard this upload only."""
    with _transfer(remote, name, sealed, checkpoint) as transfer:
        return transfer.discard()


def abort_parts(remote, name, sealed, checkpoint):
    """Release only this multipart session, including after deferred offline cancellation."""
    if checkpoint is not None:
        with _transfer(remote, name, sealed, checkpoint) as transfer:
            transfer.abort_parts()


def upload(remote, name, path, sealed, checkpoint, save_checkpoint, canceled, progress, validate_source=None):
    with _transfer(remote, name, sealed, checkpoint) as transfer:
        receipt = transfer.committed(progress)
        if receipt: return receipt
        # A marker PUT can still be in flight after a negative GET. Finish publication once begun.
        if publication_started(checkpoint):
            canceled = None
        try:
            with _errors():
                _check_cancel(canceled)
                sent = 0
                if not transfer.owned_object():
                    try:
                        with _errors():
                            sent = transfer.parts(path, save_checkpoint, canceled, progress, validate_source)
                    except _MissingUpload:
                        # Completion can win even when the response never reaches the worker.
                        if not transfer.owned_object(): raise
                transfer.verify(canceled, progress)
                _check_cancel(canceled)
                marker = canonical_bytes(transfer.marker)
                if not transfer.checkpoint.get('publishing'):
                    # Once this intent is durable the marker PUT might have succeeded even without a reply.
                    transfer.remember(dict(transfer.checkpoint, completing=True, publishing=True), save_checkpoint)
                try:
                    with _errors():
                        transfer.writer.put_object(**transfer.marker_object, Body=marker, ContentType='application/json',
                            ContentMD5=base64.b64encode(hashlib.md5(marker, usedforsecurity=False).digest()).decode('ascii'),
                            IfNoneMatch='*')
                except _ConditionalConflict:
                    receipt = transfer.committed(progress)
                    if receipt: return receipt
                    raise RetryUpload('Waiting for S3 to resolve the completion marker write.') from None
                return transfer.receipt(sent)
        except RetryUpload:
            raise
        except (UpdateError, OSError):
            receipt = transfer.discard()
            if receipt: return receipt
            raise
