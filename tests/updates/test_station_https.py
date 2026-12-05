from importlib.machinery import SourceFileLoader
from importlib.util import module_from_spec, spec_from_loader
from datetime import datetime, timedelta, timezone
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest
from unittest.mock import patch

from cryptography import x509
from cryptography.hazmat.primitives import hashes, serialization
from cryptography.hazmat.primitives.asymmetric import ec

ROOT = Path(__file__).resolve().parents[2]
loader = SourceFileLoader('station_https', str(ROOT/'tools/station-https.py'))
spec = spec_from_loader(loader.name, loader)
https = module_from_spec(spec)
loader.exec_module(https)


class StationHttpsTest(unittest.TestCase):
    def test_fullchain_with_an_intermediate_and_wrong_certificate_order(self):
        private_keys = [ec.generate_private_key(ec.SECP256R1()) for _ in range(3)]
        root, intermediate, leaf = [x509.Name([x509.NameAttribute(x509.NameOID.COMMON_NAME, name)])
                                    for name in ('Root CA', 'Issuing CA', 'd62.lab.example')]
        now = datetime.now(timezone.utc)

        def signed_certificate(subject, issuer, key, issuer_key):
            builder = (x509.CertificateBuilder().subject_name(subject).issuer_name(issuer)
                       .public_key(key.public_key()).serial_number(x509.random_serial_number())
                       .not_valid_before(now-timedelta(hours=1)).not_valid_after(now+timedelta(days=1)))
            if subject == leaf:
                builder = builder.add_extension(x509.SubjectAlternativeName([x509.DNSName('d62.lab.example')]),
                                                critical=False)
            else:
                builder = builder.add_extension(x509.BasicConstraints(ca=True, path_length=None), critical=True)
            return builder.sign(issuer_key, hashes.SHA256()).public_bytes(serialization.Encoding.PEM)

        root_pem = signed_certificate(root, root, private_keys[0], private_keys[0])
        ca_pem = signed_certificate(intermediate, root, private_keys[1], private_keys[0])
        leaf_pem = signed_certificate(leaf, intermediate, private_keys[2], private_keys[1])
        with tempfile.TemporaryDirectory() as name:
            path = Path(name)
            cert, key = path/'fullchain.pem', path/'privkey.pem'
            key.write_bytes(private_keys[2].private_bytes(serialization.Encoding.PEM,
                            serialization.PrivateFormat.PKCS8, serialization.NoEncryption()))
            cert.write_bytes(leaf_pem + ca_pem)
            self.assertEqual(len(https.check_pair(cert, key, 'd62.lab.example')), 32)
            cert.write_bytes(leaf_pem + root_pem + ca_pem)
            with self.assertRaisesRegex(ValueError, 'issuing chain'):
                https.check_pair(cert, key, 'd62.lab.example')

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
