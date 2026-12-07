"""Exercise the same pinned client used by S99 and the installed first-boot service."""
import base64
import hashlib
import http.server
from pathlib import Path
import os
import shutil
import ssl
import subprocess
import tempfile
import threading
import unittest


ROOT = Path(__file__).resolve().parents[2]
OVERLAY = ROOT / "utility-os/board/cmprovision/rootfs-overlay"
CLIENT = OVERLAY / "usr/bin/cmprovision-request"


class BootTransport(unittest.TestCase):
    def test_buildroot_and_boot_image_declare_the_pinned_transport(self):
        config = (ROOT / "utility-os/configs/cmprovision_defconfig").read_text().splitlines()
        self.assertIn("BR2_PACKAGE_LIBCURL_OPENSSL=y", config)
        self.assertNotIn("BR2_PACKAGE_LIBCURL_TLS_NONE=y", config)
        self.assertEqual((OVERLAY / "etc/cmprovision-transport-version").read_bytes(), b"spki-v1\n")

    @classmethod
    def setUpClass(cls):
        if not all(shutil.which(binary) for binary in ("sh", "curl", "openssl")):
            raise unittest.SkipTest("requires POSIX sh, curl and openssl")
        cls.temp = tempfile.TemporaryDirectory()
        cls.addClassCleanup(cls.temp.cleanup)
        base = Path(cls.temp.name)
        key, cert = base / "key", base / "cert"
        subprocess.run(["openssl", "req", "-new", "-x509", "-newkey", "rsa:2048", "-nodes",
                        "-days", "1", "-subj", "/CN=temporary-test-station", "-keyout", key, "-out", cert],
                       check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        der = subprocess.check_output(["openssl", "pkey", "-in", key, "-pubout", "-outform", "DER"])
        cls.pin = "sha256//" + base64.b64encode(hashlib.sha256(der).digest()).decode()
        cls.seen = []

        class Fixtures(http.server.BaseHTTPRequestHandler):
            def handle(self):
                try:
                    super().handle()
                except (ConnectionResetError, BrokenPipeError):
                    pass  # a peer with a mismatched pin closes before sending an HTTP request

            def do_GET(self):
                cls.seen.append((self.path, self.headers.get("Range"), self.headers.get("X-Cmprovision-Run")))
                if self.path == "/moved":
                    self.send_response(302)
                    self.send_header("Location", "/elsewhere")
                    self.end_headers()
                    return
                body = b"fixture"
                self.send_response(200)
                self.send_header("Content-Length", str(len(body)))
                self.end_headers()
                self.wfile.write(body)

            def log_message(self, *_):
                pass

        cls.server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Fixtures)
        tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        tls.load_cert_chain(cert, key)
        cls.server.socket = tls.wrap_socket(cls.server.socket, server_side=True)
        cls.origin = "https://127.0.0.1:" + str(cls.server.server_port)
        thread = threading.Thread(target=cls.server.serve_forever, daemon=True)
        thread.start()
        cls.addClassCleanup(cls.server.server_close)
        cls.addClassCleanup(cls.server.shutdown)

    def setUp(self):
        self.profile = Path(self.temp.name) / "profile"
        self.seen.clear()

    def call(self, *args, origin=None, pin=None):
        self.assertTrue(CLIENT.is_file(), "the Utility OS must ship its pinned request client")
        content = (self.origin if origin is None else origin) + "\n" + (self.pin if pin is None else pin) + "\n"
        self.profile.write_bytes(content.encode("ascii"))
        return subprocess.run(["sh", CLIENT.as_posix(), *args], env=dict(os.environ, CMP_TRANSPORT_PROFILE=self.profile.as_posix()),
                              capture_output=True, timeout=5)

    def test_only_the_enrolled_station_receives_range_and_run_headers(self):
        result = self.call("--silent", "--show-error", "--header", "Range: bytes=0-",
                           "--header", "X-Cmprovision-Run: fixture", "/uploads/image.gz")
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stdout, b"fixture")
        self.assertEqual(self.seen, [("/uploads/image.gz", "bytes=0-", "fixture")])

    def test_a_different_spki_fails_before_application_data(self):
        other = "sha256//" + base64.b64encode(bytes(32)).decode()
        result = self.call("--silent", "--header", "X-Cmprovision-Run: fixture", "/scriptexecute", pin=other)
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(self.seen, [])

    def test_a_redirect_fails_without_sending_the_second_request(self):
        result = self.call("--silent", "--header", "X-Cmprovision-Run: fixture", "/moved")
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(self.seen, [("/moved", None, "fixture")])

    def test_only_one_station_relative_path_is_accepted(self):
        for args in [(self.origin + "/uploads/test",), ("//other.test/data",),
                     ("/a", "/b"), ("--location", "/a"), ("--url", self.origin, "/a")]:
            with self.subTest(args=args):
                self.assertNotEqual(self.call(*args).returncode, 0)
        self.assertEqual(self.seen, [])

    def test_missing_pin_and_invalid_origins_stop_before_a_request(self):
        for origin, pin in [(self.origin, ""), ("http://127.0.0.1", self.pin),
                            (self.origin + "/extra", self.pin), ("https://user@localhost", self.pin),
                            ("https://localhost:65536", self.pin)]:
            with self.subTest(origin=origin):
                self.assertNotEqual(self.call("/scriptexecute", origin=origin, pin=pin).returncode, 0)
        self.assertEqual(self.seen, [])


if __name__ == "__main__":
    unittest.main()
