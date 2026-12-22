"""One administrator-defined Cisco async line per private, socket-activated relay."""
from contextlib import contextmanager
import ipaddress
import json
import os
from pathlib import Path
import re
import select
import socket
import stat


DRIVER = "Cisco reverse Telnet"
PREFIX = "cmprovision-reverse-"


def inventory(line_type, runtime=Path("/run"), owner=0):
    """Only enable lines explicitly started by the system administrator."""
    for path in sorted(runtime.glob(PREFIX + "*.sock")):
        name = path.name[len(PREFIX):-5]
        if not re.fullmatch(r"[a-zA-Z0-9][a-zA-Z0-9_-]{0,39}", name):
            continue
        try:
            info = path.lstat()
        except OSError:
            continue
        if info.st_uid != owner or not stat.S_ISSOCK(info.st_mode) or info.st_mode & 0o077:
            continue
        # Negative IDs cannot collide with a local device number.
        yield line_type(path, -info.st_ino, DRIVER, name, "", "", str(info.st_ctime_ns),
                        None, "telnet/"+name)


@contextmanager
def claim(line, refresh, writable):
    with socket.socket(socket.AF_UNIX) as channel:
        channel.settimeout(8)
        if not writable or refresh() != line:
            raise OSError("Line unavailable")
        channel.connect(str(line.node))
        if channel.recv(1) != b"\x01" or refresh() != line:
            raise OSError("Terminal server unavailable")
        channel.setblocking(False)
        yield channel.fileno()


def endpoint(raw):
    value = json.loads(raw)
    if not isinstance(value, dict) or set(value) != {"address", "line"}:
        raise ValueError("Expected an IPv4 address and an async line number")
    address, line = value["address"], value["line"]
    if not isinstance(address, str) or type(line) is not int or not 1 <= line <= 999:
        raise ValueError("Invalid line")
    ip = ipaddress.IPv4Address(address)
    if ip.is_loopback or ip.is_link_local or ip.is_unspecified or ip.is_multicast or ip.is_reserved:
        raise ValueError("Invalid terminal server")
    return str(ip), 2000 + line


class Telnet:
    """NVT stream with bounded state, including fragmented IAC and subnegotiation."""
    IAC, WILL, WONT, DO, DONT, SB, SE = 255, 251, 252, 253, 254, 250, 240

    def __init__(self):
        self.state = None
        self.remote, self.local = set(), set()
        self.cr = False

    def encode(self, data):
        if 0 not in self.local:
            data = data.replace(b"\r", b"\r\0").replace(b"\r\0\n", b"\r\n")
        return data.replace(b"\xff", b"\xff\xff")

    def receive(self, data):
        text, reply = bytearray(), bytearray()
        for byte in data:
            if self.state is None:
                if byte == self.IAC:
                    self.state = self.IAC
                else:
                    if not (self.cr and byte == 0):
                        text.append(byte)
                    self.cr = byte == 13 and 0 not in self.remote
            elif self.state == self.IAC:
                if byte == self.IAC:
                    text.append(byte)
                    self.cr = False
                self.state = byte if byte in (self.WILL, self.WONT, self.DO, self.DONT, self.SB) else None
            elif self.state == self.SB:
                if byte == self.IAC:
                    self.state = self.SE
            elif self.state == self.SE:
                self.state = None if byte == self.SE else self.SB
            else:
                remote = self.state in (self.WILL, self.WONT)
                options = self.remote if remote else self.local
                yes, no = (self.DO, self.DONT) if remote else (self.WILL, self.WONT)
                # Binary and Suppress Go Ahead in either direction, echo only by the server.
                allowed = byte in (0, 3) or remote and byte == 1
                if self.state in (self.WILL, self.DO):
                    if byte not in options:
                        reply.extend((self.IAC, yes if allowed else no, byte))
                    if allowed:
                        options.add(byte)
                elif byte in options:
                    options.remove(byte)
                    reply.extend((self.IAC, no, byte))
                self.state = None
        return bytes(text), bytes(reply)


def bridge(client, peer):
    protocol = Telnet()
    client.settimeout(5)
    peer.settimeout(5)
    client.sendall(b"\x01")
    while True:
        readable = select.select([client, peer], [], [])[0]
        for source in readable:
            chunk = source.recv(8192)
            if not chunk:
                return
            if source is client:
                peer.sendall(protocol.encode(chunk))
            else:
                text, reply = protocol.receive(chunk)
                if reply:
                    peer.sendall(reply)
                if text:
                    client.sendall(text)


if __name__ == "__main__":
    # One accepted stream, one fixed endpoint. Never interpret browser data as a destination.
    if os.environ.get("LISTEN_FDS") != "1" or os.environ.get("LISTEN_PID") != str(os.getpid()):
        raise SystemExit("Expected one systemd listening socket")
    with socket.socket(fileno=3) as listener:
        listener.settimeout(5)
        with listener.accept()[0] as client:
            try:
                with (Path(os.environ["CREDENTIALS_DIRECTORY"]) / "line").open() as config:
                    target = endpoint(config.read(1025))
                with socket.create_connection(target, timeout=5) as peer:
                    bridge(client, peer)
            except (OSError, ValueError):
                raise SystemExit("Reverse Telnet line unavailable") from None
