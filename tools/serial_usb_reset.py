"""One local FTDI/PL2303 reset per root-only socket connection."""
import fcntl
import importlib.util
import os
from pathlib import Path
import re
import stat
import sys
import time


spec = importlib.util.spec_from_file_location("cmprovision_reset_cli", Path(__file__).with_name("serial-console.py"))
cli = importlib.util.module_from_spec(spec)
sys.modules[spec.name] = cli
spec.loader.exec_module(cli)

USBDEVFS_RESET = 0x5514


def reset(key, devices=Path("/dev/bus/usb")):
    def current():
        return next((p for p in cli.inventory() if p.fingerprint() == key), None)

    line = current()
    if not line or not cli.can_reset(line):
        raise cli.Unavailable()
    usb = Path(line.usb_path)
    bus, number = int((usb / "busnum").read_text()), int(line.generation)
    node = devices / f"{bus:03d}" / f"{number:03d}"
    with cli.operator_lock(line), cli.reserve(line, current):
        # Pin the USB node before the final identity check. Never open the tty
        # just to reset it: its initial line discipline may echo incoming noise.
        fd = os.open(node, os.O_RDWR | os.O_CLOEXEC | os.O_NOFOLLOW)
        try:
            info = os.fstat(fd)
            if (not stat.S_ISCHR(info.st_mode) or os.major(info.st_rdev) != 189
                    or (usb / "dev").read_text().strip() != f"189:{os.minor(info.st_rdev)}"
                    or current() != line or not cli.can_reset(line)):
                raise cli.Unavailable()
            cli.check_owners(line.rdev, Path("/proc"))
            fcntl.ioctl(fd, USBDEVFS_RESET, 0)
        finally:
            os.close(fd)
        deadline = time.monotonic() + 1.5
        while current() != line:
            if time.monotonic() >= deadline:
                raise cli.Unavailable()
            time.sleep(.05)


def main():
    request = sys.stdin.buffer.readline(66)
    if not re.fullmatch(rb"[a-f0-9]{64}\n", request):
        return "invalid"
    try:
        reset(request[:-1].decode("ascii"))
        return "ok"
    except cli.Busy:
        return "busy"
    except (cli.Unavailable, OSError, ValueError):
        return "unavailable"


if __name__ == "__main__":
    print(main())
