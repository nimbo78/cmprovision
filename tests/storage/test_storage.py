import importlib.util
from pathlib import Path
import subprocess
import tempfile
from types import SimpleNamespace
import unittest
import os
from unittest.mock import patch

SOURCE = Path(__file__).resolve().parents[2] / 'tools/station-storage.py'

class StorageTest(unittest.TestCase):
    def setUp(self):
        spec = importlib.util.spec_from_file_location('storage', SOURCE)
        self.storage = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(self.storage)
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)

    def test_fixed_collector_reports_sizes_and_shared_snapshot_estimate(self):
        app = self.root/'app'; app.mkdir()
        uploads = app/'public'/'uploads'; uploads.mkdir(parents=True)
        commands=[]
        def run(argv, **kwargs):
            commands.append(argv)
            return SimpleNamespace(returncode=0, stdout='4096\tfixture\n')
        result=self.storage.collect({'application':app,'uploads':uploads}, app=app, runner=run)
        self.assertEqual(result['schema'],1)
        self.assertEqual(result['categories']['uploads']['bytes'],4096)
        self.assertEqual(result['snapshot'], {'shared': 0})
        self.assertEqual(len(commands), 2)
        self.assertTrue(all(command[0]=='/usr/bin/du' for command in commands))
        self.assertIn('--exclude='+str(uploads), commands[0])

    def test_symlink_and_symlink_parent_are_unknown_without_running_du(self):
        target=self.root/'real'; target.mkdir()
        (target/'child').mkdir()
        link=self.root/'link'; link.symlink_to(target, target_is_directory=True)
        def run(*args,**kwargs):self.fail('Unsafe paths must not be measured')
        for path in (link,link/'child'):
            result=self.storage.measure(path, runner=run)
            self.assertIsNone(result['bytes'])
            self.assertEqual(result['state'],'unknown')

    def test_rollback_counts_only_extra_blocks_shared_with_uploads(self):
        app = self.root/'app'
        uploads = app/'public/uploads'
        uploads.mkdir(parents=True)
        recovery = self.root/'rollback'
        recovery.mkdir()
        source = uploads/'demo-arm64.img.xz'
        source.write_bytes(b'a'*65536)
        (recovery/'pin-demo-arm64.img.xz').hardlink_to(source)
        (uploads/'temp.gz.part').write_bytes(b't'*16384)
        with patch('update_system.IMAGE_OWNER', os.getuid()):
            result = self.storage.collect({'uploads':uploads, 'update_recovery':recovery}, app=app)
        self.assertEqual(source.stat().st_blocks * 512, result['snapshot']['shared'])
        self.assertLess(result['categories']['update_recovery']['bytes'], source.stat().st_blocks * 512)

    def test_missing_directory_is_zero_but_timeout_is_unknown(self):
        self.assertEqual(self.storage.measure(self.root/'absent')['bytes'],0)
        def run(*args,**kwargs):raise subprocess.TimeoutExpired('du',1)
        value=self.storage.measure(self.root,runner=run)
        self.assertIsNone(value['bytes'])

    def test_collector_has_no_delete_operations_or_user_path_arguments(self):
        value=subprocess.run(['python3',str(SOURCE),'../../etc'],capture_output=True,text=True)
        self.assertNotEqual(value.returncode,0)
        self.assertNotIn('categories',value.stdout)

if __name__=='__main__':unittest.main()
