#!/usr/bin/python3 -I
"""Socket-activated credential service. A restart always starts locked."""
import getpass
import json
import logging
import os
from pathlib import Path
import pwd
import re
import socket
import struct
import sys
import threading
import time
import warnings

sys.path.insert(0, str(Path(__file__).resolve().parent))
from device_vault import Vault, VaultError, check
from device_inventory import Poller
from device_vault_envelope import BrowserForms
from vault_socket import request
from vault_memory import protect_process, ram_only_swap


class Service:
    def __init__(self, path, web_uid):
        self.v = Vault(path)
        self.web_uid = web_uid
        self.next_unlock = 0
        self.forms = BrowserForms()
        self.worker = Poller(self.v)
        self.poll_slot = threading.Lock()

    def queued(self):
        try:
            self.worker.poll()
        except Exception:
            logging.error("Switch inventory worker stopped.")
        finally:
            self.poll_slot.release()

    def dispatch(self, uid, body):
        check(uid in (0, self.web_uid), "Access denied.")
        op = body["op"]
        v = self.v
        if op == "status":
            return dict(v.status(), ram_only_swap=ram_only_swap())
        if op == "form":
            return self.forms.issue(body["owner"])
        if op in ("initialize", "unlock", "profile"):
            if uid != 0:
                check("master" not in body and "password" not in body, "A sealed form is required.")
            if "envelope" in body:
                body["password" if op == "profile" else "master"] = self.forms.open(body.get("owner"), op, body["envelope"])
        if op == "redeem_usb":
            check(uid == 0, "Only the local serial broker may redeem approval.")
            return v.redeem_usb(body["ticket"], body["binding"])
        if op in ("initialize", "unlock"):
            with v.guard:
                check(time.monotonic() >= self.next_unlock, "Wait before another unlock attempt.")
                self.next_unlock = time.monotonic() + 2
                (v.unlock if op == "unlock" else v.initialize)(body["master"])
                self.forms.clear()
                self.next_unlock = 0
        elif op == "lock":
            v.lock()
            self.forms.clear()
        elif op == "profile":
            v.save_profile(body.get("id"), body["label"], body.get("username") or "", body.get("password"), body.get("default") is True)
        elif op in ("delete", "resume"):
            v.profile_action(body["id"], op)
        elif op == "enroll":
            v.enroll(body["id"], body["address"], body["port"], body["pin"], body["profile"], body.get("username") or "")
        elif op == "remove":
            v.remove_target(body["id"])
        elif op == "authorize_usb":
            with v.guard:
                ticket = v.authorize_usb(body.get("profile"), body["binding"])
                pid = body.get("profile") or v.catalog["default"]
                return {"ticket": ticket, "username": v.catalog["profiles"][pid]["username"]}
        elif op == "registered":
            rows = body["switches"]
            check(isinstance(rows, dict) and len(rows) <= 128 and
                  all(re.fullmatch(r"[1-9]\d{0,16}", k) and isinstance(ip, str) and len(ip) <= 64
                      for k, ip in rows.items()), "Invalid switch registry.")
            self.worker.set_registry(rows)
            if rows and v.key is not None and self.poll_slot.acquire(blocking=False):
                threading.Thread(target=self.queued, daemon=True).start()
        else:
            raise VaultError("Unsupported vault operation.")
        return {}

    def serve(self, conn):
        with conn:
            conn.settimeout(2)
            pid, uid, gid = struct.unpack("3i", conn.getsockopt(socket.SOL_SOCKET, socket.SO_PEERCRED, 12))
            op, result = "invalid", "denied"
            try:
                with conn.makefile("rb") as stream:
                    line = stream.readline(32769)
                check(len(line) <= 32768 and line.endswith(b"\n"), "Invalid vault request.")
                body = json.loads(line)
                check(isinstance(body, dict) and isinstance(body.get("op"), str), "Invalid vault request.")
                op = body["op"] if re.fullmatch(r"[a-z_]{1,24}", body["op"]) else "invalid"
                reply = dict(self.dispatch(uid, body), ok=True)
                result = "accepted"
            except VaultError as exc:
                reply = dict(ok=False, message=str(exc))
            except (OSError, KeyError, TypeError, ValueError):
                reply = dict(ok=False, message="Cannot complete vault operation.")
            if op not in ("registered", "status"):
                logging.info("vault op=%s uid=%d result=%s", op, uid, result)
            conn.sendall(json.dumps(reply, ensure_ascii=True).encode() + b"\n")


def main():
    protect_process()
    if len(sys.argv) > 1:
        op = sys.argv[1]
        if os.getuid() != 0 or len(sys.argv) != 2 or op not in ("initialize", "unlock", "lock", "status"):
            raise SystemExit("Use sudo cmprovision-device-vault initialize|unlock|lock|status")
        fields = {}
        if op in ("initialize", "unlock"):
            if not sys.stdin.isatty():
                raise SystemExit("An interactive administrative terminal is required.")
            warnings.simplefilter("error", getpass.GetPassWarning)
            fields["master"] = getpass.getpass("Vault master passphrase: ")
            if op == "initialize" and fields["master"] != getpass.getpass("Repeat master passphrase: "):
                raise SystemExit("Passphrases differ.")
        try:
            print(json.dumps(request(op, **fields), indent=2))
        except (ValueError, OSError) as exc:
            raise SystemExit(str(exc)) from None
        return
    check(os.environ.get("LISTEN_PID") == str(os.getpid()) and os.environ.get("LISTEN_FDS") == "1", "Requires systemd socket activation.")
    service = Service("/var/lib/cmprovision-device-vault", pwd.getpwnam("www-data").pw_uid)
    logging.basicConfig(level=logging.INFO)
    logging.getLogger("paramiko").setLevel(logging.CRITICAL)
    with socket.socket(fileno=3) as listener:
        while True:
            conn, _ = listener.accept()
            try:
                service.serve(conn)
            except OSError:
                continue


if __name__ == "__main__":
    main()
