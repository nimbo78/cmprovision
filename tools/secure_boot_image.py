#!/usr/bin/python3 -I
"""Build a separate CM4 USB ramdisk for pinned enrollment or read-only diagnostics."""
import argparse
import base64
import ipaddress
import lzma
import os
from pathlib import Path
import re
import shutil
import stat
import subprocess
import sys
import tempfile
from urllib.parse import urlsplit

TOOLS = Path(__file__).resolve().parent
sys.path.insert(0, str(TOOLS))
sys.path.insert(1, str(TOOLS/'utility-os'))
from update_manifest import UpdateError
from update_utility import ManagedUtility, verify_tree
from usb_image import verify as verify_fat

BUNDLED = Path('/var/lib/cmprovision/scriptexecute64')
CAPABILITY = b'etc/cmprovision-transport-version'
CLIENT = b'usr/bin/cmprovision-request'
MAX_INITRAMFS = 512 * 1024**2


def profile_cmdline(original, origin, pin):
    endpoint = urlsplit(origin)
    host = endpoint.hostname or ''
    labels = host.split('.')
    if not (len(host) <= 253 and all(re.fullmatch(r'[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?', label)
                                     for label in labels)):
        raise ValueError('Enter an HTTPS origin with a DNS name or IPv4 address.')
    if re.fullmatch(r'[0-9.]+', host):
        ipaddress.IPv4Address(host)
    authority = host
    if endpoint.port is not None:
        if endpoint.port == 0:
            raise ValueError('Invalid HTTPS port.')
        authority += ':' + str(endpoint.port)
    if origin != 'https://' + authority:
        raise ValueError('The HTTPS origin must contain only the host and optional port.')
    if not re.fullmatch(r'sha256//[A-Za-z0-9+/]{43}=', pin):
        raise ValueError('Enter a SHA-256 SPKI pin for the station TLS public key.')
    raw = base64.b64decode(pin[8:], validate=True)
    if len(raw) != 32 or base64.b64encode(raw).decode() != pin[8:]:
        raise ValueError('Invalid SHA-256 SPKI pin.')
    text = original.decode('ascii').removesuffix('\n')
    if not re.fullmatch(r'[ -~]{1,2047}', text):
        raise ValueError('Expected one ASCII kernel command line.')
    args = [word for word in text.split() if not word.startswith('script=')]
    if any(word.startswith('cmprovision.') for word in args):
        raise ValueError('The source already contains an enrollment profile.')
    args.extend(('cmprovision.transport=spki-v1', 'cmprovision.origin=' + origin, 'cmprovision.spki=' + pin))
    result = (' '.join(args) + '\n').encode('ascii')
    if len(result) > 2048:
        raise ValueError('Enrolled kernel command line exceeds its size limit.')
    return result


def require_client(initramfs, marker, client, version):
    """Inspect two regular newc members without extracting files to the station."""
    found = set()
    with lzma.open(initramfs, 'rb') as stream:
        while stream.tell() < MAX_INITRAMFS:
            header = stream.read(110)
            if len(header) != 110 or header[:6] not in (b'070701', b'070702'):
                raise ValueError('Expected an XZ-compressed newc Utility OS initramfs.')
            fields = [int(header[i:i+8], 16) for i in range(6, 110, 8)]
            mode, size, namesize = fields[1], fields[6], fields[11]
            if not 1 <= namesize <= 4096 or stream.tell() + namesize + size > MAX_INITRAMFS:
                raise ValueError('Utility OS initramfs exceeds the supported bounds.')
            raw_name = stream.read(namesize)
            if len(raw_name) != namesize or not raw_name.endswith(b'\0'):
                raise ValueError('Invalid Utility OS initramfs member.')
            name = raw_name[:-1].removeprefix(b'./')
            stream.read((-stream.tell()) % 4)
            end = stream.tell() + size
            if name == b'TRAILER!!!':
                if size or found != {marker, client} or stream.read(4097).strip(b'\0'):
                    break
                if stream.read(1):
                    break
                return
            if name in (marker, client):
                if name in found or not stat.S_ISREG(mode):
                    break
                if name == marker and (size != len(version) or stream.read(size) != version):
                    break
                if name == client and (not mode & 0o111 or not 1 <= size <= 1024**2):
                    break
                found.add(name)
            aligned = end + (-end % 4)
            if stream.seek(aligned) != aligned:
                break
    raise ValueError('Select a Utility OS containing the ' + version.decode().strip() + ' client.')


def build_profile(source, output, origin, pin, *, diagnostics=False, compare=False):
    output = output.absolute()
    parent = output.parent
    if output.exists() or output.is_symlink() or output.is_relative_to(source.resolve()):
        raise ValueError('Choose a new output directory outside the installed Utility OS.')
    info = parent.stat()
    if parent != parent.resolve() or info.st_uid != os.geteuid() or info.st_mode & 0o022:
        raise ValueError('Use an existing output parent owned by you and writable only by you.')
    if diagnostics:
        if origin is not None or pin is not None:
            raise ValueError('Diagnostics cannot include an enrollment profile.')
        require_client(source/'scriptexecute.img', b'etc/cmprovision-diagnostics-version',
                       b'usr/sbin/cmprovision-sensor-check', b'usb-v1\n')
        # A dedicated allowlist. Do not copy the station URL or a project from cmdline.txt.
        if compare:
            require_client(source/'scriptexecute.img', b'etc/cmprovision-diagnostics-version',
                           b'usr/sbin/cmprovision-compare-storage', b'usb-v1\n')
        cmdline = b'cmprovision.diagnostics=usb-v1' + (b' cmprovision.compare=sha256' if compare else b'') + b'\n'
    else:
        if compare:
            raise ValueError('Storage comparison requires a diagnostic boot.')
        cmdline = profile_cmdline((source/'cmdline.txt').read_bytes(), origin, pin)
        require_client(source/'scriptexecute.img', CAPABILITY, CLIENT, b'spki-v1\n')
    with tempfile.TemporaryDirectory(prefix='.cm4-profile-', dir=parent) as temporary:
        stage = Path(temporary)/'image'
        stage.mkdir()
        for name in ('boot.img', 'bootfiles.bin', 'config.txt'):
            shutil.copyfile(source/'usb'/name, stage/name)
        subprocess.run(['mcopy', '-o', '-i', str(stage/'boot.img'), '-', '::/cmdline.txt'],
                       input=cmdline, check=True)
        verify_fat(source, directory=stage, cmdline=cmdline)
        stage.rename(output)


def prepare(source, output, origin, pin, owner=0, *, diagnostics=False, compare=False):
    metadata = verify_tree(source, owner=owner)
    if metadata.get('bits') != '64':
        raise ValueError('Select a 64-bit Utility OS.')
    build_profile(source, output, origin, pin, diagnostics=diagnostics, compare=compare)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--utility', required=True, help='bundled-modern or managed:<signed version>')
    parser.add_argument('--origin', help='HTTPS provisioning origin trusted by the engineer')
    parser.add_argument('--spki', help='sha256// pin read over a trusted channel')
    parser.add_argument('--diagnostics-only', action='store_true', help='prepare a read-only USB sensor check')
    parser.add_argument('--output', type=Path, required=True, help='new directory for the enrolled boot image')
    args = parser.parse_args()
    if args.diagnostics_only and (args.origin is not None or args.spki is not None):
        parser.error('--diagnostics-only cannot be combined with --origin or --spki')
    if not args.diagnostics_only and not (args.origin and args.spki):
        parser.error('enrollment requires both --origin and --spki')
    if args.utility == 'bundled-modern':
        prepare(BUNDLED, args.output, args.origin, args.spki, diagnostics=args.diagnostics_only)
    else:
        managed = ManagedUtility()
        managed.validate(args.utility)
        version = args.utility.split(':', 1)[1]
        build_profile(managed.root/'releases'/version/'boot', args.output, args.origin, args.spki,
                      diagnostics=args.diagnostics_only)
    profile = 'diagnostics-only' if args.diagnostics_only else 'enrolled'
    print(f'Prepared {profile} CM4 boot files in {args.output}')


if __name__ == '__main__':
    try:
        main()
    except (OSError, EOFError, ValueError, UpdateError, lzma.LZMAError,
            subprocess.CalledProcessError) as error:
        raise SystemExit(str(error))

