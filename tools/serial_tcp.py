#!/usr/bin/python3 -I
"""Opt-in network access to selected USB console cables on a management interface."""
import argparse
from contextlib import contextmanager, ExitStack
from dataclasses import dataclass
import fcntl
from functools import cache, partial
import hashlib
import importlib.util
from ipaddress import IPv4Address, IPv4Network
import json
import logging
import os
from pathlib import Path
import re
import select
import signal
import socket
import stat
import struct
import sys
import termios
import threading
import time


CONFIG = Path("/etc/default/cmprovision-serial-tcp.json")
TIMEOUTS = Path("/etc/default/cmprovision-console-timeouts.json")
STAND_INTERFACE = Path("/etc/default/cmprovision-stand-interface")
RESCUE_STATUS = Path("/run/cmprovision/rescue-wifi.json")
PROFILE = Path("/usr/lib/cmprovision/serial-web/profile")
BUFFER_LIMIT = 64 * 1024
DEFAULT_IDLE_TIMEOUT_MINUTES = 30
EOF_QUIET_SECONDS = 2
EOF_MAX_SECONDS = 30
POLL_MILLISECONDS = 500
NETWORK_CHECK_SECONDS = 2
LOG = logging.getLogger("cmprovision-serial-tcp")

# Isolated Python loads its dependencies from the same root-installed directory.
def sibling(name, filename):
    spec = importlib.util.spec_from_file_location(name, Path(__file__).resolve().with_name(filename))
    module = importlib.util.module_from_spec(spec)
    sys.modules[spec.name] = module
    spec.loader.exec_module(module)
    return module


cli = sibling("cmprovision_serial_console_tcp", "serial-console.py")
remote_ids = cli.RemoteInventory()
binding = sibling("cmprovision_serial_binding", "serial_binding.py")
BindingUnavailable = binding.BindingUnavailable


@dataclass(frozen=True)
class Endpoint:
    port: int
    adapter: str
    baud: int
    frame: str
    protocol: str = "raw"
    ssh_keys: tuple[str, ...] = ()
    password_hash: str = ""
    idle_timeout_minutes: int = DEFAULT_IDLE_TIMEOUT_MINUTES


@dataclass(frozen=True)
class Config:
    interface: str
    address: str
    clients: tuple[binding.ClientRange, ...]
    ports: tuple[Endpoint, ...]
    protected_networks: tuple[IPv4Network, ...] = ()

    def allows_client(self, peer, rescue_network=None):
        address = IPv4Address(peer)
        if str(address) == self.address or any(address in network for network in self.protected_networks):
            return False
        if rescue_network and address in rescue_network:
            return False
        return any(rule.first <= address <= rule.last for rule in self.clients)

    def check_connected_ports(self, lines):
        adapters = {port.adapter for port in self.ports}
        if any(has_multiple_listeners(line, adapters) for line in lines):
            raise ValueError("Assign each USB serial line to only one TCP port.")


def unicast(value):
    return binding.unicast(value, binding.STAND_AND_RESCUE if profile() == "station" else ())


def has_multiple_listeners(line, adapters):
    return len(adapters.intersection(line.aliases)) > 1


def connected_lines():
    return remote_ids.resolve(cli.inventory())


def parse_config(data):
    if not isinstance(data, dict) or set(data) != {"interface", "address", "clients", "ports"}:
        raise ValueError("Expected interface, address, clients and ports.")
    interface = data["interface"]
    blocked = binding.STAND_AND_RESCUE if profile() == "station" else ()
    address = binding.pair(interface, data["address"], blocked)["address"]
    if not isinstance(data["clients"], list) or not 1 <= len(data["clients"]) <= 32:
        raise ValueError("List 1–32 client IPv4 addresses, CIDR prefixes or ranges.")
    clients = tuple(binding.ClientRange.parse(rule) for rule in data["clients"])
    if any(rule.overlaps(network) for rule in clients for network in binding.NON_UNICAST):
        raise ValueError("Client IPv4 rules must contain only permitted unicast management addresses.")
    for network in blocked:
        if any(rule.within(network) for rule in clients):
            raise ValueError(f"Client rules entirely inside the protected network {network} cannot grant access.")
    local = IPv4Address(address)
    if any(rule.first == rule.last == local for rule in clients):
        raise ValueError("The station address cannot be a client address.")
    if not isinstance(data["ports"], list) or not 1 <= len(data["ports"]) <= 16:
        raise ValueError("Configure 1–16 console ports.")

    ports = []
    for entry in data["ports"]:
        fields = {"port", "adapter", "baud", "frame"}
        if (not isinstance(entry, dict) or not fields <= entry.keys()
                or entry.keys() - fields - {"protocol", "ssh_keys", "password_hash", "idle_timeout_minutes"}):
            raise ValueError("Each port requires port, adapter, baud and frame.")
        port, adapter, baud, frame = (entry[k] for k in ("port", "adapter", "baud", "frame"))
        if type(port) is not int or not 1024 <= port <= 65535:
            raise ValueError("Choose a TCP port from 1024 to 65535.")
        if not isinstance(adapter, str) or not adapter.isascii() or not adapter.isprintable():
            raise ValueError("Choose a stable USB ID from cmprovision-console list.")
        kind, _, name = adapter.partition("/")
        if kind not in ("by-id", "by-path") or not 1 <= len(name) <= 255 or "/" in name or name in (".", ".."):
            raise ValueError("Choose a stable USB ID from cmprovision-console list.")
        if type(baud) is not int or baud not in cli.RATES or frame not in cli.AUTO_FRAMES:
            raise ValueError("Choose a supported baud rate and a fixed frame.")
        idle_timeout = entry.get("idle_timeout_minutes", DEFAULT_IDLE_TIMEOUT_MINUTES)
        if type(idle_timeout) is not int or idle_timeout < 1:
            raise ValueError("The idle timeout must be a positive whole number of minutes.")
        protocol = entry.get("protocol", "raw")
        keys, password = entry.get("ssh_keys", []), entry.get("password_hash", "")
        if protocol not in ("raw", "ssh") or not isinstance(keys, list) or len(keys) > 8:
            raise ValueError("Choose Raw TCP or SSH with up to eight public keys.")
        if any(not isinstance(key, str) or not 1 <= len(key) <= 1024
               or not key.isascii() or not key.isprintable() for key in keys):
            raise ValueError("Use one OpenSSH public key per line.")
        if not isinstance(password, str) or (password and not re.fullmatch(r"[a-f0-9]{32}:[a-f0-9]{64}", password)):
            raise ValueError("Invalid SSH password hash.")
        if (protocol == "ssh") != bool(keys or password):
            raise ValueError("SSH requires a password or public key. Raw TCP uses the IP allowlist.")
        ports.append(Endpoint(port, adapter, baud, frame, protocol, tuple(keys), password, idle_timeout))
    adapters = {port.adapter for port in ports}
    if len({port.port for port in ports}) != len(ports) or len(adapters) != len(ports):
        raise ValueError("Each TCP port and USB identifier must be unique.")
    return Config(interface, address, clients, tuple(ports), blocked)


def read_root_text(path, limit):
    parent = path.parent.lstat()
    if not stat.S_ISDIR(parent.st_mode) or parent.st_uid != 0 or parent.st_mode & 0o022:
        raise ValueError("Insecure configuration directory.")
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    try:
        info = os.fstat(fd)
        if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022 or info.st_size > limit:
            raise ValueError("Insecure or oversized configuration file.")
        with os.fdopen(fd, "rb", closefd=False) as source:
            value = source.read(limit + 1)
        if len(value) > limit:
            raise ValueError("Oversized configuration file.")
        return value.decode("utf-8")
    finally:
        os.close(fd)


def read_timeouts():
    try:
        return read_root_text(TIMEOUTS, 65536)
    except FileNotFoundError:
        return ""


def config_digest(raw):
    return hashlib.sha256(raw.encode()).hexdigest()


def with_timeouts(raw, timeouts):
    document = json.loads(raw)
    if timeouts and isinstance(document, dict) and isinstance(document.get("ports"), list):
        labels = json.loads(timeouts)
        if not isinstance(labels, dict):
            raise ValueError("Invalid console timeout settings.")
        values = labels.get(config_digest(raw), {})
        if not isinstance(values, dict):
            raise ValueError("Invalid console timeout values.")
        for port in document["ports"]:
            if isinstance(port, dict) and isinstance(port.get("adapter"), str) and port["adapter"] in values:
                port["idle_timeout_minutes"] = values[port["adapter"]]
    return document


def profile():
    try:
        value = read_root_text(PROFILE, 64).strip()
    except FileNotFoundError:
        # Older station packages shipped no marker. Keep the station restrictions.
        return "station"
    if value not in ("station", "standalone"):
        raise ValueError("Invalid console installation profile.")
    return value


def stand_interface():
    try:
        interface = read_root_text(STAND_INTERFACE, 64).strip()
    except FileNotFoundError:
        return "eth0"
    if not binding.IFNAME.fullmatch(interface):
        raise ValueError("Invalid stand interface.")
    return interface


def rescue_status():
    try:
        state = json.loads(read_root_text(RESCUE_STATUS, 65536))
    except FileNotFoundError:
        return {}
    if not isinstance(state, dict) or state.get("schema") != 1:
        raise ValueError("Invalid rescue access point status.")
    return state


def check_management(config):
    try:
        interfaces = json.loads(cli.command(
            ["/usr/sbin/ip", "-j", "-4", "address", "show", "up", "dev", config.interface]))
    except cli.Unavailable as exc:
        raise BindingUnavailable("The management interface is unavailable.") from exc
    addresses = {IPv4Address(addr["local"]) for iface in interfaces for addr in iface.get("addr_info", [])}
    if IPv4Address(config.address) not in addresses:
        raise BindingUnavailable("The bind address is not assigned to the management interface.")
    if profile() == "station":
        return binding.check_station(config.interface, addresses, config.clients, stand_interface(), rescue_status())


def open_listener(config, endpoint):
    listener = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    try:
        listener.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
        listener.setsockopt(socket.SOL_SOCKET, socket.SO_BINDTODEVICE, config.interface.encode("ascii") + b"\0")
        listener.bind((config.address, endpoint.port))
        listener.listen(4)
        listener.setblocking(False)
        return listener
    except OSError:
        listener.close()
        raise


@contextmanager
def open_console(endpoint, *, assigned_adapters=frozenset()):
    def refresh():
        line = cli.select_line(connected_lines(), endpoint.adapter)
        if has_multiple_listeners(line, assigned_adapters):
            raise cli.Unavailable("Multiple listeners refer to this USB serial line.")
        return line

    line = refresh()
    with cli.operator_lock(line), cli.claim(line, refresh, writable=True) as fd:
        cli.set_frame(fd, endpoint.baud, endpoint.frame, mark_errors=False)
        yield fd


def serial_drained(fd):
    try:
        pending = fcntl.ioctl(fd, termios.TIOCOUTQ, bytes(4))
    except OSError:
        return False
    return struct.unpack("i", pending)[0] == 0


def bridge(client, serial, stop, idle_seconds):
    client.setblocking(False)
    network = client.fileno()
    to_serial, to_network = bytearray(), bytearray()
    outgoing = {network: to_network, serial: to_serial}
    received = {network: to_serial, serial: to_network}
    client_eof = None
    client_writable = True
    last_io = time.monotonic()
    while not stop.is_set():
        now = time.monotonic()
        if now - last_io >= idle_seconds:
            return
        if client_eof is not None:
            if now - client_eof >= EOF_MAX_SECONDS:
                return
            if not to_serial and not to_network and now - last_io >= EOF_QUIET_SECONDS and serial_drained(serial):
                return
        poll = select.poll()
        network_events = select.POLLIN if client_eof is None and len(to_serial) < BUFFER_LIMIT else 0
        network_events |= select.POLLOUT if to_network and client_writable else 0
        if network_events:
            poll.register(network, network_events)
        serial_events = select.POLLIN if client_writable and len(to_network) < BUFFER_LIMIT else 0
        serial_events |= select.POLLOUT if to_serial else 0
        poll.register(serial, serial_events)

        for fd, events in poll.poll(POLL_MILLISECONDS):
            if events & (select.POLLERR | select.POLLNVAL) or fd == serial and events & select.POLLHUP:
                return
            if fd == network and events & select.POLLHUP:
                client_writable = False
                to_network.clear()
            if events & select.POLLOUT and outgoing[fd]:
                try:
                    written = os.write(fd, outgoing[fd])
                except BlockingIOError:
                    pass
                else:
                    del outgoing[fd][:written]
                    last_io = time.monotonic()
            if events & (select.POLLIN | select.POLLHUP):
                queue = received[fd]
                room = BUFFER_LIMIT - len(queue)
                if not room or fd == network and client_eof is not None:
                    continue
                try:
                    chunk = os.read(fd, min(room, 8192))
                except BlockingIOError:
                    continue
                if chunk:
                    queue.extend(chunk)
                    last_io = time.monotonic()
                elif fd == network:
                    client_eof = last_io = time.monotonic()
                else:
                    return


def serve_client(client, peer, endpoint, stop, *, open_port=open_console):
    with client:
        try:
            with open_port(endpoint) as fd:
                LOG.info("TCP %d opened by %s", endpoint.port, peer)
                bridge(client, fd, stop, endpoint.idle_timeout_minutes * 60)
        except cli.Busy:
            LOG.info("TCP %d cable is busy", endpoint.port)
        except (OSError, termios.error, cli.Unavailable):
            LOG.info("TCP %d cable disconnected or unavailable", endpoint.port)
        finally:
            LOG.info("TCP %d closed for %s", endpoint.port, peer)


@cache
def ssh_module():
    spec = importlib.util.spec_from_file_location(
        "cmprovision_serial_ssh", Path(__file__).resolve().with_name("serial_ssh.py"),
    )
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


def notify_ready():
    address = os.environ.get("NOTIFY_SOCKET")
    if address:
        with socket.socket(socket.AF_UNIX, socket.SOCK_DGRAM) as sender:
            sender.connect("\0" + address[1:] if address.startswith("@") else address)
            sender.sendall(b"READY=1")


@dataclass
class ClientSession:
    peer: str
    stop: threading.Event
    thread: threading.Thread


def serve(config, stop):
    sessions = {}
    try:
        rescue_network = check_management(config)
        open_port = partial(open_console, assigned_adapters={port.adapter for port in config.ports})
        raw_handler = partial(serve_client, open_port=open_port)
        ssh_ports = [endpoint for endpoint in config.ports if endpoint.protocol == "ssh"]
        handlers = ssh_module().handlers(ssh_ports, read_root_text, open_port, bridge, cli.Busy, cli.Unavailable) if ssh_ports else {}
        with ExitStack() as stack:
            listeners = {stack.enter_context(open_listener(config, port)): port for port in config.ports}
            LOG.info("Listening on %s via %s for %d USB consoles", config.address, config.interface, len(listeners))
            notify_ready()
            next_network_check = time.monotonic() + NETWORK_CHECK_SECONDS
            while not stop.is_set():
                ready, _, _ = select.select(listeners, [], [], POLL_MILLISECONDS / 1000)
                now = time.monotonic()
                if now >= next_network_check:
                    rescue_network = check_management(config)
                    for session in sessions.values():
                        if not config.allows_client(session.peer, rescue_network):
                            session.stop.set()
                    next_network_check = now + NETWORK_CHECK_SECONDS
                for listener in ready:
                    try:
                        client, (peer, _) = listener.accept()
                    except (BlockingIOError, ConnectionAbortedError):
                        continue
                    endpoint = listeners[listener]
                    previous = sessions.get(endpoint)
                    if (stop.is_set() or (previous and previous.thread.is_alive())
                            or not config.allows_client(peer, rescue_network)):
                        client.close()
                        continue
                    try:
                        if not config.allows_client(peer, check_management(config)):
                            client.close()
                            continue
                        handler = handlers.get(endpoint, raw_handler)
                        cancel = threading.Event()
                        thread = threading.Thread(target=handler, args=(client, peer, endpoint, cancel))
                        thread.start()
                    except (OSError, ValueError, RuntimeError, cli.Unavailable):
                        client.close()
                        raise
                    sessions[endpoint] = ClientSession(peer, cancel, thread)
    finally:
        for session in sessions.values():
            session.stop.set()
        for session in sessions.values():
            session.thread.join()


def watch_binding(config, stop):
    unavailable = None
    while not stop.is_set():
        try:
            serve(config, stop)
            return
        except BindingUnavailable as exc:
            message = str(exc)
            if message != unavailable:
                LOG.warning("Waiting for management binding: %s", message)
                unavailable = message
                notify_ready()
            stop.wait(NETWORK_CHECK_SECONDS)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--check", action="store_true", help="validate configuration without listening")
    args = parser.parse_args()
    logging.basicConfig(level=logging.INFO, format="%(message)s")
    try:
        config = parse_config(with_timeouts(read_root_text(CONFIG, 65536), read_timeouts()))
        if args.check:
            config.check_connected_ports(connected_lines())
            check_management(config)
            print(f"{len(config.ports)} TCP consoles configured on {config.address} via {config.interface}")
            return 0

        stop = threading.Event()
        for sig in (signal.SIGTERM, signal.SIGINT):
            signal.signal(sig, lambda *_: stop.set())
        watch_binding(config, stop)
        return 0
    except (ValueError, OSError, ImportError, cli.Unavailable) as exc:
        LOG.error("TCP consoles: %s", exc)
        return 1


if __name__ == "__main__":
    sys.exit(main())
