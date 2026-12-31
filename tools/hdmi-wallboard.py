#!/usr/bin/python3
"""Optional local HDMI console. Only the small watcher/VT setup runs as root.

The renderer runs as a user of its own and only reads one JSON file; the Artisan reader that keeps that file
current is a separate unit of the web user, without a terminal. No HTTP listener, browser, X server, GPIO writes
or diagnostic requests are involved.
"""
import argparse
import curses
import fcntl
import glob
import grp
import ipaddress
import json
import math
import os
from pathlib import Path
import re
from select import select
import signal
import stat
import struct
import subprocess
import sys
import tempfile
import textwrap
import time

from hdmi_output import connected_outputs, hdmi_resolution
from display_details import failure_summary, transfer_rate, usb_waiting
from display_management import setup_url
from hdmi_rotation import device_cards, unrecognized

CONFIG = Path('/etc/default/cmprovision-wallboard.json')
RUNTIME = Path('/run/cmprovision-wallboard')
UNIT = 'cmprovision-wallboard-display.service'
TTY = '/dev/tty8'
SNAPSHOT = Path('/run/cmprovision-wallboard-data/snapshot.json')
MAX_SNAPSHOT = 2097152
RESCUE_ACCESS = Path('/run/fpms/rescue-wifi-qr.json')
RESCUE_AUTO = RUNTIME / 'rescue-wifi-qr.json'
RESCUE_CLOSED = Path('/run/fpms/rescue-wifi-qr-closed.json')
FIRST_ADMIN = Path('/run/cmprovision-bootstrap/display.json')
RESCUE_STATUS = Path('/run/cmprovision/rescue-wifi.json')
DEBOUNCE = 2   # readings in a row before a connector change counts
CONSOLEBLANK = Path('/sys/module/kernel/parameters/consoleblank')
FONTS = Path('/usr/share/consolefonts')
DEFAULTS = dict(mode='off', palette='warm', view='auto', rotation=12)
WEB_THEMES = {'warm': ('warm', 'dark'), 'warm-light': ('warm', 'light'),
              'neutral': ('neutral', 'dark'), 'neutral-light': ('neutral', 'light')}
PALETTE_ALIASES = {'phosphor': 'warm', 'mono': 'neutral'}
WEB_CSS = Path('/var/lib/cmprovision/resources/css/app.css')
CHOICES = dict(mode=('off', 'auto', 'on'), palette=tuple(WEB_THEMES),
               view=('auto', 'desk', 'map', 'flow', 'engineer'))
STOP = False
SCROLL_SECONDS = .35   # a text that does not fit runs one column per step
MARQUEE_REST = 4       # steps it rests at each end


def valid_config(data):
    if not isinstance(data, dict) or set(data) != set(DEFAULTS):
        raise ValueError('Expected mode, palette, view and rotation.')
    data = dict(data)
    if isinstance(data['palette'], str):
        data['palette'] = PALETTE_ALIASES.get(data['palette'], data['palette'])
    for key, choices in CHOICES.items():
        if data[key] not in choices:
            raise ValueError('Invalid ' + key)
    if type(data['rotation']) is not int or not 5 <= data['rotation'] <= 60:
        raise ValueError('Invalid rotation')
    return dict(data)


def read_config(path=CONFIG):
    try:
        return valid_config(json.loads(path.read_text(encoding='utf-8')))
    except (OSError, ValueError, TypeError):
        return dict(DEFAULTS)  # malformed settings fail closed


def atomic_json(path, data, private=False):
    # Both directories are root-owned. Never open a writable application path as root.
    fd, name = tempfile.mkstemp(prefix='.wallboard-', dir=path.parent)
    try:
        with os.fdopen(fd, 'w', encoding='utf-8') as out:
            json.dump(data, out)
            out.write('\n')
            out.flush()
            os.fsync(out.fileno())
            os.fchmod(out.fileno(), 0o640 if private else 0o644)
            if private:
                os.fchown(out.fileno(), 0, grp.getgrnam('cmprovision-wallboard').gr_gid)
        os.replace(name, path)
    finally:
        if os.path.exists(name):
            os.unlink(name)


def hdmi_connected(root=Path('/sys/class/drm')):
    return next(connected_outputs(root), None) is not None


def wanted(config, connected, first_setup=False):
    return config['mode'] == 'on' or (connected and (first_setup or config['mode'] == 'auto'))


def systemctl(*args):
    try:
        return subprocess.run(['/usr/bin/systemctl', *args, UNIT], timeout=15,
                              stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode == 0
    except (OSError, subprocess.TimeoutExpired):
        return False


def watch():
    RUNTIME.mkdir(mode=0o755, exist_ok=True)
    last_state = None
    last_check = 0
    active = False
    connected = hdmi_connected()
    candidate, count = connected, 0
    fresh = True            # the next start is a new connection (or boot), not a retry: only that may take the console
    failures, retry_at = 0, 0.0
    rescue_qr = AutomaticRescueQr()
    try:
        while not STOP:
            config = read_config()
            # A cable or a TV in standby flaps for a moment: a change counts after DEBOUNCE equal readings in a row.
            reading = hdmi_connected()
            if reading == connected:
                candidate, count = connected, 0
            else:
                count = count + 1 if reading == candidate else 1
                candidate = reading
                if count >= DEBOUNCE:
                    connected, count = reading, 0
            desired = wanted(config, connected, FIRST_ADMIN.is_file())
            rescue_qr.poll(wanted(config, connected))
            now = time.monotonic()
            if desired != active or now - last_check >= 10:
                active = systemctl('is-active', '--quiet')
                if active:
                    fresh, failures = False, 0
                if desired and not active:
                    if now >= retry_at:
                        if fresh:
                            (RUNTIME / 'switch-requested').write_text('1', encoding='ascii')
                            fresh = False
                        active = systemctl('start')
                        failures = 0 if active else failures + 1
                        retry_at = now + (10 if failures < 3 else 60)   # a unit that keeps failing is not hammered
                elif not desired and active:
                    systemctl('stop')
                    active = systemctl('is-active', '--quiet')
                if not desired:
                    fresh, failures = True, 0
                last_check = now
            state = dict(state='displaying' if active else ('error' if desired else ('off' if config['mode'] == 'off' else 'waiting for display')),
                         connected=connected, mode=config['mode'])
            if active and desired:
                configure_console(framebuffer_size())
                if connected and (pixels := hdmi_resolution()):
                    state['resolution'] = '%dx%d' % pixels
            if state != last_state:
                atomic_json(RUNTIME / 'status.json', state)
                print('HDMI wallboard: ' + state['state'], flush=True)
                last_state = state
            time.sleep(2)
    finally:
        rescue_qr.close()
        systemctl('stop')
        atomic_json(RUNTIME / 'status.json', dict(state='stopped', connected=hdmi_connected()))


def active_vt():
    try:
        return Path('/sys/class/tty/tty0/active').read_text().strip()
    except OSError:
        return ''


def framebuffer_size(device=Path('/dev/fb0')):
    """Visible pixels, not virtual_size, which can include offscreen buffers."""
    try:
        with device.open('rb', buffering=0) as fb:
            info = bytearray(160)  # struct fb_var_screeninfo
            fcntl.ioctl(fb.fileno(), 0x4600, info)  # FBIOGET_VSCREENINFO, read only
        width, height = struct.unpack_from('=2I', info)
        return (width, height) if 320 <= width <= 16384 and 240 <= height <= 16384 else None
    except OSError:
        return None


def font_candidates(pixels):
    # Keep >=38 text rows and >=100 columns for diagnostics plus the footer.
    # Prefer native glyphs over doubled ones of the same height.
    base = [(6, 12), (8, 14), (8, 16), (10, 18), (10, 20), (11, 22), (12, 24), (14, 28), (16, 32)]
    choices = []
    for width, height in base:
        # Same Terminus ASCII glyphs/metrics; this map also has U+2580/U+2584 for QR.
        # Lat15 and Uni2 omit those two half-blocks even though they have U+2588.
        name = 'CyrKoi-Terminus%d%s.psf.gz' % (height, ('x%d' % width) if height not in (14, 16) else '')
        for scale in (1, 2):
            fw, fh = width * scale, height * scale
            if (pixels and pixels[0] // fw >= 100 and pixels[1] // fh >= 38) or (not pixels and fh <= 28):
                choices.append(dict(name=name, double=scale == 2, width=fw, height=fh))
    return sorted(choices, key=lambda f: (-f['height'], f['double'], -f['width']))


def configure_console(pixels, force=False):
    """Root watcher adjusts only tty8's font; never switches the active VT here."""
    resolution = '%dx%d' % pixels if pixels else 'unknown'
    path = RUNTIME / 'layout.json'
    try:
        previous = json.loads(path.read_text())
        if not force and isinstance(previous, dict) and previous.get('resolution') == resolution and previous.get('format') == 2:
            return previous
    except (OSError, ValueError):
        pass
    result = dict(resolution=resolution, font='system default', format=2)
    for font in font_candidates(pixels):
        file = FONTS / font['name']
        if not file.is_file():
            continue
        command = ['/usr/bin/setfont', '-C', TTY] + (['-d'] if font['double'] else []) + [str(file)]
        try:
            applied = subprocess.run(command, capture_output=True, timeout=5).returncode == 0
        except (OSError, subprocess.TimeoutExpired):
            applied = False
        if applied:
            result.update(font=font['name'], double=font['double'], cell=[font['width'], font['height']])
            break
    # Remember a fallback too: older kernels rejecting tall fonts must not be
    # retried every two seconds. A new connection/resolution retries selection.
    atomic_json(path, result)
    print('HDMI layout: ' + json.dumps(result), flush=True)
    return result


def claim():
    RUNTIME.mkdir(mode=0o755, exist_ok=True)
    previous = active_vt()
    if previous.startswith('tty') and previous[3:].isdigit() and previous != 'tty8':
        (RUNTIME / 'previous-vt').write_text(previous, encoding='ascii')
    # Font is local to tty8; other virtual terminals retain the administrator's font.
    configure_console(framebuffer_size(), force=True)
    # The console is taken only when the watcher asked for it: a new connection or a boot. A restart after a crash or an
    # upgrade must not pull the administrator off tty1.
    flag = RUNTIME / 'switch-requested'
    switch = flag.exists()
    flag.unlink(missing_ok=True)
    if switch:
        subprocess.run(['/usr/bin/chvt', '8'], check=True, timeout=5)
    # Keep the unattended display from blanking. The interval the administrator had is remembered once: the kernel
    # parameter is the live value this very escape sequence zeroes, so release() could not read it back afterwards.
    saved = RUNTIME / 'consoleblank'
    if not saved.exists():
        try:
            saved.write_text(CONSOLEBLANK.read_text().strip(), encoding='ascii')
        except OSError:
            pass
    with open(TTY, 'w') as tty:
        tty.write('\x1b[9;0]')


def release():
    try:
        saved = RUNTIME / 'consoleblank'
        try:
            interval = int(saved.read_text())
        except (OSError, ValueError):
            interval = int(CONSOLEBLANK.read_text())
        with open(TTY, 'w') as tty:
            tty.write('\x1b[0m\x1b]R')  # restore tty8's system palette even after a killed renderer
            tty.write('\x1b[9;%d]' % min(60, math.ceil(interval / 60)))
        saved.unlink(missing_ok=True)
        previous = (RUNTIME / 'previous-vt').read_text().strip()
        if active_vt() == 'tty8' and previous.startswith('tty') and previous[3:].isdigit() and 1 <= int(previous[3:]) <= 63:
            subprocess.run(['/usr/bin/chvt', previous[3:]], check=False, timeout=5)
    except (OSError, ValueError, subprocess.TimeoutExpired):
        pass


def safe(value):
    """All external text is single-line printable ASCII, including escape/C1/combining characters."""
    return ''.join(c if 32 <= ord(c) < 127 else ' ' for c in str(value if value is not None else ''))


def duration(value):
    if value is None:
        return '--'
    value = max(0, int(value))
    return '%d:%02d' % (value // 60, value % 60)


def size(value):
    return '--' if value is None else '%.2f GiB' % (float(value) / 1073741824)


def age(value, now):
    return '--' if value is None else str(max(0, int(now - value))) + 's ago'


def snapshot_stale(data, now):
    generated = data.get('generated_at')
    return not generated or now - generated > 10


class Canvas:
    def __init__(self, cols, rows, step=0):
        self.usb_waiting = []
        self.cols, self.rows = cols, rows
        self.step = step      # which step of the scrolling texts this frame is
        self.scrolls = False  # something did not fit: the screen is redrawn every step
        self.cells = [[(' ', 'fg') for _ in range(cols)] for _ in range(rows)]

    def text(self, x, y, text, ink='fg', width=None):
        if not 0 <= y < self.rows:
            return
        value = safe(text)
        width = max(0, min(self.cols - x, width if width is not None else self.cols - x))
        if len(value) > width:
            value = value[:max(0, width - 1)] + ('~' if width else '')
        for i, char in enumerate(value):
            if 0 <= x + i < self.cols:
                self.cells[y][x + i] = (char, ink)

    def marquee(self, x, y, text, width, ink='fg'):
        """Text that fits is drawn as it is. A longer one runs through its column: it rests at the start, moves one
        column a step, rests at the end and starts over; the last column says '>' while there is more to come."""
        value = safe(text)
        width = max(0, min(self.cols - x, width))
        if len(value) <= width:
            return self.text(x, y, value, ink, width)
        self.scrolls = True
        shown = max(1, width - 1)
        last = len(value) - shown
        offset = min(max(self.step % (last + 2 * MARQUEE_REST) - MARQUEE_REST, 0), last)
        self.text(x, y, value[offset:offset + shown] + ('>' if offset < last else ' '), ink, width)

    def line(self, y, x=0, width=None):
        self.text(x, y, '-' * (width or self.cols), 'dim')

    def box(self, x, y, width, height, title):
        self.text(x, y, '+' + '-' * (width - 2) + '+', 'dim')
        self.text(x, y + height - 1, '+' + '-' * (width - 2) + '+', 'dim')
        for row in range(y + 1, y + height - 1):
            self.text(x, row, '|', 'dim')
            self.text(x + width - 1, row, '|', 'dim')
        self.text(x + 2, y, ' ' + safe(title)[:width - 6] + ' ', 'accent')

    def wrap(self, x, y, text, width, limit=2, ink='fg'):
        lines = textwrap.wrap(safe(text), width=max(1, width), break_long_words=True) or ['--']
        for i, line in enumerate(lines[:limit]):
            self.text(x, y + i, line, ink, width)

    def plain(self):
        return '\n'.join(''.join(c for c, _ in row).rstrip() for row in self.cells)


SMALL = {'C': [' ##', '#  ', ' ##'], 'M': ['# #', '###', '# #'], 'P': ['## ', '###', '#  '],
         'R': ['## ', '###', '# #'], 'O': ['###', '# #', '###'], 'V': ['# #', '# #', ' # '],
         'I': ['###', ' # ', '###'], 'S': [' ##', ' # ', '## '], 'N': ['## ', '# #', '# #'],
         'F': ['###', '## ', '#  '], 'A': [' # ', '###', '# #'], 'L': ['#  ', '#  ', '###'],
         'W': ['# #', '###', '###'], 'T': ['###', ' # ', ' # '], 'D': ['## ', '# #', '## '],
         'E': ['###', '## ', '###'], 'Y': ['# #', ' # ', ' # '], 'B': ['## ', '###', '## ']}
CHIP = ['    .--------------------.', ' +--|    WLAN Pi M4+     |--+',
        ' |  +--------------------+ |', ' |                         |',
        '[USB]  .------------.   [ETH]', ' |     |    CM4     |      |',
        ' |     | .--------. |      |', ' |     | |  eMMC  | |      |',
        " |     | '--------' |      |", " |     '------------'      |", ' +--+--+--+--+--+--+--+--+--+',
        '    |  |  |  |  |  |  |  |']
INK = {'ok': 'good', 'run': 'run', 'verify': 'verify', 'fail': 'fail', 'stale': 'warn', 'unknown': 'dim',
       'recognized': 'accent', 'unrecognized': 'warn'}


def module_ink(module):
    from display_details import display_state
    return INK.get(display_state(module), 'dim')


def identity(module):
    """The line under a module's name: its MAC under a host name; its serial under a name that already is the MAC."""
    if module.get('state') in ('recognized', 'unrecognized'):
        return safe(module.get('mac'))
    if module.get('hostname'):
        return safe(module.get('mac') or module.get('serial'))
    return 'S/N ' + safe(module.get('serial')) if module.get('mac') else safe(module.get('serial'))


def phase(module):
    if module.get('state') == 'unrecognized':
        return 'UNRECOGNIZED'
    if module.get('state') == 'quiet':
        return 'LINK ONLY'
    if module.get('state') == 'recognized':
        return 'OUR SENSOR'
    if module.get('state') == 'stale':
        return 'NO REPORT'
    if module.get('slow_write'):
        return 'SLOW WRITE'
    return safe(module.get('phase', 'unknown')).upper()


def slow_suffix(m):
    """' / SLOW +3:20': the run is that long past what the finished modules of its batch took; empty for a module that is not slow."""
    return (' / SLOW +' + duration(m['slow'])) if m.get('slow') and not m.get('slow_write') else ''


def progress_text(m):
    """63% / 25.0 MiB/s / ETA 1:00 of a module that writes, as the device card says it; None when it has no percent or is done."""
    if m.get('percent') is None or m.get('phase') in ('done', 'ready', 'failed'):
        return None
    return ' / '.join(filter(None, (str(m['percent']) + '%', run_timing(m)))) + slow_suffix(m)


def run_timing(module):
    """ETA includes the OS report when required, even when no byte counter is running."""
    speed = '%.1f MiB/s' % (module['speed'] / 1048576) if module.get('speed') else ''
    eta = 'ETA ' + duration(module['eta']) if module.get('eta') is not None else ''
    return ' / '.join(filter(None, (speed, eta)))


def rescue_banner(data):
    value = data.get('rescue_wifi')
    if not isinstance(value, dict) or not (value.get('enabled') is True or value.get('active') is True):
        return ''
    state = value.get('state')
    label = state.upper() if state in ('off', 'standby', 'waiting', 'starting', 'active', 'recovery', 'stopping', 'paused', 'fault', 'unavailable') else 'UNAVAILABLE'
    parts = ['AP ' + label]
    if value.get('active') is True:
        parts += [safe(value.get('ssid')), safe(value.get('address'))]
        clients = value.get('clients')
        parts.append((str(clients) if type(clients) is int and 0 <= clients <= 512 else '?') + ' clients')
    elif type(value.get('remaining')) is int and 0 <= value['remaining'] <= 3600:
        parts.append(duration(value['remaining']))
    return ' / '.join(parts)


def link_summary(label, link):
    parts = [label + ' ' + safe(link.get('name') or '?')]
    if not link.get('up'):
        parts.append('DOWN')
    elif link.get('kind') == 'wifi':
        ssid = link.get('ssid')
        parts.append('Wi-Fi' + (' "' + safe(ssid) + '"' if ssid else ''))
        signal = link.get('signal')
        parts.append(('%g dBm' % signal) if type(signal) in (int, float) and -127 <= signal <= 0 else 'signal ?')
    else:
        speed = link.get('speed')
        rate = ''
        if type(speed) in (int, float) and 0 < speed <= 1000000:
            rate = '%g Gb/s' % (speed / 1000) if speed >= 1000 else '%g Mb/s' % speed
        parts.append('UP' + (' ' + rate if rate else ' / speed ?' if link.get('kind') == 'ethernet' else ''))
    parts.append(safe(link.get('address')) if link.get('address') else 'no IP')
    return ' / '.join(parts)


def network_segments(data):
    station = data.get('station')
    if not isinstance(station, dict):
        return [], False
    uplink = station.get('uplink') if isinstance(station.get('uplink'), dict) else {}
    links = [link for link in (station.get('links') or [])[:32] if isinstance(link, dict) and isinstance(link.get('name'), str)]
    rescue = data.get('rescue_wifi')
    ap = rescue.get('device') if isinstance(rescue, dict) and rescue.get('active') is True else None
    standby = station.get('standby_wifi')
    device = uplink.get('device')
    connected = uplink.get('state') in ('wifi', 'wired') and device and device != ap
    seen, segments = set(), []
    if connected:
        original = next((link for link in links if link['name'] == device), {})
        primary = dict(original, name=device, kind='wifi' if uplink['state'] == 'wifi' else 'ethernet',
                       up=original.get('up', True), ssid=uplink.get('ssid'), signal=uplink.get('signal'),
                       address=uplink.get('address'), speed=uplink.get('speed'))
        segments.append(link_summary('UPLINK', primary))
        seen.add(device)
    else:
        segments.append('UPLINK / no default route' + (' / Wi-Fi disconnected' if uplink.get('state') == 'wifi_down' else ''))
    for link in sorted(links, key=lambda link: ({'stand':0, 'backup':1}.get(link.get('role'), 2), link['name'])):
        if link['name'] in seen or link['name'] == ap or not link.get('up') and link.get('role') != 'stand':
            continue
        # A disconnected radio can still report carrier. Real routes and readings take precedence.
        if (link['name'] == standby and link.get('role') == 'other' and link.get('kind') == 'wifi'
                and not link.get('ssid') and not link.get('address') and link.get('signal') is None):
            continue
        label = {'stand':'STAND', 'backup':'BACKUP'}.get(link.get('role'), 'LINK')
        segments.append(link_summary(label, link))
        seen.add(link['name'])
    if isinstance(standby, str) and standby and standby != ap and standby not in seen:
        segments.append('BACKUP ' + safe(standby) + ' / Wi-Fi / Standby')
    return segments, bool(connected)


def network_strip(c, data, y, limit=2):
    segments, connected = network_segments(data)
    lines = []
    for segment in segments:
        if lines and (len(lines[-1]) + len(segment) + 3 <= c.cols or len(lines) == limit):
            lines[-1] += ' | ' + segment
        else:
            lines.append(segment)
    for offset, line in enumerate(lines):
        c.marquee(0, y + offset, line, c.cols, 'fg' if connected else 'warn')
    return len(lines)


def header(c, data, now):
    from display_details import usb_prep_label

    c.usb_waiting = usb_waiting(data, now)
    counts = data.get('counts', {})
    rescue = rescue_banner(data)
    label = usb_prep_label(data, now, compact=True)
    unr = len(unrecognized(data))
    prep = f'[{label}]' if label else ''
    if c.cols >= 100:
        # Six columns by three rows are roughly square in a console font.
        # Keep the web mark's simple cm tile; the name is ordinary readable text.
        for row, line in enumerate(['.----.', '| cm |', "'----'"]):
            c.text(0, row, line, 'accent')
        # The name sits on the middle row of the three-row mark, two columns from it.
        c.text(8, 1, 'cmprovision', 'fg')
        c.text(21, 1, 'PROVISIONING STAND', 'dim')
        x = c.cols - (40 if unr else 36)
        if prep:
            c.text(42, 1, prep, 'warn')
        c.text(x, 0, safe(data.get('host')) + ' / HDMI', 'dim')
        count_line = ('LOCAL %02d  OURS %02d  DONE %02d' % (len(data.get('modules', [])), len(data.get('recognized', [])), counts.get('done', 0))) if data.get('recognized') else ('ON STAND %02d   DONE %02d' % (len(data.get('modules', [])), counts.get('done', 0)))
        c.text(x, 1, count_line, 'good')
        if unr:
            c.text(x + len(count_line) + 2, 1, 'UNR %d' % unr, 'warn')
        c.text(x, 2, 'RUN %02d  FAIL %02d  STALE %02d' % (counts.get('running', 0), counts.get('failed', 0), counts.get('stale', 0)), 'warn')
        if rescue:
            c.text(0, 3, rescue, 'accent' if data['rescue_wifi'].get('active') else 'warn')
        c.text(0, 4, 'PROJECT: ' + safe(data.get('project') or 'none active'), 'fg', c.cols - 32)
        c.text(c.cols - 30, 4, 'UPDATED ' + age(data.get('generated_at'), now), 'dim')
        height = network_strip(c, data, 5) if c.rows >= 30 else 0
        c.line(5 + height)
        return 7 + height
    host_width = c.cols - len(prep) - 1 if prep else c.cols
    c.text(0, 0, '[cm] cmprovision // ' + safe(data.get('host', 'HDMI')), 'accent', host_width)
    if prep:
        c.text(c.cols - len(prep), 0, prep, 'warn')
    c.text(0, 1, 'PROJECT: ' + safe(data.get('project') or 'none active'), 'dim')
    local = ('LOCAL %d / OURS %d' % (len(data.get('modules', [])), len(data.get('recognized', [])))) if data.get('recognized') else ('ON STAND %d' % len(data.get('modules', [])))
    if unr:
        local += ' / UNR %d' % unr
    summary = local + ' / DONE %d / RUN %d / FAIL %d / STALE %d' % (
        counts.get('done', 0), counts.get('running', 0), counts.get('failed', 0), counts.get('stale', 0))
    c.text(0, 2, summary if len(summary) <= c.cols else summary.replace(' / ', ' '), 'warn')
    if rescue:
        c.text(0, 3, rescue, 'accent' if data['rescue_wifi'].get('active') else 'warn')
    y = 4 if rescue else 3
    height = network_strip(c, data, y) if c.rows >= 30 else 0
    c.line(y + height)
    return y + height + 2


def port_mark(port, modules):
    found = [m for m in modules if m['serial'] in port.get('serials', [])]
    if found:
        m = sorted(found, key=lambda m: ['fail', 'stale', 'run', 'unknown', 'ok'].index(m['state']))[0]
        mark = 'WAIT' if m['state'] == 'stale' else ('FAIL' if m['state'] == 'fail' else
                ('DONE' if m['state'] == 'ok' else (str(m['percent']) + '%' if m.get('percent') is not None else phase(m)[:4])))
        return mark, module_ink(m)
    # A free port stays a quiet empty frame, with its number: the panel keeps its shape and nothing flickers on it
    if port.get('state') == 'uplink':
        if port.get('server'):
            return ' cm', 'accent'   # this station uses its web accent; a neighbour keeps the neutral palette
        if port.get('station'):
            return ' cm', 'dim'
    return {'free': ('', 'dim'), 'uplink': ('UP', 'dim'), 'unrecognized': ('UNR', 'warn'),
            'quiet': ('LNK', 'warn'), 'boot': ('BOOT', 'run'), 'recognized': ('OURS', 'accent')}.get(port.get('state'), ('?', 'dim'))


def port_pitch(switch):
    # Snapshots without physical readings use the original single-line port frames.
    return 24 if 'serial' in switch or any(
        'link_up' in p or 'poe_state' in p or 'endpoint' in p
        for group in switch.get('blocks', []) for p in group['ports']) else 10


def banks(switch, width):
    """Keep columns of verified banks in their physical order, splitting only between columns."""
    result = []
    pitch = port_pitch(switch)
    max_columns = max(1, width // pitch)
    for block in switch.get('blocks', []):
        rows = max(1, min(2, int(block['rows'])))
        ports = block['ports']
        for start in range(0, len(ports), max_columns * rows):
            part = ports[start:start + max_columns * rows]
            result.append(dict(label=block['label'], rows=rows, ports=part,
                               width=math.ceil(len(part) / rows) * pitch, height=2 + rows * 3))
    return result


def port_pages(switch, width, height):
    pages, page, x, y, line_height = [], [], 0, 0, 0
    for bank in banks(switch, width):
        if x + bank['width'] > width:
            x, y, line_height = 0, y + line_height + 1, 0
        if page and y + bank['height'] > height:
            pages.append(page)
            page, x, y, line_height = [], 0, 0, 0
        page.append((x, y, bank))
        x += bank['width'] + 1
        line_height = max(line_height, bank['height'])
    if page:
        pages.append(page)
    # Single-row uplink banks sit at the bottom of the physical front panel.
    # Align each wrapped line independently, retaining the column order.
    pages = [[(x, y + max(b['height'] for _, by, b in page if by == y) - bank['height'], bank)
              for x, y, bank in page] for page in pages]
    return pages or [[]]


# The sideways front spans 17 half-pitches including the width of the last socket.
# Each socket needs seven characters for [10GE4] and a one-character separator.
INDUSTRIAL_GUTTER = 9
INDUSTRIAL_MIN_WIDTH = 4 + INDUSTRIAL_GUTTER + 17 * 8 // 2


def industrial_ports(c, x, y, width, height, switch, tick, by_serial, by_location, host):
    from display_details import faceplate_port_label, landscape_pitch, switch_rows
    from hdmi_port_info import link_reading, port_endpoint, power_reading
    span = 16 if width >= INDUSTRIAL_MIN_WIDTH else 8
    pages = 16 // span
    page = tick % pages
    available = width - 4 - INDUSTRIAL_GUTTER
    tile_width = 2 * available // (span + 1) - 1
    left = x + 2
    caption = ['S/N ' + (safe(switch.get('serial')) or 'unknown')]
    caption.extend(f'{label} {safe(value)}' for label, value in switch_rows(switch))
    c.marquee(left, y + 1, ' · '.join(caption), width - 4, 'dim')

    # Two offline summaries can leave just six rows above the navigation hint.
    fiber_link_row = height >= 10
    power_row = height >= 11
    fiber_y = y + 2
    copper_y = fiber_y + 2 + int(fiber_link_row) + int(height >= 12)
    copper, fiber = switch['blocks']
    for block, is_copper, top in ((fiber, False, fiber_y), (copper, True, copper_y)):
        c.text(left, top, 'RJ45' if is_copper else 'SFP+', 'dim')
        c.text(left, top + 1, 'Device' if is_copper or fiber_link_row else 'ID/Link', 'dim')
        if is_copper or fiber_link_row:
            c.text(left, top + 2, 'Link/PoE' if is_copper and not power_row else 'Link', 'dim')
        if is_copper and power_row:
            c.text(left, top + 3, 'PoE', 'dim')
        for port in block['ports']:
            # Rotating the original two columns counterclockwise makes panel_y the horizontal axis.
            offset = port['panel_y'] - page * span
            if not 0 <= offset < span:
                continue
            if pages == 1:
                offset = landscape_pitch(port)
            px = left + INDUSTRIAL_GUTTER + int(offset * available // (span + 1))
            members = [by_serial[s] for s in port.get('serials', []) if s in by_serial]
            observed = by_location.get(switch['name'] + ' ' + port['name'])
            mark, ink = port_mark(port, members)
            label = faceplate_port_label(port, switch.get('model'))
            c.text(px, top, '[' + label.center(tile_width - 2) + ']', ink, tile_width)
            endpoint = port_endpoint(port, host, modules=members, observed=observed) or mark.strip() or '-'
            link = link_reading(port)[0]
            reading_ink = 'dim'
            if is_copper:
                power, power_ink = power_reading(port)
                reading_ink = {'bad': 'fail', 'warn': 'warn'}.get(power_ink, 'dim')
                if power_row:
                    c.marquee(px, top + 3, power, tile_width, reading_ink)
                    reading_ink = 'dim'
                else:
                    link += '/' + power
            if is_copper or fiber_link_row:
                c.marquee(px, top + 2, link, tile_width, reading_ink)
                rate = transfer_rate(members[0], port=port) if members else ''
                if rate and len(link) + 1 + len(rate) <= tile_width:
                    c.text(px + tile_width - len(rate), top + 2, rate, ink)
            else:
                endpoint += ' / ' + link
            c.marquee(px, top + 1, endpoint, tile_width, 'fg')
    return page, pages


def ports(c, x, y, width, height, switches, modules, tick, host=None, observations=()):
    """Draw the current panel and return the bracket-key hint when it has another page."""
    from hdmi_port_info import industrial_columns
    if not switches:
        c.box(x, y, width, height, 'PORTS')
        c.wrap(x + 2, y + 2, 'No managed switch configured. Device cards use recent module reports.', width - 4, 3, 'dim')
        return
    offline = [s for s in switches if s.get('answering') is False]
    switches = [s for s in switches if s.get('answering') is not False]
    if offline:
        limit = min(height,2) if switches else height
        start = (tick % math.ceil(len(offline)/limit))*limit
        for sw in offline[start:start+limit]:
            fields = ['OFFLINE', sw.get('name') or sw.get('host'), sw.get('model'),
                      'S/N '+safe(sw['serial']) if sw.get('serial') else None]
            c.marquee(x+1,y,' / '.join(safe(v) for v in fields if v),width-2,'warn')
            y, height = y+1, height-1
    if not switches:
        return
    switch = switches[tick % len(switches)]
    title = '%s / %s' % (switch['name'], switch.get('model') or 'automatic layout')
    c.box(x, y, width, height, title)
    pitch = port_pitch(switch)
    by_serial = {m['serial']: m for m in modules if m.get('serial')}
    by_location = {}
    if sum(s['name'] == switch['name'] for s in switches) == 1:
        for device in observations:
            label = device.get('port')
            by_location[label] = None if label in by_location else device
    if industrial_columns(switch):
        page_no, page_count = industrial_ports(c,x,y,width,height,switch,tick//len(switches),by_serial,by_location,host)
        banks_on_page = []
    else:
        pages = port_pages(switch,width-4,height-4)
        page_count = len(pages)
        page_no = (tick//len(switches)) % page_count
        banks_on_page = pages[page_no]
        if pitch > 10:
            from hdmi_port_info import link_reading, port_endpoint, power_reading
            c.marquee(x+2,y+1,'S/N '+(safe(switch.get('serial')) or 'unknown'),width-4,'dim')
    for bx, by, bank in banks_on_page:
        c.text(x + 2 + bx, y + 2 + by, bank['label'], 'dim', bank['width'])
        for i, port in enumerate(bank['ports']):
            px, py = x + 2 + bx + (i // bank['rows']) * pitch, y + 3 + by + (i % bank['rows']) * 3
            members = [by_serial[s] for s in port.get('serials', []) if s in by_serial]
            mark, ink = port_mark(port, members)
            number = str(port.get('number') if port.get('number') is not None else port['name'])
            if pitch > 10:
                link, _ = link_reading(port)
                power, power_ink = power_reading(port)
                observed = by_location.get(switch['name'] + ' ' + port['name'])
                endpoint = port_endpoint(port, host, modules=members, observed=observed)
                if not endpoint and (port.get('link_up') is True or power_ink == 'good'):
                    endpoint = 'No ID'
                title = number + ' ' + mark.strip()
                rate = transfer_rate(members[0], port=port) if members else ''
                if rate and len(title) + 1 + len(rate) <= pitch-3:
                    title += ' ' + rate
                c.text(px, py, '[' + title[:pitch-3].ljust(pitch-3) + ']', ink)
                c.marquee(px+1, py+1, endpoint, pitch-2, 'fg')
                reading_ink = {'bad': 'fail', 'warn': 'warn'}.get(power_ink, 'dim')
                c.marquee(px+1, py+2, 'Link ' + link + '  PoE ' + power, pitch-2, reading_ink)
                continue
            c.text(px, py, '.-------.', 'dim')
            c.text(px, py + 1, '|%s|' % (number + ' ' + mark)[:7].ljust(7), ink)
            c.text(px, py + 2, "'-------'", 'dim')
    if page_count > 1 or len(switches) > 1:
        label = 'SWITCH %d/%d / PORT PAGE %d/%d' % (
            tick % len(switches) + 1, len(switches), page_no + 1, page_count)
        if len(switches) > 1:
            label += ' / Next: ' + safe(switches[(tick + 1) % len(switches)]['name'])
        c.marquee(x + 2, y + height - 2, label, width - 4, 'dim')
        return '[ ] switches' if len(switches) > 1 else '[ ] port pages'


def storage_ink(module):
    from display_details import emmc_ink
    ink = emmc_ink(module.get('hardware'))
    return {'bad': 'fail', 'muted': 'dim'}.get(ink, ink)


def storage_label(hw):
    # Text consoles can have only eight colours, with accent shared by the theme.
    from display_details import emmc_ink, emmc_label
    return ('Critical · ' if emmc_ink(hw) == 'accent' else '') + emmc_label(hw)


def hardware_lines(module):
    """Display the server's interpretation, including unknowns; never infer a SKU in a renderer."""
    hw = module.get('hardware')
    if not isinstance(hw, dict) or not hw:
        return []
    value = lambda key: safe(hw.get(key)) or 'Unknown'
    model = value('model').removeprefix('Raspberry Pi ')
    return [model + ' / Rev ' + value('revision'),
            'RAM ' + value('ram') + ' / eMMC ' + (safe(storage_label(hw)) or 'Unknown'),
            'Wi-Fi ' + value('wifi'), 'SKU ' + value('sku')]


def detail(c, x, y, width, module, now, height=15):
    if module is None:
        if c.usb_waiting:
            usb = c.usb_waiting[0]
            c.wrap(x, y, usb['identity'] + ' / ' + usb['detail'], width, 4, 'warn')
        else:
            c.wrap(x, y, 'Waiting for a connected module. Plug Ethernet into the provisioning switch.', width, 4, 'dim')
        return
    ink = 'warn' if module.get('slow_write') else module_ink(module)
    if module.get('state') in ('recognized', 'unrecognized'):
        c.marquee(x, y, module['name'], width, 'accent')
        c.text(x, y + 1, identity(module), 'dim', width)
        c.marquee(x, y + 2, module['port'], width, 'dim')
        c.text(x, y + 4, phase(module), ink, width)
        c.wrap(x, y + 6, module.get('detail') or ('Verified sensor' if module['state'] == 'recognized' else ''), width, 3, 'fg')
        return
    hardware = hardware_lines(module)
    if hardware and height < 15:
        # Short card / narrow terminal: keep state and all hardware inside the available rows.
        c.marquee(x, y, module['name'], width, 'accent')
        c.text(x, y + 1, identity(module), 'dim', width)
        c.marquee(x, y + 2, module['port'], width, 'dim')
        c.text(x, y + 3, phase(module), ink, width)
        result = failure_summary(module) or progress_text(module)
        c.marquee(x, y + 4, result or 'CYCLE ' + duration(module.get('cycle')), width, ink)
        for offset, line in enumerate(hardware):
            c.marquee(x, y + 5 + offset, line, width, storage_ink(module) if offset == 1 else 'fg')
        if height > 10 and module.get('advice'):
            c.wrap(x, y + 10, 'NEXT: ' + module['advice'], width, height - 10, 'warn')
        return
    c.marquee(x, y, module['name'], width, 'accent')
    c.text(x, y + 1, identity(module), 'dim', width)
    c.marquee(x, y + 2, module['port'], width, 'dim')
    if module.get('hostname'):
        c.text(x, y + 3, 'S/N ' + safe(module.get('serial')), 'dim', width)
    c.text(x, y + 4, phase(module), ink, width)
    pct = module.get('percent')
    if pct is not None:
        bar_width = max(10, min(width - 8, 36))   # room for '[', '] ' and '100%'
        fill = round(bar_width * max(0, min(100, pct)) / 100)
        c.text(x, y + 5, '[' + '#' * fill + '.' * (bar_width - fill) + '] ' + str(pct) + '%', ink, width)
    c.text(x, y + 7, run_timing(module) or 'CYCLE ' + duration(module.get('cycle')), 'fg', width)
    diag = module.get('diagnostics')
    c.text(x, y + 9, ('DIAG: ' + diag['source'] + ' / ' + age(diag['received_at'], now)) if diag else 'DIAG: no snapshot', 'dim', width)
    detail = failure_summary(module) or module.get('detail')
    if detail:
        c.wrap(x, y + 10, detail, width, 1 if module.get('hardware') else 2, ink)
    for offset, line in enumerate(hardware):
        c.marquee(x, y + 11 + offset, line, width, storage_ink(module) if offset == 1 else 'fg')


def desk(c, data, module, now, tick, switch_offset=0, show_device_card=True):
    from hdmi_port_info import industrial_columns
    y = header(c, data, now)
    switches = data.get('switches', [])
    observations = data.get('recognized', []) + data.get('unknown', [])
    # Fit compact physical panels beside a readable card; larger banks paginate.
    natural = max((INDUSTRIAL_MIN_WIDTH if industrial_columns(s) else
                   sum(math.ceil(len(b['ports']) / max(1, b['rows'])) for b in s['blocks']) * port_pitch(s)
                   + max(0, len(s['blocks']) - 1) + 4 for s in switches if s.get('answering') is not False), default=0)
    width = max(30, min(c.cols - 42, max(round(c.cols * 0.60), natural)))
    height = min(17, max(11, c.rows - y - 10))
    show_device_card = show_device_card and c.cols >= 100
    switch_keys = ports(c, 0, y, width if show_device_card else c.cols, height, switches,
                        data.get('modules', []), tick + switch_offset, data.get('host'), observations)
    if show_device_card:
        c.box(width + 2, y, c.cols - width - 2, height, 'DEVICE CARD')
        detail(c, width + 4, y + 1, c.cols - width - 6, module, now, height=height - 2)
    table(c, y + height + 1, data.get('modules', []) + data.get('recognized', []), tick, data.get('unknown', []))
    return switch_keys


def table_rows(modules, unknown):
    """The rows of the table: [(port / device, phase, result, ink)], the modules, then what is on a port and is not a module (a device
    that says what it is over LLDP or CDP, or only who made its adapter): so the table tells what was plugged into the switch."""
    rows = []
    for m in modules:
        result = (m.get('detail') or 'Verified sensor') if m.get('state') == 'recognized' else (
            failure_summary(m) or progress_text(m) or (m.get('detail') or 'Cycle ' + duration(m.get('cycle'))) + slow_suffix(m))
        ink = 'warn' if (m.get('slow') or m.get('slow_write')) and m['state'] == 'run' else module_ink(m)
        rows.append((safe(m['port']) + ' / ' + safe(m['name']), phase(m), result, ink))
    for u in unknown:
        quiet = u.get('state') == 'quiet'
        rows.append((safe(u.get('port')) + ' / ' + safe(u.get('name')), 'LNK' if quiet else 'UNR',
                     safe(u.get('detail')) or safe(u.get('mac')), 'dim' if quiet else 'warn'))
    return rows


def table(c, y, modules, tick, unknown=()):
    """Port / device, phase and result across the whole width. The first column is as wide as the longest name needs
    (at most about half the screen), the result takes the rest; what still does not fit runs through its column."""
    phase_width = 12
    rows = table_rows(modules, unknown)
    rows.extend((usb['identity'], 'USB', usb['detail'], 'warn') for usb in c.usb_waiting)
    first = max(33, min(max((len(r[0]) for r in rows), default=0), max(33, min(c.cols - phase_width - 4 - 30, int(c.cols * .45)))))
    x_phase, x_result = first + 2, first + 2 + phase_width + 2
    c.text(0, y, 'PORT / DEVICE', 'dim')
    c.text(x_phase, y, 'PHASE', 'dim')
    c.text(x_result, y, 'PROGRESS / RESULT', 'dim')
    c.line(y + 1)
    capacity = max(1, c.rows - 5 - y - 2)
    start = (tick % max(1, math.ceil(len(rows) / capacity))) * capacity
    for i, (name, phase_text, result, ink) in enumerate(rows[start:start + capacity]):
        row = y + 2 + i
        c.marquee(0, row, name, first, ink)
        c.text(x_phase, row, phase_text[:phase_width], ink)
        c.marquee(x_result, row, result, c.cols - x_result, ink)
    if not rows:
        c.text(0, y + 2, 'No modules currently on the stand.', 'dim')


def flow(c, data, module, now, tick):
    y = header(c, data, now)
    c.text(0, y, '[ WLAN Pi M4+ ] ---> [ SWITCH / PoE ] ---> [ CM4 SENSOR FLEET ]', 'accent')
    modules = device_cards(data)
    columns = 3 if c.cols >= 150 else (2 if c.cols >= 90 else 1)
    width = (c.cols - (columns - 1) * 2) // columns
    card_height = 8
    rows = max(1, (c.rows - y - 7) // (card_height + 1))
    capacity = rows * columns
    start = (tick % max(1, math.ceil(len(modules) / capacity))) * capacity
    for i, m in enumerate(modules[start:start + capacity]):
        x, cy = (i % columns) * (width + 2), y + 2 + (i // columns) * (card_height + 1)
        c.box(x, cy, width, card_height, m['port'] + ' / ' + m['name'])
        ink = module_ink(m)
        symbol = 'UNR' if m.get('state') == 'unrecognized' else 'CM4'
        for j, line in enumerate(['.-----.', f'| {symbol} |', "'-----'"]):
            c.text(x + 2, cy + 2 + j, line, ink)
        c.text(x + 12, cy + 2, phase(m), ink, width - 14)
        result = (m.get('detail') or 'Verified sensor') if m.get('state') == 'recognized' else (
            failure_summary(m) or progress_text(m) or (str(m['percent']) + '%' if m.get('percent') is not None else m.get('detail')))
        c.marquee(x + 12, cy + 3, result, width - 14, ink)
        if m.get('state') not in ('recognized', 'unrecognized'):
            c.text(x + 12, cy + 4, 'CYCLE ' + duration(m.get('cycle')), 'dim', width - 14)
        c.text(x + 2, cy + 6, identity(m), 'dim', width - 4)
    if not modules:
        if c.usb_waiting:
            usb = c.usb_waiting[0]
            c.marquee(0, y + 3, usb['identity'] + ' / ' + usb['detail'], c.cols, 'warn')
        else:
            c.text(0, y + 3, 'Waiting for connected modules.', 'dim')


def diagnostic_result(module):
    """Keep the text preview, fallback and graphical card in sync."""
    from display_details import has_run
    issues = (module.get('diagnostics') or {}).get('issues') or []
    advice = (issues[0].get('advice') if issues else None) or module.get('advice')
    if has_run(module) and module.get('phase') == 'done' and module.get('state') == 'ok' and not (issues or advice):
        booted = 'firstboot' in (module.get('steps') or []) and module.get('os_state') == 'running'
        return 'RESULT', 'The OS reported a successful first boot.' if booted else 'Provisioning complete.', 'good'
    hint = 'Wait for the configured checks. ' if module.get('state') == 'run' else ''
    return 'NEXT', advice or hint + 'Details are in the web device card.', 'warn'


def engineer(c, data, module, now, tick):
    y = header(c, data, now)
    if not module:
        detail(c, 0, y, c.cols, None, now)
        return
    if module.get('state') == 'recognized':
        detail(c, 0, y, c.cols, module, now)
        return
    if module.get('state') in ('unrecognized', 'quiet', 'port'):
        from display_details import observed_rows, physical_rows
        from hdmi_port_info import link_reading, power_reading
        c.marquee(0, y, module.get('port', '')+' / '+module.get('name', ''), c.cols, 'accent')
        fields = []
        for switch in data.get('switches', []):
            if switch.get('answering') is False:
                continue
            for block in switch.get('blocks', []):
                for port in block.get('ports', []):
                    if module.get('port_id') and port.get('port_id') == module['port_id']:
                        fields = [('Link', link_reading(port)[0]), ('PoE', power_reading(port)[0])]
                        fields += observed_rows(module, port) + physical_rows(port, switch)
        if module.get('state') != 'port':
            c.text(0, y+1, phase(module), module_ink(module), c.cols)
        c.marquee(0, y+2, module.get('detail') or module.get('mac') or 'Network observation', c.cols, 'board')
        for i, (label, value) in enumerate(fields[:max(0, c.rows-y-10)]):
            c.marquee(0, y+4+i, label+'  '+value, c.cols, 'fg')
        return
    hardware = hardware_lines(module)
    if hardware and c.cols < 80:
        detail(c, 0, y, c.cols, module, now, height=min(14, c.rows - y - 5))
        return
    ink = 'warn' if module.get('slow_write') else module_ink(module)
    c.text(0, y, module['port'] + ' / ' + module['name'], 'accent')
    if hardware:
        # Reuse the illustration column so hardware never pushes error evidence or NEXT below the footer.
        hw = module['hardware']
        c.text(0, y + 2, '[ HARDWARE ]', 'board', 33)
        for offset, (key, label) in enumerate((('model', 'Model'), ('revision', 'Rev'), ('ram', 'RAM'),
                                               ('emmc', 'eMMC'), ('wifi', 'Wi-Fi'), ('sku', 'SKU'))):
            value = (safe(storage_label(hw) if key == 'emmc' else hw.get(key)) or 'Unknown').removeprefix('Raspberry Pi ')
            c.marquee(0, y + 4 + offset, label + ' ' + value, 33, storage_ink(module) if key == 'emmc' else 'fg')
    else:
        for i, line in enumerate(CHIP):
            c.text(0, y + 2 + i, line, 'board')
    x = 35 if c.cols >= 80 else 0
    dy = y + 2 if x else y + 15
    word = {'fail': 'FAIL', 'stale': 'WAIT', 'ok': 'DONE'}.get(module['state'],
            {'write': 'WRITE', 'verify': 'VERIFY', 'firstboot': 'OS'}.get(module['phase'], 'BOOT'))
    for row in range(3):
        c.text(x, dy + row, ' '.join(SMALL[ch][row] for ch in word), ink)
    c.text(x, dy + 4, identity(module), 'dim')
    if progress_text(module):
        c.text(x, dy + 5, ('SLOW WRITE / ' if module.get('slow_write') else '') + progress_text(module), ink, c.cols - x)
    run = ' / '.join(safe(v) for v in (module.get('project'), module.get('image'), module.get('os_state')) if v)
    if run:
        c.marquee(x, dy+8, run, c.cols-x, 'fg')
    diag = module.get('diagnostics')
    finding = module.get('cause') or (diag or {}).get('title') or module.get('detail')
    c.wrap(x, dy + 6, finding or 'No diagnostic snapshot yet.', c.cols - x, 2, ink)
    if diag:
        c.text(x, dy + 9, 'DIAG ' + diag['source'] + ' / ' + age(diag['received_at'], now), 'dim')
        facts = diag['facts']
        temp = facts.get('temperature_mc')
        temp = '%.1f C' % (float(temp) / 1000) if temp not in (None, '') else 'unknown'
        c.text(x, dy + 11, 'SNAPSHOT TEMP ' + temp + ' / POWER ' + safe(facts.get('throttled', 'unknown')), 'dim')
    below = max(y + 15, dy + 13)
    c.line(below)
    phases = ['preinstall', 'write', 'verify', 'postinstall', 'firstboot']
    c.text(0, below + 1, ' -> '.join(p.upper() for p in phases), 'dim')
    c.text(0, below + 2, 'REPORTED STEPS: ' + ', '.join(p.upper() for p in module.get('steps', []) if p in phases), ink)
    issues = (diag or {}).get('issues', [])
    evidence = module.get('reason') or (issues[0].get('evidence') if issues else None) or failure_summary(module)
    available = c.rows - 5 - (below + 4)
    # Keep a row for the result even when the connection strip fills both header rows.
    c.wrap(0, below + 4, 'EVIDENCE: ' + (evidence or module.get('detail') or 'No recognized warning in the saved snapshot.'),
           c.cols, min(2, max(0, available - 1 if available >= 2 else available)), 'fg')
    if available >= 2:
        next_y = min(below + 7, c.rows - 6)
        label, message, color = diagnostic_result(module)
        text = label + ': ' + message
        lines = min(3, c.rows - 5 - next_y)
        if lines == 1:
            c.marquee(0, next_y, text, c.cols, color)
        else:
            c.wrap(0, next_y, text, c.cols, lines, color)


def next_view(view, graphical):
    views = CHOICES['view']
    if not graphical:
        views = tuple(name for name in views if name != 'map')
        if view == 'map':
            view = 'desk'
    return views[(views.index(view) + 1) % len(views)]


def frame(data, cols, rows, selected=0, view='auto', now=None, tick=0, paused=False, step=0, switch_offset=0,
          show_device_card=True):
    from hdmi_rotation import passports
    now = now or time.time()
    c = Canvas(max(1, cols), max(1, rows), step)
    if cols < 60 or rows < 24:
        c.wrap(0, 0, 'cmprovision HDMI: terminal too small. Need at least 60 columns and 24 rows. Use Settings > HDMI display or a smaller console font.', cols, rows, 'warn')
        return c
    modules = data.get('modules', [])
    switches = data.get('switches', [])
    online = [s for s in switches if s.get('answering') is not False]
    cards = passports(data, include_stations=paused) if view == 'engineer' else device_cards(data)
    module = cards[selected % len(cards)] if cards else None
    if view == 'auto':
        view = 'engineer' if module and module['state'] in ('fail', 'stale') else 'desk'
    elif view in ('map', 'tour'):
        view = 'desk'  # The text console paginates the physical panel.
    switch_keys = None
    if view in ('flow', 'engineer'):
        (flow if view == 'flow' else engineer)(c, data, module, now, tick)
    elif view == 'empty':
        engineer(c, data, None, now, tick)
    else:
        switch_keys = desk(c, data, module, now, tick, switch_offset, show_device_card)
    problems = [m for m in modules if m['state'] in ('fail', 'stale')]
    stale = snapshot_stale(data, now)
    c.line(rows - 5)
    if stale:
        c.text(0, rows - 4, '! DATA STALE / last successful snapshot ' + age(data.get('generated_at'), now), 'fail')
    elif problems:
        m = problems[tick % len(problems)]
        c.marquee(0, rows - 4, '! ' + m['port'] + ': ' + (failure_summary(m) or phase(m)), cols, 'fail')
    elif view != 'desk' and len(online) < len(switches):
        c.text(0, rows - 4, '! A switch is offline.', 'warn')
    else:
        states = [p.get('state') for s in online for b in s['blocks'] for p in b['ports']]
        notices = [(states.count('unrecognized'), 'unrecognized'), (states.count('quiet'), 'link only')]
        summary = ' / '.join(f'{n} {label}' for n, label in notices if n)
        c.text(0, rows - 4, ('! ' + summary + '. Open Ports in the web UI.') if summary else
               'READ ONLY / ' + safe(data.get('clock')), 'warn' if summary else 'dim')
    if rows < 30:
        # Short consoles keep their card height; the otherwise empty footer row holds scrolling links.
        network_strip(c, data, rows - 3, limit=1)
    current = 'PAUSED' if paused else 'AUTO ROTATION'
    keys = 'Alt+F1 console / Alt+F8 board'
    if view == 'desk' and not show_device_card:
        current += ' / SWITCH MAP'
    elif view != 'empty':
        current += ' / CARD %d/%d / %s' % ((selected % len(cards)) + 1 if cards else 0, len(cards), view.upper())
        keys += ' / <- ->'
    c.text(0, rows - 2, current, 'dim')
    keys += ' / Space pause / V view'
    if switch_keys:
        if len(keys) + 3 + len(switch_keys) <= cols:
            keys += ' / ' + switch_keys
        else:
            c.text(cols - len(switch_keys), rows - 2, switch_keys, 'dim')
    c.text(max(0, cols - len(keys)), rows - 1, keys, 'dim')
    return c


class Reader:
    """The display's data: the JSON file that wallboard:snapshot --output keeps current in the data unit's runtime
    directory. Nothing is started from here, and nothing in the file reaches the terminal unfiltered (see safe())."""

    def __init__(self, path=None):
        self.path = path or SNAPSHOT
        self.seen = None

    def poll(self):
        try:
            info = os.stat(self.path)
            key = (info.st_ino, info.st_mtime_ns, info.st_size)
            if key == self.seen:
                return None
            self.seen = key   # a file that cannot be used is not read again until it is replaced
            if info.st_size > MAX_SNAPSHOT:
                return None
            with open(self.path, 'rb') as handle:
                value = json.loads(handle.read(MAX_SNAPSHOT + 1))
        except (OSError, ValueError, TypeError):
            return None
        if isinstance(value, dict) and value.get('version') == 1 and 'generated_at' in value and isinstance(value.get('modules'), list):
            return value
        return None

    def close(self):
        pass


def resolved_palette(palette, data):
    """Auto is a station-wide snapshot value, not the appearance of an individual browser."""
    if data.get('hdmi_auto_mode') is True:
        style = 'neutral' if palette.startswith('neutral') else 'warm'
        return style + '-light' if data.get('display_auto_mode') == 'light' else style
    return palette


def web_palette(palette, path=WEB_CSS):
    """The web CSS is the source of truth, read only when a palette is selected.

    Console cells cannot have alpha: composite text/muted over the selected page.
    Seven foreground colors plus a background fit even TERM=linux's eight slots.
    """
    style, mode = WEB_THEMES[palette]
    selector = ':root[data-style="%s"][data-mode="%s"]' % (style, mode)
    block = re.search(re.escape(selector) + r'\s*\{([^}]*)\}', path.read_text(encoding='utf-8'))
    if not block:
        raise ValueError('Missing web theme: ' + palette)
    tokens = dict(re.findall(r'--([\w-]+):\s*([^;]+);', block[1]))

    def rgb(token, background=(0, 0, 0)):
        value = tokens[token].strip()
        if re.fullmatch(r'#[0-9a-fA-F]{6}', value):
            return tuple(int(value[i:i + 2], 16) for i in (1, 3, 5))
        match = re.fullmatch(r'rgba\(\s*(\d+),\s*(\d+),\s*(\d+),\s*([\d.]+)\s*\)', value)
        if not match:
            raise ValueError('Unsupported web color: ' + token)
        alpha = float(match[4])
        return tuple(int(int(match[i + 1]) * alpha + background[i] * (1 - alpha) + .5) for i in range(3))

    bg = rgb('page')
    result = {name: rgb(token, bg) for name, token in dict(fg='text', dim='muted', accent='accent',
              good='pos-text', run='info-text', verify='verify-text', fail='neg-text', warn='warn-text').items()}
    return dict(result, bg=bg, board=result['accent'])


def root_json(path):
    """A fixed small root-owned status/close marker; never a link, pipe or app-owned file."""
    try:
        with os.fdopen(os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK), 'r', encoding='utf-8') as source:
            info = os.fstat(source.fileno())
            if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_nlink != 1 or info.st_mode & 0o022 or info.st_size > 65536:
                return {}
            value = json.loads(source.read(65537))
            return value if isinstance(value, dict) else {}
    except (OSError, ValueError, TypeError):
        return {}


def rescue_closed(started, now):
    closed = root_json(RESCUE_CLOSED).get('closed_at')
    return type(closed) in (int, float) and started <= closed <= now


def first_admin_details(card, data=None):
    if not isinstance(card, dict):
        return None
    code, host = card.get('code'), card.get('host')
    if not isinstance(code, str) or not re.fullmatch('[A-Z2-7]{16}', code):
        return None
    if not isinstance(host, str) or not re.fullmatch(r'[A-Za-z0-9-]{1,63}\.local', host):
        return None
    return {'code': code, 'host': host, 'url': setup_url()}


def setup_canvas(details, cols, rows):
    code = details['code']
    canvas = Canvas(cols, rows)
    address = 'Open '+details['url'] if details['url'] else 'Configure HTTPS from the local console or trusted SSH'
    lines = [('cm  Set up this station', 'accent'), (address, 'fg'),
             ('Setup code', 'dim'), (' '.join(code[i:i+4] for i in range(0, 16, 4)), 'accent'),
             ('Create your first web administrator', 'fg')]
    top = max(0, (rows - 9) // 2)
    for i, (line, ink) in enumerate(lines):
        canvas.text(max(0, (cols-len(line))//2), top+i*2, line, ink)
    return canvas


def first_admin_frame(card, cols, rows, data=None):
    details = first_admin_details(card, data)
    return setup_canvas(details, cols, rows) if details else None


def publish_rescue_qr(status):
    """Root watcher reveals the running AP only; the renderer gains no privilege."""
    import qrcode
    result = subprocess.run(['/usr/lib/cmprovision/rescue-wifi', 'reveal'], capture_output=True,
                            text=True, timeout=5, check=False)
    if result.returncode or len(result.stdout) > 8192:
        raise ValueError('Rescue credentials unavailable')
    value = json.loads(result.stdout).get('active')
    if not isinstance(value, dict) or value.get('ssid') != status.get('ssid'):
        raise ValueError('Rescue credentials unavailable')
    ssid, password = value.get('ssid'), value.get('password')
    if not isinstance(ssid, str) or not 1 <= len(ssid.encode('utf-8')) <= 32 or \
            any(ord(c) < 32 or ord(c) == 127 for c in ssid) or not isinstance(password, str) or \
            not 12 <= len(password) <= 63 or any(not 32 <= ord(c) <= 126 for c in password):
        raise ValueError('Rescue credentials unavailable')
    def escape(text):
        return ''.join(('\\' if c in '\\;,:"' else '') + c for c in text)
    qr = qrcode.QRCode(error_correction=qrcode.constants.ERROR_CORRECT_L, box_size=1, border=4)
    qr.add_data(f'WIFI:T:WPA;S:{escape(ssid)};P:{escape(password)};;', optimize=0)
    qr.make(fit=True)
    atomic_json(RESCUE_AUTO, dict(version=1, created_at=status['started_at'], expires_at=status['started_at']+60,
                                ssid=ssid, password=password, matrix=qr.get_matrix()), private=True)


class AutomaticRescueQr:
    def __init__(self, path=RESCUE_AUTO):
        self.path, self.activation = path, None
        self.retry_at = 0

    def close(self):
        self.activation = None
        try: self.path.unlink(missing_ok=True)
        except OSError: pass

    def poll(self, enabled, now=None, wallclock=None):
        now = time.monotonic() if now is None else now
        wallclock = time.time() if wallclock is None else wallclock
        status = root_json(RESCUE_STATUS)
        started, checked = status.get('started_at'), status.get('checked_at')
        valid = enabled and status.get('schema') == 1 and status.get('active') is True and status.get('state') in ('active', 'recovery')
        try:
            valid = valid and type(started) in (int, float) and math.isfinite(started) and 0 <= now-started < 60
            valid = valid and type(checked) in (int, float) and math.isfinite(checked) and 0 <= wallclock-checked <= 90
        except (OverflowError, ValueError):
            valid = False
        if not valid or rescue_closed(started, now):
            self.close()
            return
        activation = (started, status.get('ssid'))
        if (activation != self.activation or not self.path.exists()) and now >= self.retry_at:
            self.activation = activation
            try:
                publish_rescue_qr(status)
            except (OSError, ValueError, TypeError, ImportError, KeyError, subprocess.SubprocessError):
                # Never include credentials or helper output in journal errors.
                self.close()
                self.retry_at = now + 10
                print('HDMI rescue QR unavailable', flush=True)


def rescue_access(path=RESCUE_ACCESS, now=None):
    """An explicit FPMS reveal, shared only with this display user for at most 60 seconds."""
    now = time.monotonic() if now is None else now
    try:
        with os.fdopen(os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK), 'r', encoding='utf-8') as source:
            info = os.fstat(source.fileno())
            if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_nlink != 1 or info.st_mode & 0o037 or info.st_size > 32768:
                return None
            value = json.loads(source.read(32769))
        if value.get('version') != 1:
            return None
        start, end = value.get('created_at'), value.get('expires_at')
        if any(type(v) not in (int, float) or not math.isfinite(v) for v in (start, end)) or not start <= now < end or end - start != 60:
            return None
        matrix, ssid, password = value.get('matrix'), value.get('ssid'), value.get('password')
        if not isinstance(ssid, str) or not 1 <= len(ssid.encode('utf-8')) <= 32 or not isinstance(password, str) or \
                not 12 <= len(password) <= 63 or any(not 32 <= ord(c) <= 126 for c in password):
            return None
        if not isinstance(matrix, list) or not 29 <= len(matrix) <= 65 or (len(matrix)-29) % 4 or \
                any(not isinstance(row, list) or len(row) != len(matrix) or any(type(c) is not bool for c in row) for row in matrix):
            return None
        return value
    except (OSError, ValueError, TypeError, AttributeError, OverflowError):
        return None


def display_cards(data, now):
    """Both presentations use the same root-owned markers, AP identity and freshness checks."""
    access = rescue_access()
    if access is None:
        access = rescue_access(RESCUE_AUTO)
        if access and rescue_closed(access['created_at'], time.monotonic()):
            access = None
    ap = data.get('rescue_wifi') or {}
    if (access and ap.get('active') is True and ap.get('ssid') == access['ssid']
            and 0 <= now - data.get('generated_at', 0) <= 20):
        return access, None
    return None, first_admin_details(root_json(FIRST_ADMIN), data)


def access_frame(value, cols, rows, now=None):
    """Pack two square QR modules into each 1:2 console cell, including the quiet zone."""
    now = time.monotonic() if now is None else now
    c = Canvas(cols, rows)
    c.text(2, 0, 'RESCUE WI-FI / Scan to connect', 'accent')
    matrix = value['matrix']
    size, height = len(matrix), (len(matrix) + 1)//2
    if cols < size + 4 or rows < height + 3:
        c.text(2, 3, 'QR needs a larger console. Use the FPMS screen.', 'accent')
        return c
    top, left = max(2, (rows-height)//2), 2
    glyphs = {(False, False):(' ', 'qr00'), (True, True):(' ', 'qr11'),
              (True, False):('\u2580', 'qr10'), (False, True):('\u2584', 'qr01')}
    for y in range(height):
        for x in range(size):
            upper = matrix[y*2][x]
            lower = matrix[y*2+1][x] if y*2+1 < size else False
            c.cells[top+y][left+x] = glyphs[upper, lower]
    x, width = left+size+4, cols-(left+size+4)
    if width >= 15:
        y = top + 1
        for label, text in (('SSID', value['ssid']), ('PASSWORD', value['password'])):
            if label == 'SSID' and any(not 32 <= ord(c) < 127 for c in text):
                text = 'Scan QR for SSID'
            c.text(x, y, label, 'accent', width)
            lines = textwrap.wrap(text, width=width, replace_whitespace=False, drop_whitespace=False) or ['']
            for i, line in enumerate(lines): c.text(x, y+1+i, line, width=width)
            y += len(lines)+3
        c.text(x, y, 'Closes in %ds' % max(0, math.ceil(value['expires_at']-now)), 'accent', width)
    c.text(2, rows-1, 'FPMS: OK QR/password / KEY2 close', 'accent')
    return c


def colors(palette, qr=False, verifying=False):
    if not curses.has_colors():
        result = dict.fromkeys(['fg', 'dim', 'accent', 'good', 'run', 'verify', 'fail', 'warn', 'board', 'qr11'], 0)
        result.update(qr00=curses.A_REVERSE, qr10=curses.A_REVERSE, qr01=curses.A_REVERSE)
        return result
    curses.start_color()
    slots = dict(fg=7, dim=6, accent=3, good=2, run=4, fail=1, warn=5, board=3)
    custom = curses.can_change_color()
    if verifying and not qr:
        # Linux consoles may have just eight colours. Lend the dim slot to
        # verification only while it is visible. QR keeps its black/white slots.
        if getattr(curses, 'COLORS', 8) > 8:
            slots['verify'] = 8
        else:
            slots.update(dim=7, verify=6)
    if custom:
        rgb = web_palette(palette)
        if qr:
            rgb.update(dim=(0, 0, 0), warn=(255, 255, 255))
        for name, slot in dict(slots, bg=0).items():
            if name == 'board' or (name == 'dim' and slot == slots['fg']):
                continue
            # linux's initc terminfo multiplies by 255/1000 with integer division.
            # Round up here so every original 8-bit CSS channel survives exactly.
            curses.init_color(slot, *((channel * 1000 + 254) // 255 for channel in rgb[name]))
    else:
        slots = dict(fg=7, dim=7, accent=3, good=2, run=4, fail=1, warn=3, board=3, verify=6)
    result = {}
    for index, (name, color) in enumerate(slots.items(), 1):
        curses.init_pair(index, color, 0)
        # A_BOLD selects a different, bright palette entry on Linux consoles.
        result[name] = curses.color_pair(index) | (curses.A_BOLD if not custom and name != 'dim' else 0)
    if qr:
        black, white = (6, 5) if custom else (curses.COLOR_BLACK, curses.COLOR_WHITE)
        for index, (name, fg, bg) in enumerate((('qr00', white, white), ('qr11', black, black),
                                               ('qr10', black, white), ('qr01', black, white)), len(slots) + 1):
            curses.init_pair(index, fg, bg)
            result[name] = curses.color_pair(index)
    return result


def viewport(cols, rows):
    # Small safe margins, then use the available screen. Caps apply only to
    # unusually large/fallback consoles, not ordinary Full HD/ultrawide/4K.
    width = min(cols - 4 if cols >= 80 else cols, 240)
    height = min(rows - 2 if rows >= 28 else rows, 60)
    return width, height, max(0, (cols - width) // 2), max(0, (rows - height) // 2)


def paint_console(screen, canvas, ox, oy, inks):
    screen.erase()
    for y, row in enumerate(canvas.cells):
        x = 0
        while x < canvas.cols:
            ink = row[x][1]
            end = x + 1
            while end < canvas.cols and row[end][1] == ink:
                end += 1
            try:
                screen.addstr(oy + y, ox + x, ''.join(char for char, _ in row[x:end]), inks[ink])
            except curses.error:
                pass  # lower-right cell and a concurrent resize are normal curses errors
            x = end
    screen.refresh()


def display(screen):
    from hdmi_presentation import Presentation
    from hdmi_rotation import (AUTO_SLIDE_TYPES, PassportRotation, auto_slide_types, identity as card_key,
                               passports, rotation_seconds, visible_tour_tick)

    curses.curs_set(0)
    # ncurses can extend a timed getch for days when NTP corrects the boot clock.
    # Keep input nonblocking and wait for keys with a relative kernel timeout.
    screen.timeout(0)
    screen.keypad(True)
    reader = Reader()
    graphics = Presentation.for_console(sys.stdin.fileno(), active_vt)
    board = sys.modules[__name__]
    data = dict(version=1, generated_at=0, modules=[], switches=[], counts={})
    selected, tick, last_rotation, paused, view_override = 0, 0, time.monotonic(), False, None
    switch_offset = 0
    graphical = False
    palette_name, inks = None, None
    next_poll = 0
    rotation = PassportRotation()
    cards, profiles, paused_profiles = [], [], []
    profile = last_geometry = None
    urgent_profile = False
    previous_types = AUTO_SLIDE_TYPES
    stops = desk_stops = 0
    try:
        while not STOP:
            monotonic, now = time.monotonic(), time.time()
            update = None
            poll = monotonic >= next_poll
            if poll:
                config = read_config()
                update = reader.poll()
                next_poll = monotonic + 0.25
            if update is not None:
                manual_passports = (view_override or config['view']) == 'engineer'
                pool = (paused_profiles if paused else profiles) if manual_passports else cards
                previous = pool[selected % len(pool)] if pool else None
                identity_key = card_key(previous) if previous else None
                data = update
                cards = device_cards(data)
                paused_profiles = passports(data, include_stations=True)
                profiles = [m for m in paused_profiles if not m.get('station_kind')]
                rotation.observe(profiles)
                pool = (paused_profiles if paused else profiles) if manual_passports else cards
                selected = next((i for i, m in enumerate(pool) if card_key(m) == identity_key), 0)
            if poll:
                access, setup = display_cards(data, now)
            view = view_override or config['view']
            geometry = graphics.output.size if graphics.output else None
            if update is not None or geometry != last_geometry:
                switches = data.get('switches') or []
                if not switches:
                    stops = desk_stops = 1  # A stand without a configured switch has its own overview.
                elif geometry:
                    from hdmi_graphics import tour_stops
                    stops = tour_stops(switches, geometry)
                    desk_stops = tour_stops(switches, geometry, full_maps=False)
                else:
                    stops = desk_stops = sum(s.get('answering') is not False for s in switches)
                last_geometry = geometry
            types = auto_slide_types(data)
            if view == 'auto' and types != previous_types:
                tick, switch_offset, last_rotation = 0, 0, monotonic
                profile, urgent_profile, rotation.last_tour = None, False, 0
            previous_types = types
            if view != 'auto' or 'diagnostics' not in types:
                profile = None
            if 'diagnostics' not in types:
                rotation.pending.clear()
            device_slots = len(cards) if 'device' in types else 0
            map_slots = stops if 'map' in types else 0
            tour_size = device_slots + map_slots
            if access or setup:
                last_rotation = monotonic
            elif not paused:
                slot_view = 'engineer' if profile is not None else view
                if slot_view == 'auto':
                    duration = rotation_seconds(config, data, slot_view, tick, device_slots, map_slots)
                else:
                    duration = rotation_seconds(config, data, slot_view, tick, len(cards),
                                                desk_stops if slot_view == 'desk' else stops)
                if monotonic-last_rotation >= duration:
                    if profile is None:
                        selected += 1
                        tick += 1
                        switch_offset = 0
                    profile = None
                    last_rotation = monotonic
                if view == 'auto' and 'diagnostics' in types and (profile is None or (rotation.pending and not urgent_profile)):
                    urgent_profile = bool(rotation.pending)
                    index = rotation.take(profiles, tick, tour_size, periodic=profile is None, continuous=not tour_size)
                    if index is not None:
                        profile = card_key(profiles[index])
                        last_rotation = monotonic
            profile_index = next((i for i, m in enumerate(profiles) if card_key(m) == profile), None) if profile is not None else None
            # A slide can advance between polls. observe() expires results on the next snapshot.
            if not (paused or access or setup) and view == 'auto':
                result_index = rotation.result_index(profiles, profile_index)
                if result_index != profile_index:
                    profile_index = result_index
                    profile = card_key(profiles[profile_index])
                    last_rotation = monotonic
            if profile_index is None:
                profile = None
            shown_index = profile_index if profile is not None else selected
            shown_view = 'engineer' if profile is not None else view
            shown_tick = tick
            if shown_view == 'auto':
                shown_view = 'tour' if tour_size or 'map' in types else 'empty'
                shown_tick = visible_tour_tick(tick, device_slots, map_slots, len(cards), stops)
            show_device_card = view != 'auto' or 'device' in types
            palette = resolved_palette(config['palette'], data)
            showing = graphics.present(board, data, time.monotonic(), now, selected=shown_index, tick=shown_tick,
                                       paused=paused, view=shown_view, palette=palette, switch_offset=switch_offset,
                                       access=access, setup=setup, show_device_card=show_device_card)
            if showing:
                if not graphical:
                    # A previous text-only access card must not reappear underneath the overlay.
                    screen.erase()
                    screen.refresh()
                delay = max(0.001, graphics.motion.delay(time.monotonic(), 0.25))
            else:
                rows, cols = screen.getmaxyx()
                width, height, ox, oy = viewport(cols, rows)
                if access:
                    canvas = access_frame(access, width, height)
                elif setup:
                    canvas = setup_canvas(setup, width, height)
                else:
                    canvas = frame(data, width, height, shown_index, shown_view, now=now, tick=tick, paused=paused,
                                   step=int(time.monotonic() / SCROLL_SECONDS), switch_offset=switch_offset,
                                   show_device_card=show_device_card)
                delay = SCROLL_SECONDS if canvas.scrolls else 1.0
                verifying = any(ink == 'verify' for row in canvas.cells for _, ink in row)
                if graphical or (palette, bool(access), verifying) != palette_name:
                    inks = colors(palette, qr=bool(access), verifying=verifying)
                    palette_name = (palette, bool(access), verifying)
                    screen.bkgd(' ', inks['fg'])
                    screen.clearok(True)
                paint_console(screen, canvas, ox, oy, inks)
            graphical = showing
            if STOP:
                break
            readable, _, _ = select([sys.stdin], [], [], delay)
            if not readable:
                continue
            key = screen.getch()
            if key in (curses.KEY_RIGHT, ord('n'), curses.KEY_LEFT, ord('b')):
                delta = 1 if key in (curses.KEY_RIGHT, ord('n')) else -1
                pool = (paused_profiles if paused else profiles) if view == 'engineer' else cards
                selected = (selected + delta) % max(1, len(pool))
                profile = None
                rotation.last_tour = 0
                tick, switch_offset = 0, 0
                last_rotation = time.monotonic()
            elif key in (ord('['), ord(']')) and stops:
                profile = None
                switch_offset += 1 if key == ord(']') else -1
                last_rotation = time.monotonic()
            elif key == ord(' '):
                paused = not paused
                last_rotation = time.monotonic()
            elif key in (ord('v'), ord('V')):
                view_override = next_view(view_override or config['view'], graphical)
    finally:
        try:
            graphics.close()
        finally:
            reader.close()


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=('watch', 'display', 'claim', 'release', 'control', 'preview'))
    parser.add_argument('--snapshot')
    parser.add_argument('--cols', type=int, default=112)
    parser.add_argument('--rows', type=int, default=37)
    parser.add_argument('--view', choices=CHOICES['view'], default='auto')
    parser.add_argument('--step', type=int, default=0, help='preview: the step of the scrolling texts')
    args = parser.parse_args()
    if args.action == 'control':
        try:
            if os.geteuid() != 0:
                raise ValueError('Root required')
            atomic_json(CONFIG, valid_config(json.loads(sys.stdin.buffer.read(4097))))
            return 0
        except (OSError, ValueError, TypeError):
            print('Invalid or unavailable HDMI settings.', file=sys.stderr)
            return 1
    if args.action == 'preview':
        data = json.loads(Path(args.snapshot).read_text(encoding='utf-8'))
        print(frame(data, args.cols, args.rows, view=args.view, step=args.step).plain())
        return 0
    signal.signal(signal.SIGTERM, lambda *_: globals().__setitem__('STOP', True))
    signal.signal(signal.SIGINT, lambda *_: globals().__setitem__('STOP', True))
    if args.action == 'display':
        try:
            curses.wrapper(display)
        finally:
            # Reset only this terminal, not the global console palette (PIO_CMAP).
            reset = curses.tigetstr('oc')
            if reset:
                sys.stdout.buffer.write(reset)
                sys.stdout.buffer.flush()
    else:
        {'watch': watch, 'claim': claim, 'release': release}[args.action]()
    return 0


if __name__ == '__main__':
    sys.exit(main())
