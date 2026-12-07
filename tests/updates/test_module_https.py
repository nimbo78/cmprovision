"""The module TLS listener has its own identity and exposes only provisioning routes."""
import hashlib
import http.client
from importlib.util import module_from_spec, spec_from_file_location
from pathlib import Path
import shutil
import socket
import ssl
import subprocess
import tempfile
import unittest
from unittest.mock import patch

from cryptography import x509
from cryptography.hazmat.primitives import serialization

ROOT = Path(__file__).resolve().parents[2]
spec = spec_from_file_location('module_https', ROOT/'tools/module_https.py')
https = module_from_spec(spec)
spec.loader.exec_module(https)


class ModuleHttpsTest(unittest.TestCase):
    def test_address_is_one_of_the_stations_stand_addresses(self):
        for addr in ('172.20.0.1', '172.20.0.2'):
            self.assertEqual(https.stand_address(addr), addr)
        for addr in ('192.168.10.15', '0.0.0.0', '::', '172.20.1.3'):
            with self.subTest(addr=addr), self.assertRaises(ValueError):
                https.stand_address(addr)

    def test_station_identity_survives_reenable_and_differs_across_stations(self):
        with tempfile.TemporaryDirectory() as name:
            root = Path(name)
            with patch.object(https, 'STATE', root/'station-a'):
                first = https.identity()
                self.assertEqual(first, https.identity())
                key = https.STATE/'identity'/'key.pem'
                self.assertEqual(key.stat().st_mode & 0o777, 0o600)
                public = x509.load_pem_x509_certificate((key.parent/'cert.pem').read_bytes()).public_key()
                der = public.public_bytes(serialization.Encoding.DER, serialization.PublicFormat.SubjectPublicKeyInfo)
                self.assertEqual(first, hashlib.sha256(der).digest())
            with patch.object(https, 'STATE', root/'station-b'):
                self.assertNotEqual(first, https.identity())

    def test_configuration_separates_the_stand_and_management_routes(self):
        cfg = https.configuration('172.20.0.2', 8444)
        self.assertIn('listen 8444 ssl;', cfg)
        self.assertIn('access_log off;', cfg)
        self.assertIn('if ($server_addr != 172.20.0.2)', cfg)
        self.assertIn('allow 172.20.0.0/16;', cfg)
        self.assertIn('location = /scriptexecute/secure', cfg)
        self.assertIn('location = /station-setup', cfg)
        self.assertIn('location ^~ /uploads/', cfg)
        self.assertIn('send_timeout 6h;', cfg)
        self.assertIn('location = /index.php', cfg)
        self.assertIn('internal;', cfg)
        self.assertIn('location / { return 404; }', cfg)
        self.assertNotIn('cmprovision-https.conf', cfg)

    def test_failed_activation_preserves_previous_site_and_identity(self):
        with tempfile.TemporaryDirectory() as name:
            root = Path(name)
            site = root/'site.conf'
            with patch.object(https, 'STATE', root/'state'), patch.object(https, 'SITE', site):
                pin = https.identity()
                previous = https.configuration('172.20.0.1', 8444)
                site.write_text(previous)
                with patch.object(https, 'reload_nginx'), patch.object(https, 'verify_listener', side_effect=ValueError('not served')):
                    with self.assertRaisesRegex(ValueError, 'not served'):
                        https.enable('172.20.0.2', 8444)
                self.assertEqual(site.read_text(), previous)
                self.assertEqual(https.identity(), pin)

    def test_foreign_site_is_preserved(self):
        with tempfile.TemporaryDirectory() as name:
            root = Path(name)
            site = root/'site.conf'
            site.write_text('# administrator nginx site\n')
            with patch.object(https, 'STATE', root/'state'), patch.object(https, 'SITE', site):
                with self.assertRaisesRegex(ValueError, 'administrator'):
                    https.enable('172.20.0.2', 8444)
                self.assertEqual(site.read_text(), '# administrator nginx site\n')

    @unittest.skipUnless(shutil.which('nginx') or Path('/usr/sbin/nginx').is_file(), 'nginx required')
    def test_real_listener_serves_image_ranges_and_hides_management(self):
        executable = shutil.which('nginx') or '/usr/sbin/nginx'
        with tempfile.TemporaryDirectory() as name:
            root = Path(name)
            (root/'uploads').mkdir()
            (root/'uploads'/'board.img').write_bytes(b'0123456789')
            root.chmod(0o755)
            with socket.socket() as reservation:
                reservation.bind(('127.0.0.1', 0))
                port = reservation.getsockname()[1]
            with patch.object(https, 'STATE', root/'state'):
                pin = https.identity()
                site = https.configuration('172.20.0.1', port)
            # Use two loopback addresses to exercise the listener and its stand-address check.
            site = site.replace(f'listen {port} ssl', f'listen 127.0.0.1:{port} ssl; listen 127.0.0.2:{port} ssl')
            site = site.replace('172.20.0.1', '127.0.0.1').replace('172.20.0.0/16', '127.0.0.0/8')
            site = site.replace('/var/lib/cmprovision/public', str(root))
            site = site.replace('snippets/fastcgi-php.conf', '/etc/nginx/fastcgi_params')
            conf = root/'nginx.conf'
            conf.write_text(f'pid {root}/nginx.pid; error_log stderr; events {{}} '
                            f'http {{ access_log off; client_body_temp_path {root}/body; '
                            f'fastcgi_temp_path {root}/fastcgi; proxy_temp_path {root}/proxy; '
                            f'scgi_temp_path {root}/scgi; uwsgi_temp_path {root}/uwsgi; {site} }}')
            subprocess.run([executable, '-p', name, '-c', str(conf), '-t'], check=True, capture_output=True)
            proc = subprocess.Popen([executable, '-p', name, '-c', str(conf), '-g', 'daemon off;'],
                                    stdout=subprocess.DEVNULL, stderr=subprocess.PIPE)
            try:
                https.verify_listener(port, pin)
                ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_CLIENT)
                ctx.check_hostname = False
                ctx.load_verify_locations(cafile=str(root/'state'/'identity'/'cert.pem'))
                def request(path, method='GET', headers=None, address='127.0.0.1'):
                    conn = http.client.HTTPSConnection(address, port, context=ctx, timeout=2)
                    try:
                        conn.request(method, path, headers=headers or {})
                        response = conn.getresponse()
                        return response.status, response.read()
                    finally:
                        conn.close()
                self.assertEqual(request('/uploads/board.img', headers={'Range': 'bytes=2-5'}), (206, b'2345'))
                for path in ('/login', '/index.php', '/api/user', '/scriptexecute'):
                    with self.subTest(path=path):
                        self.assertEqual(request(path)[0], 404)
                self.assertEqual(request('/station-setup')[0], 405)
                self.assertEqual(request('/uploads/board.img', address='127.0.0.2')[0], 403)
            finally:
                proc.terminate()
                proc.communicate(timeout=5)
