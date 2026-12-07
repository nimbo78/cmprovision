#!/usr/bin/env python3
"""Pass monthly pins between jobs and propose checked OS data from an immutable build artifact."""
import argparse
import base64
from datetime import date
import hashlib
import json
import os
from pathlib import Path
import re
import stat
import subprocess
import sys
from urllib.parse import urlencode
import zipfile

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / 'tools'))
from update_manifest import UOS_VERSION_RE
from update_utility import MAX_FILE, MAX_TOTAL, REQUIRED

PINS = 'utility-os/versions.env'
MESSAGES = 'tests/fixtures/utility-os/messages.txt'
OS64 = 'scriptexecute64'
LEGACY = 'scriptexecute'
USB = {'usb/' + name for name in ('boot.img', 'bootfiles.bin', 'config.txt')}
BOOT_FILES = {f'{OS64}/{name}' for name in REQUIRED | {'MANIFEST', 'bootfiles.bin'}}
BOOT_FILES.update(f'{LEGACY}/{name}' for name in USB | {'MANIFEST'})
ARTIFACT_FILES = BOOT_FILES | {MESSAGES}
BOT_EMAIL = '41898282+github-actions[bot]@users.noreply.github.com'
BUILD_INPUTS = ('utility-os', OS64, LEGACY, 'resources/shell', 'tools/utility-os', 'tools/usb-diagnostics.py',
                'tools/secure_boot_image.py', 'tests/updates/test_secure_boot_image.py',
                'tests/tools/test_usb_diagnostics*.py', 'tests/fixtures/utility-os', 'tools/update_manifest.py',
                'tools/update_utility.py', 'image/ci/monthly_utility.py', 'image/ci/package_utility_tree.py',
                'image/ci/prepare_utility_release.py', 'image/ci/update_release.py',
                '.github/workflows/utility-os.yml', '.github/workflows/utility-os-release.yml')

PIN_FORMATS = {
    'UOS_VERSION': UOS_VERSION_RE,
    'UOS_BUILDROOT_VERSION': r'[0-9]{4}\.(?:0[1-9]|1[0-2])(?:\.[0-9]+)?',
    'UOS_LINUX_TAG': r'stable_[0-9]{8}',
    'UOS_LINUX_VERSION': r'[0-9]+\.[0-9]+\.[0-9]+',
    'UOS_FIRMWARE_TAG': r'1\.[0-9]{8}',
    'UOS_USBBOOT_TAG': r'[0-9]{8}-[0-9]{6}',
    **dict.fromkeys(('UOS_LINUX_COMMIT', 'UOS_RPI_UTILS_COMMIT'), r'[0-9a-f]{40}'),
    **dict.fromkeys(('UOS_BUILDROOT_SHA256', 'UOS_LINUX_SHA256', 'UOS_START4_SHA256', 'UOS_FIXUP4_SHA256',
                     'UOS_FIRMWARE_LICENCE_SHA256', 'UOS_RPI_UTILS_SHA256', 'UOS_BOOTFILES_SHA256',
                     'UOS_USBBOOT_LICENSE_SHA256'), r'[0-9a-f]{64}'),
}


def git(*args, data=None):
    return subprocess.check_output(['git', *args], input=data)


def source():
    sha = os.environ['GITHUB_SHA']
    if not re.fullmatch(r'[0-9a-f]{40}', sha) or git('rev-parse', 'HEAD').decode().strip() != sha:
        raise ValueError('The checkout does not match the workflow source.')
    return sha


def read_pins(raw):
    base = git('show', 'HEAD:' + PINS)
    if len(raw) > 8192 or not raw.endswith(b'\n'):
        raise ValueError('Invalid versions.env size or line ending.')
    lines = raw.decode('ascii').removesuffix('\n').split('\n')
    comments = [line for line in lines if line.startswith('#')]
    if comments != [line for line in base.decode('ascii').splitlines() if line.startswith('#')]:
        raise ValueError('Unexpected versions.env comments.')
    values = {}
    for line in lines:
        if line.startswith('#'):
            continue
        key, _, value = line.partition('=')
        if key not in PIN_FORMATS or key in values or not re.fullmatch(PIN_FORMATS[key], value):
            raise ValueError('Unknown, duplicate or invalid version pin.')
        values[key] = value
    if values.keys() != PIN_FORMATS.keys():
        raise ValueError('Incomplete versions.env.')
    return values


def export_pins():
    source()
    raw = Path(PINS).read_bytes()
    values = read_pins(raw)
    base = git('show', 'HEAD:' + PINS)
    if raw == base:
        print('changed=no')
        return
    before = read_pins(base)
    if values['UOS_VERSION'] == before['UOS_VERSION']:
        raise ValueError('New pins require a new Utility OS version.')
    print('changed=yes')
    print('data=' + base64.b64encode(raw).decode('ascii'))


def verify_inventory(pins, sizes, text):
    for directory in (OS64, LEGACY):
        manifest = directory + '/MANIFEST'
        previous = git('show', 'HEAD:' + manifest).decode('ascii').splitlines()
        supplied = text[manifest].decode('ascii').splitlines()
        if directory == OS64:
            built = [line for line in supplied if re.fullmatch(r'built=[0-9]{4}-[0-9]{2}-[0-9]{2}', line)]
            if len(built) != 1:
                raise ValueError('Missing Utility OS build date.')
            date.fromisoformat(built[0].removeprefix('built='))
            header = [previous[0], 'version=' + pins['UOS_VERSION'], 'bits=64',
                      f"kernel=Linux {pins['UOS_LINUX_VERSION']} (raspberrypi/linux {pins['UOS_LINUX_TAG']})",
                      built[0], 'buildroot=' + pins['UOS_BUILDROOT_VERSION'], 'firmware=' + pins['UOS_FIRMWARE_TAG'],
                      'rpi_utils=' + pins['UOS_RPI_UTILS_COMMIT'], 'usbboot=' + pins['UOS_USBBOOT_TAG']]
            rows = {}
        else:
            header = [line for line in previous if not line.startswith('file=')]
            rows = {line.split(' ', 2)[2]: line for line in previous if line.startswith('file=')}
        for path, (digest, size) in sizes.items():
            if path.startswith(directory + '/') and path != manifest:
                name = path.removeprefix(directory + '/')
                rows[name] = f'file={digest} {size} {name}'
        if supplied != header + [rows[name] for name in sorted(rows)]:
            raise ValueError(f'{manifest} does not match the pins or the boot files.')

    for name, key in [('start4.elf', 'UOS_START4_SHA256'), ('fixup4.dat', 'UOS_FIXUP4_SHA256'),
                      ('bootfiles.bin', 'UOS_BOOTFILES_SHA256'), ('usb/bootfiles.bin', 'UOS_BOOTFILES_SHA256')]:
        if sizes[f'{OS64}/{name}'][0] != pins[key]:
            raise ValueError('Firmware does not match its upstream pin.')
    board = 'HEAD:utility-os/board/cmprovision/'
    if (text[f'{OS64}/config.txt'] != git('show', board + 'config.txt')
            or text[f'{OS64}/cmdline.txt'] != git('show', board + 'cmdline.txt').replace(b'@UOS_VERSION@', pins['UOS_VERSION'].encode())
            or any(text[f'{directory}/usb/config.txt'] != b'boot_ramdisk=1\n' for directory in (OS64, LEGACY))
            or sizes[f'{LEGACY}/usb/bootfiles.bin'][0] != hashlib.sha256(git('show', f'HEAD:{LEGACY}/bootfiles.bin')).hexdigest()):
        raise ValueError('Boot configuration or legacy boot files differ from the checked source.')


def stage(download):
    source()
    base = git('show', 'HEAD:' + PINS)
    if os.environ['GITHUB_EVENT_NAME'] == 'schedule':
        pins_data = base64.b64decode(os.environ['PINS_DATA'], validate=True)
    else:
        pins_data = base
    pins = read_pins(pins_data)
    if os.environ['GITHUB_EVENT_NAME'] == 'schedule' and pins['UOS_VERSION'] == read_pins(base)['UOS_VERSION']:
        raise ValueError('The monthly version did not change.')
    if git('write-tree') != git('rev-parse', 'HEAD^{tree}'):
        raise ValueError('The Git index is not clean.')
    [archive] = download.iterdir()
    if not stat.S_ISREG(archive.lstat().st_mode) or archive.stat().st_size > MAX_TOTAL:
        raise ValueError('Invalid monthly ZIP.')
    with archive.open('rb') as stream:
        digest = hashlib.file_digest(stream, 'sha256').hexdigest()
    if os.environ['ARTIFACT_DIGEST'].removeprefix('sha256:') != digest:
        raise ValueError('The downloaded artifact digest does not match the build.')

    names = ARTIFACT_FILES | {PINS}
    modes = {}
    for entry in git('ls-tree', '-r', '-z', 'HEAD', '--', *sorted(names)).rstrip(b'\0').decode().split('\0'):
        metadata, name = entry.split('\t')
        mode, kind, _ = metadata.split()
        if mode not in ('100644', '100755') or kind != 'blob':
            raise ValueError('Expected regular tracked boot files.')
        modes[name] = mode
    if modes.keys() != names:
        raise ValueError('The monthly file list differs from the checked source.')

    # ZIP names are data. Only specific files become blobs; no member or permission reaches the working tree.
    blobs, sizes, text = {}, {}, {}
    with zipfile.ZipFile(archive) as bundle:
        members = bundle.infolist()
        if len(members) != len(ARTIFACT_FILES) or {m.orig_filename for m in members} != ARTIFACT_FILES:
            raise ValueError('Missing, duplicate or unexpected monthly ZIP member.')
        if sum(m.file_size for m in members) > MAX_TOTAL:
            raise ValueError('The monthly ZIP is too large.')
        for member in members:
            name = member.orig_filename
            keep = name.endswith(('MANIFEST', '.txt'))
            if (member.file_size <= 0 or member.file_size > (1024**2 if keep else MAX_FILE)
                    or stat.S_IFMT(member.external_attr >> 16) not in (0, stat.S_IFREG)
                    or member.external_attr & 0x10
                    or member.compress_type not in (zipfile.ZIP_STORED, zipfile.ZIP_DEFLATED)):
                raise ValueError('Invalid monthly ZIP entry type or size.')
            data = bundle.read(member)
            sizes[name] = (hashlib.sha256(data).hexdigest(), len(data))
            blobs[name] = git('hash-object', '-w', '--stdin', data=data).strip()
            if keep:
                text[name] = data
    verify_inventory(pins, sizes, text)
    blobs[PINS] = git('hash-object', '-w', '--stdin', data=pins_data).strip()
    index = b''.join(modes[n].encode() + b' ' + blobs[n] + b'\t' + n.encode() + b'\0' for n in sorted(names))
    git('update-index', '-z', '--index-info', data=index)
    print('version=' + pins['UOS_VERSION'])


def github(method, path, body=None):
    args = ['gh', 'api', '--method', method, path]
    if body is not None:
        args += ['--input', '-']
    return json.loads(subprocess.check_output(args, input=json.dumps(body).encode() if body is not None else None))


def publish():
    if os.environ['GITHUB_EVENT_NAME'] != 'schedule' or os.environ['GITHUB_REF'] != 'refs/heads/main':
        raise ValueError('Only a schedule on main can publish a monthly proposal.')
    sha = source()
    version = os.environ['MONTHLY_VERSION']
    if read_pins(git('show', ':' + PINS))['UOS_VERSION'] != version:
        raise ValueError('The staged version differs from the monthly proposal.')
    branch = 'utility-os/' + version
    ref = 'refs/heads/' + branch
    # checkout persists no token. Only this process can ask gh to authenticate its HTTPS Git operations.
    network = ['-c', 'credential.helper=', '-c', 'credential.helper=!gh auth git-credential']
    refs = {line.split()[1]: line.split()[0] for line in
            git(*network, 'ls-remote', '--heads', 'origin', 'refs/heads/main', ref).decode().splitlines()}
    main = refs.get('refs/heads/main')
    if main != sha:
        # A normal fetch extends the shallow checkout from its tested commit through intervening commits.
        git(*network, 'fetch', '-q', '--no-tags', 'origin', 'refs/heads/main')
        main = git('rev-parse', 'FETCH_HEAD').decode().strip()
        if subprocess.run(['git', 'merge-base', '--is-ancestor', sha, main]).returncode != 0:
            raise ValueError('main no longer descends from the tested source.')
        if git('diff', '--name-only', '--no-renames', sha, main, '--', *BUILD_INPUTS):
            raise ValueError('Utility OS inputs on main changed during the build.')
    old = refs.get(ref)
    repo = os.environ['GITHUB_REPOSITORY']
    endpoint = 'repos/' + repo + '/pulls'
    query = urlencode({'state': 'open', 'base': 'main', 'head': repo.split('/')[0] + ':' + branch})
    opened = github('GET', endpoint + '?' + query)
    existing = None
    if opened:
        [existing] = opened
        if existing['user']['login'] != 'github-actions[bot]' or not old:
            raise ValueError('The open pull request does not belong to this workflow.')
    tree = git('write-tree').decode().strip()
    parents = ['-p', sha]
    if old:
        # A proposal's first parent is the source that was checked for that run.
        git(*network, 'fetch', '-q', '--depth=2', '--no-tags', 'origin', ref)
        if git('rev-parse', 'FETCH_HEAD').decode().strip() != old:
            raise ValueError('The proposal branch moved concurrently.')
        if git('show', '-s', '--format=%ae', old).decode().strip() != BOT_EMAIL:
            raise ValueError('The proposal branch contains a manual update.')
        parents += ['-p', old]
    tip = old
    if not old or git('rev-parse', old + '^{tree}').decode().strip() != tree:
        if old and (not existing or f'<!-- cmprovision-utility-tip {old} -->' not in existing['body'].splitlines()):
            raise ValueError('The branch tip is not the last proposal published by this workflow.')
        tip = git('-c', 'user.name=github-actions[bot]', '-c', 'user.email=' + BOT_EMAIL, 'commit-tree', tree,
                  *parents, '-m', 'chore(utility-os): update to ' + version).decode().strip()
        merge_base = git('merge-base', main, tip).decode().strip()
        changes = git('diff', '--name-only', '--no-renames', '-z', merge_base, tip).split(b'\0')
        allowed = {name.encode() for name in ARTIFACT_FILES | {PINS}}
        if set(filter(None, changes)) - allowed:
            raise ValueError('The pull request would change unrelated files on main.')
        git(*network, 'push', '--force-with-lease=' + ref + ':' + (old or ''), 'origin', tip + ':' + ref)

    url = f"{os.environ['GITHUB_SERVER_URL']}/{repo}/actions/runs/{os.environ['GITHUB_RUN_ID']}"
    title = f'📦 Utility OS {version} / Утилитарная ОС {version}'
    body = (f'# 🇬🇧 English\n\nUtility OS {version} passed the build and QEMU checks. '
            f'[Pins, build log and artifacts]({url}). Run the live provisioner check before merging.\n\n---\n\n'
            f'# 🇷🇺 Русский\n\nУтилитарная ОС {version} прошла сборку и проверку в QEMU. '
            f'[Версии, журнал сборки и артефакты]({url}). Перед слиянием проверьте ОС на стенде.\n\n'
            f'<!-- cmprovision-utility-tip {tip} -->\n')
    if existing:
        github('PATCH', endpoint + '/' + str(int(existing['number'])), {'title': title, 'body': body})
    else:
        github('POST', endpoint, {'title': title, 'body': body, 'base': 'main', 'head': branch})


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest='command', required=True)
    commands.add_parser('pins')
    commands.add_parser('stage').add_argument('download', type=Path)
    commands.add_parser('publish')
    args = parser.parse_args()
    if args.command == 'pins':
        export_pins()
    elif args.command == 'stage':
        stage(args.download)
    else:
        publish()
