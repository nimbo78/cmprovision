#!/usr/bin/env python3
"""Publish a compressed image from a trusted PC. Stations need only read access."""

import argparse
import base64
import hashlib
import json
import os
from pathlib import Path
import re
import sys

from botocore.exceptions import BotoCoreError, ClientError
from cryptography.exceptions import InvalidSignature
from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PrivateKey

LIMIT = 131072


class CatalogError(ValueError):
    """Only fixed operator messages, never SDK responses or configuration values."""


def encode(data):
    return base64.b64encode(data).decode('ascii')


def generate(path):
    key = Ed25519PrivateKey.generate()
    with open(path, 'xb', opener=lambda name, flags: os.open(name, flags, 0o600)) as file:
        file.write(key.private_bytes_raw())
    return encode(key.public_key().public_bytes_raw())


def validate(row):
    if (not isinstance(row, dict) or set(row) != {'filename', 'version', 'size', 'sha256'}
            or not re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9_.+-]{0,179}\.(gz|xz|bz2|zip)', row['filename'])
            or not re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9_.+-]{0,63}', row['version'])
            or type(row['size']) is not int or row['size'] < 1
            or not re.fullmatch(r'[0-9a-f]{64}', row['sha256'])):
        raise CatalogError('Invalid filename, version, file size or SHA-256.')


def index(client, bucket, name, key):
    try:
        data = client.get_object(Bucket=bucket, Key=name)
    except ClientError as error:
        if error.response['Error']['Code'] == 'NoSuchKey':
            return [], {'IfNoneMatch': '*'}
        raise
    with data['Body'] as stream:
        raw = stream.read(LIMIT + 1)
    if len(raw) > LIMIT:
        raise CatalogError('The existing catalog exceeds 128 KiB.')
    envelope = json.loads(raw)
    body = base64.b64decode(envelope['payload'], validate=True)
    key.verify(base64.b64decode(envelope['signature'], validate=True), body)
    payload = json.loads(body)
    rows = payload['images']
    if payload['schema'] != 1 or not isinstance(rows, list) or len(rows) > 200:
        raise CatalogError('Unsupported catalog format or too many versions.')
    for row in rows:
        validate(row)
    if len({(r['filename'], r['version']) for r in rows}) != len(rows):
        raise CatalogError('Duplicate versions in the existing catalog.')
    return rows, {'IfMatch': data['ETag']}


def digest(stream):
    result = hashlib.sha256()
    size = 0
    while block := stream.read(1024 * 1024):
        result.update(block)
        size += len(block)
    return result.hexdigest(), size


def publish(client, bucket, prefix, key, path, version):
    if not re.fullmatch(r'[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*', prefix) or len(prefix) > 512:
        raise CatalogError('Invalid S3 prefix.')
    name = prefix + '/catalog.json'
    with path.open('rb') as stream:
        sha, size = digest(stream)
    row = dict(filename=path.name, version=version, size=size, sha256=sha)
    validate(row)
    rows, condition = index(client, bucket, name, key.public_key())
    for old in rows:
        if old['filename'] == path.name and old['version'] == version and old != row:
            raise CatalogError('This filename and version already refer to different bytes. Choose another version.')
    if row not in rows and len(rows) >= 200:
        raise CatalogError('The catalog already contains 200 versions.')
    body = json.dumps({'schema': 1, 'images': [row] + rows}, separators=(',', ':')).encode()
    signed = json.dumps({'payload': encode(body), 'signature': encode(key.sign(body))}).encode()
    if len(signed) > LIMIT and row not in rows:
        raise CatalogError('The new catalog would exceed 128 KiB.')

    # A failed publication can leave an object but never a reference to unverified bytes.
    obj = prefix + '/objects/' + sha
    try:
        client.head_object(Bucket=bucket, Key=obj)
    except ClientError as error:
        if error.response['Error']['Code'] not in ('404', 'NoSuchKey'):
            raise
        client.upload_file(str(path), bucket, obj)
    with client.get_object(Bucket=bucket, Key=obj)['Body'] as remote:
        if digest(remote) != (sha, size):
            raise CatalogError('Read-back verification failed. Check the stored object before retrying.')
    if row not in rows:
        client.put_object(Bucket=bucket, Key=name, Body=signed, ContentType='application/json', **condition)
    return row


def connect(profile):
    import boto3
    from botocore.config import Config

    if (not re.fullmatch(r'https://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?', profile['endpoint'])
            or not re.fullmatch('[a-z0-9-]{1,63}', profile['region'])
            or not re.fullmatch(r'[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]', profile['bucket'])
            or not os.environ.get('S3_ACCESS_KEY') or not os.environ.get('S3_SECRET_KEY')):
        raise CatalogError('Check the HTTPS endpoint, bucket, region and S3 environment variables.')
    return boto3.client('s3', endpoint_url=profile['endpoint'], region_name=profile['region'],
                        aws_access_key_id=os.environ['S3_ACCESS_KEY'], aws_secret_access_key=os.environ['S3_SECRET_KEY'],
                        config=Config(signature_version='s3v4', s3={'addressing_style': 'path'},
                                      ignore_configured_endpoint_urls=True, request_checksum_calculation='when_required',
                                      response_checksum_validation='when_required'))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest='command', required=True)
    commands.add_parser('keygen').add_argument('key', type=Path)
    put = commands.add_parser('publish')
    put.add_argument('--profile', type=Path, required=True)
    put.add_argument('--key', type=Path, required=True)
    put.add_argument('--version', required=True)
    put.add_argument('image', type=Path)
    args = parser.parse_args()
    if args.command == 'keygen':
        print(generate(args.key))
        return
    from boto3.exceptions import S3UploadFailedError

    profile = json.loads(args.profile.read_text(encoding='utf-8-sig'))
    key = Ed25519PrivateKey.from_private_bytes(args.key.read_bytes())
    if encode(key.public_key().public_bytes_raw()) != profile['public_key']:
        raise CatalogError('The signing key does not match the public key in the profile.')
    try:
        row = publish(connect(profile), profile['bucket'], profile['prefix'], key, args.image, args.version)
    except S3UploadFailedError:
        raise CatalogError('Upload failed. The catalog was not updated.') from None
    print(row['filename'], row['version'], row['size'], row['sha256'])


if __name__ == '__main__':
    try:
        main()
    except InvalidSignature:
        sys.exit('Catalog signature mismatch. Check the signing key.')
    except CatalogError as exc:
        sys.exit(str(exc))
    except FileExistsError:
        sys.exit('Key file exists. Choose a new path or keep using the existing key.')
    except ClientError as exc:
        sys.exit('S3 request failed (HTTP %s). On a conflict, refresh and retry.' % exc.response['ResponseMetadata']['HTTPStatusCode'])
    except (OSError, KeyError, TypeError, ValueError, BotoCoreError, RuntimeError) as exc:
        sys.exit('Publication failed (%s). Check the profile, key, version and image.' % type(exc).__name__)
