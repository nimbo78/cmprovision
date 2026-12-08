#!/usr/bin/python3 -I
"""Install a station-specific TLS endpoint on a management address."""

import argparse
from datetime import datetime, timedelta, timezone
import fcntl
import http.client
from importlib.machinery import SourceFileLoader
from importlib.util import module_from_spec, spec_from_loader
import ipaddress
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import socket
import ssl
import stat
import subprocess
import sys
import tempfile
import time
from urllib.parse import urlsplit

from cryptography import x509
from cryptography.exceptions import InvalidSignature, UnsupportedAlgorithm
from cryptography.hazmat.primitives import hashes, serialization
from cryptography.hazmat.primitives.asymmetric import ec
from cryptography.x509.oid import ExtendedKeyUsageOID, NameOID


SITE = Path('/etc/nginx/sites-enabled/cmprovision-https.conf')
STATE = Path('/etc/cmprovision-https')
ORIGIN = Path('/etc/cmprovision/management-origin')
PROBES = Path('/run/cmprovision-https-probes')
HTTP_SITE = Path('/etc/nginx/sites-available/cmprovision')
REFERENCE = Path('/usr/share/cmprovision/nginx/original-site')
MODULE_SITE = '/etc/nginx/sites-enabled/cmprovision-module-https.conf'
MODULE_HELPER = Path('/usr/sbin/cmprovision-module-https')
LEGACY_UNIT = Path('/etc/systemd/system/cmprovision-management-https.service')
LEGACY_CONFIG = Path('/etc/nginx/cmprovision-management-tls.conf')
LEGACY_CERTIFICATE = Path('/etc/cmprovision-management-tls/server.crt')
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
    listen = f'{args.listen}:{args.port}' if args.listen else str(args.port)
    if not args.listen:
        access = '    deny 172.20.0.0/16;\n'
    return MANAGED + f"""server {{
    listen {listen} ssl;
    server_name {args.name};
{access}    ssl_certificate {directory}/fullchain.pem;
    ssl_certificate_key {directory}/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_session_tickets off;
    add_header Strict-Transport-Security "max-age=31536000" always;

    root /var/lib/cmprovision/public;
    index index.php index.html;
    client_max_body_size 8G;
    include /usr/share/cmprovision/nginx/update-maintenance*.conf;

    location ^~ /uploads/ {{
        send_timeout 6h;
    }}

    location / {{
        try_files $uri $uri/ /index.php?$query_string;
    }}

    location = /index.php {{
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/cmprovision-fpm.sock;
        fastcgi_hide_header Strict-Transport-Security;
        fastcgi_request_buffering off;
        fastcgi_read_timeout 86400s;
    }}
    location ~ \\.php(?:/|$) {{ return 404; }}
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


def accepting_nginx_workers(master):
    child_list = Path(f'/proc/{master}/task/{master}/children')
    if not child_list.is_file():
        return set()
    accepting = set()
    for pid in child_list.read_text().split():
        try:
            title = Path(f'/proc/{pid}/cmdline').read_bytes().split(b'\0', 1)[0]
            if title == b'nginx: worker process':
                accepting.add(pid)
        except FileNotFoundError:
            pass
    return accepting


def reload_nginx():
    subprocess.run(['/usr/sbin/nginx', '-t'], check=True)
    master = subprocess.check_output(['/usr/bin/systemctl', 'show', '-p', 'MainPID', '--value', 'nginx.service'],
                                     text=True, timeout=5).strip()
    previous = accepting_nginx_workers(master) if master.isdigit() else set()
    subprocess.run(['/usr/bin/systemctl', 'reload', 'nginx.service'], check=True)
    # ExecReload sends HUP and returns before old workers stop accepting new TCP connections.
    for _ in range(100):
        if not previous or not previous.intersection(accepting_nginx_workers(master)):
            return
        time.sleep(0.05)
    raise ValueError('nginx did not switch its listening workers to the new configuration.')


def verify_listener(args, fingerprint, application=False):
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_CLIENT)
    context.check_hostname = False
    context.verify_mode = ssl.CERT_NONE
    for _ in range(10):
        try:
            with socket.create_connection((str(args.listen), args.port), timeout=1) as tcp:
                with context.wrap_socket(tcp, server_hostname=args.name) as tls:
                    served = x509.load_der_x509_certificate(tls.getpeercert(binary_form=True))
                    if served.fingerprint(hashes.SHA256()) == fingerprint:
                        if application:
                            tls.settimeout(4)
                            check_management_http(tls, origin_for(args.name, args.port))
                        return
        except (OSError, ValueError, http.client.HTTPException):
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
    except BaseException:
        if previous is None:
            SITE.unlink(missing_ok=True)
        else:
            replace_config(previous)
        reload_nginx()
        raise


def publish(path, data, mode=0o644):
    """Atomic publication from a directory owned by the administrator."""
    path.parent.mkdir(mode=0o755, parents=True, exist_ok=True)
    with tempfile.NamedTemporaryFile(dir=path.parent, delete=False) as stream:
        temporary = Path(stream.name)
        try:
            os.fchmod(stream.fileno(), mode)
            stream.write(data)
            stream.flush()
            os.fsync(stream.fileno())
            temporary.replace(path)
        finally:
            temporary.unlink(missing_ok=True)


def origin_for(name, port):
    return 'https://'+name+(f':{port}' if port != 443 else '')


def external_origin(value):
    parsed = urlsplit(value)
    try:
        name = hostname(parsed.hostname or '')
        port = parsed.port or 443
    except (ValueError, argparse.ArgumentTypeError):
        raise argparse.ArgumentTypeError('Use an HTTPS DNS origin with an optional port.') from None
    if parsed.scheme != 'https' or parsed.username is not None or parsed.password is not None or parsed.path not in ('', '/') or parsed.query or parsed.fragment or port < 1:
        raise argparse.ArgumentTypeError('Use an HTTPS DNS origin with an optional port.')
    return origin_for(name, port)


def policy(mode, origin=None):
    # Keep explicit choices even if an administrator later removes the site by hand.
    publish(STATE/'policy', (mode+'\n').encode(), 0o600)
    if origin:
        publish(ORIGIN, (origin+'\n').encode())
    else:
        ORIGIN.unlink(missing_ok=True)


def existing_endpoint():
    if SITE.is_symlink() or not SITE.is_file():
        return None
    content = SITE.read_text()
    if not content.startswith(MANAGED):
        return None
    name = re.search(r'^    server_name ([a-z0-9.-]+);$', content, re.M)
    listen = re.search(r'^    listen (?:(\d+\.\d+\.\d+\.\d+):)?(\d+) ssl;$', content, re.M)
    cert = re.search(r'^    ssl_certificate (/\S+)/fullchain\.pem;$', content, re.M)
    if not all((name, listen, cert)):
        raise ValueError('The managed HTTPS configuration has changed; inspect it locally.')
    directory = Path(cert[1])
    if directory.parent != STATE:
        raise ValueError('Unexpected managed certificate directory.')
    return argparse.Namespace(name=hostname(name[1]), listen=listen[1] or '127.0.0.1',
                              port=int(listen[2])), directory


HTTP_INCLUDE = '    include /usr/share/cmprovision/nginx/http-transport*.conf;'
DOWNLOAD_INCLUDE = '        include /usr/share/cmprovision/nginx/stand-download*.conf;'


def stock_site(content):
    def normalized(value):
        value = re.sub(r'^\s*include /usr/share/cmprovision/nginx/(?:update-maintenance|http-transport|stand-download)\*\.conf;\s*$', '', value, flags=re.M)
        value = re.sub(r'unix:/run/php/(?:cmprovision-fpm|php[\d.]*-fpm)\.sock', 'FPM', value)
        value = value.replace('location ^~ /uploads/', 'location /uploads/')
        return re.sub(r'\s+', ' ', re.sub(r'#[^\n]*', '', value)).strip()
    return REFERENCE.is_file() and normalized(content) == normalized(REFERENCE.read_text())


def prepare_http():
    if not HTTP_SITE.is_file() or HTTP_SITE.is_symlink():
        return
    content = HTTP_SITE.read_text()
    if not stock_site(content) or HTTP_INCLUDE in content:
        return
    revised = content.replace('    server_name _;', '    server_name _;\n'+HTTP_INCLUDE)
    revised = revised.replace('    location /uploads/ {', '    location ^~ /uploads/ {\n'+DOWNLOAD_INCLUDE)
    if revised == content:
        return
    previous = HTTP_SITE.read_bytes()
    publish(HTTP_SITE, revised.encode())
    try:
        subprocess.run(['/usr/sbin/nginx', '-t'], check=True)
    except (OSError, subprocess.SubprocessError):
        publish(HTTP_SITE, previous)
        raise


def known_module_site(filename, content):
    if filename != MODULE_SITE or not content.startswith('# Managed by cmprovision-module-https\n') or not MODULE_HELPER.is_file():
        return False
    address = re.search(r'^    server_name (172\.20\.0\.[12]);$', content, re.M)
    port = re.search(r'^    listen (\d{1,5}) ssl;$', content, re.M)
    if not address or not port:
        return False
    # Compare with the installed module helper's complete configuration, including its access rules.
    loader = SourceFileLoader('cmprovision_module_site', str(MODULE_HELPER))
    module = module_from_spec(spec_from_loader(loader.name, loader))
    try:
        loader.exec_module(module)
        return content.rstrip() == module.configuration(address[1], int(port[1])).rstrip()
    except (AttributeError, ImportError, OSError, ValueError):
        return False


def foreign_site():
    if HTTP_SITE.is_file() and not stock_site(HTTP_SITE.read_text()):
        return True
    # Read the active include tree. The WLAN Pi dashboard keeps its own 443 site.
    result = subprocess.run(['/usr/sbin/nginx', '-T'], capture_output=True, timeout=10)
    if result.returncode:
        return True
    for section in re.split(r'^# configuration file ', result.stdout.decode(errors='replace'), flags=re.M)[1:]:
        filename, _, data = section.partition(':\n')
        if known_module_site(filename, data):
            continue
        data = re.sub(r'#[^\n]*', '', data)
        if not re.search(r'\blisten\s+[^;]*\bssl\b', data):
            continue
        if 'wlanpi' in str(Path(filename).resolve()).lower() and 'cmprovision' not in data:
            continue
        return True
    return False


def administrator_owned(path, file_type):
    try:
        info = path.lstat()
    except OSError:
        return False
    return file_type(info.st_mode) and info.st_uid == os.geteuid() and not info.st_mode & 0o022


def legacy_management_endpoint():
    """Recognize the earlier standalone nginx service and its configured public certificate."""
    if not (administrator_owned(LEGACY_UNIT, stat.S_ISREG)
            and administrator_owned(LEGACY_CONFIG, stat.S_ISREG)
            and administrator_owned(LEGACY_CERTIFICATE.parent, stat.S_ISDIR)
            and administrator_owned(LEGACY_CERTIFICATE, stat.S_ISREG)):
        return None

    try:
        unit = LEGACY_UNIT.read_text()
        content = re.sub(r'#[^\n]*', '', LEGACY_CONFIG.read_text(errors='replace'))
    except (OSError, UnicodeError):
        return None
    command = rf'^ExecStart=/usr/sbin/nginx -c {re.escape(str(LEGACY_CONFIG))}(?:[ \t]|$)'
    if not re.search(command, unit, re.M):
        return None
    listeners = re.findall(r'^[ \t]*listen\s+([^;]+);', content, re.M)
    if len(listeners) != 1:
        return None
    listener = re.fullmatch(r'(\d+\.\d+\.\d+\.\d+):443\s+ssl', listeners[0])
    certificates = re.findall(r'^[ \t]*ssl_certificate\s+([^;]+);', content, re.M)
    if not listener or certificates != [str(LEGACY_CERTIFICATE)]:
        return None
    if not re.search(r'^[ \t]*fastcgi_pass\s+unix:/run/php/cmprovision-fpm\.sock;', content, re.M):
        return None

    try:
        address = management_address(listener[1])
        certificate = x509.load_pem_x509_certificate(pem(LEGACY_CERTIFICATE))
        names = certificate.extensions.get_extension_for_class(x509.SubjectAlternativeName)
    except (argparse.ArgumentTypeError, OSError, ValueError, x509.ExtensionNotFound):
        return None
    if address not in names.value.get_values_for_type(x509.IPAddress):
        return None
    return origin_for(str(address), 443), certificate


def legacy_service_enabled():
    link = LEGACY_UNIT.parent/'multi-user.target.wants'/LEGACY_UNIT.name
    try:
        return link.is_symlink() and link.resolve(strict=True) == LEGACY_UNIT
    except (OSError, RuntimeError):
        return False


def available_port(port):
    with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as listener:
        try:
            listener.bind(('0.0.0.0', port))
            return True
        except OSError:
            return False


def bootstrap_pair(name):
    directory = STATE/'bootstrap'
    if directory.exists():
        check_pair(directory/'fullchain.pem', directory/'privkey.pem', name)
        return directory
    temporary = Path(tempfile.mkdtemp(dir=STATE, prefix='.bootstrap-'))
    try:
        private = ec.generate_private_key(ec.SECP256R1())
        subject = x509.Name([x509.NameAttribute(NameOID.COMMON_NAME, name)])
        now = datetime.now(timezone.utc)
        certificate = (x509.CertificateBuilder().subject_name(subject).issuer_name(subject)
                       .public_key(private.public_key()).serial_number(x509.random_serial_number())
                       .not_valid_before(now-timedelta(days=1)).not_valid_after(now+timedelta(days=3650))
                       .add_extension(x509.SubjectAlternativeName([x509.DNSName(name)]), critical=False)
                       .add_extension(x509.BasicConstraints(ca=False, path_length=None), critical=True)
                       .add_extension(x509.ExtendedKeyUsage([ExtendedKeyUsageOID.SERVER_AUTH]), critical=False)
                       .sign(private, hashes.SHA256()))
        publish(temporary/'privkey.pem', private.private_bytes(serialization.Encoding.PEM,
                serialization.PrivateFormat.PKCS8, serialization.NoEncryption()), 0o600)
        publish(temporary/'fullchain.pem', certificate.public_bytes(serialization.Encoding.PEM))
        temporary.rename(directory)
    finally:
        if temporary.exists():
            shutil.rmtree(temporary)
    return directory


def stage():
    """Prepare a fresh endpoint before nginx or networking starts."""
    STATE.mkdir(mode=0o700, exist_ok=True)
    if STATE.is_symlink() or STATE.stat().st_uid != os.geteuid() or STATE.stat().st_mode & 0o077:
        raise ValueError('The station TLS directory must be private and administrator-owned.')
    with (STATE/'lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        restore_external_transition(live=False)
        current = existing_endpoint()
        if current:
            args, directory = current
            check_pair(directory/'fullchain.pem', directory/'privkey.pem', args.name)
            policy('bootstrap' if directory.name == 'bootstrap' else 'managed', origin_for(args.name, args.port))
            return
        choice = (STATE/'policy').read_text().strip() if (STATE/'policy').exists() else ''
        if choice == 'external':
            return
        if choice in ('', 'legacy') and not SITE.exists() and not SITE.is_symlink() and legacy_service_enabled():
            legacy = legacy_management_endpoint()
            if legacy:
                # Publish the origin before recording the choice so an interrupted stage can retry.
                publish(ORIGIN, (legacy[0]+'\n').encode())
                publish(STATE/'policy', b'legacy\n', 0o600)
                return
        if (choice or SITE.exists() or SITE.is_symlink() or LEGACY_UNIT.exists() or LEGACY_UNIT.is_symlink()
                or LEGACY_CONFIG.exists() or LEGACY_CONFIG.is_symlink() or foreign_site() or not available_port(8443)):
            ORIGIN.unlink(missing_ok=True)
            print('Automatic HTTPS was not opened. Use cmprovision-https install or external from the local console.', file=sys.stderr)
            return
        name = hostname(socket.gethostname().split('.')[0]+'.local')
        directory = bootstrap_pair(name)
        args = argparse.Namespace(name=name, listen=None, port=8443, allow=[])
        replace_config(configuration(args, directory).encode())
        try:
            subprocess.run(['/usr/sbin/nginx', '-t'], check=True)
            policy('bootstrap', origin_for(name, args.port))
        except (OSError, subprocess.SubprocessError):
            SITE.unlink(missing_ok=True)
            ORIGIN.unlink(missing_ok=True)
            raise


def check_management_http(tls, origin, proof=None):
    # The ACL can intentionally deny the station as a client. The updater
    # additionally checks the real local Laravel/FPM endpoint independently.
    host = urlsplit(origin).netloc
    probe_header = f'X-Cmprovision-Probe: {proof[0]}\r\n' if proof else ''
    tls.sendall(f'GET /login HTTP/1.1\r\nHost: {host}\r\n{probe_header}Connection: close\r\n\r\n'.encode('ascii'))
    with http.client.HTTPResponse(tls) as response:
        response.begin()
        if proof and response.getheader('X-Cmprovision-Proof') != proof[1]:
            raise ValueError('The HTTPS endpoint did not prove that it serves this station.')
        if response.status == 403 and not proof:
            return
        if response.status == 200:
            body = response.read(1024**2)
            if b'name="email"' in body and b'name="password"' in body:
                return
        if response.status in (301, 302, 303, 307, 308) and response.getheader('Location') in ('/setup', origin+'/setup'):
            return
    raise ValueError('The HTTPS management endpoint did not return the station login or first setup.')


def verify():
    if not ORIGIN.is_file():
        raise ValueError('No management HTTPS origin is configured. Use cmprovision-https install or external.')
    origin = external_origin(ORIGIN.read_text().strip())
    current = existing_endpoint()
    if current:
        args, directory = current
        fingerprint = check_pair(directory/'fullchain.pem', directory/'privkey.pem', args.name)
        if origin != origin_for(args.name, args.port):
            raise ValueError('The advertised HTTPS origin differs from the managed site.')
        verify_listener(args, fingerprint, application=True)
        print(origin, 'SHA-256', fingerprint.hex(':'))
        return
    choice = (STATE/'policy').read_text().strip()
    if choice not in ('external', 'legacy'):
        raise ValueError('The configured management listener is missing.')
    if choice == 'legacy':
        probe_external(origin, legacy_only=True)
    else:
        probe_external(origin)


def probe_external(origin, legacy_only=False):
    parsed = urlsplit(origin)
    legacy = legacy_management_endpoint()
    certificate = legacy[1] if legacy and origin == legacy[0] else None
    if legacy_only and certificate is None:
        raise ValueError('The legacy HTTPS configuration changed. Inspect it locally or register an external HTTPS origin.')
    if certificate is None:
        context = ssl.create_default_context()
    else:
        # Trust this one administrator-managed certificate for its own origin only.
        context = ssl.create_default_context(cadata=certificate.public_bytes(serialization.Encoding.PEM).decode('ascii'))
    with socket.create_connection((parsed.hostname, parsed.port or 443), timeout=5) as tcp:
        with context.wrap_socket(tcp, server_hostname=parsed.hostname) as tls:
            leaf = x509.load_der_x509_certificate(tls.getpeercert(binary_form=True))
            fingerprint = leaf.fingerprint(hashes.SHA256())
            if certificate is not None and fingerprint != certificate.fingerprint(hashes.SHA256()):
                raise ValueError('The HTTPS listener certificate differs from the legacy nginx configuration.')
            PROBES.mkdir(mode=0o711, exist_ok=True)
            if PROBES.is_symlink() or PROBES.stat().st_uid != 0 or PROBES.stat().st_mode & 0o022:
                raise ValueError('The management probe directory must be owned and writable only by root.')
            PROBES.chmod(0o711)
            lookup, expected = secrets.token_hex(16), secrets.token_hex(32)
            publish(PROBES/lookup, (origin+'\n'+expected+'\n').encode())
            try:
                # Only a verified TLS peer receives the lookup. The expected reply stays on this station.
                check_management_http(tls, origin, (lookup, expected))
            finally:
                (PROBES/lookup).unlink(missing_ok=True)
            print(origin, 'SHA-256', fingerprint.hex(':'))


def restore_external_transition(live):
    saved = STATE/'external-transition'
    if not saved.is_file():
        return
    data = json.loads(saved.read_bytes())
    old_site = data['site'].encode()
    if (STATE/'policy').is_file() and (STATE/'policy').read_bytes() == b'external\n' and ORIGIN.is_file() \
            and ORIGIN.read_text().strip() == data['candidate']:
        saved.unlink()
        return
    if SITE.is_symlink() or SITE.exists() and SITE.read_bytes() != old_site:
        raise ValueError('The HTTPS site changed during an interrupted switch. Inspect the local nginx configuration.')
    replace_config(old_site)
    if live:
        reload_nginx()
    restore_file(ORIGIN, data['origin'], 0o644)
    restore_file(STATE/'policy', data['policy'], 0o600)
    saved.unlink()


def restore_file(path, previous, mode):
    if previous is None:
        path.unlink(missing_ok=True)
    else:
        publish(path, previous.encode(), mode)


def register_external(origin, previous=None):
    # First prove the actual candidate while the previous listener and public origin still serve.
    probe_external(origin)
    mode = STATE/'policy'
    old_origin = ORIGIN.read_text() if ORIGIN.exists() else None
    old_mode = mode.read_text() if mode.exists() else None
    def commit():
        if previous is not None:
            # A proxy can depend on the very listener we are removing.
            probe_external(origin)
        try:
            publish(ORIGIN, (origin+'\n').encode())
            publish(mode, b'external\n', 0o600)
        except BaseException:
            restore_file(ORIGIN, old_origin, 0o644)
            restore_file(mode, old_mode, 0o600)
            raise
    if previous is None:
        commit()
        return
    saved = STATE/'external-transition'
    publish(saved, json.dumps({'site': previous.decode(), 'origin': old_origin, 'policy': old_mode,
                               'candidate': origin}).encode(), 0o600)
    update_site(previous, None, commit)
    saved.unlink()


def apply(args):
    STATE.mkdir(mode=0o700, exist_ok=True)
    if STATE.is_symlink() or STATE.stat().st_uid != 0 or STATE.stat().st_mode & 0o077:
        raise ValueError(f'{STATE} must be a root-owned private directory.')
    with (STATE/'lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        if Path('/run/cmprovision-updates/pending.json').exists() or Path('/run/cmprovision-backups/pending.json').exists():
            raise ValueError('Wait for station maintenance to finish.')
        restore_external_transition(live=True)
        previous = SITE.read_bytes() if SITE.is_file() and not SITE.is_symlink() else None
        custom = SITE.is_symlink() or previous is not None and not previous.startswith(MANAGED.encode())
        if custom:
            if args.action == 'external':
                register_external(args.origin)
                return
            raise ValueError(f'{SITE} is an existing nginx site. Leave it under its current administrator.')
        prior_certificate = re.search(
            rb'^    ssl_certificate /etc/cmprovision-https/(certificate-[a-zA-Z0-9_]+)/fullchain\.pem;$',
            previous or b'', re.M)
        if args.action == 'external':
            register_external(args.origin, previous)
        elif args.action == 'disable':
            if previous is not None:
                update_site(previous, None)
            policy('disabled')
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
                policy('managed', origin_for(args.name, args.port))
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
    install.add_argument('--allow', type=ipaddress.ip_network, action='append', default=[],
                         help='Allowed client CIDR. Repeat for more networks. Omitting it allows any reachable client.')
    actions.add_parser('disable', help='Disable this managed HTTPS site.')
    external = actions.add_parser('external', help='Use an administrator-owned HTTPS endpoint.')
    external.add_argument('--origin', type=external_origin, required=True)
    actions.add_parser('stage', help='Stage the package endpoint without starting nginx.')
    actions.add_parser('verify', help='Check the management TLS listener and show its SHA-256 fingerprint.')
    args = parser.parse_args()
    if args.action == 'install' and not 1 <= args.port <= 65535:
        parser.error('port must be between 1 and 65535')
    if os.geteuid() != 0:
        parser.error('run this command as root')
    try:
        if args.action == 'stage':
            prepare_http()
            stage()
            return
        if args.action == 'verify':
            verify()
            return
        apply(args)
    except (OSError, ValueError, http.client.HTTPException, argparse.ArgumentTypeError, subprocess.SubprocessError) as error:
        parser.exit(1, f'cmprovision-https: {error}\n')
    print({'install': 'HTTPS configuration applied.', 'external': 'External HTTPS origin registered.',
           'disable': 'Managed HTTPS site disabled.'}[args.action])


if __name__ == '__main__':
    main()
