"""Tiny loopback-only TLS fixture for the PHP sync client; stores only this test's encrypted blobs."""
from hashlib import sha256
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path
from urllib.parse import parse_qs, urlsplit
import ssl
import sys

objects = {}
directory = Path(sys.argv[1])


class Handler(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def serve(self, upload):
        token = self.headers.get("Authorization", "")
        if self.path.startswith("/project-sync/share/"):
            if token != "Bearer " + sha256(b"1" * 64).hexdigest():
                return self.send_error(403)
            if self.path.endswith("-1"):
                self.send_response(302)
                self.send_header("Location", "/project-sync/share/manifest")
                self.end_headers()
                return
            body = b"direct response"
        else:
            body = self.rfile.read(int(self.headers["Content-Length"])) if upload else b""
            query = parse_qs(urlsplit(self.path).query)
            listing = self.path.startswith("/lab?") and query.get("list-type") == ["2"]
            if (not (self.path.startswith(("/lab/project-sync/v1/", "/lab/project-sync/blobs/v1/",
                                          "/lab/project-sync/v2/", "/lab/project-sync/blobs/v2/")) or listing) or
                    not token.startswith("AWS4-HMAC-SHA256 Credential=example-access/") or
                    "/garage/s3/aws4_request" not in token or
                    self.headers.get("x-amz-content-sha256") != sha256(body).hexdigest()):
                return self.send_error(403)
            if upload:
                objects[self.path], body = body, b""
            elif self.command == "DELETE":
                objects.pop(self.path, None)
            elif listing:
                prefix = "/lab/" + query['prefix'][0]
                matches = sorted(key for key in objects if key.startswith(prefix))
                more = len(matches) > 1 and 'continuation-token' not in query
                if 'continuation-token' in query and query['continuation-token'] != ['next/+==']:
                    return self.send_error(400)
                keys = matches[:1] if more else matches[1:] if 'continuation-token' in query else matches
                entries = ''.join(f'<Contents><Key>{k[5:]}</Key><Size>{len(objects[k])}</Size>'
                                  f'<ETag>&quot;{sha256(objects[k]).hexdigest()}&quot;</ETag></Contents>' for k in keys)
                cursor = '<NextContinuationToken>next/+==</NextContinuationToken>' if more else ''
                body = (f'<ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
                        f'<Prefix>{prefix[5:]}</Prefix><KeyCount>{len(keys)}</KeyCount>'
                        f'<IsTruncated>{str(more).lower()}</IsTruncated>{entries}{cursor}</ListBucketResult>').encode()
            elif self.path in objects:
                body = objects[self.path]
            else:
                return self.send_error(404)
        self.send_response(204 if self.command == "DELETE" else 200)
        if upload:
            self.send_header("ETag", '"' + sha256(objects[self.path]).hexdigest() + '"')
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):
        self.serve(False)

    def do_PUT(self):
        self.serve(True)

    def do_DELETE(self):
        self.serve(False)


server = HTTPServer(("127.0.0.1", 0), Handler)
context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
context.load_cert_chain(directory / "cert.pem", directory / "key.pem")
server.socket = context.wrap_socket(server.socket, server_side=True)
print(server.server_address[1], flush=True)
server.serve_forever()
