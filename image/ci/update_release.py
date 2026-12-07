#!/usr/bin/env python3
"""Create and verify the signed, immutable component metadata consumed by stations."""
import argparse
from datetime import datetime, timezone
import gzip
import hashlib
import json
from pathlib import Path
import re
import stat
import subprocess
import sys
import tarfile
import tempfile

sys.path.insert(0, str(Path(__file__).resolve().parents[2]/'tools'))
from update_manifest import canonical_bytes, parse_manifest, verify_manifest, MANIFEST_NAME, SIGNATURE_NAME, MAX_ASSET, UOS_VERSION_RE
from update_utility import safe_name, verify_tree

# GitHub Releases accepts individual uploads smaller than 2 GiB.
MAX_LEGAL_ASSET = 2*1024**3 - 1
KERNEL_RE = r'[0-9]+\.[0-9]+\.[0-9]+(?:[-+][A-Za-z0-9._-]+)?'


def descriptor(path):
    if path.is_symlink() or not path.is_file(): raise ValueError('Missing regular release asset: '+path.name)
    with path.open('rb') as stream: digest = hashlib.file_digest(stream, 'sha256').hexdigest()
    return {'name': path.name, 'size': path.stat().st_size, 'sha256': digest}


def base(component, version, repository, source, timestamp, notes):
    if timestamp.isdigit(): timestamp = datetime.fromtimestamp(int(timestamp), timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ')
    return {'schema': 1, 'component': component, 'version': version,
        'tag': ('v' if component == 'application' else 'utility-os-')+version,
        'repository': repository, 'source_sha': source, 'published_at': timestamp, 'notes': notes[:8192],
        'compatibility': {'debian': ['13'], 'architectures': ['arm64', 'armhf', 'amd64'],
            'php': {'8.3': '8.3.36', '8.4': '8.4.27', '8.5': '8.5.12'},
            'min_cmprovision': '2.27.0~dev2', 'updater_protocol': 1}}


def sign(directory, value, private, public):
    raw = canonical_bytes(value)
    parse_manifest(raw, value['repository'], value['tag'])
    with tempfile.TemporaryDirectory(prefix='cmprovision-sign-') as temporary:
        payload = Path(temporary)/MANIFEST_NAME
        payload.write_bytes(raw)
        try:
            subprocess.run(['minisign', '-S', '-W', '-s', str(private), '-m', str(payload),
                '-c', 'cmprovision signed stable update', '-t', 'source:'+value['source_sha']],
                check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=15)
            signature = payload.with_name(SIGNATURE_NAME).read_bytes()
            verify_manifest(raw, signature, public, value['repository'], value['tag'])
        except (OSError, subprocess.SubprocessError) as error: raise ValueError('A matching publisher signing key is required.') from error
        (directory/MANIFEST_NAME).write_bytes(raw)
        (directory/SIGNATURE_NAME).write_bytes(signature)


def application(directory, version, repository, source, timestamp, notes, private, public):
    value = base('application', version, repository, source, timestamp, notes)
    assets = []
    for package in ('cmprovision4', 'fpms-lite'):
        path = directory/f'{package}_{version}_all.deb'
        info = subprocess.check_output(['dpkg-deb', '-f', str(path), 'Package', 'Version', 'Architecture'], text=True)
        if info.splitlines() != [f'Package: {package}', f'Version: {version}', 'Architecture: all']:
            raise ValueError('Package contents do not match the signed release.')
        assets.append(descriptor(path))
    value['assets'] = assets
    sign(directory, value, private, public)


def verify(directory, repository, tag, source, public):
    try: value = verify_manifest((directory/MANIFEST_NAME).read_bytes(), (directory/SIGNATURE_NAME).read_bytes(), public, repository, tag)
    except OSError as error: raise ValueError('The signed update metadata is missing.') from error
    if value['source_sha'] != source: raise ValueError('Signed update source does not match the audited build.')
    for asset in [*value['assets'], *([value['sources']] if 'sources' in value else [])]:
        if descriptor(directory/asset['name']) != asset: raise ValueError('Signed update asset contents changed.')
    return value


def verify_legal(legal):
    record = legal/'source-complete.json'
    if record.is_symlink() or not record.is_file() or record.stat().st_size > 1024**2:
        raise ValueError('Invalid legal-info source inventory.')
    complete = json.loads(record.read_bytes())
    items = complete.get('files') if isinstance(complete, dict) else None
    recipe = legal/'cmprovision-build-recipe.tar.gz'
    if not isinstance(items, list) or not 1 <= len(items) <= 8192 or recipe.is_symlink() or not recipe.is_file():
        raise ValueError('The matching complete legal-info sources are required.')
    checked = {}
    for item in items:
        if not isinstance(item, dict) or not safe_name(item.get('file')) or not re.fullmatch(r'[0-9a-f]{64}', str(item.get('sha256'))):
            raise ValueError('Invalid legal-info source record.')
        path = legal/item['file']
        if path not in checked:
            if not path.resolve().is_relative_to(legal.resolve()):
                raise ValueError('Legal-info source is outside the release.')
            checked[path] = descriptor(path)['sha256']
        if checked[path] != item['sha256']:
            raise ValueError('Legal-info source completeness verification failed.')


def archive_tree(destination, tree, root_name):
    # A retry of the same input must also match bytes already attached to a draft.
    def metadata(info):
        # Buildroot may hard-link a source into multiple legal-info directories.
        if info.islnk():
            path = tree/Path(info.name).relative_to(root_name)
            info.type, info.linkname, info.size = tarfile.REGTYPE, '', path.lstat().st_size
        if not (info.isdir() or info.isreg()):
            raise ValueError('Utility OS releases contain only directories and regular files.')
        info.mtime = info.uid = info.gid = 0
        info.uname = info.gname = ''
        info.mode = 0o755 if info.isdir() else 0o644
        return info

    with destination.open('wb') as raw, gzip.GzipFile(filename='', fileobj=raw, mode='wb', mtime=0) as compressed:
        with tarfile.open(fileobj=compressed, mode='w:') as output:
            output.add(tree, arcname=root_name, filter=metadata)


def prepare_utility(directory, boot, legal, expected_version=None, expected_kernel=None):
    inventory = verify_tree(boot, owner=boot.stat().st_uid)
    version = inventory.get('version', '')
    kernel = re.search(r'(?:^|[ (])('+KERNEL_RE+r')(?=$|[ )])', inventory.get('kernel', ''))
    if not re.fullmatch(UOS_VERSION_RE, version) or (expected_version is not None and version != expected_version):
        raise ValueError('Utility OS inventory version does not match the release.')
    if inventory.get('bits') != '64' or not kernel or (expected_kernel is not None and kernel[1] != expected_kernel):
        raise ValueError('Utility OS inventory architecture or kernel does not match the release.')
    verify_legal(legal)
    directory.mkdir(parents=True, exist_ok=True)
    archive_tree(directory/f'utility-os-{version}.tar.gz', boot, 'boot')
    archive_tree(directory/f'utility-os-{version}-legal-info.tar.gz', legal, 'legal-info')
    return version, kernel[1]


def sign_utility_archives(directory, version, kernel, repository, source, timestamp, notes, private, public):
    if not re.fullmatch(UOS_VERSION_RE, version or '') or not re.fullmatch(KERNEL_RE, kernel or ''):
        raise ValueError('Invalid Utility OS release coordinates.')
    archive = directory/f'utility-os-{version}.tar.gz'
    sources = directory/f'utility-os-{version}-legal-info.tar.gz'
    if set(directory.iterdir()) != {archive, sources}:
        raise ValueError('Signing requires exactly the boot and legal-info archives for this release.')
    for path, maximum in ((archive, MAX_ASSET), (sources, MAX_LEGAL_ASSET)):
        info = path.lstat()
        if not stat.S_ISREG(info.st_mode) or not 0 < info.st_size <= maximum:
            raise ValueError('Invalid Utility OS release asset type or size.')
    value = base('utility-os', version, repository, source, timestamp, notes)
    value['utility'] = {'architecture': 'aarch64', 'bits': 64, 'kernel': kernel}
    value.update(assets=[descriptor(archive)], sources=descriptor(sources))
    sign(directory, value, private, public)
    return value


def utility(directory, boot, legal, repository, source, timestamp, notes, private, public, version=None, kernel=None):
    version, kernel = prepare_utility(directory, boot, legal, version, kernel)
    return sign_utility_archives(directory, version, kernel, repository, source, timestamp, notes, private, public)


def sums(directory):
    values = [descriptor(path) for path in sorted(directory.iterdir()) if path.name != 'SHA256SUMS']
    (directory/'SHA256SUMS').write_text(''.join(f'{value["sha256"]}  {value["name"]}\n' for value in values))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('component', choices=('application', 'utility-os', 'sign-utility-archives', 'verify'))
    for name in ('directory', 'public-key'): parser.add_argument('--'+name, type=Path, required=True)
    for name in ('repository', 'source', 'timestamp'): parser.add_argument('--'+name, required=True)
    parser.add_argument('--private-key', type=Path)
    parser.add_argument('--version')
    parser.add_argument('--kernel')
    parser.add_argument('--tag')
    parser.add_argument('--notes-file', type=Path)
    parser.add_argument('--boot', type=Path)
    parser.add_argument('--legal', type=Path)
    args = parser.parse_args()
    if args.component == 'verify': verify(args.directory, args.repository, args.tag, args.source, args.public_key); return
    notes = args.notes_file.read_text() if args.notes_file else 'Verified stable component release. See the release page for details.'
    if args.component == 'application':
        application(args.directory, args.version, args.repository, args.source, args.timestamp, notes, args.private_key, args.public_key)
    elif args.component == 'sign-utility-archives':
        sign_utility_archives(args.directory, args.version, args.kernel, args.repository, args.source, args.timestamp,
                              notes, args.private_key, args.public_key)
    else:
        utility(args.directory, args.boot, args.legal, args.repository, args.source, args.timestamp, notes,
                args.private_key, args.public_key, args.version, args.kernel)
    sums(args.directory)


if __name__ == '__main__': main()
