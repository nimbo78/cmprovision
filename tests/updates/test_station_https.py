from importlib.machinery import SourceFileLoader
from importlib.util import module_from_spec, spec_from_loader
from datetime import datetime, timedelta, timezone
import ipaddress
from pathlib import Path
from types import SimpleNamespace
import shutil
import http.client
import json
import socket
import subprocess
import tempfile
import threading
import unittest
from unittest.mock import MagicMock, patch

from cryptography import x509
from cryptography.hazmat.primitives import hashes, serialization
from cryptography.hazmat.primitives.asymmetric import ec
from cryptography.x509.oid import NameOID

ROOT = Path(__file__).resolve().parents[2]
loader = SourceFileLoader('station_https', str(ROOT/'tools/station-https.py'))
spec = spec_from_loader(loader.name, loader)
https = module_from_spec(spec)
loader.exec_module(https)


class StationHttpsTest(unittest.TestCase):
    def setUp(self):
        root = Path(self.enterContext(tempfile.TemporaryDirectory()))
        self.enterContext(patch.multiple(https, LEGACY_UNIT=root/'unused.service',
                                        LEGACY_CONFIG=root/'unused.conf',
                                        LEGACY_CERTIFICATE=root/'unused.crt', create=True))

    def test_stage_preserves_the_separate_legacy_nginx_and_scopes_tls_trust_to_its_origin(self):
        with tempfile.TemporaryDirectory() as name:
            root = Path(name)
            unit = root/'cmprovision-management-https.service'
            config = root/'cmprovision-management-tls.conf'
            cert_dir = root/'legacy-certificate'
            cert_dir.mkdir(mode=0o700)
            cert = cert_dir/'server.crt'
            origin = root/'origin'
            site = root/'bootstrap-nginx.conf'
            private = root/'private'
            unit.write_text(f'[Service]\nExecStart=/usr/sbin/nginx -c {config} -g "daemon off;"\n')
            wants = root/'multi-user.target.wants'
            wants.mkdir()
            enable_link = wants/unit.name
            enable_link.symlink_to(unit)
            config.write_bytes(b'# Comment: caf\xe9\n' +
                               ('http {\nserver {\n    listen 192.0.2.3:443 ssl;\n'
                                f'    ssl_certificate {cert};\n'
                                '    fastcgi_pass unix:/run/php/cmprovision-fpm.sock;\n}\n}\n').encode())
            key = ec.generate_private_key(ec.SECP256R1())
            subject = x509.Name([x509.NameAttribute(NameOID.COMMON_NAME, 'legacy station')])
            now = datetime.now(timezone.utc)
            certificate = (x509.CertificateBuilder().subject_name(subject).issuer_name(subject)
                           .public_key(key.public_key()).serial_number(x509.random_serial_number())
                           .not_valid_before(now-timedelta(days=1)).not_valid_after(now+timedelta(days=1))
                           .add_extension(x509.SubjectAlternativeName(
                               [x509.IPAddress(ipaddress.IPv4Address('192.0.2.3'))]), critical=False)
                           .sign(key, hashes.SHA256()))
            pem = certificate.public_bytes(serialization.Encoding.PEM)
            cert.write_bytes(pem)
            for path in (unit, config, cert):
                path.chmod(0o644)
            original_config = config.read_bytes()
            with patch.multiple(https, LEGACY_UNIT=unit, LEGACY_CONFIG=config, LEGACY_CERTIFICATE=cert,
                                STATE=private, SITE=site, ORIGIN=origin, create=True), \
                    patch.object(https, 'foreign_site', return_value=False), \
                    patch.object(https, 'available_port', return_value=True), \
                    patch.object(https.socket, 'gethostname', return_value='station1'), \
                    patch.object(https.subprocess, 'run'):
                https.stage()
                https.stage()
                self.assertEqual(origin.read_text().strip(), 'https://192.0.2.3')
                self.assertEqual((private/'policy').read_text().strip(), 'legacy')
                self.assertEqual(config.read_bytes(), original_config)
                self.assertFalse(site.exists())
                self.assertFalse((private/'bootstrap').exists())

                with patch.object(https.ssl, 'create_default_context') as context, \
                        patch.object(https.socket, 'create_connection', side_effect=OSError):
                    with self.assertRaises(OSError):
                        https.verify()
                    context.assert_called_once_with(cadata=pem.decode('ascii'))
                    context.reset_mock()
                    origin.write_text('https://192.0.2.4\n')
                    with self.assertRaisesRegex(ValueError, 'legacy HTTPS configuration changed'):
                        https.verify()
                    context.assert_not_called()
                    (private/'policy').write_text('external\n')
                    with self.assertRaises(OSError):
                        https.verify()
                    context.assert_called_once_with()

                origin.write_text('https://192.0.2.3\n')
                (private/'policy').write_text('legacy\n')
                probes = MagicMock(spec=Path)
                probes.is_symlink.return_value = False
                probes.stat.return_value = SimpleNamespace(st_uid=0, st_mode=0o40711)
                proof_file = root/'probe'
                probes.__truediv__.return_value = proof_file
                with patch.object(https.ssl, 'create_default_context') as context, \
                        patch.object(https.socket, 'create_connection'), \
                        patch.object(https, 'PROBES', probes), \
                        patch.object(https, 'check_management_http') as check_http:
                    peer = context.return_value.wrap_socket.return_value.__enter__.return_value
                    other = https.bootstrap_pair('other.example')/'fullchain.pem'
                    wrong = x509.load_pem_x509_certificate(other.read_bytes())
                    peer.getpeercert.return_value = wrong.public_bytes(serialization.Encoding.DER)
                    with self.assertRaisesRegex(ValueError, 'certificate differs'):
                        https.verify()
                    check_http.assert_not_called()
                    peer.getpeercert.return_value = certificate.public_bytes(serialization.Encoding.DER)
                    https.verify()
                    check_http.assert_called_once()
                    self.assertFalse(proof_file.exists())

                enable_link.unlink()
                https.stage()
                self.assertFalse(origin.exists())
                self.assertFalse(site.exists())
                enable_link.symlink_to(unit)
                https.stage()
                self.assertEqual(origin.read_text().strip(), 'https://192.0.2.3')
                cert.chmod(0o666)
                https.stage()
                self.assertFalse(origin.exists())
                self.assertFalse(site.exists())

    def test_package_verifier_has_an_identity_separate_from_the_legacy_nginx(self):
        verifier = 'cmprovision-management-https-check.service'
        unit = (ROOT/'debian'/verifier).read_text()
        install = (ROOT/'debian/install').read_text().splitlines()
        self.assertIn(f'debian/{verifier} lib/systemd/system', install)
        self.assertNotIn('debian/cmprovision-management-https.service lib/systemd/system', install)
        after = next(line for line in unit.splitlines() if line.startswith('After='))
        self.assertIn('cmprovision-management-https.service', after.split('=', 1)[1].split())
        self.assertIn('ExecStart=/usr/sbin/cmprovision-https verify', unit.splitlines())
        self.assertIn('Restart=on-failure', unit.splitlines())
        self.assertIn('StartLimitBurst=5', unit.splitlines())

    def test_bootstrap_stages_unique_persistent_keys_and_the_mdns_origin_without_nginx(self):
        fingerprints = []
        for _ in range(2):
            with tempfile.TemporaryDirectory() as name:
                root = Path(name)
                site = root/'enabled/cmprovision-https.conf'
                site.parent.mkdir()
                with patch.multiple(https, STATE=root/'private', SITE=site, ORIGIN=root/'etc/origin', create=True), \
                        patch.object(https.socket, 'gethostname', return_value='station1'), \
                        patch.object(https, 'foreign_site', return_value=False, create=True), \
                        patch.object(https, 'available_port', return_value=True, create=True), \
                        patch.object(https.subprocess, 'run'):
                    self.assertTrue(hasattr(https, 'stage'), 'The package must stage HTTPS without reloading nginx.')
                    https.stage()
                    cert = root/'private/bootstrap/fullchain.pem'
                    key = root/'private/bootstrap/privkey.pem'
                    fingerprints.append(https.check_pair(cert, key, 'station1.local'))
                    self.assertEqual(key.stat().st_mode & 0o777, 0o600)
                    self.assertEqual((root/'etc/origin').read_text().strip(), 'https://station1.local:8443')
                    config = site.read_text()
                    self.assertIn('listen 8443 ssl;', config)
                    self.assertNotRegex(config, r'(?m)^\s*(?:allow|deny)\s+')
                    https.stage()
                    self.assertEqual(https.check_pair(cert, key, 'station1.local'), fingerprints[-1])
        self.assertNotEqual(*fingerprints)

    def test_bootstrap_respects_other_tls_administrators_and_port_ownership(self):
        for custom, available in ((True, True), (False, False)):
            with tempfile.TemporaryDirectory() as name:
                root = Path(name)
                site = root/'enabled/cmprovision-https.conf'
                site.parent.mkdir()
                with patch.multiple(https, STATE=root/'private', SITE=site, ORIGIN=root/'etc/origin', create=True), \
                        patch.object(https, 'foreign_site', return_value=custom, create=True), \
                        patch.object(https, 'available_port', return_value=available, create=True):
                    self.assertTrue(hasattr(https, 'stage'), 'The package must support offline staging.')
                    https.stage()
                    self.assertFalse(site.exists())
                    self.assertFalse((root/'etc/origin').exists())

    def test_module_and_management_sites_can_be_installed_in_either_order(self):
        rendered = ('# Managed by cmprovision-module-https\nserver {\n    listen 8444 ssl;\n'
                    '    server_name 172.20.0.1;\n    location / { return 404; }\n}\n')
        for module_first in (True, False):
            with self.subTest(module_first=module_first), tempfile.TemporaryDirectory() as name:
                root = Path(name)
                enabled = root/'enabled'
                enabled.mkdir()
                site = enabled/'management.conf'
                module = root/'installed-module-helper'
                module.write_text('def configuration(address, port):\n    return '+repr(rendered)+'\n')
                dump = (f'# configuration file {https.MODULE_SITE}:\n'+rendered).encode()
                result = subprocess.CompletedProcess(['nginx', '-T'], 0, stdout=dump if module_first else b'')
                with patch.multiple(https, STATE=root/'private', SITE=site, ORIGIN=root/'origin',
                                    HTTP_SITE=root/'absent', MODULE_HELPER=module), \
                        patch.object(https.subprocess, 'run', return_value=result), \
                        patch.object(https, 'available_port', return_value=True), \
                        patch.object(https.socket, 'gethostname', return_value='station1'):
                    https.stage()
                    self.assertTrue(site.is_file())
                    original = site.read_bytes()
                    result.stdout = dump
                    https.stage()
                    self.assertEqual(site.read_bytes(), original)
                    self.assertFalse(https.foreign_site())
                    for modified in (dump.replace(b'module-https.conf:', b'admin.conf:'),
                                     dump.replace(b'return 404;', b'return 200;'),
                                     dump.replace(b'# Managed by', b'# Created by')):
                        result.stdout = modified
                        self.assertTrue(https.foreign_site())

    def test_existing_certificate_listener_and_acl_are_adopted_verbatim(self):
        from argparse import Namespace
        import ipaddress
        with tempfile.TemporaryDirectory() as name:
            root = Path(name)
            private = root/'private'
            private.mkdir(mode=0o700)
            site = root/'enabled/cmprovision-https.conf'
            site.parent.mkdir()
            origin = root/'etc/origin'
            with patch.multiple(https, STATE=private, SITE=site, ORIGIN=origin):
                generated = https.bootstrap_pair('purchased.example')
                directory = private/'certificate-previous'
                generated.rename(directory)
                args = Namespace(listen='192.0.2.3', port=9443, name='purchased.example',
                                 allow=[ipaddress.ip_network('192.0.2.0/28')])
                previous = https.configuration(args, directory).encode()
                site.write_bytes(previous)
                https.stage()
                self.assertEqual(origin.read_text().strip(), 'https://purchased.example:9443')
                self.assertEqual(site.read_bytes(), previous)
                self.assertFalse(generated.exists())
                site.unlink()
                https.stage()
                self.assertFalse(site.exists())
                self.assertFalse(origin.exists())

    def test_https_application_probe_uses_the_canonical_host_and_reads_the_real_login(self):
        requests = []
        client, server = socket.socketpair()
        with client, server:
            def serve():
                requests.append(server.recv(2048))
                body = b'<input name="email"><input name="password">'
                server.sendall(b'HTTP/1.1 200 OK\r\nContent-Length: '+str(len(body)).encode()+b'\r\n\r\n'+body)
            thread = threading.Thread(target=serve)
            thread.start()
            client.settimeout(2)
            try:
                https.check_management_http(client, 'https://station.local:8443')
            finally:
                thread.join(3)
        self.assertIn(b'GET /login HTTP/1.1\r\nHost: station.local:8443\r\n', requests[0])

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

    def test_bad_http_response_after_removal_restores_owned_listener_and_keeps_old_origin(self):
        with tempfile.TemporaryDirectory() as name:
            root = Path(name)
            private = root/'private'
            private.mkdir(mode=0o700)
            site, origin = root/'site', root/'origin'
            previous = b'# Managed by cmprovision-https\nold server'
            site.write_bytes(previous)
            origin.write_text('https://old.example\n')
            (private/'policy').write_text('managed\n')
            observed = []
            def probe(candidate):
                observed.append((site.exists(), origin.read_text().strip()))
                if site.exists():
                    return
                client, peer = socket.socketpair()
                with client, peer:
                    peer.sendall(b'Service temporarily unavailable\r\n\r\n')
                    https.check_management_http(client, candidate)
            with patch.multiple(https, STATE=private, SITE=site, ORIGIN=origin), \
                    patch.object(https, 'probe_external', side_effect=probe), patch.object(https, 'reload_nginx') as reload:
                with self.assertRaises(http.client.BadStatusLine):
                    https.register_external('https://new.example', previous)
            self.assertEqual(observed, [(True, 'https://old.example'), (False, 'https://old.example')])
            self.assertEqual(site.read_bytes(), previous)
            self.assertEqual(origin.read_text(), 'https://old.example\n')
            self.assertEqual((private/'policy').read_text(), 'managed\n')
            self.assertEqual(reload.call_count, 2)

    def test_interrupted_external_switch_restores_the_original_site_before_nginx_starts(self):
        with tempfile.TemporaryDirectory() as name:
            root = Path(name)
            private = root/'private'
            private.mkdir(mode=0o700)
            site, origin = root/'site', root/'origin'
            saved = private/'external-transition'
            transaction = {'site': '# Managed by cmprovision-https\nprevious server',
                           'origin': 'https://previous.example\n', 'policy': 'managed\n', 'candidate': 'https://new.example'}
            origin.write_text('https://new.example\n')
            (private/'policy').write_text('managed\n')
            saved.write_text(json.dumps(transaction))
            with patch.multiple(https, STATE=private, SITE=site, ORIGIN=origin), patch.object(https, 'reload_nginx') as reload:
                https.restore_external_transition(live=False)
            self.assertEqual(site.read_text(), transaction['site'])
            self.assertEqual(origin.read_text(), transaction['origin'])
            self.assertEqual((private/'policy').read_text(), 'managed\n')
            self.assertFalse(saved.exists())
            reload.assert_not_called()


if __name__ == '__main__':
    unittest.main()
