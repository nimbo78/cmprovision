import hashlib
import io
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import tarfile
import tempfile
import unittest

from support import REPOSITORY, keypair, utility_files


ROOT = Path(__file__).resolve().parents[2]
CI = ROOT/'image/ci'
sys.path.insert(0, str(CI))
import update_release


class ReleaseWorkflowIsolationTest(unittest.TestCase):
    def test_release_jobs_only_use_the_local_build_cache_and_their_immutable_transfers(self):
        workflow = (ROOT/'.github/workflows/utility-os-release.yml').read_text()
        actions = set(re.findall(r'^\s*(?:-\s+)?uses:\s*([^@\s]+)@', workflow, re.M))
        self.assertFalse(any(action == 'actions/cache' or action.startswith('actions/cache/') for action in actions),
                         'The signing pipeline may not restore or populate a cross-run cache.')
        self.assertNotRegex(workflow, r'(?m)^\s+(?:cache|restore-keys):')
        self.assertRegex(workflow, r'(?m)^\s+UOS_CACHE:\s*\$\{\{ runner\.temp \}\}/[\w-]+$')


class UtilityReleaseCITest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.boot = self.root/'scriptexecute64'
        self.legal = self.root/'legal-info'
        for name, data in utility_files().items():
            path = self.boot/name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes(data)
        self.legal.mkdir()
        source = b'matching sources'
        (self.legal/'source.tar.gz').write_bytes(source)
        (self.legal/'cmprovision-build-recipe.tar.gz').write_bytes(b'recipe')
        (self.legal/'source-complete.json').write_text(json.dumps({'files': [
            {'file': 'source.tar.gz', 'sha256': hashlib.sha256(source).hexdigest()}]}))
        self.bundle = self.root/'release'
        self.inputs = self.root/'incoming'
        self.inputs.mkdir()

    def prepare(self, extra=None, kernel='6.18.50-cmprovision', digest=None):
        transfer = self.inputs/'candidate.tar'
        with tarfile.open(transfer, 'w', format=tarfile.USTAR_FORMAT) as archive:
            archive.add(self.boot, arcname='scriptexecute64')
            archive.add(self.legal, arcname='legal-info')
            if extra:
                archive.addfile(extra, io.BytesIO(b'x'*extra.size))
        return subprocess.run([
            sys.executable, '-I', str(CI/'prepare_utility_release.py'), '--incoming', str(self.inputs),
            '--digest', digest or hashlib.sha256(transfer.read_bytes()).hexdigest(),
            '--directory', str(self.bundle), '--boot-template', str(self.boot),
            '--version', '2026.11.1', '--kernel', kernel,
        ], capture_output=True, text=True)

    def test_build_inventory_cannot_select_another_release_version(self):
        public, private = keypair(self.root/'keys')
        result = subprocess.run([
            sys.executable, str(CI/'update_release.py'), 'utility-os', '--directory', str(self.bundle),
            '--version', '2026.11.2', '--repository', REPOSITORY, '--source', 'f'*40, '--timestamp', '0',
            '--boot', str(self.boot), '--legal', str(self.legal), '--public-key', str(public),
            '--private-key', str(private),
        ], capture_output=True, text=True)
        self.assertNotEqual(0, result.returncode, 'The publisher signed the version chosen by the build.')
        self.assertFalse((self.bundle/'cmprovision-update.json.minisig').exists())

    def test_isolated_preparation_and_disposable_signature_match_the_station_contract(self):
        result = self.prepare()
        self.assertEqual(0, result.returncode, result.stderr)
        boot = 'utility-os-2026.11.1.tar.gz'
        legal = 'utility-os-2026.11.1-legal-info.tar.gz'
        self.assertEqual({boot, legal}, {path.name for path in self.bundle.iterdir()})
        original = {name: (self.bundle/name).read_bytes() for name in (boot, legal)}
        with tarfile.open(self.bundle/boot) as archive:
            self.assertEqual(b'payload kernel8.img', archive.extractfile('boot/kernel8.img').read())
        with tarfile.open(self.bundle/legal) as archive:
            self.assertEqual(b'matching sources', archive.extractfile('legal-info/source.tar.gz').read())
        public, private = keypair(self.root/'keys')
        subprocess.run([
            sys.executable, str(CI/'update_release.py'), 'sign-utility-archives',
            '--version', '2026.11.1', '--kernel', '6.18.50-cmprovision', '--directory', str(self.bundle),
            '--repository', REPOSITORY, '--source', 'f'*40, '--timestamp', '0',
            '--public-key', str(public), '--private-key', str(private),
        ], check=True)
        value = update_release.verify(self.bundle, REPOSITORY, 'utility-os-2026.11.1', 'f'*40, public)
        self.assertEqual(('utility-os', '2026.11.1', '6.18.50-cmprovision'),
                         (value['component'], value['version'], value['utility']['kernel']))
        self.assertEqual(hashlib.sha256(original[boot]).hexdigest(), value['assets'][0]['sha256'])
        self.assertEqual(hashlib.sha256(original[legal]).hexdigest(), value['sources']['sha256'])
        self.assertEqual({boot, legal, 'SHA256SUMS', 'cmprovision-update.json', 'cmprovision-update.json.minisig'},
                         {path.name for path in self.bundle.iterdir()})
        # A retry from the same immutable input may resume an interrupted immutable draft.
        self.bundle = self.root/'retry'
        self.assertEqual(0, self.prepare().returncode)
        self.assertEqual(original, {name: (self.bundle/name).read_bytes() for name in (boot, legal)})

    def test_preparation_rejects_unexpected_members_and_source_mismatch(self):
        symlink = tarfile.TarInfo('legal-info/reference')
        symlink.type = tarfile.SYMTYPE
        symlink.linkname = 'source.tar.gz'
        for extra in (tarfile.TarInfo('other/file'), tarfile.TarInfo('scriptexecute64/unlisted'),
                      tarfile.TarInfo('legal-info/../outside'), tarfile.TarInfo('legal-info/source.tar.gz'), symlink):
            with self.subTest(extra=extra.name):
                result = self.prepare(extra)
                self.assertNotEqual(0, result.returncode)
                self.assertFalse(self.bundle.exists())
        wrong_kernel = self.prepare(kernel='6.18.66')
        self.assertNotEqual(0, wrong_kernel.returncode)
        self.assertFalse(self.bundle.exists())
        wrong_digest = self.prepare(digest='f'*64)
        self.assertNotEqual(0, wrong_digest.returncode)
        self.assertIn('SHA-256', wrong_digest.stderr)
        self.assertFalse(self.bundle.exists())
        (self.legal/'source.tar.gz').write_bytes(b'different sources')
        result = self.prepare()
        self.assertNotEqual(0, result.returncode)
        self.assertFalse(self.bundle.exists())

    def test_signing_rejects_extra_files_before_creating_a_signature(self):
        self.bundle.mkdir()
        for name in ('utility-os-2026.11.1.tar.gz', 'utility-os-2026.11.1-legal-info.tar.gz', 'extra.deb'):
            (self.bundle/name).write_bytes(b'candidate')
        public, private = keypair(self.root/'keys')
        result = subprocess.run([
            sys.executable, str(CI/'update_release.py'), 'sign-utility-archives',
            '--version', '2026.11.1', '--kernel', '6.18.50-cmprovision', '--directory', str(self.bundle),
            '--repository', REPOSITORY, '--source', 'f'*40, '--timestamp', '0',
            '--public-key', str(public), '--private-key', str(private),
        ], capture_output=True, text=True)
        self.assertNotEqual(0, result.returncode)
        self.assertFalse((self.bundle/'cmprovision-update.json.minisig').exists())

    def test_local_build_rehearsal_packages_buildroot_hardlinks_as_regular_source_files(self):
        os.link(self.legal/'source.tar.gz', self.legal/'second-copy.tar.gz')
        result = subprocess.run([
            sys.executable, '-I', str(CI/'package_utility_tree.py'), '--boot', str(self.boot),
            '--legal', str(self.legal), '--directory', str(self.bundle),
            '--version', '2026.11.1', '--kernel', '6.18.50-cmprovision',
        ], capture_output=True, text=True)
        self.assertEqual(0, result.returncode, result.stderr)
        with tarfile.open(self.bundle/'utility-os-2026.11.1-legal-info.tar.gz') as archive:
            for name in ('legal-info/source.tar.gz', 'legal-info/second-copy.tar.gz'):
                self.assertTrue(archive.getmember(name).isreg())
                self.assertEqual(b'matching sources', archive.extractfile(name).read())
        self.assertFalse((self.bundle/'cmprovision-update.json.minisig').exists())


if __name__ == '__main__':
    unittest.main()
