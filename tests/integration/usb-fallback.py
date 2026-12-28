#!/usr/bin/env python3
"""Debian 13 root-only rehearsal in disposable netns: ECM stand-in, nginx, FPM and the actual image writer.

Run from the checkout with Composer development dependencies and a testing environment.
Neither interface is a real adapter. The only write target is a temporary regular file.
"""
import gzip
import hashlib
import importlib.util
import os
from pathlib import Path
import shutil
import signal
import subprocess as sp
import tempfile
import time

ROOT = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location('usb_link', ROOT / 'tools/usb-link.py')
link = importlib.util.module_from_spec(spec)
spec.loader.exec_module(link)
link.TEMPLATE = ROOT / 'debian/nginx/usb-link.conf'
URL = 'http://169.254.77.1:8080'
SERIAL = '0000000000000001'


def fetch(path, *args):
    return sp.check_output(['curl', '--noproxy', '*', '--max-time', '3', '-sS', *args, URL + path])


def write_image(folder, compressed, digest):
    # The same Blade fragment that streams into mmcblk0, with a stub discard and a regular file.
    render = r'''
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
echo view("scriptexecute.write", ["image_url" => $argv[1], "image_bytes" => (int)$argv[2],
    "decompress" => "gzip -dc", "pieces" => null, "resume" => null])->render();
'''
    fragment = sp.check_output(['php', '-r', render, URL + '/uploads/test.img.gz', str(len(compressed))],
                               cwd=ROOT, text=True)
    disk = folder / 'emmc'
    disk.touch()
    script = '''
set -o pipefail
STORAGE="$PWD/emmc"
WRITE_WORK="$PWD"
WRITE_LOG="$PWD/write.log"
blkdiscard() { [ "$2" = "$STORAGE" ]; }
progress_mark() { :; }
progress_start() { :; }
progress_stop() { :; }
progress_note() { :; }
'''
    sp.run(['busybox', 'sh', '-c', script + fragment + '\nwrite_image\n'], cwd=folder, check=True,
           timeout=30, env={'PATH': os.environ['PATH'], 'NO_PROXY': '*'})
    with disk.open('rb') as stream:
        assert hashlib.file_digest(stream, 'sha256').digest() == digest


def exercise(folder):
    folder.chmod(0o755)
    (folder / 'uploads').mkdir()
    image = os.urandom(8 * 1024 * 1024 + 4096)
    compressed = gzip.compress(image)
    (folder / 'uploads/test.img.gz').write_bytes(compressed)
    # A tiny FastCGI fixture checks the production listener's trusted parameters.
    # UsbPrepTest exercises the Laravel claim, report and download authorization.
    (folder / 'index.php').write_text('''<?php
if ($_SERVER['CMPROVISION_USB_SERIAL'] !== '0000000000000001' || $_SERVER['SERVER_PORT'] !== '8080'
    || $_SERVER['REMOTE_ADDR'] !== '169.254.77.2') { http_response_code(403); exit; }
if ($_SERVER['REQUEST_URI'] === '/usb-ready') echo 'USB1 bootloader';
elseif ($_SERVER['REQUEST_URI'] === '/uploads/test.img.gz') header('X-Accel-Redirect: /_usb_files/test.img.gz');
else http_response_code(403);
''')
    for file in (folder / 'index.php', folder / 'uploads/test.img.gz'):
        file.chmod(0o644)
    (folder / 'uploads').chmod(0o755)
    sock = folder / 'php.sock'
    pool = folder / 'php.conf'
    pool.write_text(f'''[global]
daemonize = no
[usb-test]
user = www-data
group = www-data
listen = {sock}
listen.owner = www-data
pm = static
pm.max_children = 1
''')
    conf = link.config(SERIAL).replace('/var/lib/cmprovision/public', str(folder)).replace(
        '/run/php/cmprovision-fpm.sock', str(sock))
    fpm = next(shutil.which(exe) for exe in ['php-fpm8.4', 'php-fpm8.5', 'php-fpm8.3'] if shutil.which(exe))
    with sp.Popen([fpm, '-y', str(pool), '-F']) as server:
        try:
            child = os.fork()
            if child == 0:
                try:
                    link.isolate('cmpusb2')
                    with link.LinkStatus(folder / 'status', '1-1.2', '8') as health:
                        status = link.serve('cmpusb2', conf, health)
                except BaseException:
                    import traceback
                    traceback.print_exc()
                    os._exit(1)
                os._exit(status or 0)
            try:
                for _ in range(100):
                    if sock.exists() and b'LOWER_UP' in sp.check_output(['ip', 'link', 'show', 'usb0']):
                        break
                    time.sleep(.05)
                assert not sp.check_output(['ip', 'route', 'show', 'default'])
                assert b'cmpusb2' not in sp.check_output(['ip', '-br', 'link'])
                assert fetch('/usb-ready', '-f', '--retry', '3', '--retry-connrefused') == b'USB1 bootloader'
                assert (folder / 'status').read_text() == '1-1.2 8 ok\n'
                for path in ['/login', '/settings', '/_usb_files/test.img.gz', '/uploads/foreign.img']:
                    assert fetch(path, '-o', '/dev/null', '-w', '%{http_code}') in [b'403', b'404']
                assert fetch('/uploads/test.img.gz', '-f', '-r', '4194304-') == compressed[4194304:]
                write_image(folder, compressed, hashlib.sha256(image).digest())
                print(f'USB fallback: range OK, {len(image)} bytes written and SHA-256 verified')
                sp.run(['ip', 'link', 'delete', 'usb0'], check=True)
                for _ in range(60):
                    pid, status = os.waitpid(child, os.WNOHANG)
                    if pid:
                        child = None
                        assert status == 0
                        return
                    time.sleep(.05)
                raise AssertionError('listener did not stop on disconnect')
            finally:
                if child:
                    os.kill(child, signal.SIGTERM)
                    os.waitpid(child, 0)
        finally:
            server.terminate()


if __name__ == '__main__':
    if os.geteuid() or os.environ.get('APP_ENV') != 'testing':
        raise SystemExit('Run as root with APP_ENV=testing inside the test environment')
    os.unshare(os.CLONE_NEWNET)
    sp.run(['ip', 'link', 'add', 'usb0', 'type', 'veth', 'peer', 'name', 'cmpusb2'], check=True)
    sp.run(['ip', 'link', 'set', 'usb0', 'up'], check=True)
    sp.run(['ip', 'addr', 'add', '169.254.77.2/30', 'dev', 'usb0'], check=True)
    with tempfile.TemporaryDirectory(dir='/tmp', prefix='usb-rehearsal-') as tmp:
        exercise(Path(tmp))
