"""Publish the local HTTPS panel on one explicitly selected network address."""
import asyncio
from contextlib import suppress
import errno
import json
from pathlib import Path
import socket
import sys
import time
from types import SimpleNamespace

sys.path.insert(0, "/usr/lib/cmprovision/serial-web")
import serial_tcp as tcp


WEB_CONFIG = Path("/etc/default/cmprovision-console-web.json")
WEB_PORT = 8443
MAX_CONNECTIONS = 32


def read_settings():
    try:
        raw = tcp.read_root_text(WEB_CONFIG, 1024)
    except FileNotFoundError:
        return "", None
    value = json.loads(raw)
    if not isinstance(value, dict) or set(value) != {"interface", "address", "expires"}:
        raise ValueError("Invalid web listener configuration.")
    if type(value["expires"]) is not int or value["expires"] < 0:
        raise ValueError("Invalid web listener expiry.")
    tcp.binding.pair(value["interface"], value["address"])
    return raw, value


def active(settings):
    return settings and (not settings["expires"] or settings["expires"] > time.time())


def check(settings):
    tcp.check_management(tcp.Config(settings["interface"], settings["address"], frozenset(), ()))


async def pipe(reader, writer):
    while True:
        chunk = await reader.read(16384)
        if not chunk:
            break
        writer.write(chunk)
        await writer.drain()
    if writer.can_write_eof():
        writer.write_eof()


async def handle(reader, writer):
    local = None
    try:
        # Published clients and the local SSH tunnel have separate login rate limits.
        incoming, local = await asyncio.wait_for(
            asyncio.open_connection("127.0.0.1", WEB_PORT, local_addr=("127.0.0.2", 0)), 3,
        )
        async with asyncio.TaskGroup() as tasks:
            tasks.create_task(pipe(reader, local))
            tasks.create_task(pipe(incoming, writer))
    except* (OSError, TimeoutError):
        pass
    finally:
        writer.close()
        if local:
            local.close()


async def publish(settings):
    clients = set()

    def connect(reader, writer):
        if len(clients) >= MAX_CONNECTIONS:
            writer.close()
            return
        task = asyncio.create_task(handle(reader, writer))
        clients.add(task)
        task.add_done_callback(clients.discard)

    while active(settings):
        try:
            check(settings)
            endpoint = SimpleNamespace(port=WEB_PORT)
            with tcp.open_listener(tcp.Config(settings["interface"], settings["address"], frozenset(), ()),
                                   endpoint) as listener:
                server = await asyncio.start_server(connect, sock=listener, limit=65536)
                try:
                    tcp.notify_ready()
                    while active(settings):
                        await asyncio.sleep(1)
                        _, updated = read_settings()
                        if not updated or any(updated[key] != settings[key] for key in ("interface", "address")):
                            return
                        settings = updated
                        if active(settings):
                            check(settings)
                finally:
                    server.close()
                    pending = tuple(clients)
                    for task in pending:
                        task.cancel()
                    await asyncio.gather(*pending, return_exceptions=True)
                    await server.wait_closed()
        except tcp.BindingUnavailable:
            tcp.notify_ready()
            await asyncio.sleep(2)
            _, settings = read_settings()
        except OSError as exc:
            if exc.errno not in (errno.ENODEV, errno.EADDRNOTAVAIL):
                raise
            await asyncio.sleep(2)
    tcp.notify_ready()


if __name__ == "__main__":
    _, saved = read_settings()
    with suppress(KeyboardInterrupt):
        asyncio.run(publish(saved))
