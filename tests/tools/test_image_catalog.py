import gzip
import io
import sys
import tempfile
import unittest
from pathlib import Path
from unittest.mock import Mock

from botocore.exceptions import ClientError
from cryptography.exceptions import InvalidSignature

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "tools"))
import image_catalog as catalog


class PublisherTest(unittest.TestCase):
    def setUp(self):
        area = tempfile.TemporaryDirectory()
        self.addCleanup(area.cleanup)
        self.path = Path(area.name) / "example.img.gz"
        self.path.write_bytes(gzip.compress(b"image"))
        self.key = catalog.Ed25519PrivateKey.generate()
        self.s3 = Mock()
        self.objects = {}
        self.s3.head_object.side_effect = self.read
        self.s3.get_object.side_effect = self.read
        self.s3.upload_file.side_effect = lambda path, bucket, key: self.objects.update({key: Path(path).read_bytes()})
        self.s3.put_object.side_effect = lambda **kw: self.objects.update({kw['Key']: kw['Body']})

    def read(self, Bucket, Key):
        if Key not in self.objects:
            raise ClientError({'Error': {'Code': 'NoSuchKey'}}, 'GetObject')
        return {'ETag': '"test-etag"', 'Body': io.BytesIO(self.objects[Key])}

    def publish(self, version="1"):
        return catalog.publish(self.s3, "images", "lab", self.key, self.path, version)

    def test_only_verified_bytes_are_listed_and_a_repeat_is_idempotent(self):
        first = self.publish()
        self.assertEqual('*', self.s3.put_object.call_args.kwargs['IfNoneMatch'])
        self.assertEqual(first, self.publish())
        self.s3.put_object.assert_called_once()
        self.s3.upload_file.assert_called_once()
        self.path.write_bytes(gzip.compress(b"next"))
        with self.assertRaises(ValueError):
            self.publish()
        second = self.publish("2")
        self.assertEqual('"test-etag"', self.s3.put_object.call_args.kwargs['IfMatch'])
        rows, _ = catalog.index(self.s3, "images", "lab/catalog.json", self.key.public_key())
        self.assertEqual([second, first], rows)

    def test_corrupt_upload_never_replaces_the_catalog(self):
        self.publish()
        self.path.write_bytes(gzip.compress(b"other"))
        self.s3.upload_file.side_effect = lambda path, bucket, key: self.objects.update({key: b"damaged"})
        with self.assertRaisesRegex(ValueError, 'verification'):
            self.publish("2")
        self.s3.put_object.assert_called_once()

    def test_wrong_signer_and_bad_versions_fail_before_upload(self):
        for version in ('', '../next', 'x' * 65):
            with self.assertRaises(ValueError):
                self.publish(version)
        self.publish()
        self.key = catalog.Ed25519PrivateKey.generate()
        with self.assertRaises(InvalidSignature):
            self.publish("2")
        self.s3.upload_file.assert_called_once()
        self.s3.put_object.assert_called_once()

    def test_keygen_never_replaces_an_existing_private_key(self):
        key = self.path.with_suffix('.key')
        public = catalog.generate(key)
        with self.assertRaises(FileExistsError):
            catalog.generate(key)
        self.assertEqual(public, catalog.encode(catalog.Ed25519PrivateKey.from_private_bytes(key.read_bytes()).public_key().public_bytes_raw()))
