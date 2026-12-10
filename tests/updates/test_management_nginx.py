"""Exercise the actual packaged port-80 policy on an isolated nginx listener."""
import http.client
from argparse import Namespace
import ipaddress
from importlib.machinery import SourceFileLoader
from importlib.util import module_from_spec, spec_from_loader
from pathlib import Path
import shutil
import socket
import ssl
import subprocess
import tempfile
import time
import unittest
from unittest.mock import patch


ROOT = Path(__file__).resolve().parents[2]
loader = SourceFileLoader('management_site', str(ROOT/'tools/station-https.py'))
site = module_from_spec(spec_from_loader(loader.name, loader))
loader.exec_module(site)


@unittest.skipUnless(shutil.which('nginx'), 'requires nginx')
class ManagementNginxTest(unittest.TestCase):
    def test_real_nginx_serves_the_expected_station_certificate_and_management_origin(self):
        with tempfile.TemporaryDirectory() as name:
            path = Path(name)
            path.chmod(0o755)
            private = path/'private'
            private.mkdir(mode=0o700)
            public = path/'public'
            public.mkdir()
            (public/'login').write_text('<input name="email"><input name="password">')
            shutil.copyfile('/etc/nginx/fastcgi.conf', path/'fastcgi.conf')
            with socket.socket() as available:
                available.bind(('127.0.0.1', 0))
                port = available.getsockname()[1]
            args = Namespace(listen='127.0.0.1', port=port, name='station.local',
                             allow=[ipaddress.ip_network('127.0.0.1/32')])
            with patch.object(site, 'STATE', private):
                directory = site.bootstrap_pair(args.name)
            fingerprint = site.check_pair(directory/'fullchain.pem', directory/'privkey.pem', args.name)
            server = site.configuration(args, directory).replace('/var/lib/cmprovision/public', str(public))
            server = server.replace('snippets/fastcgi-php.conf', '/etc/nginx/snippets/fastcgi-php.conf')
            server = server.replace('/usr/share/cmprovision/nginx/update-maintenance*.conf', str(path/'maintenance*.conf'))
            conf = path/'nginx.conf'
            conf.write_text(f'pid {path}/nginx.pid; error_log {path}/nginx.log; events {{}} http {{ access_log off; {server} }}')
            proc = subprocess.Popen(['nginx', '-p', str(path), '-c', str(conf), '-g', 'daemon off;'])
            try:
                site.verify_listener(args, fingerprint, application=True)
                context = ssl.create_default_context(cafile=str(directory/'fullchain.pem'))
                for source, status in (('127.0.0.1', 200), ('127.0.0.2', 403)):
                    with self.subTest(source=source), socket.create_connection(
                            (args.listen, port), timeout=3, source_address=(source, 0)) as tcp:
                        with context.wrap_socket(tcp, server_hostname=args.name) as tls:
                            tls.sendall(b'GET /login HTTP/1.1\r\nHost: station.local\r\nConnection: close\r\n\r\n')
                            with http.client.HTTPResponse(tls) as response:
                                response.begin()
                                self.assertEqual(response.status, status)
            finally:
                proc.terminate()
                proc.wait(timeout=5)

    def test_upgraded_default_denies_management_preserves_stand_range_and_survives_reconfigure(self):
        with tempfile.TemporaryDirectory() as name:
            path = Path(name)
            path.chmod(0o755)
            packaged = (ROOT/'debian/cmprovision').read_text()
            previous = packaged.replace('php-fpm.sock', 'cmprovision-fpm.sock').replace('    server_name _;',
                '    server_name _;\n    include /usr/share/cmprovision/nginx/update-maintenance*.conf;')
            legacy = path/'legacy-nginx'
            legacy.write_text(previous)
            with patch.object(site, 'HTTP_SITE', legacy), patch.object(site, 'REFERENCE', ROOT/'debian/cmprovision'), \
                    patch.object(site.subprocess, 'run') as syntax:
                site.prepare_http()
                self.assertEqual(syntax.call_count, 1)
                revised = legacy.read_text()
                site.prepare_http()
                self.assertEqual(legacy.read_text(), revised)
                self.assertEqual(syntax.call_count, 1)
                legacy.write_text(previous.replace('client_max_body_size 8G;', 'client_max_body_size 9G;'))
                custom = legacy.read_bytes()
                site.prepare_http()
                self.assertEqual(legacy.read_bytes(), custom)

            for fragment in ('stand-download.conf', 'http-transport.conf'):
                content = (ROOT/'debian/nginx'/fragment).read_text().replace('/usr/share/cmprovision/nginx', str(path))
                (path/fragment).write_text(content.replace('allow 127.0.0.0/8;', 'allow 127.0.0.1;'))
            with socket.socket() as available:
                available.bind(('127.0.0.1', 0))
                port = available.getsockname()[1]
            public = path/'public'
            (public/'tools').mkdir(parents=True)
            (public/'uploads').mkdir()
            (public/'tools/image-access').write_text('helper')
            (public/'uploads/fixture.img').write_bytes(b'0123456789')
            (public/'index.php').write_text('')
            shutil.copyfile('/etc/nginx/fastcgi.conf', path/'fastcgi.conf')
            revised = (revised.replace('listen 80 default_server;', f'listen 127.0.0.1:{port};')
                       .replace('listen [::]:80 default_server;', '')
                       .replace('snippets/fastcgi-php.conf', '/etc/nginx/snippets/fastcgi-php.conf')
                       .replace('/usr/share/cmprovision/nginx', str(path)).replace('/var/lib/cmprovision/public', str(public))
                       .replace('/run/php/cmprovision-fpm.sock', str(path/'absent.sock')))
            (path/'nginx.conf').write_text(f'pid {path}/nginx.pid; error_log {path}/nginx.log; events {{}} http {{ access_log off; {revised} }}')
            proc = subprocess.Popen(['nginx', '-p', str(path), '-c', str(path/'nginx.conf'), '-g', 'daemon off;'])
            try:
                def request(uri, source='127.0.0.1', **headers):
                    client = http.client.HTTPConnection('127.0.0.1', port, timeout=1, source_address=(source, 0))
                    try:
                        client.request('GET', uri, headers=headers)
                        resp = client.getresponse()
                        return resp.status, resp.read()
                    finally:
                        client.close()
                for _ in range(50):
                    try:
                        self.assertEqual(request('/api/projects')[0], 403)
                        break
                    except OSError:
                        if proc.poll() is not None:
                            self.fail((path/'nginx.log').read_text())
                        time.sleep(0.05)
                self.assertEqual(request('/uploads/fixture.img', Range='bytes=2-5'), (206, b'2345'))
                self.assertEqual(request('/tools/image-access'), (200, b'helper'))
                self.assertEqual(request('/uploads/fixture.img', source='127.0.0.2')[0], 403)
                self.assertEqual(request('/tools/image-access', source='127.0.0.2')[0], 403)
                self.assertEqual(request('/index.php')[0], 403)
                self.assertEqual(request('/scriptexecute')[0], 502)
            finally:
                proc.terminate()
                proc.wait(timeout=5)
