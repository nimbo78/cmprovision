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
    return name, (usb / 'serial').read_text().strip()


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


def serve(name, settings):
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
                    try:
                        return server.wait(timeout=1)
                    except subprocess.TimeoutExpired:
                        pass
            finally:
                if server.poll() is None:
                    server.terminate()


def main(index):
    name, serial = cable(index)
    settings = config(serial)
    isolate(name)
    return serve(name, settings)


if __name__ == '__main__':
    sys.exit(main(int(sys.argv[1])))
