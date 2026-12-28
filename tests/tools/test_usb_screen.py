"""The module display uses the BusyBox awk dialect, not GNU awk."""
import re
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[2]
OVERLAY = ROOT / 'utility-os/board/cmprovision/rootfs-overlay'
SCREEN = OVERLAY / 'usr/lib/cmprovision/screen.awk'
VIEWER = OVERLAY / 'usr/sbin/cmprovision-screen'


@unittest.skipUnless(shutil.which('busybox'), 'requires BusyBox')
class UsbScreenTest(unittest.TestCase):
    def render(self, phase, value=0, total=0, link='usb', cols=80, rows=25, log='', plan='', elapsed=0):
        args = ['busybox', 'awk']
        for key, arg in [('phase', phase), ('value', value), ('total', total),
                         ('link', link), ('rows', rows), ('cols', cols), ('plan', plan), ('elapsed', elapsed)]:
            args.extend(['-v', f'{key}={arg}'])
        return subprocess.run(args + ['-f', str(SCREEN)], input=log, text=True,
                              capture_output=True, check=True).stdout

    def test_counts_sectors_and_never_treats_the_last_sector_as_success(self):
        for phase, color in [('write', 44), ('verify', 46)]:
            output = self.render(phase, 6291456, 6442450944)
            self.assertIn('3072 / 6144 MiB', output)
            self.assertIn(f'\033[0;1;30;{color}m' + ' '*33, output)
            self.assertNotIn('Completed', self.render(phase, 15000000, 6442450944))
        self.assertIn('Completed', self.render('done'))
        self.assertIn('Provisioning failed', self.render('fail'))
        self.assertIn('Preparing the bootloader', self.render('eeprom'))

    def test_run_progress_keeps_the_write_credit_during_verify_and_reserves_done(self):
        size = 5924 * 1048576
        plan = '3 185 147 3 0'
        def percent(phase, sectors, total, weights, elapsed=0):
            # At 108 columns, one cell of the unfilled slate track is one percent.
            frame = self.render(phase, sectors, total, cols=108, plan=weights, elapsed=elapsed)
            self.assertIn('Overall progress', frame)
            track = re.search(r'\033\[0;1;37;45m( +)', frame)
            self.assertIsNotNone(track)
            return 100-len(track[1])

        for phase, mib, expected in [('write', 0, 0), ('write', 5632, 52), ('write', 5924, 55),
                                     ('verify', 0, 55), ('verify', 2962, 77), ('verify', 5924, 99)]:
            output = self.render(phase, mib*2048, size, plan=plan)
            self.assertIn('Overall progress', output)
            self.assertIn(f'{mib} / 5924 MiB', output)
            self.assertEqual(expected, percent(phase, mib*2048, size, plan))
        self.assertEqual(50, percent('write', 2048, 2097152, '0 4 0 0 0'))
        self.assertEqual(99, percent('write', 4096, 2097152, '0 4 0 0 0'))
        self.assertEqual(60, percent('verify', 0, 2097152, '0 6 4 0 0'))
        self.assertEqual(99, percent('postinstall', 0, 0, plan, elapsed=20))
        self.assertIn('Completed', self.render('done', plan=plan))
        self.assertIn('Current step', self.render('write', 2048, 2097152, plan='0 0 0 0 0'))
        self.assertIn('Current step', self.render('verify', 2048, 2097152, plan='bad plan'))

    def test_console_bounds_countdown_and_shortcuts(self):
        for cols, rows in [(72, 23), (80, 25), (120, 40), (128, 23), (168, 36), (240, 67), (480, 135)]:
            for phase in ['waiting_link', 'probing', 'write', 'verify', 'postinstall', 'done', 'fail']:
                output = self.render(phase, 30, 40960, cols=cols, rows=rows, log='kernel: ' + 'x'*240,
                                     plan='3 185 147 3 0')
                self.assertIn('LIVE LOG', output)
                self.assertIn('Alt+F1  Log', output)
                self.assertIn('Alt+F3  Status', output)
                lines = re.split(r'\033\[(\d+);(\d+)H', output)
                for pos in range(1, len(lines), 3):
                    y, x = map(int, lines[pos:pos+2])
                    text = re.sub(r'\033\[[\d;]*[mH]', '', lines[pos+2])
                    self.assertTrue(1 <= y <= rows)
                    self.assertTrue(1 <= x <= cols and x + len(text) - 1 <= cols)
        self.assertIn('Seconds until USB fallback', self.render('waiting_link', 15))
        self.assertIn('Waiting for USB reply (automatic)', self.render('probing', cols=160))
        self.assertIn('Reconnecting USB', self.render('reconnect'))
        self.assertIn('ETHERNET', self.render('verify', link='ethernet'))
        self.assertNotIn('secret', self.render('secret', 'secret', 'secret', 'secret'))

    def test_completed_banner_is_green_and_distinct_from_teal_verification(self):
        palette = dict(re.findall(r'\\033\]P([0-9A-F])([0-9A-F]{6})', VIEWER.read_text()))
        green = bytes.fromhex(palette['2'])
        teal = bytes.fromhex(palette['6'])
        self.assertGreater(green[1]-max(green[0], green[2]), 90)
        self.assertLess(abs(teal[1]-teal[2]), 25)
        self.assertIn('\033[0;1;30;42m' + ' '*66, self.render('done'))

    def test_log_is_beside_or_below_the_progress_and_keeps_the_latest_error(self):
        source = ''.join(f'boot line {i}\n' for i in range(80))
        source += 'mmc0: ' + 'x'*95 + ' Card stuck being busy\nWriting image failed.\n'
        for cols, rows in [(72, 23), (100, 28), (128, 23), (240, 67)]:
            output = self.render('fail', cols=cols, rows=rows, log=source)
            self.assertNotIn('boot line 0', output)
            visible = re.sub(r'\033\[[\d;]*[mH]', '', output)
            self.assertIn('Card stuck being busy', ' '.join(visible.split()))
            self.assertIn('Writing image failed.', output)
            cells = re.split(r'\033\[(\d+);(\d+)H', output)
            def position(needle):
                return next((int(cells[i]), int(cells[i+1])) for i in range(1, len(cells), 3)
                            if needle in cells[i+2])
            title_y, title_x = position('Provisioning failed')
            log_y, log_x = position('LIVE LOG')
            if cols >= 128:
                self.assertGreater(log_x, title_x + len('Provisioning failed'))
            else:
                self.assertGreater(log_y, title_y + 7)

    def test_console_text_is_data_and_request_parameters_stay_out_of_the_panel(self):
        source = ('cmprovision: downloading the script from http://station.example/test?token=hidden\n'
                  'Authorization: Bearer hidden\n'
                  'mmc0: 100% <ok> \033[2J\n'
                  'cmprovision: executing the script\n')
        output = self.render('write', log=source)
        self.assertIn('mmc0: 100% <ok>', output)
        self.assertIn('executing the script', output)
        self.assertNotIn('hidden', output)
        self.assertNotIn('station.example', output)
        self.assertNotIn('<ok> \033[2J', output)

    def test_log_refreshes_while_progress_is_unchanged_and_fails_back_to_text(self):
        # /dev/vcs1 is a flat array of cells, with no row terminators. Its width
        # may differ from tty3. No real console or privileged ioctl in this test.
        with tempfile.TemporaryDirectory() as directory:
            tmp = Path(directory)
            def cells(*lines):
                return ''.join(line.ljust(80) for line in lines)
            (tmp / 'active').write_text('tty1\n')
            (tmp / 'state').write_text('write 1048576 1073741824 usb\n')
            (tmp / 'state-plan').write_text('0 6 4 0 0\n')
            (tmp / 'vcs').write_text(cells('cmprovision: waiting for the network link',
                'cmprovision: downloading the script from https://example.test/'.ljust(80, 'a'),
                'hidden-query-string', 'dwc2: bound driver'))
            (tmp / 'next').write_text(cells('USB not configured, retrying device detection',
                                           'Report to server failed (attempt 1 of 60)'))
            (tmp / 'tty1').touch()
            script = (VIEWER.read_text().replace('/sys/class/tty/tty0/active', 'active')
                      .replace('/run/cmprovision-screen', 'state')
                      .replace('/dev/vcs1', 'vcs').replace('/dev/tty1', 'tty1')
                      .replace('/usr/lib/cmprovision/screen.awk', str(SCREEN)))
            (tmp / 'test.sh').write_text("""
stty() { if [ -t 0 ] || [ ! -f /dev/stdin ]; then echo 28 100; else echo 25 80; fi; }
setlogcons() { echo "kernel $1" >> calls; }
chvt() { echo "tty$1" > active; echo "switch $1" >> calls; }
sleep() {
    if [ -f next ]; then
        mv next vcs
        echo 'write 0 1073741824 usb' > state
    elif [ ! -f changed ]; then
        echo 'verify 0 1073741824 usb' > state
        touch changed
    else
        mv vcs previous
    fi
}
""" + script)
            result = subprocess.run(['busybox', 'sh', 'test.sh'], cwd=tmp, stdin=subprocess.DEVNULL,
                                    capture_output=True, text=True, timeout=4)
            self.assertIn('waiting for the network link', result.stdout)
            self.assertNotIn('hidden-query-string', result.stdout)
            self.assertIn('dwc2: bound driver', result.stdout)
            self.assertIn('Report to server failed', result.stdout)
            self.assertEqual(2, result.stdout.count('Writing image  50%'))
            self.assertNotIn('Writing image  0%', result.stdout)
            self.assertIn('Verifying image  0%', result.stdout)
            self.assertEqual(3, result.stdout.count('Overall progress'))
            self.assertEqual((tmp / 'calls').read_text().splitlines(),
                             ['kernel 1', 'switch 3', 'switch 1', 'kernel 0'])

    def test_display_shell_parses_on_the_module_shell(self):
        subprocess.run(['busybox', 'sh', '-n', str(VIEWER)], check=True)
