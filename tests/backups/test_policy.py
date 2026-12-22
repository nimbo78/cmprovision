import importlib
import json
from pathlib import Path
import tempfile
import unittest

from support import ROOT
from update_manifest import UpdateError


class PolicyTest(unittest.TestCase):
    def test_rescue_configuration_is_in_the_encrypted_system_inventory(self):
        self.put('etc/default/cmprovision-rescue-wifi.json', b'{"password":"private-rescue-fixture"}')
        entries, _ = self.module.inventory(self.root, images=False, packages=False)
        self.assertIn('system/etc/default/cmprovision-rescue-wifi.json', {item.name for item in entries})

    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory()
        self.addCleanup(self.temporary.cleanup)
        self.root = Path(self.temporary.name)
        self.module = importlib.import_module('backup_policy')
        self.put('var/lib/cmprovision/.env', b'APP_KEY=fixture')
        self.put('var/lib/cmprovision/etc/dnsmasq.conf', b'fixture')
        self.put('etc/passwd', b'root:x:0:0:root:/root:/bin/bash\nadmin:x:1000:1000::/home/admin:/bin/bash\nservice:x:999:999::/var/lib/service:/usr/sbin/nologin\n')
        self.put('etc/shadow', b'root:!:1:0:99999:7:::\nadmin:$6$private-fixture-hash:1:0:99999:7:::\nservice:!:1:0:99999:7:::\n')
        self.put('etc/group', b'root:x:0:\nadmin:x:1000:\nsudo:x:27:admin\n')

    def put(self, name, data):
        path = self.root/name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_bytes(data)
        return path

    def test_managed_eap_tls_credentials_are_part_of_the_network_snapshot(self):
        directory = 'etc/NetworkManager/certs/cmprovision/profile-test/'
        profile = '[802-1x]\n'
        files = {'ca-cert': 'ca.pem', 'client-cert': 'client.pem', 'private-key': 'client.key'}
        for field, name in files.items():
            self.put(directory+name, b'fixture')
            profile += f'{field}=/{directory}{name}\n'
        self.put('etc/NetworkManager/system-connections/eap.nmconnection', profile.encode())
        entries, _ = self.module.inventory(self.root, images=False, packages=False)
        self.assertTrue({'system/'+directory+name for name in files.values()} <= {item.name for item in entries})
        (self.root/directory/'client.key').unlink()
        with self.assertRaisesRegex(UpdateError, 'missing'):
            self.module.inventory(self.root, images=False, packages=False)

    def test_payload_options_and_os_configuration_are_separate_from_runtime(self):
        self.put('var/lib/cmprovision/storage/app/firmware.bin', b'firmware')
        self.put('var/lib/cmprovision/storage/app/upload-tmp/temporary', b'omit')
        self.put('var/lib/cmprovision/public/uploads/image.img', b'image')
        self.put('var/lib/cmprovision/public/uploads/packages/check.deb', b'package')
        self.put('etc/NetworkManager/system-connections/wifi.nmconnection', b'[wifi-security]\npsk=private-fixture\n')
        self.put('home/admin/.ssh/authorized_keys', b'ssh-ed25519 fixture-key')
        entries, absent = self.module.inventory(self.root, images=False, packages=False)
        names = {item.name for item in entries}
        self.assertIn('application/storage/app/firmware.bin', names)
        self.assertIn('system/etc/NetworkManager/system-connections/wifi.nmconnection', names)
        self.assertNotIn('application/public/uploads/image.img', names)
        self.assertNotIn('application/public/uploads/packages/check.deb', names)
        self.assertFalse(any('upload-tmp' in name for name in names))
        accounts = json.loads(next(item.data for item in entries if item.name == 'system/accounts.json'))
        self.assertEqual(['root', 'admin'], [item['name'] for item in accounts])
        self.assertEqual('$6$private-fixture-hash', accounts[1]['password_hash'])
        self.assertIn('sudo', accounts[1]['groups'])
        self.assertEqual('ssh-ed25519 fixture-key', accounts[1]['authorized_keys'])
        entries, _ = self.module.inventory(self.root, images=True, packages=True)
        self.assertIn('application/public/uploads/image.img', {item.name for item in entries})
        self.assertIn('application/public/uploads/packages/check.deb', {item.name for item in entries})

    def test_required_missing_data_and_symlinked_application_members_fail(self):
        path = self.put('var/lib/cmprovision/storage/app/firmware.bin', b'fixture')
        path.unlink()
        path.symlink_to(self.root/'etc/shadow')
        with self.assertRaises(UpdateError): self.module.inventory(self.root)
        path.unlink()
        (self.root/'var/lib/cmprovision/.env').unlink()
        with self.assertRaises(UpdateError): self.module.inventory(self.root)

    def test_excluded_temporary_trees_are_not_traversed(self):
        directory = self.root/'var/lib/cmprovision/storage/app/upload-tmp'
        directory.mkdir(parents=True)
        (directory/'discarded-link').symlink_to(self.root/'etc/shadow')
        entries, _ = self.module.inventory(self.root)
        self.assertFalse(any('upload-tmp' in entry.name for entry in entries))

    def test_external_ssh_key_or_authorization_sources_cannot_be_silently_omitted(self):
        for text in (b'HostKey /opt/keys/host\n', b'AuthorizedKeysFile /opt/keys/%u\n', b'AuthorizedKeysCommand /opt/auth\n'):
            self.put('etc/ssh/sshd_config', text)
            with self.assertRaises(UpdateError): self.module.inventory(self.root)

    def test_trixie_locale_alias_captures_only_its_known_canonical_file(self):
        self.put('etc/locale.conf', b'LANG=en_GB.UTF-8\n')
        directory = self.root/'etc/default'; directory.mkdir()
        (directory/'locale').symlink_to('../locale.conf')
        entries, _ = self.module.inventory(self.root)
        item = next(item for item in entries if item.name == 'system/etc/default/locale')
        self.assertEqual('etc/locale.conf', item.source)
        (self.root/'etc/locale.conf').unlink()
        _, absent = self.module.inventory(self.root)
        self.assertIn('etc/default/locale', absent)
        (directory/'locale').unlink(); (directory/'locale').symlink_to('../shadow')
        with self.assertRaises(UpdateError): self.module.inventory(self.root)


if __name__ == '__main__': unittest.main()
