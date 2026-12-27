"""A trusted Utility OS yields a separate FAT image tied to the station TLS key."""
import base64
import hashlib
from importlib.util import module_from_spec, spec_from_file_location
import lzma
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
PIN = 'sha256//' + base64.b64encode(bytes(range(32))).decode()
ORIGIN = 'https://provisioning.example:8444'


def load_script(name, path):
    spec = spec_from_file_location(name, path)
    result = module_from_spec(spec)
    spec.loader.exec_module(result)
    return result


image = load_script('secure_boot_image', ROOT/'tools/secure_boot_image.py')
usb = load_script('usb_image', ROOT/'tools/utility-os/usb_image.py')


class ProfileTest(unittest.TestCase):
    def test_signed_cmdline_preserves_kernel_settings_and_removes_legacy_url(self):
        result = image.profile_cmdline(b'quiet readjumper script=http://old.example/start\n', ORIGIN, PIN)
        self.assertEqual(result.decode().split(), [
            'quiet', 'readjumper', 'cmprovision.transport=spki-v1',
            'cmprovision.origin=' + ORIGIN, 'cmprovision.spki=' + PIN])

    def test_profile_requires_one_canonical_https_origin_and_one_leaf_pin(self):
        for origin, pin in [('http://station.local', PIN), (ORIGIN + '/path', PIN),
                            ('https://alice@station.local', PIN), ('https://station.local:65536', PIN),
                            ('https://station.local?x=1', PIN), (ORIGIN, 'sha256//abc'),
                            (ORIGIN, PIN + ' ' + PIN)]:
            with self.subTest(origin=origin, pin=pin), self.assertRaises(ValueError):
                image.profile_cmdline(b'quiet\n', origin, pin)


@unittest.skipUnless(all(shutil.which(x) for x in ('cpio', 'mcopy', 'mkfs.fat')), 'requires cpio and FAT tools')
class BootImageTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.base = Path(self.temp.name)
        self.source = self.base/'source'
        self.source.mkdir()
        (self.source/'kernel8.img').write_bytes(b'kernel')
        for name in ('bootfiles.bin', *usb.payload_files(self.source)):
            path = self.source/name
            path.parent.mkdir(exist_ok=True)
            path.write_bytes(name.encode())
        (self.source/'cmdline.txt').write_bytes(b'readjumper script=http://172.20.0.1/scriptexecute\n')
        self.output = self.base/'new-profile'

    def make_source(self, supported=True, diagnostics=False):
        init = self.base/'initramfs'
        (init/'etc').mkdir(parents=True)
        (init/'usr/bin').mkdir(parents=True)
        marker = init/'etc/cmprovision-transport-version'
        marker.write_bytes(b'spki-v1\n' if supported else b'old\n')
        helper = init/'usr/bin/cmprovision-request'
        helper.write_bytes(b'#!/bin/sh\nexit 0\n')
        helper.chmod(0o755)
        members = b'etc/cmprovision-transport-version\nusr/bin/cmprovision-request\n'
        if diagnostics:
            (init/'etc/cmprovision-diagnostics-version').write_bytes(b'usb-v1\n')
            members += b'etc/cmprovision-diagnostics-version\n'
            if diagnostics != 'missing-probe':
                (init/'usr/sbin').mkdir()
                shutil.copy(helper, init/'usr/sbin/cmprovision-sensor-check')
                members += b'usr/sbin/cmprovision-sensor-check\n'
        archive = subprocess.run(['cpio', '--quiet', '-o', '-H', 'newc'], cwd=init,
                                 input=members,
                                 check=True, stdout=subprocess.PIPE).stdout
        (self.source/'scriptexecute.img').write_bytes(lzma.compress(archive))
        usb.build(self.source)
        inventory = ['version=2026.12.1', 'bits=64', 'kernel=Linux 6.18.65']
        for path in sorted(p for p in self.source.rglob('*') if p.is_file()):
            with path.open('rb') as stream:
                digest = hashlib.file_digest(stream, 'sha256').hexdigest()
            inventory.append(f'file={digest} {path.stat().st_size} {path.relative_to(self.source)}')
        (self.source/'MANIFEST').write_text('\n'.join(inventory) + '\n')

    def test_physical_boot_copy_contains_public_profile_and_preserves_input(self):
        self.make_source()
        original = (self.source/'usb/boot.img').read_bytes()
        image.prepare(self.source, self.output, ORIGIN, PIN, owner=os.getuid())
        boot = self.output/'boot.img'
        def read(rel):
            return subprocess.check_output(['mcopy', '-i', str(boot), '::/' + rel, '-'])

        self.assertEqual(read('cmdline.txt'), image.profile_cmdline((self.source/'cmdline.txt').read_bytes(), ORIGIN, PIN))
        self.assertEqual(read('scriptexecute.img'), (self.source/'scriptexecute.img').read_bytes())
        self.assertEqual((self.output/'config.txt').read_bytes(), b'boot_ramdisk=1\n')
        self.assertEqual((self.output/'bootfiles.bin').read_bytes(), (self.source/'bootfiles.bin').read_bytes())
        self.assertEqual(original, (self.source/'usb/boot.img').read_bytes())
        with self.assertRaises((ValueError, FileExistsError)):
            image.prepare(self.source, self.output, ORIGIN, PIN, owner=os.getuid())
        self.assertTrue(boot.is_file())

    def test_diagnostics_has_no_provisioning_url_and_does_not_change_the_installed_usb_image(self):
        self.make_source(diagnostics=True)
        original = hashlib.sha256((self.source/'usb/boot.img').read_bytes()).digest()
        image.prepare(self.source, self.output, None, None, owner=os.getuid(), diagnostics=True)
        usb.verify(self.source, directory=self.output, cmdline=b'cmprovision.diagnostics=usb-v1\n')
        self.assertEqual(original, hashlib.sha256((self.source/'usb/boot.img').read_bytes()).digest())

    def test_diagnostics_rejects_an_old_os_and_mixed_enrollment(self):
        self.make_source()
        with self.assertRaisesRegex(ValueError, 'usb-v1'):
            image.prepare(self.source, self.output, None, None, owner=os.getuid(), diagnostics=True)
        with self.assertRaisesRegex(ValueError, 'enrollment'):
            image.prepare(self.source, self.output, ORIGIN, PIN, owner=os.getuid(), diagnostics=True)
        self.assertFalse(self.output.exists())

    def test_diagnostics_requires_an_executable_probe_in_the_selected_image(self):
        self.make_source(diagnostics='missing-probe')
        with self.assertRaisesRegex(ValueError, 'usb-v1'):
            image.prepare(self.source, self.output, None, None, owner=os.getuid(), diagnostics=True)
        self.assertFalse(self.output.exists())

    def test_incompatible_ramdisk_never_becomes_an_enrolled_image(self):
        self.make_source(supported=False)
        with self.assertRaisesRegex(ValueError, 'spki-v1'):
            image.prepare(self.source, self.output, ORIGIN, PIN, owner=os.getuid())
        self.assertFalse(self.output.exists())

    def test_damaged_source_is_rejected_before_publication(self):
        self.make_source()
        (self.source/'cmdline.txt').write_bytes(b'quiet\n')
        with self.assertRaisesRegex(image.UpdateError, 'verification'):
            image.prepare(self.source, self.output, ORIGIN, PIN, owner=os.getuid())
        self.assertFalse(self.output.exists())

