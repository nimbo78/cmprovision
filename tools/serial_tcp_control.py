#!/usr/bin/python3 -I
"""Root-owned status and apply interface for network console settings."""
from contextlib import contextmanager, suppress
import fcntl
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile


def load_tcp():
    spec = importlib.util.spec_from_file_location(
        "cmprovision_serial_tcp", Path(__file__).resolve().with_name("serial_tcp.py"))
    module = importlib.util.module_from_spec(spec)
    sys.modules[spec.name] = module
    spec.loader.exec_module(module)
    return module


tcp = load_tcp()
UNIT = "cmprovision-serial-tcp.service"
LOCK = Path("/run/cmprovision-serial-tcp-control.lock")
MAX_BYTES = 65536


@contextmanager
def locked():
    fd = os.open(LOCK, os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
    try:
        try:
            fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError as error:
            raise ValueError("Console settings are being applied. Try again shortly.") from error
        yield
    finally:
        os.close(fd)


def systemctl(*args, check=True):
    result = subprocess.run(["/usr/bin/systemctl", *args], stdout=subprocess.PIPE,
                            stderr=subprocess.DEVNULL, text=True, timeout=50)
    if check and result.returncode:
        raise ValueError("The network console service could not be changed. Check its journal.")
    return result.stdout


def service_state():
    details = systemctl("show", "-p", "LoadState", "-p", "ActiveState", "-p", "UnitFileState", UNIT)
    fields = dict(line.split("=", 1) for line in details.splitlines() if "=" in line)
    if fields.get("LoadState") not in ("loaded", "masked"):
        raise ValueError("Network console settings require the installed station service.")
    return fields["ActiveState"], fields["UnitFileState"]


def config_text():
    try:
        return tcp.read_root_text(tcp.CONFIG, MAX_BYTES)
    except FileNotFoundError:
        return ""


def revision(raw, state):
    return hashlib.sha256("\n".join((*state, raw)).encode()).hexdigest()


def management_addresses():
    records = json.loads(tcp.cli.command(["/usr/sbin/ip", "-j", "-4", "address", "show", "up"]))
    result = []
    for record in records:
        for item in record.get("addr_info", []):
            try:
                address = tcp.unicast(item["local"])
                interface = record["ifname"]
                tcp.check_management(tcp.Config(interface, address, frozenset(), ()))
            except (ValueError, OSError, tcp.cli.Unavailable):
                continue
            result.append({"interface": interface, "address": address})
    return result


def status():
    raw, state = config_text(), service_state()
    config = json.loads(raw) if raw else None
    fingerprint = None
    if config is not None:
        tcp.parse_config(config)
        for endpoint in config["ports"]:
            endpoint["has_password"] = bool(endpoint.pop("password_hash", ""))
        with suppress(FileNotFoundError):
            ssh = tcp.ssh_module()
            fingerprint = ssh.host_identity(tcp.read_root_text).fingerprint
    return {"config": config, "revision": revision(raw, state), "active": state[0] == "active",
            "enabled": state[1] in ("enabled", "enabled-runtime"), "addresses": management_addresses(),
            "ssh_fingerprint": fingerprint}


def effective_config(document, raw):
    if not isinstance(document, dict) or not isinstance(document.get("ports"), list) or len(document["ports"]) > 16:
        raise ValueError("Configure up to 16 USB consoles.")
    existing = tcp.parse_config(json.loads(raw)).ports if raw else ()
    old_passwords = {entry.adapter: entry.password_hash for entry in existing}
    old_ids = set(old_passwords)
    current_ids = {name for device in tcp.cli.inventory() for name in (device.by_id, device.by_path) if name}
    for endpoint in document["ports"]:
        if not isinstance(endpoint, dict) or "password_hash" in endpoint:
            raise ValueError("Invalid network console entry.")
        adapter = endpoint.get("adapter")
        if not isinstance(adapter, str) or adapter not in old_ids | current_ids:
            raise ValueError("Choose a connected USB adapter.")
        password = endpoint.pop("password", "")
        keep = endpoint.pop("keep_password", False)
        if not isinstance(password, str) or type(keep) is not bool or (keep and password):
            raise ValueError("Choose either a new password or the existing password.")
        if endpoint.get("protocol") == "ssh":
            ssh = tcp.ssh_module()
            if keep:
                endpoint["password_hash"] = old_passwords.get(adapter, "")
                if not endpoint["password_hash"]:
                    raise ValueError("There is no saved password for this adapter.")
            if password:
                endpoint["password_hash"] = ssh.hash_password(password)
        elif keep or password:
            raise ValueError("Passwords apply only to SSH consoles.")
    config = tcp.parse_config(document)
    for entry in config.ports:
        if entry.protocol == "ssh":
            tcp.ssh_module().public_keys(entry.ssh_keys)
    return config


def write_atomic(path, data):
    fd, name = tempfile.mkstemp(prefix="." + path.name + "-", dir=path.parent)
    try:
        with os.fdopen(fd, "wb") as stream:
            stream.write(data)
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(name, path)
    finally:
        with suppress(FileNotFoundError):
            os.unlink(name)


def ensure_host_key(config):
    if any(entry.protocol == "ssh" for entry in config.ports):
        ssh = tcp.ssh_module()
        try:
            ssh.host_identity(tcp.read_root_text)
        except FileNotFoundError:
            with tempfile.TemporaryDirectory(prefix=".serial-host-key-", dir=ssh.HOST_KEY.parent) as directory:
                candidate = Path(directory) / "host-key"
                subprocess.run(["/usr/bin/ssh-keygen", "-q", "-t", "ed25519", "-N", "", "-f", str(candidate)],
                               check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=5)
                write_atomic(ssh.HOST_KEY, candidate.read_bytes())


def change(enabled, document, raw, previous):
    if document is not None:
        config = effective_config(document, raw)
        if enabled:
            tcp.check_management(config)
        ensure_host_key(config)
    changed = document is not None and (not raw or document != json.loads(raw))
    if changed:
        write_atomic(tcp.CONFIG, (json.dumps(document) + "\n").encode())
    try:
        if enabled:
            systemctl("enable", UNIT)
            systemctl("restart" if changed and previous[0] == "active" else "start", UNIT)
        else:
            systemctl("stop", UNIT)
            systemctl("disable", UNIT)
    except (ValueError, OSError, subprocess.TimeoutExpired) as error:
        try:
            systemctl("stop", UNIT)
            if changed:
                if raw:
                    write_atomic(tcp.CONFIG, raw.encode())
                else:
                    tcp.CONFIG.unlink(missing_ok=True)
            if previous[1] == "enabled-runtime":
                systemctl("disable", UNIT)
                systemctl("enable", "--runtime", UNIT)
            elif previous[1] in ("enabled", "disabled"):
                systemctl("enable" if previous[1] == "enabled" else "disable", UNIT)
            if previous[0] == "active":
                systemctl("reset-failed", UNIT, check=False)
                systemctl("start", UNIT)
        except (ValueError, OSError, subprocess.TimeoutExpired) as rollback:
            raise ValueError("Applying settings failed and service recovery failed. Check the station journal.") from rollback
        raise ValueError("Applying settings failed. Previous console settings were restored.") from error


def request(value):
    if not isinstance(value, dict):
        raise ValueError("Invalid network console request.")
    action = value.get("action")
    if action == "status" and value.keys() == {"action"}:
        return status()
    raw, previous = config_text(), service_state()
    if value.get("revision") != revision(raw, previous):
        raise ValueError("Console settings changed. Reload the page before saving.")
    if action == "disable" and value.keys() == {"action", "revision"}:
        change(False, None, raw, previous)
    elif action == "save" and value.keys() == {"action", "revision", "enabled", "config"}:
        if type(value["enabled"]) is not bool or not isinstance(value["config"], dict):
            raise ValueError("Invalid network console request.")
        change(value["enabled"], value["config"], raw, previous)
    else:
        raise ValueError("Invalid network console request.")
    return status()


def main():
    try:
        if len(sys.argv) != 1 or os.geteuid() != 0:
            raise ValueError("Use the station controller with no arguments.")
        text = sys.stdin.buffer.read(MAX_BYTES + 1)
        if len(text) > MAX_BYTES:
            raise ValueError("The network console settings are too large.")
        with locked():
            response = {"ok": True, "result": request(json.loads(text))}
    except (json.JSONDecodeError, KeyError, OSError, subprocess.SubprocessError, ImportError, tcp.cli.Unavailable):
        response = {"ok": False, "error": "Console settings are unavailable. Check package installation and the service journal."}
    except ValueError as error:
        response = {"ok": False, "error": str(error)}
    print(json.dumps(response))


if __name__ == "__main__":
    main()
