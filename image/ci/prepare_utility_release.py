#!/usr/bin/env python3
"""Verify an unsigned build on a clean runner and assemble the two public Utility OS assets."""
import argparse
import hashlib
from pathlib import Path
import shutil
import stat
import sys
import tarfile
import tempfile

# The downloaded file is data. Import release code only from this checkout, also under python -I.
sys.path.insert(0, str(Path(__file__).resolve().parent))
from update_release import prepare_utility
from update_utility import MAX_FILE, MAX_TOTAL, safe_name

MAX_INPUT = 8*1024**3
MAX_LEGAL_FILE = 2*1024**3
MAX_ENTRIES = 32768


def plain_members(raw):
    # Read fixed ustar headers. Extension records must never be expanded or interpreted.
    zero = bytes(tarfile.BLOCKSIZE)
    while True:
        header = raw.read(tarfile.BLOCKSIZE)
        if header == zero:
            if raw.read(tarfile.BLOCKSIZE) != zero or any(chunk.strip(b'\0') for chunk in iter(lambda: raw.read(1024**2), b'')):
                raise ValueError('Unexpected data after the build transfer.')
            return
        member = tarfile.TarInfo.frombuf(header, 'utf-8', 'strict')
        if member.type not in (tarfile.REGTYPE, tarfile.AREGTYPE, tarfile.DIRTYPE):
            raise ValueError('The build transfer must contain only regular files and directories.')
        if not 0 <= member.size <= MAX_LEGAL_FILE or (member.isdir() and member.size):
            raise ValueError('Invalid build transfer member size.')
        yield member
        raw.seek(-member.size % tarfile.BLOCKSIZE, 1)


def copy_member(raw, path, size):
    with path.open('xb') as output:
        while size:
            chunk = raw.read(min(size, 1024**2))
            if not chunk:
                raise ValueError('Truncated build transfer.')
            output.write(chunk)
            size -= len(chunk)


def prepare(incoming, digest, directory, boot_template, version, kernel):
    artifacts = list(incoming.iterdir())
    if len(artifacts) != 1:
        raise ValueError('Expected one immutable build transfer.')
    transfer = artifacts[0]
    info = transfer.lstat()
    if not stat.S_ISREG(info.st_mode) or not 0 < info.st_size <= MAX_INPUT:
        raise ValueError('Invalid build transfer size or type.')
    with transfer.open('rb') as raw:
        if hashlib.file_digest(raw, 'sha256').hexdigest() != digest:
            raise ValueError('Build transfer does not match the immutable artifact SHA-256.')
    boot_files = {path.relative_to(boot_template).as_posix() for path in boot_template.rglob('*') if path.is_file()}
    boot_dirs = {path.relative_to(boot_template).as_posix() for path in boot_template.rglob('*') if path.is_dir()}
    seen = set()
    boot_seen = set()
    boot_size = 0
    with tempfile.TemporaryDirectory(prefix='utility-release-') as temporary:
        stage = Path(temporary)
        with transfer.open('rb') as raw:
            for entry in plain_members(raw):
                name = entry.name
                if not safe_name(name) or name in seen or len(seen) >= MAX_ENTRIES:
                    raise ValueError('Unsafe, duplicate or excessive build transfer entries.')
                seen.add(name)
                root, _, relative = name.partition('/')
                if root == 'scriptexecute64':
                    if entry.isdir():
                        if relative and relative not in boot_dirs:
                            raise ValueError('Unexpected Utility OS boot directory.')
                    else:
                        if relative not in boot_files or entry.size > MAX_FILE:
                            raise ValueError('Unexpected Utility OS boot file or size.')
                        boot_seen.add(relative)
                        boot_size += entry.size
                        if boot_size > MAX_TOTAL:
                            raise ValueError('Utility OS boot tree exceeds its size limit.')
                elif root != 'legal-info' or (not relative and not entry.isdir()):
                    raise ValueError('Unexpected build transfer root.')
                path = stage/name
                if entry.isdir():
                    path.mkdir(parents=True, exist_ok=True)
                else:
                    if entry.size > shutil.disk_usage(stage).free - 64*1024**2:
                        raise ValueError('Insufficient space to prepare the Utility OS release.')
                    path.parent.mkdir(parents=True, exist_ok=True)
                    copy_member(raw, path, entry.size)
        if boot_seen != boot_files:
            raise ValueError('Build transfer does not match the boot files at the release commit.')
        prepare_utility(directory, stage/'scriptexecute64', stage/'legal-info', version, kernel)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    for argument in ('incoming', 'directory', 'boot-template'):
        parser.add_argument('--'+argument, required=True, type=Path)
    for argument in ('digest', 'version', 'kernel'):
        parser.add_argument('--'+argument, required=True)
    args = parser.parse_args()
    prepare(args.incoming, args.digest, args.directory, args.boot_template, args.version, args.kernel)
