#!/usr/bin/python3
"""One short-lived, route-isolated USB provisioning listener per CM4 cable."""
import os
from pathlib import Path
import pwd
import re
import signal
import socket
import subprocess
import sys
import tempfile

TEMPLATE = Path('/usr/share/cmprovision/nginx/usb-link.conf')
IP = '/usr/sbin/ip'


def cable(index):
    name = socket.if_indextoname(index)
    if name != f'cmpusb{index}':
        raise ValueError('not a reserved USB link')
    device = (Path('/sys/class/net') / name / 'device').resolve(strict=True)
    if (device / 'driver').resolve(strict=True).name != 'cdc_ether':
        raise ValueError('not a CDC ECM interface')
    usb = device.parent
    for field, expected in [('idVendor', '1d6b'), ('idProduct', '0104'),
                            ('manufacturer', 'cmprovision'), ('product', 'cmprovision diagnostics')]:
        if (usb / field).read_text().strip() != expected:
            raise ValueError('not a cmprovision gadget')
    return name, (usb / 'serial').read_text().strip(), usb.name, (usb / 'devnum').read_text().strip()


class LinkStatus:
    """Expose just the port, enumeration and TX health outside this private namespace."""
    def __init__(self, path, port, device):
        self.path = path
        self.prefix = f'{port} {device} '
        self.previous = None
        self.state = None
        self.fd = None

    def __enter__(self):
        # Open in the root-owned systemd RuntimeDirectory before dropping privileges.
        # No directory write access, helper process or shared network namespace needed.
        try:
            self.fd = os.open(self.path, os.O_CREAT | os.O_WRONLY | os.O_TRUNC | os.O_NOFOLLOW, 0o644)
            os.fchmod(self.fd, 0o644)
        except OSError:
            self.close()
        return self

    def close(self):
        if self.fd is not None:
            os.close(self.fd)
            self.fd = None

    def __exit__(self, *args):
        self.close()

    def sample(self, name, counters=Path('/proc/net/dev')):
        if self.fd is None:
            return
        try:
            for line in counters.read_text().splitlines():
                interface, _, values = line.partition(':')
                if interface.strip() != name:
                    continue
                tx, errors = map(int, values.split()[9:11])
                state = self.state or 'ok'
                if self.previous:
                    sent, failed = self.previous
                    if tx != sent:
                        state = 'ok'
                    elif errors > failed:
                        state = 'stalled'
                self.previous = tx, errors
                if state != self.state:
                    data = (self.prefix + state + '\n').encode('ascii')
                    os.pwrite(self.fd, data, 0)
                    os.ftruncate(self.fd, len(data))
                    self.state = state
                return
        except (OSError, ValueError):
            pass  # Observation must never interrupt an image transfer.


def config(serial):
    if not re.fullmatch('[a-f0-9]{16}', serial) or serial == '0' * 16:
        raise ValueError('invalid module serial')
    return TEMPLATE.read_text().replace('@SERIAL@', serial)


def isolate(name):
    # No persistent namespace, routing changes, DHCP or forwarding on the station.
    # Only the ip child returns to the original namespace to move the single cable.
    host = os.open('/proc/self/ns/net', os.O_RDONLY)
    try:
        os.unshare(os.CLONE_NEWNET)
        subprocess.run([IP, 'link', 'set', 'dev', name, 'netns', str(os.getpid())],
                       preexec_fn=lambda: os.setns(host, os.CLONE_NEWNET),
                       pass_fds=(host,), check=True)
    finally:
        os.close(host)
    subprocess.run([IP, 'addr', 'add', '169.254.77.1/30', 'dev', name], check=True)
    subprocess.run([IP, 'link', 'set', 'dev', name, 'up'], check=True)


def serve(name, settings, status):
    account = pwd.getpwnam('www-data')
    os.setgroups([])
    os.setgid(account.pw_gid)
    os.setuid(account.pw_uid)
    os.umask(0o077)
    signal.signal(signal.SIGTERM, lambda *_: sys.exit(0))
    with tempfile.TemporaryDirectory(prefix='cmprovision-usb-', dir='/tmp') as root:
        path = Path(root) / 'nginx.conf'
        path.write_text(settings)
        with subprocess.Popen(['/usr/sbin/nginx', '-e', 'stderr', '-p', root + '/',
                               '-c', str(path), '-g', 'daemon off;']) as server:
            try:
                while True:
                    try:
                        socket.if_nametoindex(name)
                    except OSError:
                        break  # USB disconnected
                    status.sample(name)
                    try:
                        return server.wait(timeout=1)
                    except subprocess.TimeoutExpired:
                        pass
            finally:
                if server.poll() is None:
                    server.terminate()


def main(index):
    name, serial, port, device = cable(index)
    settings = config(serial)
    isolate(name)
    with LinkStatus(Path(f'/run/cmprovision-usb-link-{index}/status'), port, device) as status:
        return serve(name, settings, status)


if __name__ == '__main__':
    sys.exit(main(int(sys.argv[1])))
