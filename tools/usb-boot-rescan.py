#!/usr/bin/python3
"""One runtime-resume probe after a CM4 boot ROM disappears on a known hub.

Linux can exhaust enumeration before dwc2 starts. On resume the hub driver
looks again at connected ports with no child. Never reset a hub, unbind a
driver, toggle port power or send a command to a board.
"""
from contextlib import ExitStack
import fcntl
import os
from pathlib import Path
import re
import signal
import sys
import time

DIAG_IMAGE = Path('/run/cmprovision-usb-diag/boot/boot.img')
DETECT_LOCKS = Path('/run/cmprovision-console')
TERMINUS = ('1a40', '0801')
GENESYS = ('05e3', '0610')


def read(path):
    return path.read_text().strip()


def identity(path):
    return read(path / 'idVendor'), read(path / 'idProduct')


def idle_companions(root, hub, port, model):
    # Terminus has the radio and, in diagnostics only, an optional FTDI.
    # On a downstream Genesys only the single idle FTDI may be present.
    if identity(root / hub) != model or read(root / hub / 'maxchild') != '4':
        return None
    if read(root / hub / 'power/control') != 'auto':
        return None
    radio = guard = None
    devices = []
    for n in '1234':
        child = root / f'{hub}.{n}'
        state = read(root / f'{hub}:1.0' / f'{hub}-port{n}' / 'state')
        if n == port:
            if state != 'default' or child.exists():
                return None
        elif state != 'not attached' or child.exists():
            if state != 'configured' or not (child / 'power/control').is_file() or read(child / 'power/control') != 'on':
                return None
            interface = root / f'{child.name}:1.0'
            kind = identity(child)
            if model == TERMINUS and kind == ('0489', 'e0e2') and not radio:
                if (interface / 'driver').resolve(strict=True).name != 'btusb':
                    return None
                radios = list((interface / 'bluetooth').glob('hci[0-9]*'))
                if len(radios) != 1 or any(radios[0].glob('hci*:*')):
                    return None
                radio = radios[0]
            elif kind == ('0403', '6001') and not guard and (model == GENESYS or DIAG_IMAGE.is_file()):
                if (read(child / 'bNumInterfaces') != '1' or read(interface / 'supports_autosuspend') != '1'
                        or (interface / 'driver').resolve(strict=True).name != 'ftdi_sio'):
                    return None
                lines = list(interface.glob('ttyUSB[0-9]*'))
                if len(lines) != 1 or not re.fullmatch(r'ttyUSB[0-9]+', lines[0].name):
                    return None
                guard = lines[0] / 'tty' / lines[0].name / 'dev'
                if not guard.is_file() or os.path.lexists(Path('/run/lock') / ('LCK..' + lines[0].name)):
                    return None
            else:
                return None
            devices.append((child, read(child / 'devnum')))
    if (model == TERMINUS and not radio) or (model == GENESYS and not guard):
        return None
    return devices, guard


def restore(control):
    control.seek(0)
    control.write(b'on\n')


def lock_console(stack, guard):
    """Share the two exclusion points used by serial-console.operator_lock and reserve."""
    lock = stack.enter_context(guard.open('r'))
    fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
    number = lock.read().strip()
    if not re.fullmatch(r'[0-9]+:[0-9]+', number):
        return False
    # A standalone detector can hold just the reservation. Never create its files.
    path = DETECT_LOCKS / number.replace(':', '-')
    try:
        fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    except FileNotFoundError:
        return True
    stack.callback(os.close, fd)
    fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
    return True


def recover(name, root=Path('/sys/bus/usb/devices'), sleep=time.sleep):
    match = re.fullmatch(r'([0-9]+-[0-9]+(?:\.[0-9]+)*)\.([1-4])', name)
    if not match or identity(root / name) != ('0a5c', '2711'):
        return
    hub, port = match.groups()
    parent = root / hub
    model = identity(parent)
    if model not in (TERMINUS, GENESYS):
        return
    device = read(parent / 'devnum')
    # Both ROM stages reuse the port. Stop early on a normal enumeration.
    sleep(25)
    companions = idle_companions(root, hub, port, model)
    if not companions or read(parent / 'devnum') != device:
        return
    # Let the CM finish its 60 s Ethernet wait and restart its unconfigured
    # dwc2 first. An early resume can enumerate ACM/ECM with stalled OUT
    # endpoints. Recheck the entire topology before changing any policy.
    sleep(65)
    if idle_companions(root, hub, port, model) != companions or read(parent / 'devnum') != device:
        return

    # Retain descriptors so unplugging cannot redirect a restore to a new device.
    # Both drivers can veto runtime suspend. Never open the UART itself.
    devices, guard = companions
    with ExitStack() as stack:
        if guard:
            try:
                if not lock_console(stack, guard):
                    return
            except OSError:
                return
        controls = [stack.enter_context((child / 'power/control').open('r+b', buffering=0))
                    for child, _ in devices]
        if idle_companions(root, hub, port, model) != companions or read(parent / 'devnum') != device:
            return
        print('USB boot port still at default address, requesting one idle resume', flush=True)
        for control in controls:
            stack.callback(restore, control)
            control.write(b'auto\n')
        for _ in range(24):
            sleep(0.25)
            if (root / name).exists() or read(parent / 'power/runtime_status') == 'suspended':
                break
    sleep(3)
    print('USB device detected' if (root / name).exists() else 'USB device still missing')


if __name__ == '__main__':
    # Always run the restore block on an ordinary service stop.
    signal.signal(signal.SIGTERM, lambda *_: sys.exit(0))
    try:
        recover(sys.argv[1])
    except OSError as error:
        print(f'USB boot probe skipped: {error.strerror}', file=sys.stderr)
