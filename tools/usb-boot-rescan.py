#!/usr/bin/python3
"""One runtime-resume probe after a CM4 boot ROM disappears on a Terminus hub.

Linux can exhaust enumeration before dwc2 starts. On resume the hub driver
looks again at connected ports with no child. Never reset a hub, unbind a
driver, toggle port power or send a command to a board.
"""
from pathlib import Path
import re
import signal
import sys
import time


def read(path):
    return path.read_text().strip()


def identity(path):
    return read(path / 'idVendor'), read(path / 'idProduct')


def idle_adapter(root, hub, port):
    # Only the tested four-port hub with a single, idle btusb sibling.
    if identity(root / hub) != ('1a40', '0801') or read(root / hub / 'maxchild') != '4':
        return None
    if read(root / hub / 'power/control') != 'auto':
        return None
    adapter = None
    for n in '1234':
        child = root / f'{hub}.{n}'
        state = read(root / f'{hub}:1.0' / f'{hub}-port{n}' / 'state')
        if n == port:
            if state != 'default' or child.exists():
                return None
        elif state != 'not attached' or child.exists():
            if adapter or state != 'configured' or identity(child) != ('0489', 'e0e2'):
                return None
            interface = root / f'{child.name}:1.0'
            if (interface / 'driver').resolve(strict=True).name != 'btusb':
                return None
            radios = list((interface / 'bluetooth').glob('hci[0-9]*'))
            if len(radios) != 1 or any(radios[0].glob('hci*:*')):
                return None
            if read(child / 'power/control') != 'on':
                return None
            adapter = child
    return adapter


def recover(name, root=Path('/sys/bus/usb/devices'), sleep=time.sleep):
    match = re.fullmatch(r'([0-9]+-[0-9]+(?:\.[0-9]+)*)\.([1-4])', name)
    if not match or identity(root / name) != ('0a5c', '2711'):
        return
    hub, port = match.groups()
    parent = root / hub
    if identity(parent) != ('1a40', '0801'):
        return
    device = read(parent / 'devnum')
    # Both ROM stages reuse the port. Stop early on a normal enumeration.
    sleep(25)
    adapter = idle_adapter(root, hub, port)
    if not adapter or read(parent / 'devnum') != device:
        return
    # Let the CM finish its 60 s Ethernet wait and restart its unconfigured
    # dwc2 first. An early resume can enumerate ACM/ECM with stalled OUT
    # endpoints. Recheck the entire topology before changing any policy.
    sleep(65)
    if idle_adapter(root, hub, port) != adapter or read(parent / 'devnum') != device:
        return

    # Keep one descriptor across the wait: never restore to a replacement
    # device at a reused USB address. btusb may veto autosuspend at any time.
    with (adapter / 'power/control').open('r+b', buffering=0) as control:
        if idle_adapter(root, hub, port) != adapter or read(parent / 'devnum') != device:
            return
        try:
            print('USB boot port still at default address, requesting one idle resume', flush=True)
            control.write(b'auto\n')
            for _ in range(24):
                sleep(0.25)
                if (root / name).exists() or read(parent / 'power/runtime_status') == 'suspended':
                    break
        finally:
            control.seek(0)
            control.write(b'on\n')
    sleep(3)
    print('USB device detected' if (root / name).exists() else 'USB device still missing')


if __name__ == '__main__':
    # Always run the restore block on an ordinary service stop.
    signal.signal(signal.SIGTERM, lambda *_: sys.exit(0))
    try:
        recover(sys.argv[1])
    except OSError as error:
        print(f'USB boot probe skipped: {error.strerror}', file=sys.stderr)
