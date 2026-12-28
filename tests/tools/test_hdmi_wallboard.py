import importlib.util
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
from types import SimpleNamespace
import unittest
from unittest.mock import Mock, patch

TOOLS = Path(__file__).resolve().parents[2] / 'tools'
sys.path.insert(0, str(TOOLS))
spec = importlib.util.spec_from_file_location('wallboard', TOOLS / 'hdmi-wallboard.py')
w = importlib.util.module_from_spec(spec)
spec.loader.exec_module(w)


class FirstAdminCardTest(unittest.TestCase):
    @patch.object(w, 'setup_url', return_value='https://wlanpi.local:8443/setup')
    def test_private_setup_only_overrides_off_on_a_connected_monitor(self, _url):
        self.assertTrue(w.wanted({'mode': 'off'}, True, first_setup=True))
        self.assertFalse(w.wanted({'mode': 'off'}, False, first_setup=True))
        self.assertFalse(w.wanted({'mode': 'off'}, True, first_setup=False))
        for cols, rows in [(80, 24), (137, 38), (240, 60)]:
            canvas = w.first_admin_frame({'code': 'ABCDEFGHIJKLMNOP', 'host': 'wlanpi.local'}, cols, rows)
            self.assertIn('ABCD EFGH IJKL MNOP', canvas.plain())
            self.assertIn('https://wlanpi.local:8443/setup', canvas.plain())


def device(serial='1000000000000001', state='run', phase='write'):
    return dict(serial=serial, name='wlanpi-demo', port='sw01 Gi0/1', phase=phase, state=state, percent=63,
                speed=25 * 1048576, eta=60, cycle=200, detail='Writing image', diagnostics=None, steps=['preinstall', 'write'])


def snapshot():
    return dict(version=1, generated_at=1000, host='wlanpi-da2', project='Test project', clock='12:00 UTC',
                modules=[device()], switches=[], counts=dict(done=0, running=1, failed=0, stale=0))


class DiagnosticResultTest(unittest.TestCase):
    def test_text_fallback_uses_the_cause_on_the_card_table_and_footer(self):
        data = snapshot()
        module = data['modules'][0]
        module.update(state='fail', phase='failed', cause='EEPROM: no SPI chip',
                      detail='Error during preinstall. Return code 1.', percent=None, speed=None, eta=None)
        self.assertEqual(w.table_rows([module], [])[0][2], module['cause'])
        for view in ('desk', 'engineer', 'flow'):
            screen = w.frame(data, 160, 40, view=view, now=1001).plain()
            self.assertIn(module['cause'], screen)
            self.assertNotIn('Error during preinstall', screen)

    def test_text_fallback_reports_only_confirmed_boot_and_keeps_module_advice(self):
        data = snapshot()
        module = data['modules'][0]

        def frame():
            return w.frame(data, 160, 40, view='engineer', now=1001).plain()

        module.update(phase='firstboot', steps=['write', 'verify', 'firstboot'])
        self.assertIn('Wait for the configured checks', frame())
        module.update(phase='done', state='ok', detail=None, os_state='running', percent=100)
        self.assertIn('RESULT: The OS reported a successful first boot.', frame())
        self.assertNotIn('Wait for', frame())
        module.update(os_state=None)
        self.assertIn('RESULT: Provisioning complete.', frame())
        module.update(os_state='running', steps=['write', 'verify'])
        self.assertIn('RESULT: Provisioning complete.', frame())
        module.update(advice='Check the power supply.', diagnostics=dict(
            source='test', received_at=1000, title='Warning', facts={}, issues=[dict(evidence='Low power')]))
        self.assertIn('NEXT: Check the power supply.', frame())
        self.assertNotIn('RESULT:', frame())


class UsbPrepHeaderTest(unittest.TestCase):
    def test_a_waiting_usb_board_does_not_prompt_the_operator_to_plug_in_ethernet(self):
        data = dict(generated_at=100, usb_prep_batch_active=True,
                    usb_pending=[dict(port='1-2.3', stage='stalled')])
        for width in (80, 160):
            output = w.frame(data, width, 35, now=101, view='desk').plain()
            self.assertIn('USB 1-2.3', output)
            self.assertIn('USB transmission stalled', output)
            self.assertNotIn('No modules currently', output)
            self.assertNotIn('Plug Ethernet', output)

    def test_batch_and_timer_have_distinct_badges_on_both_console_widths(self):
        for width in (80, 160):
            with self.subTest(width=width):
                data = dict(generated_at=100, usb_prep_until=0, usb_prep_batch_active=True)
                self.assertIn('[USB->ETH]', w.frame(data, width, 35, now=101).plain())
                data.update(usb_prep_batch_active=False, usb_prep_until=102)
                self.assertIn('[USB Prep]', w.frame(data, width, 35, now=101).plain())
                self.assertNotIn('[USB', w.frame(data, width, 35, now=102).plain())


class RescueWifiTest(unittest.TestCase):
    def test_automatic_qr_uses_activation_deadline_without_extending_on_poll(self):
        status = dict(schema=1, active=True, state='active', ssid='Lab rescue', started_at=100, checked_at=1000)
        calls = []
        with tempfile.TemporaryDirectory() as folder:
            path = Path(folder)/'auto.json'
            def publish(status):
                calls.append(status['started_at'])
                path.write_text('demo')
            with patch.object(w, 'root_json', return_value=status), patch.object(w, 'publish_rescue_qr', side_effect=publish):
                qr = w.AutomaticRescueQr(path)
                qr.poll(True, now=101, wallclock=1001)
                qr.poll(True, now=130, wallclock=1001)
                self.assertEqual(calls, [100])
                qr.poll(True, now=160, wallclock=1001)
                self.assertFalse(path.exists())
                qr.poll(True, now=200, wallclock=1001)
                self.assertEqual(calls, [100])
                status['started_at'] = 210
                qr.poll(True, now=211, wallclock=1001)
                self.assertEqual(calls, [100, 210])

    def test_no_automatic_qr_for_disabled_hdmi_inactive_or_stale_ap(self):
        good = dict(schema=1, active=True, state='active', ssid='Lab', started_at=100, checked_at=1000)
        for enabled, change, now in ((False, {}, 101), (True, dict(active=False), 101),
                                    (True, dict(checked_at=800), 101), (True, dict(started_at=None), 101),
                                    (True, {}, 99), (True, dict(started_at=10**500), 101),
                                    (True, dict(checked_at=float('nan')), 101)):
            with self.subTest(enabled=enabled, change=change), tempfile.TemporaryDirectory() as folder:
                with patch.object(w, 'root_json', return_value=dict(good, **change)), patch.object(w, 'publish_rescue_qr') as publish:
                    w.AutomaticRescueQr(Path(folder)/'auto.json').poll(enabled, now=now, wallclock=1001)
                    publish.assert_not_called()

    def test_automatic_qr_retries_and_reconnects_with_original_activation_time(self):
        status = dict(schema=1, active=True, state='active', ssid='Lab', started_at=100, checked_at=1000)
        with tempfile.TemporaryDirectory() as folder:
            path = Path(folder)/'auto.json'
            calls = []
            def publish(value):
                calls.append(value['started_at'])
                if len(calls) == 1: raise ValueError('temporary helper failure')
                path.write_text('demo')
            with patch.object(w, 'root_json', return_value=status), patch.object(w, 'publish_rescue_qr', side_effect=publish):
                qr = w.AutomaticRescueQr(path)
                qr.poll(True, now=101, wallclock=1001)
                qr.poll(True, now=102, wallclock=1001)
                self.assertEqual(calls, [100])
                qr.poll(True, now=111, wallclock=1001)
                self.assertTrue(path.exists())
                qr.poll(False, now=120, wallclock=1001)
                self.assertFalse(path.exists())
                qr.poll(True, now=130, wallclock=1001)
                self.assertTrue(path.exists())
                self.assertEqual(calls, [100, 100, 100])
                qr.poll(True, now=160, wallclock=1001)
                self.assertFalse(path.exists())

    def test_manual_fpms_close_suppresses_auto_card_for_this_activation_only(self):
        status = dict(schema=1, active=True, state='active', ssid='Lab', started_at=100, checked_at=1000)
        marker = dict(closed_at=120)
        def read(path): return marker if path == w.RESCUE_CLOSED else status
        with tempfile.TemporaryDirectory() as folder, patch.object(w, 'root_json', side_effect=read), \
                patch.object(w, 'publish_rescue_qr') as publish:
            qr = w.AutomaticRescueQr(Path(folder)/'auto.json')
            qr.poll(True, now=121, wallclock=1001)
            publish.assert_not_called()
            status['started_at'] = 130
            qr.poll(True, now=131, wallclock=1001)
            publish.assert_called_once()

    def test_auto_publisher_uses_running_credentials_and_original_expiry(self):
        with patch.object(w.subprocess, 'run', return_value=SimpleNamespace(returncode=0, stdout=json.dumps(dict(
                ssid='STAGED', password='staged-secret', active=dict(ssid='Lab;:test', password='real;secret:123'))))), \
                patch.object(w, 'atomic_json') as write:
            w.publish_rescue_qr(dict(ssid='Lab;:test', started_at=100))
            args, options = write.call_args
            value = args[1]
            self.assertEqual(value['created_at'], 100)
            self.assertEqual(value['expires_at'], 160)
            self.assertEqual(value['password'], 'real;secret:123')
            self.assertTrue(options['private'])
            self.assertNotIn('staged-secret', json.dumps(value))
            self.assertLessEqual(len(value['matrix']), 64)

    def test_temporary_access_card_keeps_qr_quiet_zone_and_hides_after_expiry(self):
        value = dict(version=1, created_at=100, expires_at=160, ssid='Lab rescue', password='example-pass-123',
                     matrix=[[False]*37 for _ in range(37)])
        with tempfile.TemporaryDirectory() as folder:
            path = Path(folder)/'qr.json'
            path.write_text(json.dumps(value))
            path.chmod(0o640)
            real_fstat = os.fstat
            def root_stat(fd):
                value = real_fstat(fd)
                return SimpleNamespace(st_mode=value.st_mode, st_uid=0, st_nlink=value.st_nlink, st_size=value.st_size)
            with patch.object(w.os, 'fstat', side_effect=root_stat):
                self.assertIsNotNone(w.rescue_access(path, now=120))
            self.assertIsNone(w.rescue_access(path, now=160))
            self.assertIsNone(w.rescue_access(path, now=99))
            for cols, rows in ((100, 35), (160, 45), (240, 60)):
                canvas = w.access_frame(value, cols, rows, now=120)
                self.assertIn('Lab rescue', canvas.plain())
                self.assertIn('example-pass-123', canvas.plain())
                self.assertIn('40s', canvas.plain())
                qr = [(x, y) for y, row in enumerate(canvas.cells) for x, (_, ink) in enumerate(row) if ink.startswith('qr')]
                self.assertEqual(len(qr), 37*19)
            path.chmod(0o644)
            self.assertIsNone(w.rescue_access(path, now=120))

    def test_qr_console_cells_reconstruct_the_exact_original_modules(self):
        matrix = [[(x + y) % 3 == 0 for x in range(37)] for y in range(37)]
        value = dict(matrix=matrix, ssid='Lab', password='example-pass-123', expires_at=160)
        canvas = w.access_frame(value, 100, 35, now=120)
        packed = [[(char, ink) for char, ink in row if ink.startswith('qr')] for row in canvas.cells]
        packed = [row for row in packed if row]
        restored = []
        for row in packed:
            restored.append([ink in ('qr11', 'qr10') for char, ink in row])
            restored.append([ink in ('qr11', 'qr01') for char, ink in row])
        self.assertEqual(restored[:len(matrix)], matrix)

    def test_access_reader_rejects_links_oversize_and_invalid_matrix(self):
        with tempfile.TemporaryDirectory() as folder:
            path = Path(folder)/'qr.json'
            target = Path(folder)/'target.json'
            target.write_text('{}')
            path.symlink_to(target)
            self.assertIsNone(w.rescue_access(path, now=120))
            path.unlink()
            path.write_text('x'*32769)
            path.chmod(0o640)
            self.assertIsNone(w.rescue_access(path, now=120))
            path.write_text(json.dumps(dict(version=1, created_at=100, expires_at=160,
                                          ssid='Lab', password='secret-123456', matrix=[[1]])))
            self.assertIsNone(w.rescue_access(path, now=120))

    def test_active_ap_shows_its_ssid_ip_and_clients_in_every_view(self):
        data = snapshot()
        data['rescue_wifi'] = dict(enabled=True, active=True, state='active', ssid='cmprovision-rescue',
                                   address='192.168.240.1', clients=2)
        for width, height in ((100, 35), (160, 45), (240, 68)):
            for view in ('desk', 'flow', 'engineer'):
                with self.subTest(width=width, view=view):
                    frame = w.frame(data, width, height, view=view, now=1001).plain()
                    self.assertIn('AP ACTIVE', frame)
                    self.assertIn('cmprovision-rescue', frame)
                    self.assertIn('192.168.240.1', frame)
                    self.assertIn('2 clients', frame)

    def test_waiting_ap_shows_ten_minute_countdown_and_disabled_ap_adds_no_banner(self):
        data = snapshot()
        self.assertNotIn('RESCUE AP', w.frame(data, 160, 45, now=1001).plain())
        data['rescue_wifi'] = dict(enabled=True, active=False, state='waiting', remaining=600)
        self.assertIn('AP WAITING / 10:00', w.frame(data, 160, 45, now=1001).plain())


class StationLinksTest(unittest.TestCase):
    def data(self):
        data = snapshot()
        data['station'] = dict(uplink=dict(state='wifi', device='wlan1', ssid='Lab 78', signal=-53,
                                         address='192.0.2.4', rate=52), links=[
            dict(name='eth0', kind='ethernet', role='stand', up=True, speed=1000, address='172.20.0.1'),
            dict(name='eth1', kind='ethernet', role='other', up=True, speed=100, address='198.51.100.7'),
            dict(name='wlan1', kind='wifi', role='uplink', up=True, ssid='Lab 78', signal=-53, address='192.0.2.4')])
        return data

    def test_connections_are_visible_in_every_full_hd_and_ultrawide_view(self):
        for cols, rows in ((137, 38), (172, 40)):
            for view in ('desk', 'flow', 'engineer'):
                text = w.frame(self.data(), cols, rows, view=view, now=1001).plain()
                for expected in ('UPLINK wlan1', 'Lab 78', '-53 dBm', '192.0.2.4', 'STAND eth0',
                                 '1 Gb/s', '172.20.0.1', 'LINK eth1', '100 Mb/s', '198.51.100.7'):
                    self.assertIn(expected, text, (cols, rows, view))
                self.assertEqual(1, text.count('wlan1'), 'the primary link is not duplicated')
                self.assertIn('PROJECT: Test project', text)
                self.assertIn('WRITE', text)

    def test_wired_uplink_tells_link_speed_and_address(self):
        data = self.data()
        data['station']['uplink'] = dict(state='wired', device='eth1', speed=100, address='198.51.100.7')
        text = w.frame(data, 137, 38, now=1001).plain()
        for expected in ('UPLINK eth1', '100 Mb/s', '198.51.100.7', 'STAND eth0'):
            self.assertIn(expected, text)
        self.assertEqual(1, text.count('eth1'))

    def test_unknown_ethernet_speed_is_explicit(self):
        data = self.data()
        data['station']['uplink'] = dict(state='wired', device='eth1', speed=None, address='198.51.100.7')
        text = w.frame(data, 137, 38, now=1001).plain()
        self.assertIn('speed ?', text)
        self.assertNotIn('0 Mb/s', text)

    def test_missing_quality_and_address_are_not_reported_as_zero_or_healthy(self):
        data = self.data()
        data['station']['uplink'].update(ssid=None, signal=None, address=None)
        text = w.frame(data, 137, 38, now=1001).plain()
        self.assertIn('UPLINK wlan1', text)
        self.assertIn('no IP', text)
        self.assertNotIn('0 dBm', text)
        data['station']['uplink'] = dict(state='wifi_down', device='wlan1')
        text = w.frame(data, 137, 38, now=1001).plain()
        self.assertIn('no default route', text)
        self.assertIn('Wi-Fi disconnected', text)

    def test_active_rescue_radio_is_not_mislabeled_as_a_management_connection(self):
        data = self.data()
        data['station']['uplink'] = dict(state='wifi_down', device='wlan0')
        data['station']['links'].append(dict(name='wlan0', role='other', kind='wifi', up=True, address='192.168.240.1'))
        data['rescue_wifi'] = dict(enabled=True, active=True, state='active', device='wlan0',
                                   ssid='demo-rescue', address='192.168.240.1', clients=0)
        text = w.frame(data, 137, 38, now=1001).plain()
        self.assertIn('AP ACTIVE', text)
        self.assertIn('no default route', text)
        self.assertNotIn('UPLINK wlan0', text)
        self.assertNotIn('LINK wlan0', text)

    def test_short_console_keeps_hardware_visible_and_scrolls_connection_details(self):
        data = self.data()
        data['modules'][0]['hardware'] = dict(model='Compute Module 4', revision='1.1', ram='4 GiB',
                                             emmc='32 GB', wifi='Built-in', sku='CM4104032')
        frames = [w.frame(data, 60, 24, view='engineer', now=1001, step=step).plain() for step in range(200)]
        for text in frames:
            self.assertIn('CM4104032', text)
            self.assertIn('WRITE', text)
        all_frames = '\n'.join(frames)
        for expected in ('Lab 78', '192.0.2.4', '172.20.0.1', '198.51.100.7'):
            self.assertIn(expected, all_frames)

    def test_full_hd_connections_keep_failure_evidence_and_next_action_visible(self):
        data = self.data()
        data['station']['uplink']['ssid'] = 'Wireless-network-for-office-lab'
        data['modules'][0].update(state='fail', phase='failed', detail='MMC timeout',
            advice='Check power and module seating', hardware=dict(model='Compute Module 4', revision='1.0',
                ram='4 GiB', emmc='Fitted; not detected', wifi='Built-in', sku='Unknown'))
        for raw_cols, raw_rows in ((137, 38), (172, 40)):
            cols, rows = w.viewport(raw_cols, raw_rows)[:2]
            text = w.frame(data, cols, rows, view='engineer', now=1001).plain()
            for expected in ('UPLINK wlan1', 'EVIDENCE: MMC timeout', 'NEXT: Check power and module seating',
                             'Fitted; not detected'):
                self.assertIn(expected, text, (cols, rows))

    def test_network_names_cannot_inject_terminal_controls_or_expose_credentials(self):
        data = self.data()
        data['station']['uplink'].update(ssid='Lab\x1b[31m\nLobby\x07\u202e', password='never-display-this', profile='private-profile')
        text = w.frame(data, 137, 38, now=1001).plain()
        self.assertIn('Lab', text)
        for value in ('\x1b', '\x07', '\u202e', 'never-display-this', 'private-profile'):
            self.assertNotIn(value, text)


class ReaderTest(unittest.TestCase):
    def test_a_replaced_file_is_read_once_and_unusable_ones_are_ignored(self):
        with tempfile.TemporaryDirectory() as directory:
            path, spare = Path(directory) / 'snapshot.json', Path(directory) / 'next'
            reader = w.Reader(path)
            self.assertIsNone(reader.poll(), 'nothing there yet')
            path.write_text(json.dumps(snapshot()))
            self.assertEqual('wlanpi-da2', reader.poll()['host'])
            self.assertIsNone(reader.poll(), 'the same file is not read twice')
            spare.write_text(json.dumps(dict(snapshot(), host='next')))
            os.replace(spare, path)
            self.assertEqual('next', reader.poll()['host'])
            for bad in ('not json', json.dumps(dict(snapshot(), version=2)), json.dumps(dict(snapshot(), modules='x')), json.dumps([])):
                spare.write_text(bad)
                os.replace(spare, path)
                self.assertIsNone(reader.poll(), bad)
            spare.write_bytes(b' ' * (w.MAX_SNAPSHOT + 10))
            os.replace(spare, path)
            self.assertIsNone(reader.poll(), 'a file over the limit is never read')

    def test_the_renderer_starts_no_process_and_has_no_database(self):
        source = Path(w.__file__).read_text()
        display = source[source.index('class Reader:'):source.index('def web_palette(')]
        self.assertNotIn('subprocess', display)
        self.assertNotIn('artisan', display)


class WatcherTest(unittest.TestCase):
    def test_setup_card_wakes_disabled_hdmi_without_revealing_rescue_credentials(self):
        with tempfile.TemporaryDirectory() as directory:
            card = Path(directory) / 'display.json'
            card.touch()
            with patch.object(w, 'FIRST_ADMIN', card), patch.object(w.AutomaticRescueQr, 'poll') as poll:
                calls, _ = self.drive([True]*10, ticks=2, mode='off')
                self.assertIn(('start',), calls)
                self.assertTrue(poll.called)
                self.assertTrue(all(call.args == (False,) for call in poll.call_args_list))

    def drive(self, readings, start_ok=(), ticks=12, mode='auto', console_resolution='1920x1080', states=None):
        """Run the watcher for some ticks of a fake clock; returns (systemctl calls, console-switch flag seen at each start)."""
        calls, seen, active, clock = [], [], [False], [0.0]
        results = iter(start_ok)
        it = iter(readings)

        with tempfile.TemporaryDirectory() as directory:
            run = Path(directory)
            flag = run / 'switch-requested'

            def systemctl(*args):
                calls.append(args)
                if args[0] == 'start':
                    seen.append(flag.exists())
                    flag.unlink(missing_ok=True)   # what claim() does
                    active[0] = next(results, True)
                    return active[0]
                if args[0] == 'stop':
                    active[0] = False
                    return True
                return active[0]

            def sleep(seconds):
                if states is not None:
                    states.append(json.loads((run / 'status.json').read_text()))
                clock[0] += seconds
                if clock[0] >= ticks * 2:
                    w.STOP = True

            with patch.object(w, 'RUNTIME', run), patch.object(w, 'read_config', return_value=dict(w.DEFAULTS, mode=mode)), \
                    patch.object(w, 'configure_console', return_value={'resolution': console_resolution}), \
                    patch.object(w, 'hdmi_connected', side_effect=lambda: next(it, readings[-1])), \
                    patch.object(w, 'systemctl', side_effect=systemctl), patch.object(w.time, 'sleep', side_effect=sleep), \
                    patch.object(w.time, 'monotonic', side_effect=lambda: clock[0]):
                w.STOP = False
                w.watch()
                w.STOP = False
        return calls, seen

    def test_hdmi_status_uses_the_active_hdmi_mode_with_a_dpi_panel(self):
        states = []
        with patch.object(w, 'hdmi_resolution', side_effect=[(1920, 1080), (1280, 720), None]):
            self.drive([True], ticks=3, console_resolution='480x800', states=states)
        self.assertEqual(['1920x1080', '1280x720', None], [state.get('resolution') for state in states])

    def test_a_flapping_connector_starts_nothing_and_a_steady_one_starts_once(self):
        calls, _ = self.drive([False, True, False, True, False, True, False])
        self.assertEqual(0, calls.count(('start',)), 'one reading is not a connection')
        calls, seen = self.drive([False, True, True], ticks=8)
        self.assertEqual(1, calls.count(('start',)))
        self.assertEqual([True], seen, 'a new connection asks for the console')

    def test_a_retry_after_a_failed_start_does_not_ask_for_the_console_again(self):
        calls, seen = self.drive([True], start_ok=(False, True), ticks=12)
        self.assertEqual(2, calls.count(('start',)))
        self.assertEqual([True, False], seen, 'only the first start of a connection takes the console')

    def test_a_unit_that_keeps_failing_is_not_hammered(self):
        calls, _ = self.drive([True], start_ok=(False,) * 20, ticks=30)
        self.assertEqual(3, calls.count(('start',)), 'ten seconds apart three times, then a minute')


class ConsoleTest(unittest.TestCase):
    def run_claim(self, directory, switch, blank='600\n'):
        run = Path(directory)
        (run / 'tty8').write_text('')
        (run / 'blank').write_text(blank)
        if switch:
            (run / 'switch-requested').write_text('1')
        with patch.object(w, 'RUNTIME', run), patch.object(w, 'TTY', str(run / 'tty8')), patch.object(w, 'CONSOLEBLANK', run / 'blank'), \
                patch.object(w, 'active_vt', return_value='tty1'), patch.object(w, 'configure_console'), \
                patch.object(w, 'framebuffer_size', return_value=(1920, 1080)), patch.object(w.subprocess, 'run') as run_command:
            w.claim()
        return run_command

    def test_the_console_is_taken_only_when_the_watcher_asked_for_it(self):
        with tempfile.TemporaryDirectory() as directory:
            command = self.run_claim(directory, switch=True)
            command.assert_called_once()
            self.assertEqual(['/usr/bin/chvt', '8'], command.call_args.args[0])
            self.assertFalse((Path(directory) / 'switch-requested').exists(), 'the request is used up')
        with tempfile.TemporaryDirectory() as directory:
            command = self.run_claim(directory, switch=False)
            command.assert_not_called()   # a restart after a crash or an upgrade leaves the administrator on tty1

    def test_the_blanking_interval_the_administrator_had_comes_back_on_release(self):
        with tempfile.TemporaryDirectory() as directory:
            run = Path(directory)
            self.run_claim(directory, switch=False, blank='600\n')
            self.assertEqual('600', (run / 'consoleblank').read_text())
            (run / 'blank').write_text('0\n')   # what the kernel reports once claim has switched the blanking off
            self.run_claim(directory, switch=False, blank='0\n')
            self.assertEqual('600', (run / 'consoleblank').read_text(), 'a restart does not overwrite the remembered value')
            (run / 'tty8').write_text('')
            with patch.object(w, 'RUNTIME', run), patch.object(w, 'TTY', str(run / 'tty8')), patch.object(w, 'CONSOLEBLANK', run / 'blank'), \
                    patch.object(w, 'active_vt', return_value='tty1'):
                w.release()
            self.assertIn('\x1b[9;10]', (run / 'tty8').read_text(), 'ten minutes, as it was')
            self.assertFalse((run / 'consoleblank').exists())


class SettingsTest(unittest.TestCase):
    def test_full_map_setting_and_view_key_fall_back_to_the_console_on_tty(self):
        config = w.valid_config(dict(w.DEFAULTS, mode='auto', view='map'))
        self.assertEqual('map', config['view'])
        self.assertEqual('map', w.next_view('desk', graphical=True))
        self.assertEqual('flow', w.next_view('desk', graphical=False))
        self.assertEqual('flow', w.next_view('map', graphical=False))
        self.assertEqual('auto', w.next_view('engineer', graphical=True))
        data = snapshot()
        self.assertEqual(w.frame(data, 132, 37, view='desk', now=1002).plain(),
                         w.frame(data, 132, 37, view='map', now=1002).plain())

    def test_old_palettes_preserve_unattended_auto_on_upgrade(self):
        for old, new in [('phosphor', 'warm'), ('mono', 'neutral')]:
            data = w.valid_config(dict(w.DEFAULTS, mode='auto', palette=old))
            self.assertEqual(new, data['palette'])
            self.assertTrue(w.wanted(data, True))

    def test_usb_c_monitor_starts_auto_only_for_an_external_display_connector(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            for name in ('card0-eDP-1', 'card0-DPI-1', 'card0-DSI-1', 'card0-Writeback-1', 'usb1'):
                (root / name).mkdir()
                (root / name / 'status').write_text('connected')
            self.assertFalse(w.hdmi_connected(root))
            for name in ('card2-DP-1', 'card10-USB-2'):
                connector = root / name
                connector.mkdir()
                status = connector / 'status'
                status.write_text('connected')
                self.assertTrue(w.wanted({'mode': 'auto'}, w.hdmi_connected(root)))
                self.assertFalse(w.wanted({'mode': 'off'}, w.hdmi_connected(root)))
                status.unlink()
                self.assertFalse(w.hdmi_connected(root))

    def test_off_auto_on_and_both_connectors(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            for name in ('card1-HDMI-A-1', 'card1-HDMI-A-2'):
                (root / name).mkdir()
                (root / name / 'status').write_text('disconnected\n')
            self.assertFalse(w.hdmi_connected(root))
            (root / 'card1-HDMI-A-2/status').write_text('connected\n')
            self.assertTrue(w.hdmi_connected(root))
        for mode, connected, expected in [('off', True, False), ('auto', False, False), ('auto', True, True), ('on', False, True)]:
            self.assertEqual(expected, w.wanted(dict(mode=mode), connected))

    def test_invalid_or_missing_settings_fail_closed_and_writes_are_atomic(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'settings.json'
            self.assertEqual('off', w.read_config(path)['mode'])
            path.write_text('{"mode":"on"}')
            self.assertEqual('off', w.read_config(path)['mode'])
            w.atomic_json(path, dict(w.DEFAULTS, mode='auto'))
            self.assertEqual('auto', w.read_config(path)['mode'])
            self.assertEqual(0o644, path.stat().st_mode & 0o777)
        for data in [dict(w.DEFAULTS, mode='on;reboot'), dict(w.DEFAULTS, rotation=True), dict(w.DEFAULTS, rotation=0), dict(w.DEFAULTS, path='/etc/passwd')]:
            with self.assertRaises(ValueError):
                w.valid_config(data)


class ScalingTest(unittest.TestCase):
    def test_full_hd_ultrawide_and_4k_preserve_readable_rows_and_use_screen_width(self):
        for pixels, cell, grid in [((1920, 1080), (14, 28), (137, 38)),
                                  ((3440, 1440), (20, 36), (172, 40)),
                                  ((3840, 2160), (28, 56), (137, 38))]:
            font = w.font_candidates(pixels)[0]
            self.assertEqual(cell, (font['width'], font['height']))
            self.assertEqual(grid, (pixels[0] // font['width'], pixels[1] // font['height']))
            width, height, ox, oy = w.viewport(*grid)
            self.assertGreaterEqual(width / grid[0], .95)
            self.assertGreaterEqual(height, 36)
            data = snapshot()
            data['modules'][0].update(state='fail', phase='failed', advice='Reseat the module')
            rendered = w.frame(data, width, height, view='engineer', now=1001).plain()
            self.assertIn('NEXT: Reseat the module', rendered)
            self.assertIn('V view', rendered)
            self.assertIn('| cm |', rendered)
            self.assertIn('cmprovision', rendered)

    def test_tall_font_rejection_falls_back_without_retries_or_changing_active_console(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            for name in ['CyrKoi-Terminus28x14.psf.gz', 'CyrKoi-Terminus32x16.psf.gz']:
                (root / name).touch()
            with patch.object(w, 'RUNTIME', root), patch.object(w, 'FONTS', root), \
                    patch.object(w.subprocess, 'run', side_effect=lambda args, **kw: SimpleNamespace(returncode=int('-d' in args))) as run:
                layout = w.configure_console((3840, 2160))
                self.assertEqual([16, 32], layout['cell'])
                calls = run.call_count
                self.assertGreater(calls, 1)
                self.assertEqual(layout, w.configure_console((3840, 2160)))
                self.assertEqual(calls, run.call_count, 'a failed tall font must not be retried every poll')
                w.configure_console((1920, 1080))
                self.assertGreater(run.call_count, calls, 'a resolution change must select a new font')
                self.assertTrue(all(c.args[0][:3] == ['/usr/bin/setfont', '-C', '/dev/tty8'] for c in run.call_args_list))

    def test_upgrade_replaces_cached_font_missing_qr_half_blocks(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root/'CyrKoi-Terminus28x14.psf.gz').touch()
            (root/'layout.json').write_text(json.dumps(dict(resolution='1920x1080', font='Lat15-Terminus28x14.psf.gz')))
            with patch.object(w, 'RUNTIME', root), patch.object(w, 'FONTS', root), \
                    patch.object(w.subprocess, 'run', return_value=SimpleNamespace(returncode=0)) as run:
                layout = w.configure_console((1920, 1080))
                run.assert_called_once()
                self.assertEqual(layout['font'], 'CyrKoi-Terminus28x14.psf.gz')

    def test_framebuffer_uses_visible_geometry_instead_of_virtual_buffer(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'fb'
            path.touch()
            def ioctl(fd, request, info):
                w.struct.pack_into('=4I', info, 0, 1920, 1080, 1920, 2160)
            with patch.object(w.fcntl, 'ioctl', side_effect=ioctl):
                self.assertEqual((1920, 1080), w.framebuffer_size(path))
            with patch.object(w.fcntl, 'ioctl', side_effect=OSError):
                self.assertIsNone(w.framebuffer_size(path))

    def test_ultrawide_shows_three_cards_and_full_hd_shows_two(self):
        data = snapshot()
        data['modules'] = [dict(device(str(i)), name='DEVICE%d' % i) for i in range(1, 7)]
        for width, columns in [(133, 2), (168, 3)]:
            lines = w.frame(data, width, 38, view='flow', now=1001).plain().splitlines()
            first = next(line for line in lines if 'DEVICE1' in line)
            self.assertEqual(columns, first.count('DEVICE'))


class RenderingTest(unittest.TestCase):
    def test_device_cards_share_the_hardware_identity_without_decoding_it_again(self):
        data = snapshot()
        data['modules'][0]['hardware'] = dict(model='Raspberry Pi Compute Module 4', revision='1.1',
                                            ram='4 GiB', emmc='32 GB (detected)', wifi='Built-in', sku='CM4104032 (inferred)')
        for view in ('desk', 'engineer'):
            rendered = w.frame(data, 160, 45, view=view, now=1001).plain()
            for expected in ('Compute Module 4', 'Rev 1.1', '4 GiB', '32 GB', 'Wi-Fi Built-in', 'CM4104032', 'inferred'):
                self.assertIn(expected, rendered, view)

    def test_hardware_does_not_overwrite_status_in_a_narrow_engineer_view_or_escape_a_short_card(self):
        data = snapshot()
        data['modules'][0]['hardware'] = dict(model='Compute Module 4', revision='1.1', ram='4 GiB',
                                            emmc='32 GB', wifi='Built-in', sku='CM4104032 (inferred)')
        for cols, rows in ((60, 24), (79, 38), (112, 27), (112, 30), (112, 33)):
            view = 'engineer' if cols < 80 else 'desk'
            lines = w.frame(data, cols, rows, view=view, now=1001).plain().splitlines()
            text = '\n'.join(lines)
            self.assertIn('WRITE', text)
            self.assertIn('CM4104032', text)
            self.assertIn('1000000000000001', text)
            if view == 'desk':
                border = max(n for n, line in enumerate(lines) if line.count('+') >= 4)
                sku = next(n for n, line in enumerate(lines) if 'CM4104032' in line)
                self.assertLess(sku, border, (cols, rows))

    def test_full_hd_hardware_keeps_failure_evidence_and_next_action_visible(self):
        data = snapshot()
        data['modules'][0].update(state='fail', phase='failed', detail='MMC timeout', advice='Check power and module seating',
                                  hardware=dict(model='Compute Module 4', revision='1.0', ram='4 GiB',
                                                emmc='Fitted; not detected', wifi='Built-in', sku='Unknown'))
        rendered = w.frame(data, 137, 38, view='engineer', now=1001).plain()
        for expected in ('EVIDENCE: MMC timeout', 'NEXT: Check power and module seating', 'Fitted; not detected'):
            self.assertIn(expected, rendered)

    def test_web_css_is_the_palette_source_and_alpha_text_is_composited(self):
        path = Path(__file__).resolve().parents[2] / 'resources/css/app.css'
        expected = {'warm': ((255, 138, 61), (0, 0, 0)), 'warm-light': ((226, 104, 28), (255, 255, 255)),
                    'neutral': ((129, 140, 248), (11, 17, 32)), 'neutral-light': ((99, 102, 241), (243, 244, 246))}
        for name, (accent, bg) in expected.items():
            palette = w.web_palette(name, path)
            self.assertEqual(accent, palette['accent'])
            self.assertEqual(bg, palette['bg'])
        self.assertEqual((230, 230, 230), w.web_palette('warm', path)['fg'])
        self.assertEqual((138, 138, 138), w.web_palette('warm', path)['dim'])
        self.assertEqual((51, 51, 51), w.web_palette('warm-light', path)['fg'])
        with tempfile.TemporaryDirectory() as directory:
            changed = Path(directory) / 'app.css'
            changed.write_text(path.read_text().replace('--accent: #ff8a3d;', '--accent: #e37021;'))
            self.assertEqual((227, 112, 33), w.web_palette('warm', changed)['accent'], 'future web changes must reach HDMI')

    def test_linux_palette_keeps_exact_rgb_without_bold_selecting_other_slots(self):
        rgb = w.web_palette('warm', Path(__file__).resolve().parents[2] / 'resources/css/app.css')
        with patch.object(w.curses, 'has_colors', return_value=True), patch.object(w.curses, 'start_color'), \
                patch.object(w.curses, 'can_change_color', return_value=True), patch.object(w, 'web_palette', return_value=rgb), \
                patch.object(w.curses, 'init_color') as init, patch.object(w.curses, 'init_pair') as pairs, \
                patch.object(w.curses, 'color_pair', side_effect=lambda number: number << 8):
            inks = w.colors('warm')
        slots = {call.args[0]: tuple(c * 255 // 1000 for c in call.args[1:]) for call in init.call_args_list}
        self.assertEqual(8, len(slots))
        self.assertEqual(rgb['accent'], slots[3])
        self.assertEqual(rgb['bg'], slots[0])
        for index, name in enumerate(('fg', 'dim', 'accent', 'good', 'run', 'fail', 'warn', 'board'), 1):
            self.assertEqual(index << 8, inks[name], 'bold must not bypass our RGB slot')
            self.assertEqual(rgb[name], slots[pairs.call_args_list[index - 1].args[1]])

    def test_verification_can_use_the_cyan_slot_on_eight_colour_consoles(self):
        rgb = w.web_palette('warm', Path(__file__).resolve().parents[2] / 'resources/css/app.css')
        with patch.object(w.curses, 'has_colors', return_value=True), patch.object(w.curses, 'start_color'), \
                patch.object(w.curses, 'can_change_color', return_value=True), patch.object(w, 'web_palette', return_value=rgb), \
                patch.object(w.curses, 'COLORS', 8, create=True), patch.object(w.curses, 'init_color') as init, \
                patch.object(w.curses, 'init_pair') as pairs, patch.object(w.curses, 'color_pair', side_effect=lambda n: n):
            inks = w.colors('warm', verifying=True)
        slots = {call.args[0]: tuple(c * 255 // 1000 for c in call.args[1:]) for call in init.call_args_list}
        self.assertEqual(8, len(slots))
        for name in ('run', 'verify', 'fg', 'good'):
            self.assertEqual(rgb[name], slots[pairs.call_args_list[inks[name] - 1].args[1]])
        self.assertNotEqual(rgb['run'], rgb['verify'])

    def test_non_programmable_terminal_keeps_readable_fallback(self):
        with patch.object(w.curses, 'has_colors', return_value=True), patch.object(w.curses, 'start_color'), \
                patch.object(w.curses, 'can_change_color', return_value=False), patch.object(w.curses, 'init_color') as init, \
                patch.object(w.curses, 'init_pair'), patch.object(w.curses, 'color_pair', return_value=1):
            self.assertIn('accent', w.colors('neutral-light'))
            init.assert_not_called()

    def test_escape_sequences_and_unicode_cannot_control_the_terminal(self):
        self.assertNotIn('\x1b', w.safe('\x1b[2J\u009b2J\nmodule\t\u202e'))
        self.assertTrue(all(32 <= ord(c) < 127 for c in w.safe('עברית\n\x1b[31m')))

    def test_all_views_and_device_states_fit_full_hd_and_fallback_terminals(self):
        for cols, rows in [(137, 38), (112, 37), (120, 33), (80, 30), (60, 24), (40, 15)]:
            for view in ('auto', 'desk', 'flow', 'engineer'):
                for state, phase in [('run', 'write'), ('fail', 'failed'), ('ok', 'done'), ('stale', 'write')]:
                    data = snapshot()
                    data['modules'] = [device(state=state, phase=phase)]
                    canvas = w.frame(data, cols, rows, view=view, now=1002)
                    self.assertEqual(rows, len(canvas.cells))
                    self.assertTrue(all(len(row) == cols for row in canvas.cells))
                    self.assertIn('cmprovision' if cols < 100 else 'PROJECT', canvas.plain())

    def test_disconnected_reader_never_leaves_a_healthy_looking_screen(self):
        c = w.frame(snapshot(), 112, 37, now=1011)
        self.assertIn('DATA STALE', c.plain())
        data = snapshot()
        data['modules'][0].update(state='fail', phase='failed', detail='MMC did not initialize')
        c = w.frame(data, 112, 37, view='desk', now=1001)
        self.assertIn('! sw01 Gi0/1: MMC did not initialize', c.plain())

    def test_large_switch_pagination_never_loses_or_reorders_a_port(self):
        ports = [dict(number=i, name='Gi1/0/' + str(i), serials=[], state='free') for i in range(1, 49)]
        switch = dict(blocks=[dict(label='RJ45', rows=2, ports=ports)], answering=True, name='sw48', model='C9200L')
        pages = w.port_pages(switch, 60, 13)
        seen = [p['number'] for page in pages for _, _, bank in page for p in bank['ports']]
        self.assertEqual(list(range(1, 49)), seen)
        self.assertGreater(len(pages), 1)
        # Adjacent entries occupy a column: 1 above 2, then 3 above 4.
        self.assertEqual([1, 2, 3, 4], [p['number'] for p in pages[0][0][2]['ports'][:4]])

    def test_console_port_tiles_show_switch_serial_endpoint_and_independent_readings(self):
        ports = [
            dict(number=1, name='Gi0/1', state='uplink', station={'name':'peer'}, endpoint='peer',
                 link_up=True, speed=1000, poe_state='delivering', watts=3.2),
            dict(number=2, name='Gi0/2', state='free', endpoint=None,
                 link_up=False, speed=10, poe_state='delivering', watts=23.7),
        ]
        sw = dict(name='bench-west', model='2960CX', serial='DEMO-WEST-02', answering=True,
                  blocks=[dict(label='RJ45', rows=2, ports=ports)])
        canvas = w.Canvas(110, 22)
        w.ports(canvas, 0, 0, 90, 17, [sw], [], 0)
        lines = canvas.plain().splitlines()
        for value in ('S/N DEMO-WEST-02', 'peer', 'Link 1G  PoE 3.2 W', 'Link Down  PoE 23.7 W', 'No ID'):
            self.assertTrue(any(value in line for line in lines), value)
        self.assertFalse(any('10M' in line for line in lines))
        sw['answering'] = False
        canvas = w.Canvas(110, 22)
        w.ports(canvas, 0, 0, 90, 17, [sw], [], 0)
        self.assertIn('OFFLINE', canvas.plain())
        self.assertNotIn('3.2 W', canvas.plain())
        self.assertIn('S/N DEMO-WEST-02', canvas.plain())

    def test_cisco_uplinks_align_with_bottom_row_and_double_digit_labels_fit(self):
        ports = [dict(number=i, name='Gi0/' + str(i), serials=[], state='free') for i in range(1, 13)]
        switch = dict(name='Cisco', model='2960CX', answering=True, blocks=[
            dict(label='RJ45', rows=2, ports=ports[:4]),
            dict(label='RJ45', rows=2, ports=ports[4:8]),
            dict(label='RJ45 uplinks', rows=1, ports=ports[8:10]),
            dict(label='SFP', rows=1, ports=ports[10:]),
        ])
        page = w.port_pages(switch, 90, 12)[0]
        self.assertEqual([0, 0, 3, 3], [y for _, y, _ in page])
        c = w.Canvas(100, 20)
        w.ports(c, 0, 0, 100, 20, [switch], [], 0)
        lines = c.plain().splitlines()
        self.assertTrue(any('|2      |' in line and '|10     |' in line for line in lines))
        self.assertTrue(any('|1      |' in line and '|10     |' not in line for line in lines))
        data = snapshot()
        data['switches'] = [switch]
        data['modules'] = []
        for cols, rows in [(133, 36), (168, 38)]:
            rendered = w.frame(data, cols, rows, view='desk', now=1001).plain()
            for number in (9, 10, 11, 12):
                self.assertIn('|%s|' % str(number).ljust(7), rendered)
            self.assertIn('DEVICE CARD', rendered)


class OfflineSwitchNavigationTest(unittest.TestCase):
    def switch(self, name, answering):
        return dict(name=name, model='Model', serial='SN-'+name, answering=answering,
                    blocks=[dict(label='RJ45', rows=1, ports=[
                        dict(name='Gi0/1', number=1, state='uplink', endpoint='peer-'+name)])])

    def test_switch_keys_and_next_name_follow_the_responding_switches(self):
        data = snapshot()
        east, spare, west = data['switches'] = [
            self.switch('east', True), self.switch('spare', False), self.switch('west', True)]

        def render(offset):
            return w.frame(data, 160, 40, view='desk', now=1001, switch_offset=offset).plain()

        for offset, current, following in ((0, 'east', 'west'), (1, 'west', 'east'), (-1, 'west', 'east')):
            text = render(offset)
            self.assertIn('peer-'+current, text)
            self.assertIn('Next: '+following, text)
            self.assertIn('[ ] switches', text)
            self.assertIn('OFFLINE / spare / Model / S/N SN-spare', text)
            self.assertEqual(1, text.lower().count('offline'))
            self.assertNotIn('peer-spare', text)

        self.assertEqual(1, w.frame(data, 160, 40, view='flow', now=1001).plain().lower().count('offline'))
        west['answering'] = False
        for offset in (0, 1, -1):
            text = render(offset)
            self.assertIn('peer-east', text)
            self.assertNotIn('peer-west', text)
            self.assertNotIn('Next:', text)
            self.assertNotIn('[ ] switches', text)

        east['answering'] = False
        for offset in (0, 2, -1):
            text = render(offset)
            for switch in (east, spare, west):
                self.assertIn('OFFLINE / {name} / Model / S/N {serial}'.format(**switch), text)
            self.assertNotIn('peer-', text)
            self.assertNotIn('[ ] switches', text)
            self.assertIn('wlanpi-demo', text)

        west['answering'] = True
        self.assertIn('peer-west', render(1))

    def test_single_live_switch_offers_keys_for_its_real_port_pages(self):
        data = snapshot()
        rack, spare = data['switches'] = [self.switch('rack', True), self.switch('spare', False)]
        rack['blocks'] = [dict(label='RJ45', rows=2, ports=[
            dict(name='Gi1/0/%d' % n, number=n, state='free') for n in range(1, 49)])]
        for offset, page in ((0, 1), (1, 2), (-1, 12)):
            text = w.frame(data, 100, 30, view='desk', now=1001, switch_offset=offset).plain()
            self.assertIn('PORT PAGE %d/12' % page, text)
            self.assertIn('[ ] port pages', text.splitlines()[-1])
        compact = w.frame(data, 60, 24, view='desk', now=1001).plain()
        self.assertIn('[ ] port pages', '\n'.join(compact.splitlines()[-2:]))
        rack['answering'], spare['answering'] = False, True
        self.assertNotIn('[ ]', w.frame(data, 100, 30, view='desk', now=1001).plain().splitlines()[-1])

    def test_outage_rows_allow_the_desk_to_count_only_live_port_warnings(self):
        data = snapshot()
        rack, spare = data['switches'] = [self.switch('rack', True), self.switch('spare', False)]
        rack['blocks'][0]['ports'][0]['state'] = 'quiet'
        spare['blocks'][0]['ports'][0]['state'] = 'unrecognized'
        text = w.frame(data, 160, 40, view='desk', now=1001).plain()
        self.assertIn('1 link only', text)
        self.assertNotIn('1 unrecognized', text)
        self.assertIn('OFFLINE / spare', text)

    def tour_frames(self, read_snapshot, moments, keys=None):
        from hdmi_presentation import Presentation

        screen, presentation, reader = Mock(), Mock(), Mock()
        screen.getmaxyx.return_value = (40, 160)
        presentation.output, presentation.present.return_value = None, False
        now = 0
        moments = iter(moments)
        frames = {}

        def getch():
            nonlocal now
            now = next(moments, None)
            if now is None:
                w.STOP = True
            return (keys or {}).get(now, -1)

        def paint(screen, canvas, ox, oy, inks):
            frames[now] = canvas.plain()

        reader.poll.side_effect = lambda: read_snapshot(now)
        screen.getch.side_effect = getch
        with patch.object(w, 'STOP', False), patch.dict(sys.modules, {w.__name__: w}), \
             patch.object(w, 'select', return_value=([sys.stdin], [], [])), \
             patch.object(w.time, 'monotonic', side_effect=lambda: now), patch.object(w.time, 'time', return_value=1001), \
             patch.object(w.curses, 'curs_set'), patch.object(w, 'colors', return_value={'fg': 0}), \
             patch.object(w, 'Reader', return_value=reader), patch.object(w, 'display_cards', return_value=(None, None)), \
             patch.object(w, 'read_config', return_value=dict(w.DEFAULTS, rotation=5)), \
             patch.object(Presentation, 'for_console', return_value=presentation), patch.object(w, 'paint_console', paint):
            w.display(screen)
        return frames

    def test_auto_does_not_replace_done_with_poe_when_the_slide_changes_between_updates(self):
        def read_snapshot(now):
            if now == 5:
                return None  # The slide advances before the next switch poll.
            data = snapshot()
            data['hdmi_auto_slide_types'] = ['diagnostics']
            module = data['modules'][0]
            linked = now in (0, 6)
            module.update(started_at=900, phase='firstboot', steps=['write', 'verify', 'firstboot'],
                          port_id='p1' if linked else None, detail='Checking OS')
            if now >= 4:
                module.update(phase='done', state='ok', os_state='running', detail='Done')
            rack = self.switch('rack', True)
            rack['blocks'][0]['ports'][0].update(port_id='p1', link_up=linked, poe_state='delivering')
            data['switches'] = [rack]
            return data

        frames = self.tour_frames(read_snapshot, (2, 4, 5, 6))
        self.assertIn('Checking OS', frames[2])
        for moment in (4, 5, 6):
            self.assertNotIn('PoE without link', frames[moment])
            self.assertIn('RESULT: The OS reported a successful first boot.', frames[moment])

    def test_tty_tour_counts_only_online_maps_and_keeps_the_real_passport_when_all_go_offline(self):
        def read_snapshot(now):
            data = snapshot()
            data['switches'] = [self.switch('rack', now < 15 or now >= 25), self.switch('spare', False)]
            return data

        frames = self.tour_frames(read_snapshot, (5, 10, 15, 20, 21, 25, 30), {21: ord(']')})
        self.assertEqual([10, 20, 21, 30], [moment for moment, text in frames.items() if ' / ENGINEER' in text])
        self.assertIn('peer-rack', frames[5])
        self.assertIn('OFFLINE / rack / Model / S/N SN-rack', frames[15])
        self.assertIn('wlanpi-demo', frames[15])
        self.assertNotIn('peer-rack', frames[15])
        self.assertIn('peer-rack', frames[25])


class AutoAppearanceTest(unittest.TestCase):
    def test_auto_follows_shared_station_snapshot_and_missing_data_is_dark(self):
        self.assertEqual('warm-light', w.resolved_palette('warm', {'hdmi_auto_mode': True, 'display_auto_mode': 'light'}))
        self.assertEqual('neutral', w.resolved_palette('neutral', {'hdmi_auto_mode': True, 'display_auto_mode': 'dark'}))
        self.assertEqual('warm', w.resolved_palette('warm', {'hdmi_auto_mode': True}))
        self.assertEqual('neutral-light', w.resolved_palette('neutral-light', {'display_auto_mode': 'dark'}))
        self.assertEqual('neutral-light', w.resolved_palette('neutral', {'hdmi_auto_mode': True, 'display_auto_mode': 'light'}))


class UnknownDevicesTest(unittest.TestCase):
    """The table says what is on a port and is not a module: what it says about itself, or who made its adapter."""

    def frame(self, unknown, modules=None, cols=137, **extra):
        data = snapshot()
        data['modules'] = [device()] if modules is None else modules
        if unknown is not None:
            data['unknown'] = unknown
        data.update(extra)
        return w.frame(data, cols, 38, view='desk', now=1001).plain()

    def row(self, text, needle):
        return next(line for line in text.splitlines() if needle in line)

    def test_a_device_that_says_what_it_is_has_a_row_with_its_name_and_what_it_says(self):
        text = self.frame([dict(port='sw01 Gi0/4', state='unrecognized', name='ap-lobby', mac='00:0a:95:dd:ee:ff',
                                detail='Cisco AP 1832 / 192.168.1.5 / wlan-ap', says=True)])
        line = self.row(text, 'sw01 Gi0/4 / ap-lobby')
        self.assertIn('UNR', line)
        self.assertIn('Cisco AP 1832 / 192.168.1.5 / wlan-ap', line)

    def test_a_device_that_says_nothing_shows_its_maker_and_its_mac(self):
        text = self.frame([dict(port='sw01 Gi0/6', state='unrecognized', name='INGRAM MICRO SERVICES', mac='10:e9:92:12:34:56',
                                detail='10:e9:92:12:34:56', says=False)])
        line = self.row(text, 'sw01 Gi0/6 / INGRAM MICRO SERVICES')
        self.assertIn('UNR', line)
        self.assertIn('10:e9:92:12:34:56', line)

    def test_unrecognized_device_gets_one_card_and_one_row_separate_from_a_quiet_link(self):
        data = snapshot()
        data.update(modules=[], recognized=[], counts={}, unknown=[
            dict(port='rack Gi0/2', state='unrecognized', name='test-ap', mac='02:00:00:00:00:42'),
            dict(port='rack Gi0/3', state='quiet', name='quiet port')])
        for view in ('desk', 'flow', 'engineer'):
            text = w.frame(data, 140, 42, view=view, now=1001).plain()
            self.assertIn('UNR 1', text.splitlines()[1])
            self.assertIn('UNRECOGNIZED', text)
            self.assertIn('test-ap', text)
            self.assertNotIn('CYCLE ', text)
            self.assertNotIn('Waiting for', text)
            if view == 'desk':
                self.assertEqual(text.count('rack Gi0/2 / test-ap'), 1)
                self.assertIn('LNK', self.row(text, 'rack Gi0/3 / quiet port'))
            if view == 'flow':
                self.assertNotIn('quiet port', text)

    def test_unrecognized_does_not_push_the_silent_count_off_a_short_console(self):
        unknown = [dict(port=f'rack Gi0/{i}', state='unrecognized', name=f'device-{i}') for i in range(1, 13)]
        text = self.frame(unknown, cols=60, recognized=[dict(port='rack Gi0/14', state='recognized', name='sensor')],
                          counts=dict(stale=1))
        line = text.splitlines()[2]
        self.assertIn('UNR 12', line)
        self.assertIn('STALE 1', line)

    def test_a_quiet_link_is_lnk_and_the_modules_come_first(self):
        text = self.frame([dict(port='sw01 Gi0/7', state='quiet', name='unknown device', mac=None, detail='link is up, nothing sent from it', says=False)])
        self.assertIn('LNK', self.row(text, 'sw01 Gi0/7 / unknown device'))
        self.assertLess(text.index('sw01 Gi0/1 / wlanpi-demo'), text.index('sw01 Gi0/7'))

    def test_a_snapshot_without_the_list_still_shows_the_modules(self):
        text = self.frame(None)
        self.assertIn('sw01 Gi0/1 / wlanpi-demo', text)
        self.assertNotIn('UNR', text)

    def test_with_no_module_the_devices_are_not_hidden_by_the_empty_message(self):
        text = self.frame([dict(port='sw01 Gi0/4', state='unrecognized', name='ap-lobby', mac='a', detail='x', says=True)], modules=[])
        self.assertIn('ap-lobby', text)
        self.assertNotIn('No modules currently on the stand.', text)
        self.assertIn('No modules currently on the stand.', self.frame([], modules=[]))

    def test_what_a_device_calls_itself_never_reaches_the_screen_as_a_control_character(self):
        text = self.frame([dict(port='sw01 Gi0/4', state='unrecognized', name='evil\x1b[31m‮ name', mac='a', detail='bell\x07', says=True)])
        self.assertNotIn('\x1b', text)
        self.assertNotIn('\x07', text)
        self.assertNotIn('‮', text)
        self.assertIn('evil', text)


class RecognizedSensorTest(unittest.TestCase):
    def test_sensor_is_ours_in_port_table_card_and_other_views(self):
        data = snapshot()
        sensor = dict(port='sw01 Gi0/9', state='recognized', name='wlanpi-fd3', mac='e4:5f:01:62:9f:d3',
                      detail='Flashed by wlanpi-da2 / boot 1 of 20')
        data['modules'] = []
        data['recognized'] = [sensor]
        data['unknown'] = []
        data['switches'] = [dict(name='sw01', model='switch', answering=True, blocks=[dict(label='PORTS', rows=1, ports=[dict(name='Gi0/9', number=9, state='recognized', filter='recognized', serials=[], server=False)])])]
        for view in ('desk', 'flow', 'engineer'):
            text = w.frame(data, 137, 38, view=view, now=1001).plain()
            self.assertIn('OUR SENSOR', text, view)
            self.assertIn('wlanpi-fd3', text, view)
            self.assertIn('Flashed by wlanpi-da2', text, view)
        text = w.frame(data, 137, 38, view='desk', now=1001).plain()
        self.assertIn('OURS', text)
        self.assertNotIn('unrecognized', text)
        self.assertIn('CARD 1/1', text)


class ProgressInOtherViewsTest(unittest.TestCase):
    """The speed of a write is on the flow cards and under the name in the engineer view, as it is in the table and on the card."""

    def test_first_boot_carries_eta_without_speed_until_the_report_or_an_overrun(self):
        boot = dict(device(phase='firstboot'), percent=93, speed=None, eta=27)
        self.assertEqual('93% / ETA 0:27', w.progress_text(boot))
        self.assertEqual('ETA 0:27', w.run_timing(boot))
        self.assertEqual('99%', w.progress_text(dict(boot, percent=99, eta=None)))
        self.assertIsNone(w.progress_text(dict(boot, phase='done', percent=100, eta=None)))

    def test_the_flow_card_says_percent_speed_and_time_left(self):
        data = snapshot()
        data['modules'] = [device()]
        text = w.frame(data, 137, 38, view='flow', now=1001).plain()
        self.assertIn('63% / 25.0 MiB/s / ETA 1:00', text)

    def test_a_flow_card_with_no_speed_yet_keeps_what_it_said(self):
        data = snapshot()
        data['modules'] = [dict(device(), speed=None)]
        text = w.frame(data, 137, 38, view='flow', now=1001).plain()
        self.assertIn('63% / ETA 1:00', text)
        self.assertNotIn('MiB/s', text)

    def test_a_done_module_shows_no_speed(self):
        data = snapshot()
        data['modules'] = [dict(device(), phase='done', state='ok', detail='Provisioning completed')]
        self.assertNotIn('MiB/s', w.frame(data, 137, 38, view='flow', now=1001).plain())

    def test_the_engineer_view_has_the_line_for_a_module_that_writes(self):
        data = snapshot()
        data['modules'] = [device()]
        text = w.frame(data, 137, 38, view='engineer', now=1001).plain()
        self.assertIn('63% / 25.0 MiB/s / ETA 1:00', text)


class QuietPortsTest(unittest.TestCase):
    """A free port is an empty frame with its number; the provisioner's own port says cm."""

    def panel(self, ports):
        switch = dict(name='sw01', model='2960CX', answering=True, blocks=[dict(label='RJ45', rows=2, ports=ports)])
        c = w.Canvas(60, 12)
        w.ports(c, 0, 0, 60, 12, [switch], [], 0)
        return c.plain()

    def test_a_free_port_keeps_its_frame_and_number_but_no_word(self):
        ports = [dict(number=i, name='Gi0/' + str(i), serials=[], state='free') for i in range(1, 5)]
        text = self.panel(ports)
        self.assertNotIn('FREE', text)
        for number in range(1, 5):
            self.assertIn('|%d      |' % number, text)
        self.assertEqual(4, text.count('.-------.'), 'every port keeps its frame')

    def test_the_panel_has_the_same_shape_whatever_the_ports_say(self):
        free = [dict(number=i, name='Gi0/' + str(i), serials=[], state='free') for i in range(1, 5)]
        busy = [dict(p, state='unrecognized') for p in free]
        shape = lambda text: [line.replace('UNR', '   ').replace(' ', '') for line in text.splitlines()]
        self.assertEqual(shape(self.panel(busy)), shape(self.panel(free)))

    def test_the_port_with_the_provisioner_says_cm_and_other_uplinks_say_up(self):
        ports = [dict(number=7, name='Gi0/7', serials=[], state='uplink', server=True),
                 dict(number=8, name='Gi0/8', serials=[], state='uplink', server=False),
                 dict(number=9, name='Gi0/9', serials=[], state='uplink')]
        text = self.panel(ports)
        self.assertIn('|7  cm  |', text, 'cm stands one column further from the number than UP')
        self.assertIn('|8 UP   |', text)
        self.assertIn('|9 UP   |', text, 'a snapshot of an older version has no word about the provisioner')

    def test_cm_fits_beside_a_two_digit_port_number(self):
        text = self.panel([dict(number=10, name='Gi0/10', serials=[], state='uplink', server=True)])
        self.assertIn('|10  cm |', text)

    def test_another_station_has_a_neutral_cm_mark_instead_of_up(self):
        port = dict(number=7, name='Gi0/7', serials=[], state='uplink', server=False,
                    station=dict(name='wlanpi-d62', address='172.20.0.2', version='2.30.2', provisioner=False))
        self.assertEqual((' cm', 'dim'), w.port_mark(port, []))
        self.assertIn('|7  cm  |', self.panel([port]))
        self.assertEqual((' cm', 'accent'), w.port_mark(dict(port, server=True), []))

    def test_a_stale_station_record_on_a_disconnected_port_keeps_its_empty_frame(self):
        port = dict(number=7, name='Gi0/7', serials=[], state='free', server=False,
                    station=dict(name='wlanpi-d62'))
        self.assertEqual(('', 'dim'), w.port_mark(port, []))
        self.assertNotIn('cm', self.panel([port]))

    def test_the_provisioner_flag_means_nothing_on_a_port_that_is_not_an_uplink(self):
        self.assertEqual('', w.port_mark(dict(state='free', server=True), [])[0])


class LayoutTest(unittest.TestCase):
    """The header lines up with the logo, the table uses the width, and a text that does not fit scrolls."""

    LONG_PORT = 't-iof-sw01-provision Gi0/1'
    LONG_NAME = 'wlanpi-1-very-long-device-name-sensor0'
    LONG_TEXT = LONG_PORT + ' / ' + LONG_NAME
    LONG_DETAIL = 'The module stopped reporting for a long time, check power and the cable on the port'

    def long_snapshot(self):
        data = snapshot()
        data['modules'] = [dict(device(), port=self.LONG_PORT, name=self.LONG_NAME, state='fail', phase='failed', percent=None, speed=None, detail=self.LONG_DETAIL),
                           dict(device('1000000000000002'), port='sw01 Gi0/2', name='wlanpi-demo')]
        return data

    def row_of(self, canvas, text):
        return next(line for line in canvas.plain().splitlines() if text in line)

    def test_the_name_is_on_the_middle_row_of_the_logo_with_a_two_column_gap(self):
        lines = w.frame(snapshot(), 112, 37, now=1001).plain().splitlines()
        self.assertEqual('.----.', lines[0][:6])
        self.assertTrue(lines[1].startswith('| cm |  cmprovision  PROVISIONING STAND'), lines[1])
        self.assertEqual("'----'", lines[2][:6])
        self.assertEqual('', lines[0][6:].strip()[:0], 'nothing else of the name on the logo rows above and below')
        self.assertNotIn('cmprovision', lines[0] + lines[2])
        self.assertNotIn('PROVISIONING', lines[0] + lines[2])

    def test_a_text_that_fits_stays_still_and_a_longer_one_rests_runs_and_starts_over(self):
        c = w.Canvas(40, 1)
        c.marquee(0, 0, 'short', 10)
        self.assertEqual('short', c.plain())
        text = 'abcdefghijklmnopqrstuvwxyz'      # 26 characters in a column of 10: nine show, the tenth says there is more
        seen = []
        for step in range(2 * w.MARQUEE_REST + 17 + 3):
            c = w.Canvas(40, 1, step=step)
            c.marquee(0, 0, text, 10)
            seen.append(c.plain())
        self.assertEqual('abcdefghi>', seen[0])
        self.assertEqual(['abcdefghi>'] * (w.MARQUEE_REST + 1), seen[:w.MARQUEE_REST + 1], 'it rests at the start')
        self.assertEqual('bcdefghij>', seen[w.MARQUEE_REST + 1], 'then runs one column a step')
        end = 'rstuvwxyz'
        self.assertIn(end, seen, 'the last characters are shown in full')
        self.assertNotIn('>', seen[seen.index(end)], 'with nothing more to come at the end')
        self.assertEqual(seen[0], seen[2 * w.MARQUEE_REST + 17], 'and it starts over')

    def test_a_canvas_knows_whether_anything_scrolls_so_the_screen_is_redrawn_fast_only_then(self):
        c = w.Canvas(40, 2)
        c.marquee(0, 0, 'fits', 10)
        self.assertFalse(c.scrolls)
        c.marquee(0, 1, 'x' * 30, 10)
        self.assertTrue(c.scrolls)

    def test_the_port_and_device_column_grows_to_the_longest_name_when_the_screen_is_wide(self):
        c = w.frame(self.long_snapshot(), 172, 40, view='desk', now=1001)
        self.assertIn(self.LONG_TEXT + ' ', self.row_of(c, 'Gi0/1 / '), 'a 172-column screen shows the whole name, nothing scrolls')
        self.assertFalse(c.scrolls)

    def test_the_table_has_a_rule_under_its_header_across_the_whole_width(self):
        for cols in (172, 112):
            lines = w.frame(self.long_snapshot(), cols, 40, view='desk', now=1001).plain().splitlines()
            head = next(i for i, line in enumerate(lines) if line.startswith('PORT / DEVICE'))
            self.assertEqual('-' * cols, lines[head + 1])
            self.assertTrue(lines[head].split()[-1] == 'RESULT')
            self.assertTrue(lines[head + 2].strip(), 'the first row follows the rule')

    def test_on_a_narrower_screen_the_long_name_scrolls_through_the_column_until_all_of_it_was_seen(self):
        seen = set()
        shown = []
        for step in range(0, 80):
            c = w.frame(self.long_snapshot(), 112, 40, view='desk', now=1001, step=step)
            line = self.row_of(c, 'Gi0/1 / ')
            shown.append(line)
            seen.add(line.split('  ')[0].rstrip('> '))
        text = ' '.join(shown)
        self.assertIn(self.LONG_NAME[-7:] + ' ', text + ' ', 'the end of the device name comes into view')
        self.assertTrue(c.scrolls)
        self.assertIn('>', shown[0])
        # the other module's short text does not move
        self.assertTrue(all('sw01 Gi0/2 / wlanpi-demo' in self.row_of(w.frame(self.long_snapshot(), 112, 40, view='desk', now=1001, step=s), 'Gi0/2 / ') for s in (0, 5, 30)))

    def test_a_long_result_uses_the_rest_of_the_row_and_scrolls_only_when_it_must(self):
        wide = w.frame(self.long_snapshot(), 172, 40, view='desk', now=1001)
        self.assertIn(self.LONG_DETAIL, self.row_of(wide, 'Gi0/1 / '))
        narrow = w.frame(self.long_snapshot(), 112, 40, view='desk', now=1001)
        self.assertNotIn(self.LONG_DETAIL, narrow.plain())

    def test_the_device_card_and_the_alert_line_scroll_too(self):
        data = self.long_snapshot()
        data['modules'][0]['name'] = 'sensor-with-an-extremely-long-hostname-for-the-scroll-test'
        card = [w.frame(data, 112, 40, view='desk', now=1001, step=step).plain().splitlines()[8].split('|')[-2] for step in range(0, 120)]
        self.assertTrue(card[0].strip().startswith('sensor-with-an'))
        self.assertTrue(any('scroll-test' in line for line in card), 'the end of the name of the device on the card comes into view')
        data = self.long_snapshot()
        tail = []
        for step in range(0, 120):
            c = w.frame(data, 100, 40, view='desk', now=1001, step=step)
            tail.append(c.plain().splitlines()[36])   # the alert line, four rows above the bottom
        self.assertTrue(any('the port' in line for line in tail), 'the end of the alert shows up as it runs')


class IdentityTest(unittest.TestCase):
    """A module is its host name or its MAC; the serial is never the name and never shown twice."""

    MAC = 'e4:5f:01:62:9f:d3'

    def card(self, **extra):
        data = snapshot()
        data['modules'] = [dict(device(), mac=self.MAC, **extra)]
        c = w.frame(data, 112, 40, view='desk', now=1001)
        lines = c.plain().splitlines()
        return [line.split('|')[-2].strip() for line in lines[8:12]]

    def test_the_card_of_a_module_with_a_host_name_shows_the_host_name_the_mac_the_port_and_the_serial_last(self):
        self.assertEqual(['wlanpi-sensor1', self.MAC, 'sw01 Gi0/1', 'S/N 1000000000000001'],
                         self.card(name='wlanpi-sensor1', hostname='wlanpi-sensor1'))

    def test_the_card_of_a_module_without_one_is_titled_by_its_mac_and_the_serial_is_not_a_second_title(self):
        card = self.card(name=self.MAC, hostname=None)
        self.assertEqual([self.MAC, 'S/N 1000000000000001', 'sw01 Gi0/1'], card[:3])
        self.assertEqual(1, card.count(self.MAC))

    def test_a_snapshot_of_the_older_shape_still_draws(self):
        # no mac and no hostname keys (the data unit of an earlier version): the serial is under the name as before
        self.assertEqual(['wlanpi-demo', '1000000000000001', 'sw01 Gi0/1'],
                         [line.split('|')[-2].strip() for line in w.frame(snapshot(), 112, 40, view='desk', now=1001).plain().splitlines()[8:11]])

    def test_the_other_views_show_the_same_second_line(self):
        data = snapshot()
        data['modules'] = [dict(device(), mac=self.MAC, hostname=None, name=self.MAC)]
        for view in ('flow', 'engineer'):
            rendered = w.frame(data, 137, 38, view=view, now=1001).plain()
            self.assertIn('S/N 1000000000000001', rendered, view)
            self.assertNotIn('\n1000000000000001', rendered)


class SpeedInTheTableTest(unittest.TestCase):
    """The table says how fast the image goes, as the device card does, next to the percent and the time left."""

    def row(self, module, cols=137):
        data = snapshot()
        data['modules'] = [module]
        c = w.frame(data, cols, 38, view='desk', now=1001)
        return next(line for line in c.plain().splitlines() if 'sw01 Gi0/1 / ' in line)

    def test_a_module_that_writes_shows_percent_speed_and_time_left(self):
        self.assertIn('63% / 25.0 MiB/s / ETA 1:00', self.row(device()))

    def test_a_module_with_no_speed_yet_shows_what_it_knew_before(self):
        row = self.row(dict(device(), speed=None))
        self.assertIn('63% / ETA 1:00', row)
        self.assertNotIn('MiB/s', row)

    def test_the_card_and_the_table_say_the_speed_the_same_way(self):
        data = snapshot()
        data['modules'] = [dict(device(), speed=3.5 * 1048576)]
        rendered = w.frame(data, 137, 38, view='desk', now=1001).plain()
        self.assertEqual(2, rendered.count('3.5 MiB/s'), 'once on the card, once in the table')

    def test_a_finished_module_shows_its_result_not_a_speed(self):
        row = self.row(dict(device(), phase='done', state='ok', detail='Provisioning completed'))
        self.assertNotIn('MiB/s', row)


class SlowModuleTest(unittest.TestCase):
    """A module that runs well past what the finished ones of its batch took says so in the table and on the cards."""

    def row(self, module, cols=137):
        data = snapshot()
        data['modules'] = [module]
        c = w.frame(data, cols, 38, view='desk', now=1001)
        return next(line for line in c.plain().splitlines() if 'sw01 Gi0/1 / ' in line)

    def test_a_slow_module_shows_how_long_it_is_past_the_others_after_its_time_left(self):
        self.assertIn('63% / 25.0 MiB/s / ETA 1:00 / SLOW +3:20', self.row(dict(device(), slow=200)))

    def test_a_module_that_is_not_slow_shows_no_flag(self):
        for module in (device(), dict(device(), slow=None), dict(device(), slow=0)):
            self.assertNotIn('SLOW', self.row(module))

    def test_a_slow_module_without_a_percent_yet_is_flagged_too(self):
        row = self.row(dict(device(phase='preinstall'), percent=None, speed=None, eta=None, detail='Running the scripts', slow=75))
        self.assertIn('Running the scripts / SLOW +1:15', row)

    def test_a_slow_module_is_drawn_in_the_warning_colour_and_a_finished_one_keeps_its_own(self):
        rows = w.table_rows([dict(device(), slow=200), dict(device(state='ok', phase='done'), slow=200)], [])
        self.assertEqual(['warn', 'good'], [row[3] for row in rows])

    def test_the_card_and_the_engineer_view_say_it_as_well(self):
        data = snapshot()
        data['modules'] = [dict(device(), slow=200)]
        self.assertIn('SLOW +3:20', w.frame(data, 137, 38, view='desk', now=1001).plain())
        self.assertIn('SLOW +3:20', w.frame(data, 137, 38, view='engineer', now=1001).plain())


class ProgressBarTest(unittest.TestCase):
    def test_the_bar_and_its_percent_fit_the_device_card_at_every_width(self):
        for cols in (100, 112, 137, 172):   # below 100 columns there is no device card
            rendered = w.frame(snapshot(), cols, 38, view='desk', now=1001).plain()
            line = next(line for line in rendered.splitlines() if '[#' in line)
            self.assertIn('] 63%', line, cols)
            self.assertNotIn('~', line, cols)


if __name__ == '__main__':
    unittest.main()
