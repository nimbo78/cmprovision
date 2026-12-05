from importlib.machinery import SourceFileLoader
from importlib.util import module_from_spec, spec_from_loader
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest
from unittest.mock import patch


ROOT = Path(__file__).resolve().parents[2]
loader = SourceFileLoader('station_https', str(ROOT/'tools/station-https.py'))
spec = spec_from_loader(loader.name, loader)
https = module_from_spec(spec)
loader.exec_module(https)


class StationHttpsTest(unittest.TestCase):
    @unittest.skipUnless(shutil.which('openssl'), 'requires openssl')
    def test_accepts_wildcard_key_pair_and_rejects_mismatched_host_or_key(self):
        with tempfile.TemporaryDirectory() as name:
            path = Path(name)
            chain, key, wrong = path/'chain.pem', path/'key.pem', path/'wrong.pem'
            subprocess.run(['openssl', 'req', '-new', '-x509', '-newkey', 'ec',
                            '-pkeyopt', 'ec_paramgen_curve:prime256v1', '-nodes',
                            '-days', '1', '-subj', '/CN=*.lab.example',
                            '-addext', 'subjectAltName=DNS:*.lab.example',
                            '-out', chain, '-keyout', key],
                           check=True, capture_output=True)
            subprocess.run(['openssl', 'genpkey', '-algorithm', 'EC',
                            '-pkeyopt', 'ec_paramgen_curve:prime256v1', '-out', wrong],
                           check=True, capture_output=True)
            self.assertEqual(len(https.check_pair(chain, key, 'd62.lab.example')), 32)
            with self.assertRaisesRegex(ValueError, 'does not cover'):
                https.check_pair(chain, key, 'd62.other.lab.example')
            with self.assertRaisesRegex(ValueError, 'matching'):
                https.check_pair(chain, wrong, 'd62.lab.example')

    def test_failed_listener_check_restores_the_original_site(self):
        with tempfile.TemporaryDirectory() as name:
            site = Path(name)/'cmprovision-https.conf'
            site.write_bytes(b'old server')
            with patch.object(https, 'SITE', site), patch.object(https, 'reload_nginx') as reload:
                def failed_listener():
                    self.assertEqual(site.read_bytes(), b'new server')
                    raise ValueError('wrong certificate')
                with self.assertRaisesRegex(ValueError, 'wrong certificate'):
                    https.update_site(b'old server', b'new server', failed_listener)
                self.assertEqual(reload.call_count, 2)
            self.assertEqual(site.read_bytes(), b'old server')


if __name__ == '__main__':
    unittest.main()
