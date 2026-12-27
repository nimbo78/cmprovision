"""Choose one fixed USB boot profile, including after a station power loss."""
import os
from pathlib import Path
import stat
import sys

LIB = Path(__file__).resolve().parent
STATE = Path('/var/lib/cmprovision/storage/framework')
NORMAL = Path('/var/lib/cmprovision/etc/boot/usb')
DIAGNOSTIC = Path('/run/cmprovision-usb-diag/boot')


def selection(state):
    # The web worker can only select a mode. Never parse its data or accept
    # paths, kernel arguments, or executables from the writable directory.
    if not stat.S_ISDIR(state.lstat().st_mode):
        raise ValueError('USB mode directory unavailable')
    selected = None
    for full, name in enumerate(('usb-diag.json', 'usb-diag-full.json')):
        try:
            info = (state / name).lstat()
        except FileNotFoundError:
            continue
        if selected is not None or not stat.S_ISREG(info.st_mode):
            raise ValueError('Ambiguous USB boot selection')
        selected = bool(full)
    return selected


def boot():
    mode = selection(STATE)
    target = NORMAL
    if mode is not None:
        sys.path.insert(0, str(LIB))
        from secure_boot_image import BUNDLED, prepare
        target = DIAGNOSTIC
        prepare(BUNDLED, target, None, None, diagnostics=True, compare=mode)
    if selection(STATE) != mode:
        raise ValueError('USB mode changed during startup')
    os.execv('/usr/bin/rpiboot', ['/usr/bin/rpiboot', '-l', '-d', str(target)])


if __name__ == '__main__':
    try:
        boot()
    except Exception as error:
        print(f'Cannot prepare USB boot: {error}', file=sys.stderr)
        sys.exit(78)
