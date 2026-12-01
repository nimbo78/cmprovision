"""Local administration and the root control endpoint for the standalone console."""
import argparse
import fcntl
import getpass
import json
import os
from pathlib import Path
import ssl
import subprocess
import sys


ROOT = Path("/usr/lib/cmprovision-console")
WEB_USER = "cmconsole-web"
TLS = Path("/etc/cmprovision-console/tls")
EXTERNAL = "cmprovision-console-https.service"


def load_modules():
    # -I drops script-local search paths. These directories are package-owned.
    sys.path[0:0] = [str(ROOT / "web"), "/usr/lib/cmprovision/serial-web"]


def apply_web(pair, expires=0):
    import exposure
    import serial_tcp_control as control

    raw, previous = exposure.read_settings()
    if pair is not None:
        if not isinstance(pair, dict) or set(pair) != {"interface", "address"}:
            raise ValueError("Choose a management interface and IPv4 address.")
        if pair not in control.management_addresses():
            raise ValueError("The chosen management address is unavailable.")
        settings = {**pair, "expires": expires}
        control.write_atomic(exposure.WEB_CONFIG, (json.dumps(settings) + "\n").encode())
    else:
        exposure.WEB_CONFIG.unlink(missing_ok=True)
    try:
        # A first administrator can keep the temporary listener from its own connection.
        same_live_pair = pair and exposure.active(previous) and pair == {
            "interface": previous["interface"], "address": previous["address"],
        } and control.systemctl("is-active", EXTERNAL, check=False).strip() == "active"
        if not same_live_pair:
            control.systemctl("restart" if pair else "stop", EXTERNAL)
        if pair:
            exposure.check(settings)
    except (ValueError, OSError, subprocess.SubprocessError) as error:
        if raw:
            control.write_atomic(exposure.WEB_CONFIG, raw.encode())
        else:
            exposure.WEB_CONFIG.unlink(missing_ok=True)
        control.systemctl("restart" if exposure.active(previous) else "stop", EXTERNAL)
        raise ValueError("Could not publish HTTPS. The previous address was restored.") from error


def web_status():
    import exposure
    from auth import digest
    import serial_tcp_control as control

    raw, saved = exposure.read_settings()
    info = {"revision": digest(raw), "pair": None}
    if exposure.active(saved):
        info["pair"] = {"interface": saved["interface"], "address": saved["address"]}
        info["temporary"] = bool(saved["expires"])
        try:
            exposure.check(saved)
        except (ValueError, OSError) as exc:
            info["reason"] = str(exc)
        else:
            state = control.systemctl("show", "-p", "ActiveState", "--value", EXTERNAL).strip()
            if state not in ("active", "activating"):
                info["reason"] = "The HTTPS listener is stopped. Check the service journal."
    return info


def request(document):
    import serial_tcp_control as control

    with control.locked():
        if isinstance(document, dict) and document.get("action") == "set-web":
            if set(document) != {"action", "revision", "pair"} or document["revision"] != web_status()["revision"]:
                raise ValueError("Web settings changed. Reload the page before saving.")
            apply_web(document["pair"])
            return web_status()
        result = control.request(document)
        result["web"] = web_status()
        return result


def serve_request():
    try:
        data = sys.stdin.buffer.readline(65537)
        if not data.endswith(b"\n") or len(data) > 65536:
            raise ValueError("Invalid console request.")
        answer = {"ok": True, "result": request(json.loads(data))}
    except ValueError as exc:
        answer = {"ok": False, "error": str(exc)}
    except (OSError, KeyError, subprocess.SubprocessError):
        answer = {"ok": False, "error": "Console settings are unavailable. Check the service journal."}
    print(json.dumps(answer))


def accounts_worker():
    from auth import Accounts

    accounts = Accounts(Path("/var/lib/cmprovision-console-web/console.sqlite"))
    job = json.loads(sys.stdin.readline())
    try:
        if job["action"] == "bootstrap":
            result = accounts.bootstrap()
        else:
            accounts.put_user(job["name"], job["password"], job["role"])
            result = {}
        print(json.dumps({"result": result}))
    except ValueError as exc:
        print(json.dumps({"error": str(exc)}))


def edit_accounts(job):
    run = subprocess.run(
        ["/usr/sbin/runuser", "-u", WEB_USER, "--", "/usr/bin/python3", "-I", "-B",
         str(ROOT / "admin.py"), "account-worker"],
        text=True, input=json.dumps(job) + "\n", capture_output=True, timeout=30, check=True,
    )
    outcome = json.loads(run.stdout)
    if "error" in outcome:
        raise ValueError(outcome["error"])
    return outcome["result"]


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    actions = parser.add_subparsers(dest="action", required=True)
    initial = actions.add_parser("bootstrap")
    initial.add_argument("--interface")
    initial.add_argument("--address")
    user = actions.add_parser("user")
    user.add_argument("name")
    user.add_argument("--role", choices=("admin", "operator"), required=True)
    actions.add_parser("control")
    actions.add_parser("account-worker")
    args = parser.parse_args()
    os.umask(0o077)
    load_modules()
    if args.action == "account-worker" and os.geteuid() != 0:
        accounts_worker()
        return
    if os.geteuid() != 0:
        parser.error("Use sudo.")
    if args.action == "account-worker":
        parser.error("Must run under the web service account.")
    if args.action == "control":
        serve_request()
    elif args.action == "bootstrap":
        if bool(args.interface) != bool(args.address):
            parser.error("Specify both the interface and its IPv4 address.")
        try:
            identity = ssl.PEM_cert_to_DER_cert((TLS / "cert.pem").read_text())
            import hashlib
            import serial_tcp_control as control

            with control.locked():
                bootstrap = edit_accounts({"action": "bootstrap"})
                if args.interface:
                    apply_web({"interface": args.interface, "address": args.address}, bootstrap["expires"])
            print("Setup code (15 minutes):", bootstrap["code"])
            print("HTTPS certificate SHA-256:", hashlib.sha256(identity).hexdigest())
        except (ValueError, OSError, subprocess.SubprocessError) as exc:
            parser.exit(1, f"{exc}\n")
    else:
        password = getpass.getpass("Web password: ")
        if password != getpass.getpass("Repeat password: "):
            parser.exit(1, "Passwords do not match.\n")
        try:
            edit_accounts({"action": "user", "name": args.name, "password": password, "role": args.role})
        except (ValueError, OSError, subprocess.SubprocessError) as exc:
            parser.exit(1, f"{exc}\n")


if __name__ == "__main__":
    main()
