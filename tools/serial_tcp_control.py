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
BINDING = Path("/etc/default/cmprovision-console-binding.json")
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


def optional_text(path, limit):
    try:
        return tcp.read_root_text(path, limit)
    except FileNotFoundError:
        return ""


def config_text():
    return optional_text(tcp.CONFIG, MAX_BYTES)


def revision(raw, state, selection="", timeouts=""):
    return hashlib.sha256(json.dumps([*state, raw, selection, timeouts]).encode()).hexdigest()


def management_addresses():
    records = json.loads(tcp.cli.command(["/usr/sbin/ip", "-j", "-4", "address", "show", "up"]))
    result = []
    for record in records:
        for item in record.get("addr_info", []):
            try:
                address = tcp.unicast(item["local"])
                interface = record["ifname"]
                tcp.check_management(tcp.Config(interface, address, (), ()))
            except (ValueError, OSError, tcp.cli.Unavailable):
                continue
            result.append({"interface": interface, "address": address})
    return result


def read_binding(raw, selection):
    if raw:
        config = json.loads(raw)
        tcp.parse_config(config)
        return {"interface": config["interface"], "address": config["address"]}
    if not selection:
        return None
    value = json.loads(selection)
    if value == "web_only":
        return value
    if not isinstance(value, dict) or set(value) != {"interface", "address"}:
        raise ValueError("Invalid management binding.")
    return tcp.binding.pair(value["interface"], value["address"])


def binding_status(raw, selection, addresses, timeouts):
    try:
        pair = read_binding(raw, selection)
    except (ValueError, KeyError, TypeError):
        return {"state": "invalid", "pair": None, "reason": "The saved console configuration is invalid."}
    if pair is None:
        return {"state": "unset", "pair": None}
    if pair == "web_only":
        return {"state": "web_only", "pair": None}
    if pair not in addresses:
        return {"state": "unavailable", "pair": pair, "reason": "The saved management address is unavailable."}
    if raw:
        try:
            tcp.check_management(tcp.parse_config(tcp.with_timeouts(raw, timeouts)))
        except (ValueError, OSError, tcp.cli.Unavailable) as error:
            return {"state": "unavailable", "pair": pair, "reason": str(error)}
    return {"state": "selected", "pair": pair}


def status():
    raw, state = config_text(), service_state()
    selection = optional_text(BINDING, 1024)
    timeouts = tcp.read_timeouts()
    addresses = management_addresses()
    binding_info = binding_status(raw, selection, addresses, timeouts)
    try:
        config = tcp.with_timeouts(raw, timeouts) if raw and binding_info["state"] != "invalid" else None
    except (ValueError, KeyError, TypeError):
        config = None
        binding_info = {"state": "invalid", "pair": None, "reason": "The saved console configuration is invalid."}
    fingerprint = None
    if config is not None:
        tcp.parse_config(config)
        for endpoint in config["ports"]:
            endpoint["has_password"] = bool(endpoint.pop("password_hash", ""))
        with suppress(FileNotFoundError):
            ssh = tcp.ssh_module()
            fingerprint = ssh.host_identity(tcp.read_root_text).fingerprint
    return {"config": config, "revision": revision(raw, state, selection, timeouts),
            "active": state[0] == "active" and binding_info["state"] == "selected",
            "enabled": state[1] in ("enabled", "enabled-runtime"), "addresses": addresses,
            "ssh_fingerprint": fingerprint, "binding": binding_info}


def effective_config(document, raw, timeouts="", *, ports_only=False):
    if not isinstance(document, dict) or not isinstance(document.get("ports"), list) or len(document["ports"]) > 16:
        raise ValueError("Configure up to 16 USB consoles.")
    try:
        existing = tcp.parse_config(tcp.with_timeouts(raw, timeouts)).ports if raw else ()
    except (ValueError, TypeError, KeyError):
        existing = ()
    old_ports = {entry.adapter: entry for entry in existing}
    connected = tcp.connected_lines()
    current_ids = {name for device in connected for name in device.aliases}
    known_ids = old_ports.keys() | current_ids
    for endpoint in document["ports"]:
        if not isinstance(endpoint, dict) or "password_hash" in endpoint:
            raise ValueError("Invalid network console entry.")
        adapter = endpoint.get("adapter")
        if not isinstance(adapter, str) or adapter not in known_ids:
            raise ValueError("Choose a connected USB adapter.")
        previous = old_ports.get(adapter)
        if previous is not None:
            endpoint.setdefault("idle_timeout_minutes", previous.idle_timeout_minutes)
        password = endpoint.pop("password", "")
        keep = endpoint.pop("keep_password", False)
        if not isinstance(password, str) or type(keep) is not bool or (keep and password):
            raise ValueError("Choose either a new password or the existing password.")
        if endpoint.get("protocol") == "ssh":
            ssh = tcp.ssh_module()
            if keep:
                endpoint["password_hash"] = previous.password_hash if previous is not None else ""
                if not endpoint["password_hash"]:
                    raise ValueError("There is no saved password for this adapter.")
            if password:
                endpoint["password_hash"] = ssh.hash_password(password)
        elif keep or password:
            raise ValueError("Passwords apply only to SSH consoles.")
    config = tcp.parse_config(document)
    # A scoped removal can repair multiple old collisions one listener at a time.
    removing_only = ports_only and set(config.ports) < set(existing)
    if not removing_only:
        config.check_connected_ports(connected)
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


def station_documents(document, raw, timeouts):
    # Keep per-port timeouts out of configurations used by older station packages.
    legacy = {**document, "ports": [dict(port) for port in document["ports"]]}
    requested = {}
    for port in legacy["ports"]:
        minutes = port.pop("idle_timeout_minutes", None)
        if minutes is not None and minutes != tcp.DEFAULT_IDLE_TIMEOUT_MINUTES:
            requested[port["adapter"]] = minutes
    current = json.dumps(legacy) + "\n"
    previous_values = {}
    try:
        if raw:
            previous_values = {port["adapter"]: port["idle_timeout_minutes"]
                               for port in tcp.with_timeouts(raw, timeouts)["ports"] if "idle_timeout_minutes" in port}
    except (ValueError, TypeError, KeyError):
        pass
    entries = {}
    if previous_values and raw != current:
        entries[tcp.config_digest(raw)] = previous_values
    if requested:
        entries[tcp.config_digest(current)] = requested
    return current, (json.dumps(entries) + "\n") if entries else ""


def restore_file(path, contents):
    if contents:
        write_atomic(path, contents.encode())
    else:
        path.unlink(missing_ok=True)


def change(enabled, document, raw, previous, timeouts=""):
    # A ports-only change leaves systemd's boot policy and stopped listeners alone.
    preserve_state = enabled is None
    was_running = previous[0] == "active"
    current, next_timeouts = raw, timeouts
    if document is not None:
        config = effective_config(document, raw, timeouts, ports_only=preserve_state)
        if enabled or (preserve_state and was_running):
            tcp.check_management(config)
        ensure_host_key(config)
        if tcp.profile() == "station":
            current, next_timeouts = station_documents(document, raw, timeouts)
        else:
            current = json.dumps(document) + "\n"
    changed = (current, next_timeouts) != (raw, timeouts)
    restart_attempted = False
    try:
        if next_timeouts != timeouts:
            restore_file(tcp.TIMEOUTS, next_timeouts)
        if current != raw:
            write_atomic(tcp.CONFIG, current.encode())
        if preserve_state:
            if changed and was_running:
                restart_attempted = True
                systemctl("try-restart", UNIT)
        elif enabled:
            systemctl("enable", UNIT)
            systemctl("restart" if changed and previous[0] == "active" else "start", UNIT)
        else:
            systemctl("stop", UNIT)
            systemctl("disable", UNIT)
    except (ValueError, OSError, subprocess.TimeoutExpired) as error:
        try:
            repair_service = not preserve_state or restart_attempted
            if repair_service:
                systemctl("stop", UNIT)
            if current != raw:
                restore_file(tcp.CONFIG, raw)
            if next_timeouts != timeouts:
                restore_file(tcp.TIMEOUTS, timeouts)
            if not preserve_state:
                if previous[1] == "enabled-runtime":
                    systemctl("disable", UNIT)
                    systemctl("enable", "--runtime", UNIT)
                elif previous[1] in ("enabled", "disabled"):
                    systemctl("enable" if previous[1] == "enabled" else "disable", UNIT)
            if repair_service and was_running:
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
    selection = optional_text(BINDING, 1024)
    timeouts = tcp.read_timeouts()
    if value.get("revision") != revision(raw, previous, selection, timeouts):
        raise ValueError("Console settings changed. Reload the page before saving.")
    if action == "disable" and value.keys() == {"action", "revision"}:
        change(False, None, raw, previous)
    elif action == "save" and value.keys() == {"action", "revision", "enabled", "config"}:
        if type(value["enabled"]) is not bool or not isinstance(value["config"], dict):
            raise ValueError("Invalid network console request.")
        change(value["enabled"], value["config"], raw, previous, timeouts)
    elif action == "save-ports" and value.keys() == {"action", "revision", "ports"}:
        if not raw:
            raise ValueError("Configure network access with the first console port.")
        stored = json.loads(raw)
        if not isinstance(stored, dict):
            raise ValueError("The saved console configuration is invalid.")
        change(None, {**stored, "ports": value["ports"]}, raw, previous, timeouts)
    elif action == "set-binding" and value.keys() == {"action", "revision", "choice"}:
        if raw:
            raise ValueError("Change the binding in the existing remote console settings.")
        choice = value["choice"]
        if choice != "web_only" and choice not in management_addresses():
            raise ValueError("Choose an available management address.")
        write_atomic(BINDING, (json.dumps(choice) + "\n").encode())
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
