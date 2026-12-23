from datetime import datetime, timedelta, timezone
from importlib.machinery import SourceFileLoader
from importlib.util import module_from_spec, spec_from_loader
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

from cryptography import x509
from cryptography.hazmat.primitives import hashes, serialization
from cryptography.hazmat.primitives.asymmetric import ec
from cryptography.x509.oid import NameOID


def load(name):
    loader = SourceFileLoader(name, str(Path(__file__).resolve().parents[2]/'tools'/f'{name}.py'))
    module = module_from_spec(spec_from_loader(name, loader))
    loader.exec_module(module)
    return module


class RoamingHttpsTest(unittest.TestCase):
    def setUp(self):
        self.tool = load('roaming-https')
        self.https = h = load('station-https')
        root = Path(self.enterContext(tempfile.TemporaryDirectory()))
        h.LEGACY_UNIT, h.LEGACY_CONFIG = root/'stand.service', root/'stand.conf'
        h.LEGACY_CERTIFICATE, h.STATE, h.ORIGIN, h.SITE = root/'server.crt', root, root/'origin', root/'site'
        h.LEGACY_UNIT.write_text(f'ExecStart=/usr/sbin/nginx -c {h.LEGACY_CONFIG}\n')
        (root/'multi-user.target.wants').mkdir()
        (root/'multi-user.target.wants'/h.LEGACY_UNIT.name).symlink_to(h.LEGACY_UNIT)
        (root/'policy').write_text('external\n')
        self.first, self.next = '192.0.2.11', '198.51.100.15'
        h.ORIGIN.write_text('https://'+self.first+'\n')
        h.LEGACY_CONFIG.write_text(
            f'    listen {self.first}:443 ssl;\n    server_name station.local {self.first};\n'
            f'    ssl_certificate {h.LEGACY_CERTIFICATE};\n    deny all;\n'
            '    fastcgi_pass unix:/run/php/cmprovision-fpm.sock;\n')
        key = ec.generate_private_key(ec.SECP256R1())
        (root/'server.key').write_bytes(key.private_bytes(serialization.Encoding.PEM,
            serialization.PrivateFormat.PKCS8, serialization.NoEncryption()))
        (root/'server.key').chmod(0o600)
        now = datetime.now(timezone.utc)
        subject = x509.Name([x509.NameAttribute(NameOID.COMMON_NAME, 'station.local')])
        san = [x509.DNSName('station.local')] + [x509.IPAddress(h.ipaddress.ip_address(ip)) for ip in (self.first, self.next)]
        self.leaf = (x509.CertificateBuilder().subject_name(subject).issuer_name(subject)
            .public_key(key.public_key()).serial_number(x509.random_serial_number())
            .not_valid_before(now-timedelta(days=1)).not_valid_after(now+timedelta(days=30))
            .add_extension(x509.SubjectAlternativeName(san), False)
            .add_extension(x509.BasicConstraints(ca=False, path_length=None), True)
            .sign(key, hashes.SHA256()).public_bytes(serialization.Encoding.PEM))
        h.LEGACY_CERTIFICATE.write_bytes(self.leaf)
        (root/'roaming.crt').write_bytes(self.leaf)
        # The production helper rejects group-writable metadata, regardless of the developer's umask.
        for path in (h.LEGACY_UNIT, h.LEGACY_CONFIG, h.LEGACY_CERTIFICATE, root/'roaming.crt'):
            path.chmod(0o644)
        self.restart = self.enterContext(patch.object(self.tool, 'restart'))
        self.probe = self.enterContext(patch.object(h, 'probe_external'))

    def test_only_default_wireless_uplink_with_local_address(self):
        route = dict(dev='wlan1', prefsrc='192.168.53.11', metric=10)
        select = self.tool.preferred_ip
        self.assertEqual(select([dict(route, metric=20, dev='wlan0'), route]), route['prefsrc'])
        for choices in ([], [dict(route, dev='eth0')], [dict(route, dev='tun0')],
                        [dict(route, prefsrc='127.0.0.1')], [dict(route, prefsrc='192.0.2.3')],
                        [dict(route, flags=['linkdown'])], [dict(route, prefsrc='172.20.0.1')],
                        [dict(route, prefsrc='')], [dict(route, dev='eth0', metric=5), route]):
            self.assertIsNone(select(choices))

    def test_reuses_known_certificate_and_updates_only_listener_and_name(self):
        h = self.https
        before = h.LEGACY_CONFIG.read_text()
        self.tool.follow(h, self.next)
        self.assertEqual(h.LEGACY_CONFIG.read_text(), before.replace(self.first, self.next))
        self.assertEqual(h.LEGACY_CERTIFICATE.read_bytes(), self.leaf)
        self.assertEqual(h.ORIGIN.read_text(), 'https://'+self.next+'\n')
        self.probe.assert_called_once_with('https://'+self.next, legacy_only=True)
        self.tool.follow(h, self.next)
        self.restart.assert_called_once()

    def test_new_address_gets_server_leaf_only_and_return_restores_original(self):
        h = self.https
        self.tool.follow(h, '203.0.113.14')
        origin, cert = h.legacy_management_endpoint()
        self.assertEqual(origin, 'https://203.0.113.14')
        self.assertFalse(cert.extensions.get_extension_for_class(x509.BasicConstraints).value.ca)
        cert.verify_directly_issued_by(cert)
        self.assertIn('station.local', cert.extensions.get_extension_for_class(
            x509.SubjectAlternativeName).value.get_values_for_type(x509.DNSName))
        self.tool.follow(h, self.first)
        self.assertEqual(h.LEGACY_CERTIFICATE.read_bytes(), self.leaf)

    def test_failed_probe_restores_all_files(self):
        h = self.https
        self.probe.side_effect = ValueError('not our login')
        before = (h.ORIGIN.read_bytes(), h.LEGACY_CONFIG.read_bytes(), h.LEGACY_CERTIFICATE.read_bytes())
        with self.assertRaises(ValueError):
            self.tool.follow(h, '203.0.113.14')
        self.assertEqual(before, (h.ORIGIN.read_bytes(), h.LEGACY_CONFIG.read_bytes(), h.LEGACY_CERTIFICATE.read_bytes()))
        self.assertEqual(self.restart.call_count, 2)

    def test_interrupted_move_restores_only_known_files_before_retry(self):
        h = self.https
        config = h.LEGACY_CONFIG.read_text()
        changed = config.replace(self.first, self.next)
        journal = h.STATE/'roaming-pending.json'
        old = h.ORIGIN.read_text()
        journal.write_text(h.json.dumps([[self.leaf.decode()]*2, [config, changed], [old, 'https://'+self.next+'\n']]))
        h.LEGACY_CONFIG.write_text('operator edit')
        with self.assertRaises(ValueError):
            self.tool.follow(h, self.first)
        self.assertEqual(h.LEGACY_CONFIG.read_text(), 'operator edit')
        h.LEGACY_CONFIG.write_text(changed)
        self.tool.follow(h, self.first)
        self.assertFalse(journal.exists())
        self.assertEqual(h.LEGACY_CONFIG.read_text(), config)
        self.restart.assert_called_once()

    def test_interrupted_move_retries_on_new_network_without_binding_the_old_address(self):
        h = self.https
        old = h.ORIGIN.read_text()
        config = h.LEGACY_CONFIG.read_text()
        changed = config.replace(self.first, self.next)
        journal = h.STATE/'roaming-pending.json'
        journal.write_text(h.json.dumps([[self.leaf.decode()]*2, [config, changed], [old, 'https://'+self.next+'\n']]))
        h.LEGACY_CONFIG.write_text(changed)
        h.LEGACY_CONFIG.chmod(0o600)

        def bind_current_address():
            if self.first in h.LEGACY_CONFIG.read_text():
                raise OSError('old address is no longer local')

        self.restart.side_effect = bind_current_address
        self.tool.follow(h, self.next)
        self.restart.assert_called_once()
        self.probe.assert_called_once_with('https://'+self.next, legacy_only=True)
        self.assertFalse(journal.exists())
        self.assertEqual(h.LEGACY_CONFIG.read_text(), changed)
        self.assertEqual(h.ORIGIN.read_text(), 'https://'+self.next+'\n')
        self.assertEqual(h.LEGACY_CONFIG.stat().st_mode & 0o777, 0o600)

    def test_never_overrides_another_site_or_external_origin(self):
        h = self.https
        h.ORIGIN.write_text('https://other.invalid\n')
        self.tool.follow(h, self.next)
        h.ORIGIN.write_text('https://'+self.first+'\n')
        h.SITE.touch()
        self.tool.follow(h, self.next)
        h.SITE.unlink()
        (h.STATE/'roaming.crt').unlink()
        self.tool.follow(h, self.next)
        self.restart.assert_not_called()
        self.probe.assert_not_called()
