"""Authenticate SSH clients and pass one binary terminal channel to the USB relay."""
from base64 import b64decode
from contextlib import suppress
import hashlib
import hmac
import io
import logging
import os
from pathlib import Path
import select
import socket
import threading
import time

import paramiko


HOST_KEY = Path("/etc/default/cmprovision-serial-ssh-host-key")
USERNAME = "console"
WINDOW = 65536
LOG = logging.getLogger("cmprovision-serial-tcp")


def password_digest(value, salt):
    return hashlib.pbkdf2_hmac("sha256", value.encode("utf-8"), salt, 600_000).hex()


def hash_password(value):
    if not isinstance(value, str) or not 12 <= len(value) <= 128 or "\x00" in value:
        raise ValueError("Choose an SSH console password of 12–128 characters.")
    salt = os.urandom(16)
    return salt.hex() + ":" + password_digest(value, salt)


def public_keys(lines):
    keys = set()
    for line in lines:
        parts = line.split(maxsplit=2)
        if len(parts) < 2 or parts[0] != "ssh-ed25519":
            raise ValueError("Use OpenSSH Ed25519 public keys, one per line.")
        try:
            blob = b64decode(parts[1], validate=True)
            key = paramiko.Ed25519Key(data=blob)
            if key.asbytes() != blob:
                raise ValueError("Invalid Ed25519 public key.")
            keys.add(blob)
        except (ValueError, EOFError, paramiko.SSHException) as error:
            raise ValueError("Use valid OpenSSH Ed25519 public keys, one per line.") from error
    return keys


def host_identity(read_root_text):
    try:
        return paramiko.Ed25519Key(file_obj=io.StringIO(read_root_text(HOST_KEY, 8192)))
    except paramiko.SSHException as error:
        raise ValueError("The station's network console host key is invalid.") from error


class ConsoleLogin(paramiko.ServerInterface):
    def __init__(self, keys, password_hash):
        self.keys = keys
        self.password_hash = password_hash
        self.failures = 0
        self.channel_opened = False
        self.shell = threading.Event()

    def get_allowed_auths(self, username):
        if username != USERNAME or self.failures >= 3:
            return ""
        return ",".join(method for method, configured in (
            ("publickey", self.keys), ("password", self.password_hash)) if configured)

    def check_auth_publickey(self, username, key):
        if username == USERNAME and key.get_name() == "ssh-ed25519" and key.asbytes() in self.keys:
            return paramiko.AUTH_SUCCESSFUL
        return paramiko.AUTH_FAILED

    def check_auth_password(self, username, password):
        if self.failures < 3 and username == USERNAME and self.password_hash and len(password) <= 128:
            salt, expected = self.password_hash.split(":")
            if hmac.compare_digest(password_digest(password, bytes.fromhex(salt)), expected):
                return paramiko.AUTH_SUCCESSFUL
        self.failures += 1
        return paramiko.AUTH_FAILED

    def check_channel_request(self, kind, chanid):
        if kind != "session" or self.channel_opened:
            return paramiko.OPEN_FAILED_ADMINISTRATIVELY_PROHIBITED
        self.channel_opened = True
        return paramiko.OPEN_SUCCEEDED

    def check_channel_pty_request(self, channel, term, width, height, pixelwidth, pixelheight, modes):
        return True

    def check_channel_window_change_request(self, channel, width, height, pixelwidth, pixelheight):
        return True

    def check_channel_shell_request(self, channel):
        if self.shell.is_set():
            return False
        self.shell.set()
        return True


def network_channel(transport, login, stop):
    deadline = time.monotonic() + 15
    channel = None
    while transport.is_active() and not stop.is_set() and time.monotonic() < deadline and login.failures < 3:
        if channel is None:
            channel = transport.accept(timeout=.2)
        elif channel.closed:
            break
        elif login.shell.wait(.2):
            return channel
    return None


def relay_channel(channel, stream, stop):
    """Keep independent bounded buffers and drain output after SSH input EOF."""
    incoming, outgoing = bytearray(), bytearray()
    input_eof = stream_eof = write_eof = False
    stream.setblocking(False)
    channel.setblocking(False)
    while not stop.is_set() and not channel.closed:
        readers = []
        if not input_eof and len(incoming) < WINDOW:
            readers.append(channel)
        if not stream_eof and len(outgoing) < WINDOW:
            readers.append(stream)
        readable, writable, _ = select.select(readers, [stream] if incoming else [], [], .05)
        if channel in readable:
            with suppress(socket.timeout):
                chunk = channel.recv(min(16384, WINDOW - len(incoming)))
                input_eof = not chunk
                incoming.extend(chunk)
        if stream in readable:
            chunk = stream.recv(min(16384, WINDOW - len(outgoing)))
            stream_eof = not chunk
            outgoing.extend(chunk)
        if stream in writable:
            del incoming[:stream.send(incoming)]
        if outgoing and channel.send_ready():
            with suppress(socket.timeout):
                del outgoing[:channel.send(bytes(outgoing))]
        if stream_eof and not outgoing:
            return
        if input_eof and not incoming and not write_eof:
            stream.shutdown(socket.SHUT_WR)
            write_eof = True


def use_console(channel, endpoint, peer, stop, open_console, bridge):
    with open_console(endpoint) as fd:
        LOG.info("SSH %d opened by %s", endpoint.port, peer)
        stream, serial = socket.socketpair()
        with stream, serial:
            cancelled = threading.Event()

            def pump_uart():
                with serial:
                    with suppress(OSError):
                        bridge(serial, fd, cancelled, endpoint.idle_timeout_minutes * 60)

            worker = threading.Thread(target=pump_uart)
            worker.start()
            try:
                relay_channel(channel, stream, stop)
            finally:
                cancelled.set()
                worker.join()


def handlers(endpoints, read_root_text, open_console, bridge, busy, unavailable):
    identity = host_identity(read_root_text)
    return {entry: handler(entry, identity, public_keys(entry.ssh_keys), open_console, bridge, busy, unavailable)
            for entry in endpoints}


def handler(endpoint, identity, keys, open_console, bridge, busy, unavailable):
    def serve(client, peer, _endpoint, stop):
        with client, paramiko.Transport(client, default_window_size=WINDOW, default_max_packet_size=16384) as transport:
            transport.get_security_options().key_types = ("ssh-ed25519",)
            transport.disabled_algorithms["pubkeys"] = [key for key in transport.preferred_pubkeys if key != "ssh-ed25519"]
            transport.add_server_key(identity)
            transport.banner_timeout = transport.auth_timeout = transport.handshake_timeout = 10
            login = ConsoleLogin(keys, endpoint.password_hash)
            try:
                transport.start_server(event=threading.Event(), server=login)
                channel = network_channel(transport, login, stop)
                if channel is None:
                    return
                with channel:
                    try:
                        use_console(channel, endpoint, peer, stop, open_console, bridge)
                        channel.send_exit_status(0)
                    except (busy, unavailable):
                        channel.sendall_stderr(b"USB console is busy or unavailable.\r\n")
                        channel.send_exit_status(1)
            except (EOFError, OSError, paramiko.SSHException):
                LOG.debug("SSH %d connection ended", endpoint.port)
            finally:
                LOG.info("SSH %d closed for %s", endpoint.port, peer)

    return serve
