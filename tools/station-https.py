#!/usr/bin/python3 -I
"""Install a station-specific TLS endpoint on a management address."""

import argparse
from datetime import datetime, timezone
import fcntl
import ipaddress
import os
from pathlib import Path
import re
import shutil
import socket
import ssl
import subprocess
import tempfile
import time

from cryptography import x509
from cryptography.exceptions import InvalidSignature, UnsupportedAlgorithm
from cryptography.hazmat.primitives import hashes


SITE = Path('/etc/nginx/sites-enabled/cmprovision-https.conf')
STATE = Path('/etc/cmprovision-https')
MANAGED = '# Managed by cmprovision-https\n'
PEM_LIMIT = 128 * 1024


def hostname(value):
    value = value.lower().rstrip('.')
    label = r'[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?'
    if len(value) > 253 or not re.fullmatch(rf'{label}(?:\.{label})+', value):
        raise argparse.ArgumentTypeError('Enter the DNS name covered by the certificate.')
    return value


def management_address(value):
    try:
        address = ipaddress.IPv4Address(value)
    except ValueError as error:
        raise argparse.ArgumentTypeError('Enter the IPv4 management address.') from error
    if address.is_unspecified or address.is_multicast or int(address) == 0xffffffff:
        raise argparse.ArgumentTypeError('Choose a specific management address.')
    return address


def pem(source):
    if not source.is_file():
        raise ValueError(f'Expected a regular PEM file at {source}')
    with source.open('rb') as stream:
        data = stream.read(PEM_LIMIT + 1)
    if not 0 < len(data) <= PEM_LIMIT:
        raise ValueError(f'The PEM file at {source} is empty or too large')
    return data


def dns_covers(pattern, name):
    pattern = pattern.lower()
    if pattern.startswith('*.'):
        left, dot, suffix = name.partition('.')
        return bool(left and dot and suffix == pattern[2:])
    return pattern == name


def check_pair(fullchain, key, name):
    chain = x509.load_pem_x509_certificates(fullchain.read_bytes())
    leaf = chain[0]
    try:
        names = leaf.extensions.get_extension_for_class(x509.SubjectAlternativeName)
    except x509.ExtensionNotFound as error:
        raise ValueError('The certificate must declare the station DNS name in its SAN.') from error
    if not any(dns_covers(pattern, name) for pattern in names.value.get_values_for_type(x509.DNSName)):
        raise ValueError(f'The certificate does not cover {name}.')
    now = datetime.now(timezone.utc)
    if any(not entry.not_valid_before_utc <= now < entry.not_valid_after_utc for entry in chain):
        raise ValueError('A certificate in the chain is expired or is not valid yet.')
    for certificate, issuer in zip(chain, chain[1:]):
        try:
            certificate.verify_directly_issued_by(issuer)
        except (ValueError, TypeError, InvalidSignature, UnsupportedAlgorithm) as error:
            raise ValueError('Use the server certificate followed by its issuing chain.') from error
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    try:
        context.load_cert_chain(fullchain, key, password=lambda: '')
    except ssl.SSLError as error:
        raise ValueError('Use a matching, unencrypted PEM private key.') from error
    return leaf.fingerprint(hashes.SHA256())


def configuration(args, directory):
    access = ''.join(f'    allow {network};\n' for network in args.allow)
    if access:
        access += '    deny all;\n'
    return MANAGED + f"""server {{
    listen {args.listen}:{args.port} ssl;
    server_name {args.name};
{access}    ssl_certificate {directory}/fullchain.pem;
    ssl_certificate_key {directory}/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_session_tickets off;

    root /var/lib/cmprovision/public;
    index index.php index.html;
    client_max_body_size 8G;
    include /usr/share/cmprovision/nginx/update-maintenance*.conf;

    location /uploads/ {{
        send_timeout 6h;
    }}

    location / {{
        try_files $uri $uri/ /index.php?$query_string;
    }}

    location ~ \\.php$ {{
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/cmprovision-fpm.sock;
        fastcgi_request_buffering off;
        fastcgi_read_timeout 86400s;
    }}
}}
"""


def replace_config(content):
    with tempfile.NamedTemporaryFile(dir=SITE.parent, prefix='.cmprovision-https-', delete=False) as file:
        temporary = Path(file.name)
        try:
            os.fchmod(file.fileno(), 0o644)
            file.write(content)
            file.flush()
            os.fsync(file.fileno())
            temporary.replace(SITE)
        finally:
            temporary.unlink(missing_ok=True)


def reload_nginx():
    subprocess.run(['/usr/sbin/nginx', '-t'], check=True)
    subprocess.run(['/usr/bin/systemctl', 'reload', 'nginx.service'], check=True)


def verify_listener(args, fingerprint):
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_CLIENT)
    context.check_hostname = False
    context.verify_mode = ssl.CERT_NONE
    for _ in range(10):
        try:
            with socket.create_connection((str(args.listen), args.port), timeout=1) as tcp:
                with context.wrap_socket(tcp, server_hostname=args.name) as tls:
                    served = x509.load_der_x509_certificate(tls.getpeercert(binary_form=True))
                    if served.fingerprint(hashes.SHA256()) == fingerprint:
                        return
        except OSError:
            pass
        time.sleep(0.3)
    raise ValueError('The management listener did not present the new certificate.')


def update_site(previous, content, verify=None):
    try:
        if content is None:
            SITE.unlink()
        else:
            replace_config(content)
        reload_nginx()
        if verify:
            verify()
    except (OSError, ValueError, subprocess.SubprocessError, KeyboardInterrupt):
        if previous is None:
            SITE.unlink(missing_ok=True)
        else:
            replace_config(previous)
        reload_nginx()
        raise


def apply(args):
    STATE.mkdir(mode=0o700, exist_ok=True)
    if STATE.is_symlink() or STATE.stat().st_uid != 0 or STATE.stat().st_mode & 0o077:
        raise ValueError(f'{STATE} must be a root-owned private directory.')
    with (STATE/'lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        if Path('/run/cmprovision-updates/pending.json').exists() or Path('/run/cmprovision-backups/pending.json').exists():
            raise ValueError('Wait for station maintenance to finish.')
        if SITE.is_symlink():
            raise ValueError(f'{SITE} is an existing nginx site. Leave it under its current administrator.')
        previous = SITE.read_bytes() if SITE.exists() else None
        if previous is not None and not previous.startswith(MANAGED.encode()):
            raise ValueError(f'{SITE} is already managed outside this command.')
        prior_certificate = re.search(
            rb'^    ssl_certificate /etc/cmprovision-https/(certificate-[a-zA-Z0-9_]+)/fullchain\.pem;$',
            previous or b'', re.M)
        if args.action == 'disable':
            if previous is None:
                return
            update_site(previous, None)
        else:
            directory = Path(tempfile.mkdtemp(dir=STATE, prefix='certificate-'))
            fullchain, key = directory/'fullchain.pem', directory/'privkey.pem'
            try:
                fullchain.write_bytes(pem(args.fullchain))
                fd = os.open(key, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600)
                with os.fdopen(fd, 'wb') as private:
                    private.write(pem(args.key))
                fingerprint = check_pair(fullchain, key, args.name)
                update_site(previous, configuration(args, directory).encode(), lambda: verify_listener(args, fingerprint))
            except BaseException:
                # If restoring the old nginx configuration itself failed, keep
                # the files so a live or on-disk configuration can still use them.
                active = SITE.read_bytes() if SITE.exists() else b''
                if str(directory).encode() not in active:
                    shutil.rmtree(directory)
                raise
        if prior_certificate:
            generation = STATE/prior_certificate.group(1).decode()
            if generation.is_dir() and not generation.is_symlink():
                shutil.rmtree(generation)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    actions = parser.add_subparsers(dest='action', required=True)
    install = actions.add_parser('install', help='Install or replace an HTTPS certificate.')
    install.add_argument('--listen', required=True, type=management_address)
    install.add_argument('--port', type=int, default=443)
    install.add_argument('--name', required=True, type=hostname)
    install.add_argument('--fullchain', required=True, type=Path)
    install.add_argument('--key', required=True, type=Path)
    install.add_argument('--allow', type=ipaddress.ip_network, action='append', default=[])
    actions.add_parser('disable', help='Disable this managed HTTPS site.')
    args = parser.parse_args()
    if args.action == 'install' and not 1 <= args.port <= 65535:
        parser.error('port must be between 1 and 65535')
    if os.geteuid() != 0:
        parser.error('run this command as root')
    try:
        apply(args)
    except (OSError, ValueError, subprocess.SubprocessError) as error:
        parser.exit(1, f'cmprovision-https: {error}\n')
    print('HTTPS configuration applied.' if args.action == 'install' else 'Managed HTTPS site disabled.')


if __name__ == '__main__':
    main()
