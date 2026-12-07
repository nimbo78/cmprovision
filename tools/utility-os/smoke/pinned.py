"""Boot the built kernel and initramfs with an enrolled station on QEMU's private network."""
import base64
import hashlib
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
import ssl
import subprocess
import sys
import tempfile
import threading


def check(boot, work):
    with tempfile.TemporaryDirectory(dir=work) as temporary:
        cert, key = (Path(temporary) / name for name in ("fixture.crt", "fixture.key"))
        subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1",
                        "-subj", "/CN=qemu-fixture", "-keyout", key, "-out", cert],
                       check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        public = subprocess.check_output(["openssl", "pkey", "-in", key, "-pubout", "-outform", "DER"])
        pin = "sha256//" + base64.b64encode(hashlib.sha256(public).digest()).decode()
        wrong = "sha256//" + base64.b64encode(bytes(32)).decode()
        requests = []

        class Station(BaseHTTPRequestHandler):
            def handle(self):
                try:
                    super().handle()
                except (ConnectionResetError, BrokenPipeError):
                    pass

            def do_GET(self):
                requests.append((self.path.split("?")[0], self.headers.get("X-Cmprovision-Run")))
                if self.path.startswith("/scriptexecute/secure?"):
                    body = f"""#!/bin/sh
# cmprovision-transport spki-v1
trap 'poweroff -f' EXIT
head -n 1 "$CMP_TRANSPORT_PROFILE" >/tmp/wrong-profile
echo '{wrong}' >>/tmp/wrong-profile
CMP_TRANSPORT_PROFILE=/tmp/wrong-profile cmprovision-request --silent --header 'X-Cmprovision-Run: rejected-fixture' /rejected
[ "$?" -eq 90 ] || exit 1
cmprovision-request --fail --silent --header 'X-Cmprovision-Run: accepted-fixture' /accepted
""".encode()
                else:
                    body = b"fixture"
                self.send_response(200)
                self.send_header("Content-Length", str(len(body)))
                self.end_headers()
                self.wfile.write(body)

            def log_message(self, *_):
                pass

        with ThreadingHTTPServer(("127.0.0.1", 0), Station) as server:
            context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
            context.load_cert_chain(cert, key)
            server.socket = context.wrap_socket(server.socket, server_side=True)
            threading.Thread(target=server.serve_forever, daemon=True).start()
            origin = f"https://10.0.2.2:{server.server_port}"
            cmdline = f"console=ttyAMA0 cmprovision.transport=spki-v1 cmprovision.origin={origin} cmprovision.spki={pin}"
            try:
                with (work / "qemu-pinned.log").open("wb") as log:
                    subprocess.run(["qemu-system-aarch64", "-M", "virt", "-cpu", "cortex-a72", "-smp", "2",
                                    "-m", "768", "-nographic", "-no-reboot", "-kernel", boot / "kernel8.img",
                                    "-initrd", boot / "scriptexecute.img", "-append", cmdline, "-netdev", "user,id=n0",
                                    "-device", "virtio-net-device,netdev=n0"], stdout=log, stderr=subprocess.STDOUT,
                                   timeout=180, check=True)
            finally:
                server.shutdown()
        if requests != [("/scriptexecute/secure", None), ("/accepted", "accepted-fixture")]:
            raise RuntimeError(f"unexpected pinned provisioning requests {requests!r}")


if __name__ == "__main__":
    check(Path(sys.argv[1]), Path(sys.argv[2]))
