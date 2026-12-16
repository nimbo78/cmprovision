import os
from pathlib import Path
import tarfile
import tempfile
import unittest

from support import CONTEXT, signed_utility_archive, utility_files
from update_manifest import UpdateError
from update_store import UpdateStore
from update_utility import ManagedUtility, verify_tree


class UtilityTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.store = UpdateStore(self.root/'updates', self.root/'run', owner=os.getuid())
        self.files = utility_files()

    def archive(self, extra=None):
        return signed_utility_archive(self.root, self.files, extra)

    def test_checked_archive_is_installed_without_changing_active_link(self):
        archive, envelope, key = self.archive()
        utility = ManagedUtility(self.store, self.root/'managed', key)
        selector = utility.prepare(envelope, archive)
        self.assertEqual('managed:2026.11.1', selector)
        self.assertEqual('2026.11.1', utility.validate(selector)['version'])
        with self.assertRaises(UpdateError): utility.validate(selector, dict(CONTEXT, cmprovision='2.0.0'))
        self.assertFalse((self.root/'managed/current').exists())
        self.assertEqual(0o755, (self.root/'managed/releases/2026.11.1/boot').stat().st_mode & 0o777)

    def test_unmanaged_32_bit_inventory_is_rejected_even_when_all_file_hashes_match(self):
        tree = self.root/'boot'
        for name, content in self.files.items():
            path = tree/name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes(content)
        verify_tree(tree, owner=os.getuid())
        manifest = tree/'MANIFEST'
        manifest.write_bytes(manifest.read_bytes().replace(b'bits=64', b'bits=32'))
        with self.assertRaisesRegex(UpdateError, '64-bit'):
            verify_tree(tree, owner=os.getuid())

    def test_paths_links_duplicates_special_files_and_oversized_members_are_rejected(self):
        for name, kind, size in [('../escape', tarfile.REGTYPE, 1), ('/tmp/escape', tarfile.REGTYPE, 1),
                ('boot/../escape', tarfile.REGTYPE, 1), ('boot/kernel8.img', tarfile.REGTYPE, 1),
                ('boot/link', tarfile.SYMTYPE, 0), ('boot/device', tarfile.CHRTYPE, 0)]:
            with self.subTest(name=name, kind=kind):
                extra = tarfile.TarInfo(name)
                extra.type, extra.size = kind, size
                archive, envelope, key = self.archive(extra)
                with self.assertRaises(UpdateError): ManagedUtility(self.store, self.root/'managed', key).prepare(envelope, archive)
                self.assertFalse((self.root/'managed/releases/2026.11.1').exists())

    def test_missing_or_corrupt_inventory_usb_files_and_version_are_rejected(self):
        for name in ('MANIFEST', 'usb/boot.img', 'kernel8.img'):
            with self.subTest(name=name):
                old = self.files.pop(name)
                archive, envelope, key = self.archive()
                with self.assertRaises(UpdateError): ManagedUtility(self.store, self.root/'managed', key).prepare(envelope, archive)
                self.files[name] = old


if __name__ == '__main__': unittest.main()
