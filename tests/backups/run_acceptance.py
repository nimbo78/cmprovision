#!/usr/bin/env python3
"""Real account/SSH/NM/SQLite/package recovery proof, only inside an isolated Debian station."""
import hashlib
import json
import os
import re
import shutil
from pathlib import Path
import subprocess
import sys
import tempfile
import time
import uuid

sys.path.insert(0, '/usr/lib/cmprovision')
from backup_archive import inspect_archive
from backup_restore import Restorer
from backup_restore_system import LinuxRestoreSystem
from backup_store import BackupStore
from backup_worker import Worker


def command(*args, **options): return subprocess.check_output(args, text=True, **options).strip()


def check_clean_station_restore(store, system, archive, password, vlan_uuid):
    command('nmcli', 'connection', 'delete', 'uuid', vlan_uuid)
    def link_present():
        return subprocess.run(['ip', 'link', 'show', 'dev', 'cv9c32a815'], capture_output=True).returncode == 0

    for _ in range(20):
        if not link_present(): break
        time.sleep(.25)
    else:
        raise AssertionError('The clean destination still has the virtual device')
    restorer = Restorer(store, system)
    options = dict(mode='same-station', groups=['network'])
    preview = restorer.run(archive, password, **options)
    assert preview['install'] == [] and not preview['requires_snapshot_software_opt_in']
    assert not link_present(), 'Preview changed the network'
    restored = restorer.run(archive, password, apply=True, **options)
    assert restored['install'] == []
    for _ in range(40):
        records = json.loads(command('ip', '-j', '-4', 'address', 'show'))
        if any(r['ifname'] == 'cv9c32a815' and any(a['local'] == '198.18.15.2' for a in r['addr_info']) for r in records):
            break
        time.sleep(.5)
    else:
        raise AssertionError('NetworkManager did not automatically activate the restored VLAN')
    link, = json.loads(command('ip', '-d', '-j', 'link', 'show', 'dev', 'cv9c32a815'))
    assert link['link'] == 'restore-trunk' and link['linkinfo']['info_data']['id'] == 15
    assert command('nmcli', '-g', 'connection.uuid', 'connection', 'show', 'backup-vlan15') == vlan_uuid
    assert system.package_files_verified('cmprovision4')
    print('PASS: clean same-station preview and apply reused installed packages; NetworkManager recreated VLAN 15 with its address.')


def run():
    if (os.geteuid() != 0 or Path('/etc/hostname').read_text().strip() != 'cmprovision-backups-bench'
            or not Path('/fixture/backup-acceptance-only').is_file() or not Path('/run/systemd/container').is_file()):
        raise RuntimeError('Refusing to run outside the dedicated disposable backup container.')
    command('systemctl', 'start', 'nginx', 'php8.4-fpm', 'cmprovision-network-init', 'NetworkManager')
    for name in ('cmprovision-dnsmasq', 'cmprovision-rpiboot'):
        assert subprocess.run(['systemctl', 'is-enabled', name], capture_output=True, text=True).stdout.strip() == 'masked'
    fixture = Path(tempfile.mkdtemp(prefix='backup-run-', dir='/fixture'))
    if subprocess.run(['ip', 'link', 'show', 'bench0'], capture_output=True).returncode:
        command('ip', 'link', 'add', 'bench0', 'type', 'dummy')
    command('ip', 'link', 'set', 'bench0', 'address', '02:00:00:00:01:01')
    if subprocess.run(['getent', 'passwd', 'backupoperator'], capture_output=True).returncode:
        command('groupadd', '--gid', '1901', 'backupoperator')
        command('useradd', '--uid', '1901', '--gid', '1901', '--groups', 'sudo', '--create-home', '--shell', '/bin/bash', 'backupoperator')
    assert command('id', '-u', 'backupoperator') == '1901'
    password_hash = command('openssl', 'passwd', '-6', '-stdin', input='disposable fixture password\n')
    subprocess.run(['chpasswd', '-e'], input='backupoperator:'+password_hash+'\n', text=True, check=True)
    key = fixture/'key'; command('ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-f', str(key))
    ssh = Path('/home/backupoperator/.ssh'); ssh.mkdir(mode=0o700, exist_ok=True); os.chown(ssh, 1901, 1901)
    authorized = ssh/'authorized_keys'; authorized.write_bytes(key.with_suffix('.pub').read_bytes()); authorized.chmod(0o600); os.chown(authorized, 1901, 1901)
    profile = Path('/etc/NetworkManager/system-connections/backup-fixture.nmconnection')
    profile.write_text('[connection]\nid=backup-fixture\nuuid=7162dccc-d186-486c-a354-9b96768e3a30\ntype=ethernet\ninterface-name=bench0\nautoconnect=false\n[ethernet]\nmac-address=02:00:00:00:01:01\n[ipv4]\nmethod=disabled\n[ipv6]\nmethod=disabled\n'); profile.chmod(0o600)
    command('nmcli', 'connection', 'reload')
    command('nmcli', 'connection', 'add', 'type', 'dummy', 'ifname', 'restore-trunk', 'con-name', 'restore-trunk',
            'ipv4.method', 'manual', 'ipv4.addresses', '198.18.90.1/30', 'ipv4.never-default', 'yes', 'ipv6.method', 'disabled')
    command('nmcli', '--wait', '15', 'connection', 'up', 'restore-trunk')
    command('nmcli', 'connection', 'add', 'type', 'vlan', 'con-name', 'backup-vlan15', 'ifname', 'cv9c32a815',
            'dev', 'restore-trunk', 'id', '15', 'ipv4.method', 'manual', 'ipv4.addresses', '198.18.15.2/24',
            'ipv4.never-default', 'yes', 'ipv6.method', 'disabled')
    command('nmcli', '--wait', '15', 'connection', 'up', 'backup-vlan15')
    vlan_uuid = command('nmcli', '-g', 'connection.uuid', 'connection', 'show', 'backup-vlan15')
    for conffile in ('/etc/nginx/sites-available/cmprovision', '/var/lib/cmprovision/etc/dnsmasq.conf'):
        with Path(conffile).open('a') as config: config.write('\n# disposable station settings\n')
    root_hash = hashlib.sha256(next(line for line in Path('/etc/shadow').read_text().splitlines() if line.startswith('root:')).encode()).hexdigest()
    broker = subprocess.run(['runuser', '-u', 'www-data', '--', 'sudo', '-n', '/usr/lib/cmprovision/station-backups'], input='{"action":"status"}', text=True, capture_output=True, check=True)
    assert json.loads(broker.stdout)['result']['schema'] == 1
    assert subprocess.run(['runuser', '-u', 'www-data', '--', 'sudo', '-n', '/usr/lib/cmprovision/station-backups', '--recover'], capture_output=True).returncode != 0
    store = BackupStore(); system = LinuxRestoreSystem(store)
    store.configure_password('disposable full archive master password')
    original_id = store.configuration()['station_id']
    display = Path('/etc/default/cmprovision-fpms.json')
    display.write_text('{"enabled":true,"open_on_start":true}\n'); display.chmod(0o644)
    job, _ = store.begin(uuid.uuid4().hex*2, 'download', {'images': False, 'packages': False})
    Worker(store, system).run(job['id'])
    result = store.operation(job['id'])
    assert result['state'] == 'ready', result['message']
    # Another successful restore may retire the broker's temporary download.
    archive = fixture/'source.cmpbackup'
    shutil.copy(store.download_file(job['id']), archive)
    with inspect_archive(archive, 'disposable full archive master password', store.private) as verified:
        assert 'system/accounts.json' in {item['name'] for item in verified.manifest['members']}
        assert all(item['provenance'] in ('local-snapshot', 'signed-release') for item in verified.manifest['software'])
        captured = {}
        for item in verified.manifest['software']:
            if not item.get('package'): continue
            path = fixture/('captured-'+item['package']+'.deb')
            with path.open('xb') as output: verified.copy(item['archive'], output)
            captured[item['package']] = path
    check_clean_station_restore(store, system, archive, 'disposable full archive master password', vlan_uuid)
    # Keep the two station packages aligned, including in the mandatory pre-restore copy.
    candidate_version = system.platform.package('cmprovision4')+'+backupacceptance1'
    candidates = []
    for name, path in captured.items():
        candidate = fixture/('candidate-'+name); command('dpkg-deb', '-R', str(path), str(candidate))
        control = candidate/'DEBIAN/control'
        control.write_text(re.sub(r'^Version: .+$', 'Version: '+candidate_version, control.read_text(), flags=re.M))
        candidate_deb = fixture/('candidate-'+name+'.deb')
        command('dpkg-deb', '-Zgzip', '-z1', '--threads-max=1', '--build', str(candidate), str(candidate_deb))
        candidates.append(str(candidate_deb))
    subprocess.run(['dpkg', '--force-confold', '-i', *candidates],
        env=dict(os.environ, CMPROVISION_NO_SNAPSHOT='1', DEBIAN_FRONTEND='noninteractive'), check=True,
        stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    stale = Path('/var/lib/cmprovision/storage/app/after-backup-'+uuid.uuid4().hex); stale.write_text('must disappear'); os.chown(stale, 33, 33)
    command('ip', 'link', 'set', 'bench0', 'address', '02:00:00:00:01:02')
    command('usermod', '--lock', 'backupoperator'); authorized.write_text('')
    from acceptance_management_https import add_destination_acl
    destination_site = add_destination_acl()
    plan = Restorer(store, system).run(archive, 'disposable full archive master password', apply=True,
        groups=['network', 'display', 'web'], selected_accounts=['backupoperator'],
        interfaces={name: name for name in ('bench0', 'restore-trunk', 'cv9c32a815')}, allow_snapshot=True)
    assert plan['preserved'] == ['ssh', 'host', 'role']
    assert 'etc/nginx/sites-available/cmprovision' not in plan['system_files']
    assert Path('/etc/nginx/sites-available/cmprovision').read_bytes() == destination_site
    assert not stale.exists()
    assert authorized.read_bytes() == key.with_suffix('.pub').read_bytes()
    assert next(line.split(':')[1] for line in Path('/etc/shadow').read_text().splitlines() if line.startswith('backupoperator:')) == password_hash
    assert hashlib.sha256(next(line for line in Path('/etc/shadow').read_text().splitlines() if line.startswith('root:')).encode()).hexdigest() == root_hash
    assert command('nmcli', '--escape', 'no', '-g', '802-3-ethernet.mac-address', 'connection', 'show', 'backup-fixture').lower() == '02:00:00:00:01:02'
    assert store.configuration()['station_id'] != original_id and store.configuration()['master_password'] is None
    assert store.configuration()['schedule']['enabled'] is False and store.configuration()['pending'] is None
    assert command('runuser', '-u', 'www-data', '--', 'sqlite3', '/var/lib/cmprovision/database/database.sqlite', 'PRAGMA quick_check;') == 'ok'
    assert command('sshd', '-t') == ''
    assert json.loads(command('runuser', '-u', 'www-data', '--', 'cat', str(display))) == {'enabled': True, 'open_on_start': True}
    for name in ('cmprovision-dnsmasq', 'cmprovision-rpiboot'):
        assert subprocess.run(['systemctl', 'is-enabled', name], capture_output=True, text=True).stdout.strip() == 'masked'
    assert system.platform.package('cmprovision4') != candidate_version
    print('PASS: real full backup/restore, archived package downgrade/install, account hash/key, emergency root, NM MAC mapping, SQLite/www-data, disabled schedule/new UUID and masked station role.')


if __name__ == '__main__': run()
