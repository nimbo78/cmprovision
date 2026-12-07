"""Exercise the hosted monthly writer with a tiny local Git origin and no GitHub credentials."""
import base64
from contextlib import chdir, contextmanager
import hashlib
import importlib.util
import os
from pathlib import Path
import stat
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch
import warnings
import zipfile


ROOT = Path(__file__).resolve().parents[2]
SCRIPT = ROOT / 'image/ci/monthly_utility.py'
PINS = 'utility-os/versions.env'
MESSAGES = 'tests/fixtures/utility-os/messages.txt'


def sha(data):
    return hashlib.sha256(data).hexdigest()


def git(repo, *args):
    return subprocess.check_output(['git', '-C', str(repo), *args], text=True).strip()


class MonthlyUtilityTest(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.root = Path(temporary.name)
        self.repo = self.root / 'repo'
        self.repo.mkdir()
        git(self.repo, 'init', '-q', '-b', 'main')
        git(self.repo, 'config', 'user.name', 'Local test')
        git(self.repo, 'config', 'user.email', 'local@example.invalid')
        git(self.repo, 'config', 'core.autocrlf', 'false')
        self.download = self.root / 'download'
        self.download.mkdir()
        self.archive = self.download / 'utility-os-42-1.zip'

        # Derive boot paths from the shipped manifests, also available in an exported source tree.
        names = {MESSAGES, 'scriptexecute64/MANIFEST', 'scriptexecute/MANIFEST'}
        for osdir in ('scriptexecute64', 'scriptexecute'):
            for line in (ROOT / osdir / 'MANIFEST').read_text().splitlines():
                if line.startswith('file='):
                    name = line.split(' ', 2)[2]
                    if osdir == 'scriptexecute64' or name.startswith('usb/'):
                        names.add(osdir + '/' + name)
        self.files = {name: (name + '\n').encode() for name in names}
        self.pin_text = (ROOT / PINS).read_text().splitlines()
        self.values = dict(line.split('=', 1) for line in self.pin_text if line.startswith('UOS_'))
        self.values.update(UOS_VERSION='2025.10', UOS_RPI_UTILS_COMMIT='1' * 40)
        for name, key in [('start4.elf', 'UOS_START4_SHA256'), ('fixup4.dat', 'UOS_FIXUP4_SHA256'),
                          ('bootfiles.bin', 'UOS_BOOTFILES_SHA256')]:
            self.values[key] = sha(self.files['scriptexecute64/' + name])
        self.files['scriptexecute64/usb/bootfiles.bin'] = self.files['scriptexecute64/bootfiles.bin']
        for osdir in ('scriptexecute', 'scriptexecute64'):
            self.files[osdir + '/usb/config.txt'] = b'boot_ramdisk=1\n'
        self.write('scriptexecute/bootfiles.bin', self.files['scriptexecute/usb/bootfiles.bin'])
        self.write('utility-os/board/cmprovision/config.txt', self.files['scriptexecute64/config.txt'])
        self.write('utility-os/board/cmprovision/cmdline.txt', b'console=tty1 uos=@UOS_VERSION@\n')
        self.write(PINS, self.pins())
        self.inventories()
        for name, data in self.files.items():
            self.write(name, data)
        git(self.repo, 'add', '.')
        git(self.repo, 'update-index', '--chmod=+x', 'scriptexecute64/overlays/dwc2.dtbo')
        git(self.repo, 'commit', '-qm', 'Checked source')
        self.source = git(self.repo, 'rev-parse', 'HEAD')

        self.values.update(UOS_VERSION='2025.11', UOS_RPI_UTILS_COMMIT='2' * 40)
        self.files['scriptexecute64/kernel8.img'] = b'updated kernel image'
        self.inventories()
        self.env = dict(os.environ, GITHUB_EVENT_NAME='schedule', GITHUB_REF='refs/heads/main',
                        GITHUB_SHA=self.source, PINS_DATA=base64.b64encode(self.pins()).decode(),
                        MONTHLY_VERSION='2025.11', GITHUB_SERVER_URL='https://github.com',
                        GITHUB_REPOSITORY='example/cmprovision', GITHUB_RUN_ID='42')
        self.env.pop('GH_TOKEN', None)
        self.env.pop('GITHUB_TOKEN', None)

    def write(self, name, data):
        path = self.repo / name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_bytes(data)

    def pins(self):
        return ('\n'.join(line if line.startswith('#') else line.split('=')[0] + '=' + self.values[line.split('=')[0]]
                          for line in self.pin_text) + '\n').encode()

    def inventories(self):
        version = self.values['UOS_VERSION']
        self.files['scriptexecute64/cmdline.txt'] = ('console=tty1 uos=' + version + '\n').encode()
        self.files[MESSAGES] = ('# The messages of the tools of the utility OS ' + version + ', recorded under QEMU\n').encode()
        for osdir in ('scriptexecute', 'scriptexecute64'):
            manifest = osdir + '/MANIFEST'
            metadata = (ROOT / manifest).read_text().split('file=')[0].splitlines()
            if osdir == 'scriptexecute64':
                metadata = [line if not line.startswith(('version=', 'rpi_utils=')) else
                            ('version=' + version if line.startswith('version=') else
                             'rpi_utils=' + self.values['UOS_RPI_UTILS_COMMIT']) for line in metadata]
            data = {n.removeprefix(osdir + '/'): v for n, v in self.files.items()
                    if n.startswith(osdir + '/') and n != manifest}
            if osdir == 'scriptexecute':
                data['bootfiles.bin'] = self.files['scriptexecute/usb/bootfiles.bin']
            rows = [f'file={sha(data[name])} {len(data[name])} {name}' for name in sorted(data)]
            self.files[manifest] = ('\n'.join(metadata + rows) + '\n').encode()

    def pack(self, files=None, duplicate=False):
        with zipfile.ZipFile(self.archive, 'w', compression=zipfile.ZIP_DEFLATED) as archive:
            for name, content in (self.files if files is None else files).items():
                archive.writestr(name, content)
            if duplicate:
                with warnings.catch_warnings():
                    warnings.simplefilter('ignore', UserWarning)
                    archive.writestr(MESSAGES, b'second copy')
        self.env['ARTIFACT_DIGEST'] = sha(self.archive.read_bytes())

    def run_helper(self, *args):
        return subprocess.run([sys.executable, '-I', str(SCRIPT), *map(str, args)], cwd=self.repo, env=self.env,
                              capture_output=True, text=True)

    def test_updater_emits_only_a_validated_changed_pin_file(self):
        same = self.run_helper('pins')
        self.assertEqual(0, same.returncode, same.stderr)
        self.assertEqual('changed=no', same.stdout.strip())
        self.write(PINS, self.pins())
        moved = self.run_helper('pins')
        self.assertEqual(0, moved.returncode, moved.stderr)
        outputs = dict(line.split('=', 1) for line in moved.stdout.splitlines())
        self.assertEqual('yes', outputs['changed'])
        self.assertEqual(self.pins(), base64.b64decode(outputs['data'], validate=True))
        for bad in (self.pins() + b'UOS_EXTRA=1\n', self.pins() + b'UOS_VERSION=2025.12\n',
                    self.pins().replace(b'UOS_LINUX_TAG=stable_', b'UOS_LINUX_TAG=draft '),
                    self.pins().replace(b'UOS_LINUX_COMMIT=', b'# missing '),
                    self.pins() + b'# unexpected comment\n', self.pins().replace(b'2025.11\n', b'2025.13\n')):
            with self.subTest(bad=bad[-45:]):
                self.write(PINS, bad)
                failure = self.run_helper('pins')
                self.assertNotEqual(0, failure.returncode)
                self.assertNotIn('data=', failure.stdout)

    def test_only_the_expected_complete_archive_is_staged_with_trusted_modes(self):
        self.pack()
        result = self.run_helper('stage', self.download)
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual('version=2025.11', result.stdout.strip())
        self.assertEqual('updated kernel image', git(self.repo, 'show', ':scriptexecute64/kernel8.img'))
        self.assertEqual(self.pins().decode().strip(), git(self.repo, 'show', ':' + PINS))
        self.assertTrue(git(self.repo, 'ls-files', '-s', 'scriptexecute64/overlays/dwc2.dtbo').startswith('100755 '))
        self.assertEqual(self.source, git(self.repo, 'rev-parse', 'HEAD'))

    def test_archive_or_pin_rejection_leaves_the_git_index_untouched(self):
        base_tree = git(self.repo, 'write-tree')
        regular = 'scriptexecute64/kernel8.img'
        symlink = zipfile.ZipInfo(regular)
        symlink.create_system = 3
        symlink.external_attr = (stat.S_IFLNK | 0o777) << 16
        variants = {
            'extra path': dict(self.files, **{'scriptexecute64/notes': b'extra'}),
            'missing path': {n: v for n, v in self.files.items() if n != MESSAGES},
            'wrong path': dict(self.files, **{'scriptexecute64/../notes': b'extra'}),
            'symbolic link': {symlink if n == regular else n: v for n, v in self.files.items()},
            'wrong inventory': dict(self.files, **{regular: b'incomplete transfer'}),
            'wrong source version': dict(self.files, **{'scriptexecute64/MANIFEST':
                self.files['scriptexecute64/MANIFEST'].replace(b'version=2025.11', b'version=2025.10')}),
            'legacy inventory': dict(self.files, **{'scriptexecute/MANIFEST':
                self.files['scriptexecute/MANIFEST'] + b'note=extra\n'}),
            'wrong upstream firmware': dict(self.files, **{'scriptexecute64/start4.elf': b'other firmware'}),
            'duplicates': self.files, 'wrong digest': self.files, 'wrong source': self.files, 'invalid pins': self.files,
        }
        for label, files in variants.items():
            with self.subTest(label=label), patch.dict(self.env):
                self.pack(files, duplicate=label == 'duplicates')
                if label == 'wrong digest':
                    self.env['ARTIFACT_DIGEST'] = '0' * 64
                if label == 'wrong source':
                    self.env['GITHUB_SHA'] = '1' * 40
                if label == 'invalid pins':
                    self.env['PINS_DATA'] = base64.b64encode(self.pins() + b'UNEXPECTED=true\n').decode()
                result = self.run_helper('stage', self.download)
                self.assertNotEqual(0, result.returncode, label)
                self.assertEqual(base_tree, git(self.repo, 'write-tree'))

    def test_pull_request_and_manual_rehearsals_use_only_the_source_pins(self):
        self.values.update(UOS_VERSION='2025.10', UOS_RPI_UTILS_COMMIT='1' * 40)
        self.inventories()
        self.pack()
        for event in ('pull_request', 'workflow_dispatch'):
            with self.subTest(event=event), patch.dict(self.env, GITHUB_EVENT_NAME=event, PINS_DATA='unused'):
                git(self.repo, 'read-tree', 'HEAD')
                checked = self.run_helper('stage', self.download)
                self.assertEqual(0, checked.returncode, checked.stderr)
                self.assertEqual('version=2025.10', checked.stdout.strip())
                self.assertNotEqual(0, self.run_helper('publish').returncode)

    @contextmanager
    def publication(self):
        remote = self.root / 'origin.git'
        git(self.repo, 'clone', '-q', '--bare', str(self.repo), str(remote))
        checkout = self.root / 'writer'
        git(self.repo, 'clone', '-q', '--depth=1', remote.as_uri(), str(checkout))
        self.repo = checkout
        self.pack()
        stage = self.run_helper('stage', self.download)
        self.assertEqual(0, stage.returncode, stage.stderr)
        spec = importlib.util.spec_from_file_location('monthly_utility', SCRIPT)
        writer = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(writer)
        stored = {}

        def github(method, path, body=None):
            if method == 'GET':
                self.assertIn('head=example%3Autility-os%2F2025.11', path)
                return [{'number': 17, 'user': {'login': 'github-actions[bot]'}, 'body': stored['body']}] if stored else []
            self.assertEqual('repos/example/cmprovision/pulls' + ('/17' if stored else ''), path)
            self.assertEqual('PATCH' if stored else 'POST', method)
            if not stored:
                self.assertEqual('main', body['base'])
                self.assertEqual('utility-os/2025.11', body['head'])
            stored.update(body)
            return {'number': 17}

        with patch.dict(os.environ, self.env, clear=True), patch.object(writer, 'github', github), chdir(self.repo):
            yield writer, remote, stored

    def advance_main(self, remote, name, data):
        contributor = self.root / 'contributor'
        git(self.repo, 'clone', '-q', str(remote), str(contributor))
        path = contributor / name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_bytes(data)
        git(contributor, 'add', '--', name)
        git(contributor, '-c', 'user.name=Local test', '-c', 'user.email=local@example.invalid',
            'commit', '-qm', 'Concurrent update')
        git(contributor, 'push', '-q', 'origin', 'main')
        return git(contributor, 'rev-parse', 'HEAD')

    def test_docs_can_advance_on_main_while_the_proposal_keeps_its_tested_parent(self):
        with self.publication() as (writer, remote, _):
            main = self.advance_main(remote, 'docs/operations.md', b'New documentation\n')
            writer.publish()
            tip = git(remote, 'rev-parse', 'refs/heads/utility-os/2025.11')
            self.assertEqual(self.source, git(remote, 'rev-parse', tip + '^'))
            self.assertEqual(main, git(remote, 'rev-parse', 'main'))
            self.assertEqual('', git(remote, 'diff', '--name-only', self.source, tip, '--', 'docs'))

    def test_changed_main_pins_preserve_the_new_main_and_skip_the_proposal(self):
        with self.publication() as (writer, remote, stored):
            main = self.advance_main(remote, PINS, self.pins())
            with self.assertRaises(ValueError):
                writer.publish()
            self.assertEqual(main, git(remote, 'rev-parse', 'main'))
            self.assertEqual('', git(remote, 'for-each-ref', '--format=%(refname)', 'refs/heads/utility-os'))
            self.assertEqual({}, stored)

    def test_retrying_an_older_run_preserves_a_proposal_built_after_unrelated_changes(self):
        with self.publication() as (writer, remote, _):
            newer_source = self.advance_main(remote, 'docs/operations.md', b'New documentation\n')
            git(self.repo, 'fetch', '-q', 'origin', 'main')
            git(self.repo, 'read-tree', 'HEAD')
            git(self.repo, 'checkout', '-q', '--detach', newer_source)
            with patch.dict(os.environ, GITHUB_SHA=newer_source), patch.dict(self.env, GITHUB_SHA=newer_source):
                prepared = self.run_helper('stage', self.download)
                self.assertEqual(0, prepared.returncode, prepared.stderr)
                writer.publish()
            ref = 'refs/heads/utility-os/2025.11'
            newer_proposal = git(remote, 'rev-parse', ref)
            git(self.repo, 'read-tree', 'HEAD')
            git(self.repo, 'checkout', '-q', '--detach', self.source)
            prepared = self.run_helper('stage', self.download)
            self.assertEqual(0, prepared.returncode, prepared.stderr)
            with self.assertRaises(ValueError):
                writer.publish()
            self.assertEqual(newer_proposal, git(remote, 'rev-parse', ref))
            self.assertEqual('New documentation', git(remote, 'show', ref + ':docs/operations.md'))

    def test_real_git_publication_can_be_retried_and_refreshes_the_existing_pull_request(self):
        with self.publication() as (writer, remote, stored):
            writer.publish()
            ref = 'refs/heads/utility-os/2025.11'
            first = git(remote, 'rev-parse', ref)
            self.assertEqual(self.source, git(remote, 'rev-parse', first + '^'))
            self.assertEqual('updated kernel image', git(remote, 'show', ref + ':scriptexecute64/kernel8.img'))
            self.assertIn('https://github.com/example/cmprovision/actions/runs/42', stored['body'])
            self.assertIn('# 🇷🇺 Русский', stored['body'])
            writer.publish()
            self.assertEqual(first, git(remote, 'rev-parse', ref))
            # Simulate another checked build of the same version on the same base.
            self.files['scriptexecute64/kernel8.img'] = b'rebuilt kernel'
            self.inventories()
            self.pack()
            git(self.repo, 'read-tree', 'HEAD')
            staged = self.run_helper('stage', self.download)
            self.assertEqual(0, staged.returncode, staged.stderr)
            writer.publish()
            refreshed = git(remote, 'rev-parse', ref)
            self.assertNotEqual(first, refreshed)
            git(remote, 'merge-base', '--is-ancestor', first, refreshed)
            self.assertEqual('rebuilt kernel', git(remote, 'show', ref + ':scriptexecute64/kernel8.img'))
            self.assertEqual(self.source, git(remote, 'rev-parse', 'main'))
            # The PR records the exact tip it previously published. Even a matching Git email alone
            # cannot authorize replacement of a collaborator's subsequent commit.
            manual = git(self.repo, '-c', 'user.name=Local test', '-c', 'user.email=41898282+github-actions[bot]@users.noreply.github.com',
                         'commit-tree', 'HEAD^{tree}', '-p', refreshed, '-m', 'Manual edit')
            git(self.repo, 'push', '-q', 'origin', manual + ':' + ref)
            with self.assertRaises(ValueError):
                writer.publish()
            self.assertEqual(manual, git(remote, 'rev-parse', ref))


if __name__ == '__main__':
    unittest.main()
