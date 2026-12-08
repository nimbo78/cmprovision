#!/usr/bin/python3 -I
"""Manage the TLS listener used by enrolled Compute Modules on the stand."""
import argparse
import base64
from datetime import datetime, timedelta, timezone
import fcntl
import hashlib
import ipaddress
import os
from pathlib import Path
import re
import socket
import ssl
import subprocess
import tempfile
import time

from cryptography import x509
from cryptography.hazmat.primitives import hashes, serialization
from cryptography.hazmat.primitives.asymmetric import ec
from cryptography.x509.oid import ExtendedKeyUsageOID, NameOID


STATE = Path('/etc/cmprovision-module-https')
SITE = Path('/etc/nginx/sites-enabled/cmprovision-module-https.conf')
MANAGED = '# Managed by cmprovision-module-https\n'
STATION = ('172.20.0.1', '172.20.0.2')


def stand_address(value):
    if value not in STATION:
        raise ValueError('Choose the primary or secondary provisioning address (172.20.0.1 or 172.20.0.2).')
    return value


def private_state():
    STATE.mkdir(mode=0o700, exist_ok=True)
    if STATE.is_symlink() or STATE.stat().st_uid != os.geteuid() or STATE.stat().st_mode & 0o077:
        raise ValueError('The module TLS identity directory must be private and administrator-owned.')


def public_pin(certificate):
    spki = certificate.public_key().public_bytes(serialization.Encoding.DER,
                                                serialization.PublicFormat.SubjectPublicKeyInfo)
    return hashlib.sha256(spki).digest()


def identity():
    private_state()
    directory = STATE/'identity'
    if not directory.exists():
        with tempfile.TemporaryDirectory(prefix='.tls-', dir=STATE) as name:
            stage = Path(name)/'identity'
            stage.mkdir(mode=0o700)
            key = ec.generate_private_key(ec.SECP256R1())
            now = datetime.now(timezone.utc)
            subject = x509.Name([x509.NameAttribute(NameOID.COMMON_NAME, 'cmprovision module endpoint')])
            cert = (x509.CertificateBuilder().subject_name(subject).issuer_name(subject)
                    .public_key(key.public_key()).serial_number(x509.random_serial_number())
                    .not_valid_before(now-timedelta(days=1)).not_valid_after(now+timedelta(days=3650))
                    .add_extension(x509.SubjectAlternativeName([x509.IPAddress(ipaddress.IPv4Address(a)) for a in STATION]), False)
                    .add_extension(x509.ExtendedKeyUsage([ExtendedKeyUsageOID.SERVER_AUTH]), False)
                    .sign(key, hashes.SHA256()))
            with (stage/'key.pem').open('xb') as private:
                os.fchmod(private.fileno(), 0o600)
                private.write(key.private_bytes(serialization.Encoding.PEM, serialization.PrivateFormat.PKCS8,
                                              serialization.NoEncryption()))
            (stage/'cert.pem').write_bytes(cert.public_bytes(serialization.Encoding.PEM))
            stage.rename(directory)
    cert_path, key_path = directory/'cert.pem', directory/'key.pem'
    if directory.is_symlink() or cert_path.is_symlink() or key_path.is_symlink() or key_path.stat().st_mode & 0o077:
        raise ValueError('The module TLS identity or private key has unsafe permissions.')
    ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER).load_cert_chain(cert_path, key_path, password=lambda: '')
    return public_pin(x509.load_pem_x509_certificate(cert_path.read_bytes()))


def configuration(address, port):
    stand_address(address)
    if not 1 <= port <= 65535:
        raise ValueError('Invalid module HTTPS port.')
    return MANAGED + f"""server {{
    listen {port} ssl;
    server_name {address};
    access_log off;
    # Networking may not have assigned the stand address when nginx starts.
    if ($server_addr != {address}) {{ return 403; }}
    allow 172.20.0.0/16;
    deny all;
    ssl_certificate {STATE}/identity/cert.pem;
    ssl_certificate_key {STATE}/identity/key.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_session_tickets off;
    root /var/lib/cmprovision/public;
    location = /scriptexecute/secure {{
        if ($request_method !~ "^(GET|POST)$") {{ return 405; }}
        rewrite ^ /index.php last;
    }}
    location = /station-setup {{
        if ($request_method != POST) {{ return 405; }}
        rewrite ^ /index.php last;
    }}
    location = /index.php {{
        internal;
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/cmprovision-fpm.sock;
        fastcgi_read_timeout 180s;
    }}
    location ^~ /uploads/ {{
        limit_except GET {{ deny all; }}
        send_timeout 6h;
        try_files $uri =404;
    }}
    location ~ ^/tools/(ledpattern|image-access)$ {{
        limit_except GET {{ deny all; }}
        try_files $uri =404;
    }}
    location / {{ return 404; }}
}}
"""


def current():
    if SITE.is_symlink() or (SITE.exists() and not SITE.is_file()):
        raise ValueError('The module TLS site belongs to the administrator.')
    result = SITE.read_text() if SITE.exists() else None
    if result is not None and not result.startswith(MANAGED):
        raise ValueError('The module TLS site belongs to the administrator.')
    return result


def write_site(content):
    if content is None:
        SITE.unlink(missing_ok=True)
        return
    with tempfile.NamedTemporaryFile(dir=SITE.parent, delete=False) as stream:
        temporary = Path(stream.name)
        try:
            os.fchmod(stream.fileno(), 0o644)
            stream.write(content.encode())
            stream.flush()
            os.fsync(stream.fileno())
            temporary.replace(SITE)
        finally:
            temporary.unlink(missing_ok=True)


def reload_nginx():
    subprocess.run(['/usr/sbin/nginx', '-t'], check=True)
    subprocess.run(['/usr/bin/systemctl', 'reload', 'nginx.service'], check=True)


def verify_listener(port, expected):
    # This local probe checks the enrolled public key immediately after reload.
    ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_CLIENT)
    ctx.check_hostname = False
    ctx.verify_mode = ssl.CERT_NONE
    for _ in range(10):
        try:
            with socket.create_connection(('127.0.0.1', port), timeout=1) as tcp, ctx.wrap_socket(tcp) as tls:
                leaf = x509.load_der_x509_certificate(tls.getpeercert(binary_form=True))
                if public_pin(leaf) == expected:
                    return
        except OSError:
            pass
        time.sleep(0.2)
    raise ValueError('The TLS listener did not present the enrolled station key.')


def change(previous, content, check=None):
    if content == previous:
        if check:
            check()
        return
    try:
        write_site(content)
        reload_nginx()
        if check:
            check()
    except (OSError, ValueError, subprocess.SubprocessError, KeyboardInterrupt):
        write_site(previous)
        reload_nginx()
        raise


def enable(address, port):
    previous = current()
    revised = configuration(address, port)
    if not previous or f'    listen {port} ssl;\n' not in previous:
        with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as listener:
            listener.bind(('0.0.0.0', port))
    pin = identity()
    change(previous, revised, lambda: verify_listener(port, pin))
    return pin


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    action = parser.add_subparsers(dest='command', required=True)
    activate = action.add_parser('enable')
    activate.add_argument('--address', required=True, choices=STATION)
    activate.add_argument('--port', type=int, default=8444)
    action.add_parser('show')
    action.add_parser('disable')
    args = parser.parse_args()
    if os.geteuid() != 0:
        parser.error('Run this local command as root.')
    private_state()
    with (STATE/'lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        previous = current()
        if args.command == 'disable':
            change(previous, None)
            print('Module HTTPS disabled.')
            return
        if args.command == 'enable':
            address, port = args.address, args.port
            pin = enable(address, port)
        else:
            if not previous:
                raise ValueError('The module HTTPS listener has not been enabled.')
            address = re.search(r'^    server_name ([0-9.]+);$', previous, re.M)
            port = re.search(r'^    listen ([0-9]+) ssl;$', previous, re.M)
            if not address or not port:
                raise ValueError('Inspect the module TLS site configuration locally.')
            address, port = stand_address(address[1]), int(port[1])
            pin = identity()
            verify_listener(port, pin)
        print(f'https://{address}:{port}')
        print('sha256//' + base64.b64encode(pin).decode('ascii'))


if __name__ == '__main__':
    try:
        main()
    except (OSError, ValueError, subprocess.SubprocessError) as error:
        raise SystemExit(str(error))
