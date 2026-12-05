"""Encrypted accounts for explicitly enrolled switch inventory. No network or CLI."""
import base64
import copy
import ctypes
import ctypes.util
import json
import ipaddress
import os
from pathlib import Path
import re
import secrets
import tempfile
import threading
import time


class VaultError(ValueError):
    pass


def check(condition, message):
    if not condition:
        raise VaultError(message)


def field(value, maximum, optional=False):
    if optional and value == "":
        return value
    check(isinstance(value, str) and bool(value) and value.isprintable()
          and len(value.encode()) <= maximum, "Invalid credential field.")
    return value


def encode(value):
    return base64.b64encode(value).decode("ascii")


def decode(value):
    return base64.b64decode(value, validate=True)


def packed(value):
    return json.dumps(value, ensure_ascii=False, separators=(",", ":"), sort_keys=True).encode()


def atomic(path, content):
    with tempfile.NamedTemporaryFile(dir=path.parent, delete=False) as out:
        tmp = Path(out.name)
        try:
            out.write(content)
            out.flush()
            os.fsync(out.fileno())
        except BaseException:
            tmp.unlink(missing_ok=True)
            raise
    try:
        os.replace(tmp, path)
        fd = os.open(path.parent, os.O_RDONLY | os.O_DIRECTORY)
        try:
            os.fsync(fd)
        finally:
            os.close(fd)
    finally:
        tmp.unlink(missing_ok=True)


# Use the Debian libsodium ABI directly so opening a wrapped key never copies
# its plaintext into a Python bytes/string object. Other plaintext is transient.
lib = ctypes.CDLL(ctypes.util.find_library("sodium") or "libsodium.so.23")
U64 = ctypes.c_ulonglong
P = ctypes.c_void_p
Z = ctypes.c_size_t
lib.sodium_mlock.argtypes = lib.sodium_munlock.argtypes = [P, Z]
lib.crypto_pwhash.argtypes = [P, U64, P, U64, P, U64, Z, ctypes.c_int]
lib.randombytes_buf.argtypes = [P, Z]
lib.crypto_aead_xchacha20poly1305_ietf_encrypt.argtypes = [P, P, P, U64, P, U64, P, P, P]
lib.crypto_aead_xchacha20poly1305_ietf_decrypt.argtypes = [P, P, P, P, U64, P, U64, P, P]
check(lib.sodium_init() >= 0, "Cannot initialize secure memory.")


class Key:
    def __init__(self):
        # A separate page prevents munlock of another key sharing its page.
        import mmap
        self.page = mmap.mmap(-1, mmap.PAGESIZE)
        self.ptr = ctypes.addressof(ctypes.c_char.from_buffer(self.page))
        if lib.sodium_mlock(self.ptr, mmap.PAGESIZE) != 0:
            self.page.close()
            raise VaultError("Cannot lock key memory.")

    def close(self):
        if not self.page.closed:
            lib.sodium_munlock(self.ptr, len(self.page))  # includes sodium_memzero
            self.page.close()

    def __enter__(self):
        return self

    def __exit__(self, *exc):
        self.close()


def derive(key, phrase, salt):
    field(phrase, 1024)
    raw = phrase.encode()
    check(len(salt) == 16 and lib.crypto_pwhash(key.ptr, 32, raw, len(raw), salt, 3,
          64 * 1024**2, 2) == 0, "Cannot derive the vault key.")  # Argon2id13


def seal(key, purpose, value):
    nonce = secrets.token_bytes(24)
    src, length = (value.ptr, 32) if isinstance(value, Key) else (value, len(value))
    out = ctypes.create_string_buffer(length + 16)
    result = lib.crypto_aead_xchacha20poly1305_ietf_encrypt(
        out, None, src, length, purpose, len(purpose), None, nonce, key.ptr)
    check(result == 0, "Encryption failed.")
    return encode(nonce + out.raw)


def unseal(key, purpose, value, into=None):
    blob = decode(value)
    size = len(blob) - 40
    check(size >= 0 and (into is None or size == 32), "Invalid vault record.")
    out = into.ptr if into is not None else ctypes.create_string_buffer(size)
    result = lib.crypto_aead_xchacha20poly1305_ietf_decrypt(
        out, None, None, blob[24:], size + 16, purpose, len(purpose), blob[:24], key.ptr)
    check(result == 0, "Incorrect master passphrase or damaged vault.")
    if into is None:
        return out.raw


class Vault:
    MAX_FILE = 2 * 1024**2

    def __init__(self, directory):
        self.directory = Path(directory)
        self.path = self.directory / "vault.json"
        self.binding_path = self.directory / "station-binding"
        self.guard = threading.RLock()
        self.key = self.header = self.catalog = None
        self.tickets = {}

    def initialize(self, phrase):
        with self.guard:
            check(not self.path.exists(), "Vault already exists.")
            check(len(field(phrase, 1024)) >= 16, "Use at least 16 characters for the master passphrase.")
            self.directory.mkdir(mode=0o700, parents=True, exist_ok=True)
            key = Key()
            try:
                lib.randombytes_buf(key.ptr, 32)
                salt = secrets.token_bytes(16)
                with Key() as wrapping:
                    derive(wrapping, phrase, salt)
                    header = dict(version=1, salt=encode(salt), wrapped=seal(wrapping, b"cmprov-v1/key"+salt, key))
                self.header, self.key = header, key
                self._save(dict(profiles={}, targets={}, default=None))
            except BaseException:
                key.close()
                self.lock()
                raise

    def unlock(self, phrase):
        with self.guard:
            check(self.key is None, "Vault is already unlocked.")
            key = Key()
            try:
                with self.path.open("rb") as src:
                    raw = src.read(self.MAX_FILE + 1)
                check(len(raw) <= self.MAX_FILE, "Vault exceeds size limit.")
                obj = json.loads(raw)
                check(set(obj) == {"version", "salt", "wrapped", "catalog"} and obj["version"] == 1, "Unsupported vault.")
                salt = decode(obj["salt"])
                with Key() as wrapping:
                    derive(wrapping, phrase, salt)
                    unseal(wrapping, b"cmprov-v1/key"+salt, obj["wrapped"], into=key)
                catalog = json.loads(unseal(key, b"cmprov-v1/catalog", obj.pop("catalog")))
                check(isinstance(catalog["profiles"], dict) and isinstance(catalog["targets"], dict), "Invalid catalog.")
                self.key, self.header, self.catalog = key, obj, catalog
            except Exception:
                key.close()
                raise VaultError("Cannot unlock this vault.") from None

    def lock(self):
        with self.guard:
            self.tickets.clear()
            if self.key:
                self.key.close()
            self.key = self.header = self.catalog = None

    def _active(self):
        check(self.key is not None, "Vault is locked.")

    def _save(self, catalog):
        self._active()
        image = packed(dict(self.header, catalog=seal(self.key, b"cmprov-v1/catalog", packed(catalog))))
        check(len(image) <= self.MAX_FILE, "Vault exceeds size limit.")
        atomic(self.path, image)
        self.catalog = catalog

    def _binding(self, create=False):
        if not self.binding_path.exists() and create:
            atomic(self.binding_path, secrets.token_hex(32).encode())
        try:
            return self.binding_path.read_text("ascii")
        except FileNotFoundError:
            return None

    def status(self):
        with self.guard:
            if self.key is None:
                return {"state": "locked" if self.path.is_file() else "uninitialized", "profiles": [], "targets": []}
            catalog = self.catalog
            profiles = [{k: v for k, v in p.items() if k != "secret"} for p in catalog["profiles"].values()]
            targets = [{**{k: v for k, v in t.items() if k != "binding"},
                        "approved": t["binding"] == self._binding()} for t in catalog["targets"].values()]
            return dict(state="unlocked", default=catalog["default"], profiles=profiles, targets=targets)

    def save_profile(self, pid, label, username, password, default=False):
        with self.guard:
            self._active()
            catalog = copy.deepcopy(self.catalog)
            profiles = catalog["profiles"]
            check(pid in profiles if pid else len(profiles) < 64, "Unknown profile or profile limit reached.")
            pid = pid or secrets.token_hex(16)
            old = profiles.get(pid, {})
            secret = old.get("secret")
            if password:
                secret = seal(self.key, b"cmprov-v1/profile/"+pid.encode(), field(password, 512).encode())
            check(secret is not None, "A device password is required.")
            profiles[pid] = dict(id=pid, label=field(label, 80), username=field(username, 128, True),
                                 paused=old.get("paused", False), secret=secret)
            if default or not catalog["default"]:
                catalog["default"] = pid
            self._save(catalog)
            self.tickets.clear()
            return pid

    def profile_action(self, pid, action):
        with self.guard:
            self._active()
            catalog = copy.deepcopy(self.catalog)
            check(pid in catalog["profiles"], "Unknown profile.")
            if action == "resume":
                catalog["profiles"][pid]["paused"] = False
            elif action == "delete":
                check(all(t["profile"] != pid for t in catalog["targets"].values()), "Remove enrolled targets first.")
                del catalog["profiles"][pid]
                if catalog["default"] == pid:
                    catalog["default"] = next(iter(catalog["profiles"]), None)
            else:
                raise VaultError("Unknown profile action.")
            self._save(catalog)
            self.tickets.clear()

    def _credential(self, pid):
        p = self.catalog["profiles"][pid]
        return dict(username=p["username"], password=unseal(self.key, b"cmprov-v1/profile/"+pid.encode(), p["secret"]).decode())

    @staticmethod
    def _lease(binding):
        check(set(binding) == {"session", "owner", "challenge"} and all(isinstance(v, str) and
              re.fullmatch(r"[a-f0-9]{64}", v) for v in binding.values()), "Invalid USB session.")
        return tuple(binding[k] for k in ("owner", "session", "challenge"))

    def authorize_usb(self, pid, binding):
        with self.guard:
            self._active()
            pid = pid or self.catalog["default"]
            check(pid in self.catalog["profiles"], "Select a saved profile.")
            lease = self._lease(binding)
            now = time.monotonic()
            self.tickets = {k: v for k, v in self.tickets.items() if v[0] > now and v[2] != lease}
            check(len(self.tickets) < 64, "Too many pending approvals.")
            token = secrets.token_hex(32)
            self.tickets[token] = (now + 10, pid, lease)
            return token

    def redeem_usb(self, ticket, binding):
        with self.guard:
            self._active()
            entry = self.tickets.pop(ticket, None)
            check(entry and entry[0] >= time.monotonic() and entry[2] == self._lease(binding), "USB approval expired.")
            return self._credential(entry[1])

    def enroll(self, sid, address, port, fingerprint, pid, username):
        with self.guard:
            self._active()
            check(isinstance(sid, str) and re.fullmatch(r"[1-9]\d{0,16}", sid), "Select a registered switch.")
            ip = ipaddress.ip_address(address)
            check(not (ip.is_loopback or ip.is_unspecified or ip.is_multicast or ip.is_link_local
                       or "%" in address or getattr(ip, "ipv4_mapped", None)), "Invalid switch management IP.")
            check(type(port) is int and 1 <= port <= 65535, "Invalid SSH port.")
            check(isinstance(fingerprint, str) and re.fullmatch(r"SHA256:[A-Za-z0-9+/]{43}", fingerprint),
                  "Enter a verified OpenSSH SHA256 fingerprint.")
            check(pid in self.catalog["profiles"], "Select a saved profile.")
            field(username, 128, True)
            check(username or self.catalog["profiles"][pid]["username"], "SSH needs a username.")
            catalog = copy.deepcopy(self.catalog)
            check(sid in catalog["targets"] or len(catalog["targets"]) < 128, "Target limit reached.")
            catalog["targets"][sid] = dict(id=sid, address=str(ip), port=port, pin=fingerprint,
                profile=pid, username=username, binding=self._binding(create=True), enrolment=secrets.token_hex(16),
                result="pending", next_check=0, observation=None)
            self._save(catalog)

    def remove_target(self, sid):
        with self.guard:
            self._active()
            catalog = copy.deepcopy(self.catalog)
            check(sid in catalog["targets"], "Unknown SSH target.")
            del catalog["targets"][sid]
            self._save(catalog)
