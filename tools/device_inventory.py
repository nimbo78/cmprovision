"""Poll only individually enrolled switches still present in the station registry."""
import base64
import copy
import hashlib
import hmac
import ipaddress
import logging
import socket
import threading
import time

import paramiko
from serial_transfer import screen_lines
from switch_inventory_reader import InventoryRead, complete_inventory, user_prompt


def connect(target):
    sock = socket.create_connection((target["address"], target["port"]), timeout=5)
    try:
        transport = paramiko.Transport(sock)
        transport.banner_timeout = transport.auth_timeout = 6
        transport.start_client(timeout=7)
        return transport
    except BaseException:
        sock.close()
        raise


def read_inventory(transport, valid):
    with transport.open_session(timeout=5) as channel:
        channel.settimeout(4)
        channel.get_pty(term="vt100", width=132, height=100)
        channel.invoke_shell()
        start = bytearray()
        reader = None
        deadline = time.monotonic() + 45
        while time.monotonic() < deadline and valid():
            data = channel.recv(8192)
            if not data:
                break
            if reader is None:
                start.extend(data)
                if len(start) > 8192:
                    break
                prompt = user_prompt(screen_lines(bytes(start))[-1].strip(" "))
                if not prompt:
                    continue
                reader = InventoryRead(prompt)
                tx = reader.send()
            else:
                tx = reader.feed(data)
                if reader.command is None:
                    return reader.result
            if tx:
                channel.sendall(tx)
    raise ValueError("Switch inventory could not be read.")


class Poller:
    def __init__(self, vault, connector=connect, reader=read_inventory):
        self.vault, self.connect, self.reader = vault, connector, reader
        self.busy = threading.Lock()
        self.registry = {}
        self.registry_lock = threading.RLock()

    def set_registry(self, registered):
        addresses = {}
        for sid, value in registered.items():
            try:
                if "%" not in value:
                    addresses[sid] = str(ipaddress.ip_address(value))
            except ValueError:
                continue
        with self.registry_lock:
            self.registry = addresses

    def poll(self, registered=None):
        if registered is not None:
            self.set_registry(registered)
        if not self.busy.acquire(blocking=False):
            return
        try:
            with self.registry_lock:
                registered = self.registry.copy()
            for sid, ip in registered.items():
                with self.vault.guard:
                    v = self.vault
                    if v.key is None:
                        return
                    t = v.catalog["targets"].get(sid)
                    if (not t or t["address"] != ip or t["binding"] != v._binding()
                            or t["result"] == "key_changed" or t["next_check"] > time.time()
                            or v.catalog["profiles"][t["profile"]]["paused"]):
                        continue
                    key = v.key
                self._one(sid, t, key)
        finally:
            self.busy.release()

    def _one(self, sid, t, key):
        v = self.vault
        def valid():
            with v.guard, self.registry_lock:
                return (self.registry.get(sid) == t["address"] and v.key is key and v.catalog["targets"].get(sid, {}).get("enrolment") == t["enrolment"]
                        and v._binding() == t["binding"])
        transport, expiry, observation, result = None, None, None, "unreachable"
        try:
            transport = self.connect(t)
            # Paramiko's PTY/shell request waits are independent of recv timeouts.
            expiry = threading.Timer(55, transport.close)
            expiry.daemon = True
            expiry.start()
            digest = hashlib.sha256(transport.get_remote_server_key().asbytes()).digest()
            actual = "SHA256:" + base64.b64encode(digest).decode().rstrip("=")
            if not hmac.compare_digest(t["pin"], actual):
                result = "key_changed"
                return
            with v.guard, self.registry_lock:
                if not valid() or v.catalog["profiles"][t["profile"]]["paused"]:
                    return
                account = v._credential(t["profile"])
                login = t["username"] or account["username"]
                if not login:
                    result = "username_required"
                    return
                # Set the pause durably before sending. A crash or uncertain
                # handshake cannot advance the same password to the next switch.
                c = copy.deepcopy(v.catalog)
                c["profiles"][t["profile"]]["paused"] = True
                v._save(c)
                try:
                    transport.auth_password(login, account["password"], fallback=False)
                    if not transport.is_authenticated():
                        raise paramiko.AuthenticationException()
                except paramiko.AuthenticationException:
                    result = "authentication_rejected"
                    return
                finally:
                    del account
                c = copy.deepcopy(v.catalog)
                c["profiles"][t["profile"]]["paused"] = False
                v._save(c)
            result = "inventory_unavailable"
            observation = self.reader(transport, valid)
            result = "ok" if complete_inventory(observation) else "partial"
        except (OSError, EOFError, ValueError, paramiko.SSHException):
            pass
        finally:
            if expiry:
                expiry.cancel()
            if transport:
                transport.close()
            with v.guard:
                if valid():
                    c = copy.deepcopy(v.catalog)
                    target = c["targets"][sid]
                    stamp = int(time.time())
                    target.update(result=result, checked_at=stamp, next_check=stamp + (1800 if result == "ok" else 300))
                    if result == "ok":
                        target.pop("partial", None)
                        target["observation"] = dict(observation, source="ssh", observed_at=stamp)
                    elif result == "partial":
                        target["partial"] = dict(observation, source="ssh", observed_at=stamp)
                    v._save(c)
                    logging.info("switch inventory target=%s result=%s", sid, result)
