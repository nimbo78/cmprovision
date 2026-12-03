"""Local vault protocol shared by the station CLI and the exclusive UART broker."""
import json
import socket

SOCKET = "/run/cmprovision-device-vault.sock"


def request(op, **fields):
    with socket.socket(socket.AF_UNIX) as conn:
        conn.settimeout(8)
        conn.connect(SOCKET)
        conn.sendall(json.dumps(dict(fields, op=op), separators=(",", ":")).encode() + b"\n")
        with conn.makefile("rb") as stream:
            line = stream.readline(262145)
        if not line.endswith(b"\n") or len(line) > 262144:
            raise ValueError("Invalid vault reply.")
        reply = json.loads(line)
        if not reply.get("ok"):
            raise ValueError(reply.get("message", "Vault unavailable."))
        return reply
