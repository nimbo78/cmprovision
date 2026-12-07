"""Use the disposable station's real nginx, public certificate and Laravel host guard."""
import http.client
from contextlib import closing
import os
from pathlib import Path
import ssl
import subprocess
import time
from urllib.parse import urlsplit


def add_destination_acl():
    site = Path('/etc/nginx/sites-available/cmprovision')
    block = """
server {
    listen 127.0.0.1:9447 ssl;
    server_name destination.local;
    ssl_certificate /etc/cmprovision-https/bootstrap/fullchain.pem;
    ssl_certificate_key /etc/cmprovision-https/bootstrap/privkey.pem;
    allow 127.0.0.1;
    deny all;
    root /var/lib/cmprovision/public;
    location / { try_files $uri =404; }
}
"""
    if block not in site.read_text():
        with site.open('a') as output:
            output.write(block)
    subprocess.run(['nginx', '-t'], check=True, capture_output=True)
    subprocess.run(['systemctl', 'reload', 'nginx'], check=True)
    return site.read_bytes()


def check_external_transitions(origin):
    endpoint = urlsplit(origin)
    certificate = '/etc/cmprovision-https/bootstrap/fullchain.pem'
    verified = ssl.create_default_context(cafile=certificate)
    environment = dict(os.environ, SSL_CERT_FILE=certificate)
    site = Path('/etc/nginx/sites-enabled/cmprovision-https.conf')
    fixture = site.with_name('cmprovision-acceptance-external.conf')
    advertised = Path('/etc/cmprovision/management-origin')
    mode = Path('/etc/cmprovision-https/policy')
    saved_site, saved_origin, saved_mode = site.read_bytes(), advertised.read_bytes(), mode.read_bytes()
    assert not fixture.exists() and saved_mode.strip() == b'bootstrap'
    old_listener = f'    listen {endpoint.port} ssl;'
    original = saved_site.decode()
    assert original.count(old_listener) == 1

    def at(port):
        return f'https://{endpoint.hostname}:{port}'

    def login_status(port):
        deadline = time.monotonic() + 5
        while True:
            try:
                with closing(http.client.HTTPSConnection(endpoint.hostname, port, context=verified, timeout=5)) as client:
                    client.request('GET', '/login')
                    reply = client.getresponse()
                    reply.read()
                    return reply.status
            except ConnectionRefusedError:
                if time.monotonic() >= deadline:
                    raise
                time.sleep(0.1)

    def select(port, success=True):
        result = subprocess.run(['/usr/sbin/cmprovision-https', 'external', '--origin', at(port)],
                                env=environment, capture_output=True, timeout=30)
        assert (result.returncode == 0) == success, result.stderr.decode()

    def reload():
        subprocess.run(['nginx', '-t'], check=True, capture_output=True)
        subprocess.run(['systemctl', 'reload', 'nginx'], check=True)

    try:
        sites = []
        for port in (9443, 9444, 9445, 9446, 9448):
            server = original.replace(old_listener, f'    listen 127.0.0.1:{port} ssl;')
            if port == 9445:
                server = server.replace('    location / {', '    location = /login { return 403; }\n    location / {')
            elif port == 9446:
                server = server.replace('    location / {',
                    '''    location = /login { return 200 '<input name="email"><input name="password">'; }\n    location / {''')
            elif port == 9448:
                # This otherwise genuine external proxy depends on the managed listener it would replace.
                proxy = (f'    location = /login {{ proxy_pass https://127.0.0.1:{endpoint.port}; '
                         f'proxy_ssl_server_name on; proxy_ssl_name {endpoint.hostname}; proxy_ssl_verify on; '
                         f'proxy_ssl_trusted_certificate {certificate}; proxy_set_header Host $http_host; }}\n')
                server = server.replace('    location / {', proxy+'    location / {')
            sites.append(server)
        fixture.write_text('\n'.join(sites))
        reload()
        assert login_status(endpoint.port) == 200 and login_status(9443) == 421
        select(9445, success=False)
        select(9446, success=False)
        select(9448, success=False)
        assert site.read_bytes() == saved_site and advertised.read_bytes() == saved_origin
        assert mode.read_bytes() == saved_mode and login_status(endpoint.port) == 200
        select(9443)
        assert not site.exists() and advertised.read_text().strip() == at(9443)
        assert mode.read_text().strip() == 'external' and login_status(9443) == 200
        assert login_status(9444) == 421
        select(9444)
        assert login_status(9443) == 421 and login_status(9444) == 200
        select(9445, success=False)
        assert advertised.read_text().strip() == at(9444) and mode.read_text().strip() == 'external'
        assert login_status(9444) == 200 and login_status(9443) == 421
    finally:
        fixture.unlink(missing_ok=True)
        site.write_bytes(saved_site)
        advertised.write_bytes(saved_origin)
        mode.write_bytes(saved_mode)
        reload()
    print('PASS: managed and external HTTPS origin transitions with working login and rollback.')
