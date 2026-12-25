"""All system commands are mocked; tests must never reboot their host."""
import importlib.util
import fcntl
import json
import os
from pathlib import Path
import subprocess
import tempfile
import unittest
from unittest.mock import Mock, patch

ROOT = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location('station_power', ROOT / 'tools/station-power.py')
power = importlib.util.module_from_spec(spec)
spec.loader.exec_module(power)
BOOT = '11111111-1111-4111-8111-111111111111'


class PowerControlTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.root = Path(self.temp.name) / 'power'
        self.run = Mock(return_value=subprocess.CompletedProcess([], 0, '', ''))
        self.owner = patch.object(power, 'ROOT_UID', os.geteuid())
        self.owner.start()
        self.controller = power.Controller(self.root, self.run, clock=lambda: 100, boot=lambda: BOOT)

    def tearDown(self):
        self.owner.stop()
        self.temp.cleanup()

    def test_only_normal_reboot_and_poweroff_are_scheduled_with_fixed_delay(self):
        for action in ('reboot', 'poweroff'):
            with self.subTest(action=action):
                if self.root.exists(): (self.root / 'pending.json').unlink(missing_ok=True)
                result = self.controller.schedule(action)
                self.assertEqual(action, result['action'])
                self.assertEqual(5, result['delay'])
                args, kwargs = self.run.call_args
                self.assertEqual(['/usr/bin/systemd-run', '--quiet', '--collect', '--unit=cmprovision-station-power',
                    '--on-active=5s', '--timer-property=AccuracySec=1s', '--', '/usr/bin/systemctl', action], args[0])
                self.assertNotIn('--force', args[0])
                self.assertEqual(5, kwargs['timeout'])
                self.assertEqual(result, json.loads((self.root / 'pending.json').read_text()))
                self.assertEqual(0o644, (self.root / 'pending.json').stat().st_mode & 0o777)

    def test_only_private_panel_boot_can_request_the_fixed_firmware_argument(self):
        with self.assertRaises(power.PowerError):
            self.controller.schedule('poweroff', tryboot=True)
        self.controller.schedule('reboot', tryboot=True)
        self.assertEqual(self.run.call_args.args[0][-4:],
                         ['/usr/bin/python3', '-I', str(ROOT / 'tools/station-power.py'), '--panel-tryboot'])
        self.assertTrue(self.controller.pending()['confirmed'])

    def test_tryboot_refuses_a_package_manager_lock_held_by_another_process(self):
        lock = Path(self.temp.name) / 'dpkg-lock'
        lock.touch()
        with power.package_locks((lock,)):
            child = subprocess.run(['/usr/bin/python3', '-c',
                'import fcntl,sys; f=open(sys.argv[1],"r+"); fcntl.lockf(f,fcntl.LOCK_EX|fcntl.LOCK_NB)', str(lock)],
                capture_output=True)
            self.assertNotEqual(child.returncode, 0)
        with lock.open('r+') as stream:
            fcntl.lockf(stream, fcntl.LOCK_EX | fcntl.LOCK_NB)

    def test_late_dpkg_lock_reports_a_definite_deferral_before_calling_systemctl(self):
        coordinator = Mock()
        with (patch.object(power.os, 'geteuid', return_value=0),
              patch.object(power.sys, 'argv', ['station-power.py', '--panel-tryboot']),
              patch.object(power.sys, 'path', list(power.sys.path)),
              patch.dict(power.sys.modules, {'display_auto': coordinator}),
              patch.object(power, 'Controller') as controller,
              patch.object(power, 'package_locks', side_effect=BlockingIOError()),
              patch.object(power.subprocess, 'run') as run):
            controller.return_value.pending.return_value = {'action': 'reboot', 'confirmed': True, 'boot_id': BOOT}
            self.assertEqual(power.main(), 0)
            coordinator.defer_handoff.assert_called_once_with(Path('/var/lib/cmprovision-display-auto/boot.json'), BOOT)
            run.assert_not_called()

    def test_bad_actions_never_spawn_a_process(self):
        for action in ('halt', 'reboot; id', '--force', None, True, ['reboot']):
            with self.subTest(action=action), self.assertRaises(power.PowerError):
                self.controller.schedule(action)
        self.run.assert_not_called()

    def test_duplicate_requests_do_not_schedule_twice(self):
        self.controller.schedule('reboot')
        with self.assertRaises(power.PowerError): self.controller.schedule('poweroff')
        self.assertEqual(1, self.run.call_count)

    def test_scheduler_failure_or_timeout_keeps_an_uncertain_pending_marker(self):
        for failure in (subprocess.CompletedProcess([], 1, '', 'error'), subprocess.TimeoutExpired([], 5)):
            if self.root.exists(): (self.root / 'pending.json').unlink(missing_ok=True)
            self.run.reset_mock()
            self.run.side_effect = failure if isinstance(failure, Exception) else None
            self.run.return_value = failure
            with self.assertRaises(power.PowerError): self.controller.schedule('poweroff')
            self.assertFalse(json.loads((self.root / 'pending.json').read_text())['confirmed'])

    def test_symlink_or_group_writable_runtime_is_refused(self):
        self.root.mkdir(mode=0o755)
        self.root.chmod(0o777)
        with self.assertRaises(power.PowerError): self.controller.schedule('reboot')
        self.root.chmod(0o755)
        (self.root / 'control.lock').symlink_to('/dev/null')
        with self.assertRaises((power.PowerError, OSError)): self.controller.schedule('reboot')
        self.run.assert_not_called()

    def test_runtime_is_readable_by_the_web_gate_even_with_restrictive_umask(self):
        previous = os.umask(0o077)
        try: self.controller.schedule('reboot')
        finally: os.umask(previous)
        self.assertEqual(0o755, self.root.stat().st_mode & 0o777)

    def test_existing_private_or_wrong_owner_runtime_is_refused(self):
        self.root.mkdir(mode=0o700)
        with self.assertRaises(power.PowerError): self.controller.schedule('reboot')
        self.root.chmod(0o755)
        with patch.object(power, 'ROOT_UID', os.geteuid() + 1), self.assertRaises(power.PowerError):
            self.controller.schedule('reboot')
        self.run.assert_not_called()

    def test_pending_file_symlink_is_never_followed(self):
        self.root.mkdir(mode=0o755)
        target = Path(self.temp.name) / 'untouched'
        target.write_text('keep')
        (self.root / 'pending.json').symlink_to(target)
        with self.assertRaises(power.PowerError): self.controller.schedule('reboot')
        self.assertEqual('keep', target.read_text())
        self.run.assert_not_called()

    def test_old_boot_and_expired_pending_do_not_block_new_requests(self):
        self.controller.schedule('reboot')
        data = json.loads((self.root / 'pending.json').read_text())
        for change in ({'boot_id': '22222222-2222-4222-8222-222222222222'}, {'scheduled_at': -21}):
            (self.root / 'pending.json').write_text(json.dumps(dict(data, **change)))
            self.assertIsNone(self.controller.pending())

    def test_panel_request_uses_fixed_www_data_transient_service_and_json_stdin(self):
        self.run.return_value = subprocess.CompletedProcess([], 0, '{"ok":true,"result":{"stage":"confirm"}}', '')
        request = {'operation': 'prepare', 'action': 'reboot'}
        result = power.panel(request, self.run)
        self.assertTrue(result['ok'])
        command = self.run.call_args.args[0]
        self.assertEqual('/usr/bin/systemd-run', command[0])
        self.assertIn('--uid=www-data', command)
        self.assertEqual(['/usr/bin/php', '/var/lib/cmprovision/artisan', 'station:power', '--json'], command[-4:])
        self.assertEqual(request, json.loads(self.run.call_args.kwargs['input']))
        self.assertNotIn('reboot', command)

    def test_invalid_panel_payloads_never_start_a_service(self):
        for request in ({'operation': 'shell', 'command': 'id'}, {'operation': 'prepare', 'action': 'reboot;id'},
                        {'operation': 'confirm', 'token': '../x', 'interrupt': True},
                        {'operation': 'confirm', 'token': 'a'*64, 'interrupt': 'yes'}, {'operation': 'status', 'path': '/tmp/x'}):
            with self.subTest(request=request), self.assertRaises(power.PowerError): power.panel(request, self.run)
        self.run.assert_not_called()

    def test_appearance_requests_use_the_same_fixed_unprivileged_app_bridge(self):
        self.run.return_value = subprocess.CompletedProcess([], 0, '{"ok":true,"result":{"stage":"appearance","mode":"auto","observed_at":100}}', '')
        for request in ({'operation': 'appearance'}, {'operation': 'set-appearance', 'mode': 'auto'}):
            with self.subTest(request=request):
                self.assertTrue(power.panel(request, self.run)['ok'])
                command = self.run.call_args.args[0]
                self.assertIn('--uid=www-data', command)
                self.assertEqual(['station:power', '--json'], command[-2:])
                self.assertEqual(request, json.loads(self.run.call_args.kwargs['input']))
                self.assertNotIn('auto', command)

    def test_malformed_appearance_payloads_never_start_a_service(self):
        requests = [{'operation': 'set-appearance', 'mode': value} for value in ('', 'blue', 'light;id', None, True, [], {})]
        requests += [{'operation': 'appearance', 'mode': 'dark'}, {'operation': 'set-appearance'},
                     {'operation': 'set-appearance', 'mode': 'light', 'action': 'poweroff'}]
        for request in requests:
            with self.subTest(request=request), self.assertRaises(power.PowerError):
                power.panel(request, self.run)
        self.run.assert_not_called()

    def test_screen_timeout_uses_only_the_fixed_unprivileged_panel_protocol(self):
        self.run.return_value = subprocess.CompletedProcess([], 0, '{"ok":true}', '')
        for payload in ({'operation': 'screen-timeout'}, {'operation': 'set-screen-timeout', 'seconds': 0}):
            self.assertTrue(power.panel(payload, self.run)['ok'])
            self.assertIn('--uid=www-data', self.run.call_args.args[0])
            self.assertEqual(payload, json.loads(self.run.call_args.kwargs['input']))
        self.run.reset_mock()
        for value in (True, -1, 3601, '60', [], None):
            with self.assertRaises(power.PowerError):
                power.panel({'operation': 'set-screen-timeout', 'seconds': value}, self.run)
        with self.assertRaises(power.PowerError):
            power.panel({'operation': 'screen-timeout', 'action': 'poweroff'}, self.run)
        self.run.assert_not_called()


    def test_panel_labels_only_accept_a_run_and_kind_or_an_opaque_ticket(self):
        self.run.return_value = subprocess.CompletedProcess([], 0, '{"ok":true}', '')
        token = 'b'*64
        preview = dict(operation='label-preview', ref='42:'+token, kind='case')
        submit = dict(operation='label-print', token=token)
        for request in [preview, dict(preview, kind='box'), dict(preview, kind='fault'),
                        submit, dict(submit, operation='label-status')]:
            self.assertTrue(power.panel(request, self.run)['ok'])
            self.assertEqual(json.loads(self.run.call_args.kwargs['input']), request)
        self.run.reset_mock()
        for request in [dict(preview, ref=1), dict(preview, kind='test'), dict(preview, ref='0:'+token),
                        dict(preview, address='other'), dict(submit, id=1), dict(submit, token='bad'),
                        dict(submit, kind='box'), dict(operation='label-status', id=1)]:
            with self.assertRaises(power.PowerError):
                power.panel(request, self.run)
        self.run.assert_not_called()

    def test_usb_requests_are_bounded_and_do_not_accept_paths_or_project_ids(self):
        self.run.return_value = subprocess.CompletedProcess([], 0, '{"ok":true}', '')
        ticket = 'a' * 64
        apply = dict(operation='usb-apply', action='batch', token=ticket)
        for request in [dict(operation='usb-menu'), dict(operation='usb-cancel', token=ticket),
                        apply, dict(apply, action='prep'), dict(apply, action='stop')]:
            self.assertTrue(power.panel(request, self.run)['ok'])
            self.assertIn('--uid=www-data', self.run.call_args.args[0])
            self.assertEqual(request, json.loads(self.run.call_args.kwargs['input']))
        self.run.reset_mock()
        for request in (dict(apply, project_id=1), dict(apply, action='reboot'), dict(apply, token='../path'),
                        dict(operation='usb-cancel'), dict(operation='usb-menu', action='prep')):
            with self.assertRaises(power.PowerError):
                power.panel(request, self.run)
        self.run.assert_not_called()


if __name__ == '__main__': unittest.main()
