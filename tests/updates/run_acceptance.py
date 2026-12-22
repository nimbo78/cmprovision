#!/usr/bin/env python3
"""Run only INSIDE the dedicated container: real dpkg/snapshot/HTTP, injected health failure."""
import base64
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import ssl
import subprocess
import sys
import tempfile
import tarfile
import time
import urllib.parse
import urllib.error
import urllib.request
import uuid
from unittest.mock import patch

from acceptance_version import candidate_version
from acceptance_wait import wait_worker_idle
from acceptance_management_https import add_destination_acl, check_external_transitions

sys.path.insert(0, '/usr/lib/cmprovision')
from update_manifest import UpdateError, canonical_bytes
from update_store import UpdateStore
from update_system import LinuxSystem
from update_worker import Worker


def command(*args): return subprocess.check_output(args, text=True).strip()
def enabled(name): return subprocess.run(['systemctl', 'is-enabled', name], capture_output=True, text=True).stdout.strip()


def commission_station():
    origin = Path('/etc/cmprovision/management-origin').read_text().strip()
    assert origin == 'https://cmprovision-update-bench.local:8443'
    trust = ssl.create_default_context(cafile='/etc/cmprovision-https/bootstrap/fullchain.pem')
    client = urllib.request.build_opener(urllib.request.ProxyHandler({}),
        urllib.request.HTTPSHandler(context=trust), urllib.request.HTTPCookieProcessor())
    with client.open(origin+'/login', timeout=15) as response:
        assert response.url == origin+'/setup'
        assert response.headers['Strict-Transport-Security'] == 'max-age=31536000'
        form = response.read()
    token = re.search(rb'name="_token"\s+value="([^"]+)"', form)
    assert token and b'name="setup_code"' in form
    code = command('/usr/sbin/cmprovision-first-admin', 'show')
    password = 'Aa1!' + uuid.uuid4().hex
    fields = {'_token': token[1].decode(), 'setup_code': code, 'name': 'Acceptance operator',
              'email': 'operator@example.test', 'password': password, 'password_confirmation': password}
    with client.open(origin+'/setup', urllib.parse.urlencode(fields).encode(), timeout=20) as response:
        assert response.url == origin+'/settings/setup'
    print('PASS: offline install, first boot and HTTPS administrator setup on the disposable station.')
    return origin, client


def run():
    if Path('/etc/hostname').read_text().strip() != 'cmprovision-update-bench' or not Path('/fixture/usbboot-shim.deb').exists():
        raise RuntimeError('Refusing to run outside the dedicated disposable container.')
    fixture = Path(tempfile.mkdtemp(prefix='run-', dir='/fixture'))
    system = LinuxSystem(UpdateStore())
    broker = subprocess.run(['/usr/sbin/runuser', '-u', 'www-data', '--', '/usr/bin/sudo', '-n',
        '/usr/lib/cmprovision/station-updates'], input='{"action":"status"}', text=True, capture_output=True, check=True)
    assert json.loads(broker.stdout)['result']['schema'] == 1
    refused = subprocess.run(['/usr/sbin/runuser', '-u', 'www-data', '--', '/usr/bin/sudo', '-n',
        '/usr/lib/cmprovision/station-updates', '--recover'], capture_output=True)
    assert refused.returncode != 0
    original = system.package('cmprovision4')
    version = candidate_version(original)
    system.command(['/usr/bin/systemctl', 'start', 'nginx', 'php8.4-fpm', 'cmprovision-network-init',
                    'cmprovision-first-admin.service'])
    origin, client = commission_station()
    check_external_transitions(origin)
    system.http_health({})
    for name in ('cmprovision-dnsmasq', 'cmprovision-rpiboot'):
        assert enabled(name) == 'masked'
    package = next(Path('/fixture').glob('cmprovision4_*.deb'))
    target = fixture/'candidate'
    subprocess.run(['dpkg-deb', '-R', str(package), str(target)], check=True)
    key, public = fixture/'key.sec', fixture/'key.pub'
    subprocess.run(['minisign', '-G', '-W', '-s', str(key), '-p', str(public)], check=True, stdout=subprocess.DEVNULL)
    # Keep one fixture issuer across installs and dpkg-repacked recovery packages.
    # Otherwise a later install may legitimately replace the repacked conffile default.
    shutil.copyfile(public, target/'etc/cmprovision-updates/publisher.pub')
    control = target/'DEBIAN/control'
    text = control.read_text().replace('Version: '+original+'\n', 'Version: '+version+'\n')
    assert text != control.read_text()
    control.write_text(text)
    (target/'var/lib/cmprovision/update-acceptance-version').write_text(version+'\n')
    # Give the fixture package a different bundled version. The selector stays
    # bundled-modern across a downgrade, but the installed boot tree changes.
    bundle = target/'var/lib/cmprovision/scriptexecute64/MANIFEST'
    old_bundle = next(line.split('=', 1)[1] for line in bundle.read_text().splitlines() if line.startswith('version='))
    year, month, *patches = old_bundle.split('.')
    new_bundle = f'{year}.{month}.{int(patches[0]) + 1 if patches else 1}'
    bundle.write_text(bundle.read_text().replace('version='+old_bundle, 'version='+new_bundle))
    candidate = fixture/f'cmprovision4_{version}_all.deb'
    subprocess.run(['dpkg-deb', '--build', str(target), str(candidate)], check=True)
    # Only this disposable station trusts the ephemeral fixture publisher.
    shutil.copyfile(public, '/etc/cmprovision-updates/publisher.pub')
    os.chmod('/etc/cmprovision-updates/publisher.pub', 0o644)
    asset = {'name': candidate.name, 'size': candidate.stat().st_size,
             'sha256': hashlib.sha256(candidate.read_bytes()).hexdigest()}
    value = {'schema': 1, 'component': 'application', 'version': version, 'tag': 'v'+version,
        'repository': 'nimbo78/cmprovision', 'source_sha': 'f'*40, 'published_at': '2026-11-09T00:00:00Z',
        'notes': 'Disposable package acceptance fixture, never published.',
        'compatibility': {'debian': ['13'], 'architectures': ['amd64'], 'php': {'8.4': '8.4.27'},
            'min_cmprovision': original, 'updater_protocol': 1},
        'assets': [asset, {'name': f'fpms-lite_{version}_all.deb', 'size': 1, 'sha256': 'a'*64}]}
    raw = canonical_bytes(value)
    metadata = fixture/'manifest.json'
    metadata.write_bytes(raw)
    subprocess.run(['minisign', '-S', '-W', '-s', str(key), '-m', str(metadata)], check=True, stdout=subprocess.DEVNULL)
    envelope = {'id': hashlib.sha256(raw).hexdigest(), 'manifest': value, 'raw': base64.b64encode(raw).decode(),
        'signature': base64.b64encode(metadata.with_name('manifest.json.minisig').read_bytes()).decode(), 'incompatible': None}
    class Source:
        repository = 'nimbo78/cmprovision'
        key = public
        selected = envelope
        files = {candidate.name: candidate}
        def release(self, *args): return self.selected
        def fetch(self, tag, asset, destination, progress):
            shutil.copyfile(self.files[asset['name']], destination)
            progress(asset['size'], asset['size'])
    number = 0
    store = system.store
    source = Source()
    worker = Worker(store, source, system)
    def operation(action, **args):
        nonlocal number
        number += 1
        entry, _ = store.begin(dict(action=action, nonce=uuid.uuid4().hex+uuid.uuid4().hex, **args))
        worker.run(entry['id'])
        return store.operation(entry['id'])
    def download():
        entry = operation('download', component='application', tag='v'+version)
        assert entry['state'] == 'ready', entry
        return next(item for item in store.snapshot()['ready'] if item['id'] == envelope['id'])
    ready = download()
    def check_offline_web():
        assert command('systemctl', 'is-active', 'nginx.service') == 'active'
        assert subprocess.run(['systemctl', 'is-active', 'php8.4-fpm.service'],
                              capture_output=True, text=True).stdout.strip() == 'inactive'
        for path in ('/settings?tab=updates', '/index.php'):
            try:
                client.open(origin+path, timeout=5).close()
            except urllib.error.HTTPError as error:
                with error:
                    assert error.code == 503
                    assert error.headers['Strict-Transport-Security'] == 'max-age=31536000'
                    assert error.headers['X-Cmprovision-Maintenance'] == 'station-update'
                    assert b'Station update in progress' in error.read()
            else:
                raise AssertionError('The maintenance page should respond while PHP is stopped')

    backup = system.backup
    recover = system.recover

    def check_before_snapshot(identity):
        check_offline_web()
        return backup(identity)

    def check_before_recovery(*args, **kwargs):
        check_offline_web()
        destination_site = add_destination_acl()
        result = recover(*args, **kwargs)
        assert Path('/etc/nginx/sites-available/cmprovision').read_bytes() == destination_site
        return result

    system.backup = check_before_snapshot
    system.recover = check_before_recovery
    # A full scratch filesystem must reject an application update while HTTP and
    # provisioning are still available, even when the snapshot volume has room.
    from update_broker import Broker
    subprocess.run(['mount', '-t', 'tmpfs', '-o', 'size=16M,mode=1777', 'tmpfs', '/var/tmp'], check=True)
    try:
        preview = Broker(store).request({'action': 'space', 'candidate': ready['id']})
        assert not preview['sufficient'] and any(row['location'] == '/var/tmp' and row['shortfall'] > 0
                                                 for row in preview['volumes']), preview
        with patch.object(system, 'pause', wraps=system.pause) as pause:
            refused = operation('apply', candidate=ready['id'], receipt=ready['receipt'])
        pause.assert_not_called()
        assert refused['state'] == 'failed' and '/var/tmp' in refused['message'], refused['message']
        assert not store.snapshot()['pending'] and system.package('cmprovision4') == original
        system.http_health({})
    finally:
        subprocess.run(['umount', '/var/tmp'], check=True)
    health = system.health
    def reject_target(expected, services):
        health(expected, services)
        if expected.get('version') == version: raise UpdateError('Injected post-install health failure for rollback acceptance.')
    system.health = reject_target
    entry = operation('apply', candidate=ready['id'], receipt=ready['receipt'])
    assert entry['state'] == 'rolled-back', entry
    assert system.package('cmprovision4') == original
    assert not store.snapshot()['pending']
    assert not Path('/var/lib/cmprovision/update-acceptance-version').exists()
    system.health = health
    ready = download()
    entry = operation('apply', candidate=ready['id'], receipt=ready['receipt'])
    assert entry['state'] == 'succeeded', entry
    assert system.package('cmprovision4') == version
    assert Path('/etc/cmprovision-updates/publisher.pub').read_bytes() == public.read_bytes()
    assert Path('/var/lib/cmprovision/update-acceptance-version').read_text().strip() == version
    application_result = entry
    worker.run(entry['id']) # Lost-reply replay cannot repeat dpkg.
    for name in ('cmprovision-dnsmasq', 'cmprovision-rpiboot'):
        assert enabled(name) == 'masked'
        assert subprocess.run(['systemctl', 'is-active', name], capture_output=True).returncode != 0
    print('PASS: real Debian package apply, injected-health automatic rollback, replay, HTTP health and observer masks.')

    # Exercise the independent store with the package's real boot payload (fixture version;
    # no sensor is booted or written and this metadata is never published).
    boot = fixture/'boot'
    shutil.copytree('/var/lib/cmprovision/scriptexecute64', boot)
    inventory = boot/'MANIFEST'
    lines = inventory.read_text().splitlines()
    old_version = next(line for line in lines if line.startswith('version='))
    bundled_version = old_version.split('=', 1)[1]
    if bundled_version.count('.') == 1:
        bundled_version += '.0'
    utility_version = candidate_version(bundled_version)
    utility_tag = f'utility-os-{utility_version}'
    selector = f'managed:{utility_version}'
    kernel_line = next(line for line in lines if line.startswith('kernel='))
    kernel = re.search(r'[0-9]+\.[0-9]+\.[0-9]+(?:[-+][A-Za-z0-9._-]+)?', kernel_line)
    assert kernel, 'Utility OS boot inventory must identify the kernel.'
    inventory.write_text('\n'.join(f'version={utility_version}' if line == old_version else line for line in lines)+'\n')
    archive = fixture/f'{utility_tag}.tar.gz'
    with tarfile.open(archive, 'w:gz') as output: output.add(boot, arcname='boot')
    uos = dict(value, component='utility-os', version=utility_version, tag=utility_tag,
        compatibility=dict(value['compatibility'], min_cmprovision=version),
        assets=[{'name': archive.name, 'size': archive.stat().st_size, 'sha256': hashlib.sha256(archive.read_bytes()).hexdigest()}],
        sources={'name': f'{utility_tag}-legal-info.tar.gz', 'size': 1, 'sha256': 'a'*64},
        utility={'architecture': 'aarch64', 'bits': 64, 'kernel': kernel[0]})
    raw_uos = canonical_bytes(uos)
    metadata_uos = fixture/'uos.json'
    metadata_uos.write_bytes(raw_uos)
    subprocess.run(['minisign', '-S', '-W', '-s', str(key), '-m', str(metadata_uos)], check=True, stdout=subprocess.DEVNULL)
    utility_envelope = {'id': hashlib.sha256(raw_uos).hexdigest(), 'manifest': uos, 'raw': base64.b64encode(raw_uos).decode(),
        'signature': base64.b64encode(metadata_uos.with_name('uos.json.minisig').read_bytes()).decode(), 'incompatible': None}
    source.selected = utility_envelope
    source.files[archive.name] = archive
    before = system.context()['utility_selector']
    entry = operation('download', component='utility-os', tag=utility_tag)
    assert entry['state'] == 'ready', entry
    assert system.context()['utility_selector'] == before
    # Preparing an OS is read-only. A damaged application point must fail before dpkg.
    snapshot = Path(application_result['backup']['directory'])
    system_archive = snapshot/'system-config.tar.gz'
    held = snapshot.parent/'held-system-config.tar.gz'
    system_archive.rename(held)
    try:
        with patch.object(system, 'command', wraps=system.command) as commands:
            refused = operation('rollback', operation=application_result['id'])
        assert all(call.args[0][0] != '/usr/bin/dpkg' for call in commands.call_args_list)
        assert refused['state'] == 'failed' and 'services' not in refused and 'backup' not in refused, refused
        assert 'snapshot' in refused['message'].lower(), refused['message']
        assert not store.snapshot()['pending'] and system.package('cmprovision4') == version
        system.http_health({})
    finally:
        held.rename(system_archive)
    entry = operation('rollback', operation=application_result['id'])
    assert entry['state'] == 'succeeded', entry
    assert system.package('cmprovision4') == original
    try: system.validate_utility(selector)
    except UpdateError: pass
    else: raise AssertionError('Incompatible managed Utility OS accepted after application rollback.')
    print('PASS: real application rollback and prepared Utility OS compatibility rejection after downgrade.')

    # Interrupt after real dpkg installation, then damage the live updater and issuer key.
    # The stable boot dispatcher must run the retained modules and restore the issuer too.
    source.selected = envelope
    ready = download()
    install = system.install
    class Interrupted(BaseException): pass
    def interrupt(*args, **options):
        install(*args, **options)
        raise Interrupted()
    system.install = interrupt
    request, _ = store.begin({'action': 'apply', 'candidate': ready['id'], 'receipt': ready['receipt'],
        'nonce': uuid.uuid4().hex+uuid.uuid4().hex})
    try: worker.run(request['id'])
    except Interrupted: pass
    else: raise AssertionError('Interruption was not injected.')
    assert store.snapshot()['pending']
    Path('/usr/lib/cmprovision/update_worker.py').write_text('invalid replacement payload !\n')
    Path('/etc/cmprovision-updates/publisher.pub').write_text('invalid replacement issuer key\n')
    subprocess.run(['/usr/bin/python3', '-B', '-I', '/var/lib/cmprovision-updates/recover.py'], check=True)
    for unused in range(120):
        result = store.operation(request['id'])
        if result['state'] == 'recovery-required' or (result['state'] == 'rolled-back' and not store.snapshot()['pending']): break
        time.sleep(2)
    assert result['state'] == 'rolled-back', result
    assert not store.snapshot()['pending']
    # A terminal record precedes final pruning. Do not race the retained recovery worker.
    wait_worker_idle(lambda: store.lock('worker', blocking=False), UpdateError)
    assert system.package('cmprovision4') == original
    assert Path('/etc/cmprovision-updates/publisher.pub').read_bytes() == public.read_bytes()
    print('PASS: interrupted real install recovered through retained Python runner despite damaged live helper/key.')

    # Re-establish the compatible application and keep its rollback across OS changes.
    system.install = install
    source.selected = envelope
    ready = download()
    application_result = operation('apply', candidate=ready['id'], receipt=ready['receipt'])
    assert application_result['state'] == 'succeeded', application_result
    assert system.package('cmprovision4') == version
    source.selected = utility_envelope
    entry = operation('download', component='utility-os', tag=utility_tag)
    assert entry['state'] == 'ready', entry
    ready_uos = next(item for item in store.snapshot()['ready'] if item['release']['component'] == 'utility-os')
    entry = operation('apply', candidate=ready_uos['id'], receipt=ready_uos['receipt'])
    assert entry['state'] == 'succeeded', entry
    assert system.context()['utility_selector'] == selector
    utility_result = entry
    entry = operation('rollback', operation=utility_result['id'])
    assert entry['state'] == 'succeeded', entry
    assert system.context()['utility_selector'] == before
    entry = operation('activate', selector=selector)
    assert entry['state'] == 'succeeded', entry
    assert [item['id'] for item in store.snapshot()['recoveries']] == [entry['id'], application_result['id']]
    snapshot = Path(application_result['backup']['directory'])
    assert snapshot.is_dir() and Path(application_result['runner']['directory']).is_dir()
    stale = operation('rollback', operation=utility_result['id'])
    assert stale['state'] == 'failed', stale
    assert stale['message'] == 'The selected recovery snapshot is no longer retained.', stale
    assert system.package('cmprovision4') == version
    assert system.context()['utility_selector'] == selector
    assert not store.snapshot()['pending']
    restored = operation('rollback', operation=application_result['id'])
    assert restored['state'] == 'succeeded', restored
    assert system.package('cmprovision4') == original
    assert system.context()['utility_selector'] == before
    assert [item['id'] for item in store.snapshot()['recoveries']] == [restored['id'], entry['id']]
    assert entry['previous']['utility_os_version'] == new_bundle
    assert system.context()['utility_os_version'] == old_bundle
    refused = operation('rollback', operation=entry['id'])
    assert refused['state'] == 'failed' and 'bundled Utility OS' in refused['message'], refused
    assert 'services' not in refused and system.context()['utility_selector'] == before
    assert [item['id'] for item in store.snapshot()['recoveries']] == [restored['id'], entry['id']]
    assert not snapshot.exists() and not store.snapshot()['pending']
    system.http_health({})
    print('PASS: independent recovery points, real application rollback, retired and mismatched OS targets rejected.')


if __name__ == '__main__': run()
