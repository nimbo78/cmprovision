#!/usr/bin/python3 -I
# Opt-in NetworkManager hook for the separate, self-signed management nginx.
from datetime import datetime, timedelta, timezone
import fcntl
from importlib.machinery import SourceFileLoader
from importlib.util import module_from_spec, spec_from_loader
from ipaddress import IPv4Address, IPv4Network
import json
from pathlib import Path
import re
import stat
import subprocess
import sys

from cryptography import x509
from cryptography.hazmat.primitives import hashes, serialization
from cryptography.x509.oid import ExtendedKeyUsageOID

NETWORKS = tuple(map(IPv4Network, ('10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16',
                                  '100.64.0.0/10', '198.18.0.0/15')))


def preferred_ip(routes):
    usable = [r for r in routes if 'linkdown' not in r.get('flags', [])]
    route = min(usable, key=lambda r: r.get('metric', 0), default={})
    if not re.fullmatch(r'wlan[0-9]+', route.get('dev', '')):
        return None
    try:
        address = IPv4Address(route.get('prefsrc', ''))
    except ValueError:
        return None
    if address not in IPv4Network('172.20.0.0/16') and any(address in net for net in NETWORKS):
        return str(address)
    return None


def certificate(h, current, address, seed):
    original = x509.load_pem_x509_certificate(h.pem(seed))
    for leaf in (original, current):
        if leaf.extensions.get_extension_for_class(x509.BasicConstraints).value.ca:
            raise ValueError('Never rotate a CA certificate')
        leaf.verify_directly_issued_by(leaf)

    def public_key(leaf):
        return leaf.public_key().public_bytes(serialization.Encoding.DER, serialization.PublicFormat.SubjectPublicKeyInfo)

    if public_key(current) != public_key(original):
        raise ValueError('The operator replaced the station key')
    san = original.extensions.get_extension_for_class(x509.SubjectAlternativeName).value
    now = datetime.now(timezone.utc)
    if address in san.get_values_for_type(x509.IPAddress) and original.not_valid_before_utc <= now < original.not_valid_after_utc:
        return original.public_bytes(serialization.Encoding.PEM)
    keyfile = seed.with_name('server.key')
    if not h.administrator_owned(keyfile, stat.S_ISREG) or keyfile.stat().st_mode & 0o077:
        raise ValueError('Expected an administrator-only server key')
    key = serialization.load_pem_private_key(h.pem(keyfile), password=None)
    names = [name for name in san if isinstance(name, x509.DNSName)]
    leaf = (x509.CertificateBuilder().subject_name(original.subject).issuer_name(original.subject)
            .public_key(original.public_key()).serial_number(x509.random_serial_number())
            .not_valid_before(now-timedelta(minutes=5)).not_valid_after(now+timedelta(days=365))
            .add_extension(x509.SubjectAlternativeName([*names, x509.IPAddress(address)]), False)
            .add_extension(x509.BasicConstraints(ca=False, path_length=None), True)
            .add_extension(x509.ExtendedKeyUsage([ExtendedKeyUsageOID.SERVER_AUTH]), False)
            .sign(key, hashes.SHA256()))
    leaf.verify_directly_issued_by(leaf)
    return leaf.public_bytes(serialization.Encoding.PEM)


def restart():
    subprocess.run(['/usr/bin/systemctl', 'restart', 'cmprovision-management-https.service'],
                   check=True, timeout=15)


def follow(h, address):
    seed = h.LEGACY_CERTIFICATE.with_name('roaming.crt')
    if (not address or h.SITE.exists() or h.SITE.is_symlink() or not h.legacy_service_enabled()
            or not h.administrator_owned(seed, stat.S_ISREG) or not h.ORIGIN.is_file()
            or (h.STATE/'policy').read_text().strip() not in ('legacy', 'external')):
        return
    paths = (h.LEGACY_CERTIFICATE, h.LEGACY_CONFIG, h.ORIGIN)
    journal = h.STATE/'roaming-pending.json'

    def replace(path, data):
        h.publish(path, data, path.stat().st_mode & 0o777)

    def undo():
        changes = json.loads(journal.read_text())
        if any(path.read_text() not in pair for path, pair in zip(paths, changes, strict=True)):
            raise ValueError('The HTTPS files were edited during a move. Review the saved configuration.')
        for path, (original, _) in zip(paths, changes, strict=True):
            replace(path, original.encode())
        journal.unlink()

    recovering = journal.exists()
    if recovering:
        undo()
    endpoint = h.legacy_management_endpoint()
    if not endpoint or h.ORIGIN.read_text().strip() != endpoint[0]:
        return
    # After a move the old IP may no longer be local. Bind only the current address.
    if endpoint[0] == 'https://'+address:
        if recovering:
            restart()
        return
    previous, current = endpoint
    old = previous.removeprefix('https://')
    config = h.LEGACY_CONFIG.read_text()
    pattern = rf'(?m)^([ \t]*(?:listen|server_name(?:[ \t]+[^;\s]+)*)[ \t]+){re.escape(old)}(?=:443\s+ssl;|[ \t;])'
    updated = re.sub(pattern, lambda m: m[1]+address, config)
    if updated == config:
        raise ValueError('Unexpected management listener')
    new_leaf = certificate(h, current, IPv4Address(address), seed)
    contents = (new_leaf.decode(), updated, 'https://'+address+'\n')
    changes = [(path.read_text(), data) for path, data in zip(paths, contents, strict=True)]
    h.publish(journal, json.dumps(changes).encode(), 0o600)
    try:
        replace(h.LEGACY_CERTIFICATE, new_leaf)
        replace(h.LEGACY_CONFIG, updated.encode())
        restart()
        h.probe_external('https://'+address, legacy_only=True)
        replace(h.ORIGIN, contents[2].encode())
        journal.unlink()
    except BaseException:
        undo()
        restart()
        raise


def main():
    if len(sys.argv) != 3 or sys.argv[2] not in ('up', 'down', 'dhcp4-change', 'connectivity-change', 'reapply'):
        return
    loader = SourceFileLoader('station_https', '/usr/sbin/cmprovision-https')
    h = module_from_spec(spec_from_loader(loader.name, loader))
    loader.exec_module(h)
    if not h.administrator_owned(h.STATE, stat.S_ISDIR):
        return
    with (h.STATE/'lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        if (h.STATE/'external-transition').exists() or any(
                Path(f'/run/cmprovision-{name}/pending.json').exists() for name in ('updates', 'backups')):
            return
        routes = subprocess.check_output(['/usr/sbin/ip', '-j', '-4', 'route', 'list', 'default'], timeout=3)
        follow(h, preferred_ip(json.loads(routes)))


if __name__ == '__main__':
    main()
