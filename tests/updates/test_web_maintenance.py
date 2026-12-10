import http.client
from pathlib import Path
import shutil
import socket
import subprocess
import tempfile
import time
import unittest


ROOT = Path(__file__).resolve().parents[2]
NGINX = shutil.which('nginx')


@unittest.skipUnless(NGINX, 'requires the nginx executable')
class WebMaintenanceTest(unittest.TestCase):
    def test_wait_page_precedes_php_and_gateway_errors_are_only_converted_in_maintenance(self):
        with tempfile.TemporaryDirectory(prefix='cmprovision-web-') as name:
            path = Path(name)
            path.chmod(0o755)
            pending = path/'pending.json'
            fallback = (ROOT/'debian/nginx/update-maintenance.conf').read_text()
            phase = path/'snapshot-phase.txt'
            fallback = fallback.replace('/run/cmprovision-updates/pending.json', str(pending))
            fallback = fallback.replace('/run/cmprovision-updates/snapshot-phase.txt', str(phase))
            view = ROOT/'resources/views/station-update-maintenance.blade.php'
            fallback = fallback.replace('/var/lib/cmprovision/resources/views/station-update-maintenance.blade.php',
                                        str(path/'wait.html'))
            (path/'wait.html').write_bytes(view.read_bytes())
            (path/'fallback.conf').write_text(fallback)
            with socket.socket() as sock:
                sock.bind(('127.0.0.1', 0))
                port = sock.getsockname()[1]
            config = path/'nginx.conf'
            config.write_text(f"""pid {path}/nginx.pid;
error_log {path}/error.log;
events {{}}
http {{
    access_log off;
    server {{
        listen 127.0.0.1:{port};
        allow 127.0.0.1;
        deny all;
        include {path}/fallback.conf;
        location / {{ rewrite ^ /index.php last; }}
        location = /index.php {{ fastcgi_pass unix:{path}/php.sock; }}
        location = /login {{ return 200 'Login'; }}
    }}
}}
""")
            server = subprocess.Popen([NGINX, '-c', str(config), '-g', 'daemon off;'])
            try:
                def request(uri, method='GET', source='127.0.0.1'):
                    connection = http.client.HTTPConnection('127.0.0.1', port, timeout=1, source_address=(source, 0))
                    try:
                        connection.request(method, uri)
                        response = connection.getresponse()
                        return response.status, dict(response.getheaders()), response.read()
                    finally:
                        connection.close()

                for _ in range(40):
                    try:
                        result = request('/settings?tab=updates')
                        break
                    except OSError:
                        if server.poll() is not None:
                            self.fail((path/'error.log').read_text())
                        time.sleep(0.05)
                else:
                    self.fail('nginx did not start')
                self.assertEqual(result[0], 502)
                self.assertNotIn('X-Cmprovision-Maintenance', result[1])
                self.assertEqual(request('/_cmprovision_update_maintenance')[0], 404)
                pending.touch()
                self.assertEqual(request('/settings?tab=updates', source='127.0.0.2')[0], 403)
                for uri, method in (('/settings?tab=updates', 'GET'), ('/livewire/update', 'POST')):
                    status, headers, body = request(uri, method)
                    self.assertEqual(status, 503)
                    self.assertEqual(headers['X-Cmprovision-Maintenance'], 'station-update')
                    self.assertEqual(headers['Cache-Control'], 'no-store')
                    self.assertEqual(headers['Retry-After'], '8')
                    self.assertIn(b'Station update in progress', body)
                    self.assertIn(b'url=/settings?tab=updates', body)
                self.assertNotIn(b'error occurred', body)
                for label in ('Writing the recovery snapshot.', 'Verifying the recovery snapshot.'):
                    phase.write_text(label)
                    status, headers, body = request('/settings?tab=updates')
                    self.assertEqual(status, 503)
                    self.assertIn(label.encode(), body)
                self.assertEqual(request('/_cmprovision_update_snapshot_phase')[0], 404)
                self.assertEqual(request('/login')[0], 200)
                pending.unlink()
                self.assertEqual(request('/settings?tab=updates')[0], 502)
            finally:
                server.terminate()
                server.wait(timeout=5)


if __name__ == '__main__':
    unittest.main()
