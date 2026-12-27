"""Authenticated Flask adapter for the existing serial broker and network controller."""
import json
import os
from pathlib import Path
import re
import secrets
import socket
import time
import unicodedata

from flask import Flask, abort, g, jsonify, redirect, render_template, request, session, url_for

from auth import Accounts, digest, random_token


SOCKET = "/run/cmprovision-serial-web.sock"
CONTROL = "/run/cmprovision-console-control.sock"
BODY_LIMIT = 6 * 1048576 + 8192
OPERATIONS = {"open", "poll", "close", "write", "file_preview", "file_page", "file_action"}
ERROR_STATUS = {"invalid": 422, "expired": 410, "conflict": 409, "busy": 409, "forbidden": 403}


def exchange(path, payload, timeout, response_limit):
    try:
        with socket.socket(socket.AF_UNIX) as connection:
            connection.settimeout(timeout)
            connection.connect(path)
            connection.sendall(json.dumps(payload, ensure_ascii=False).encode() + b"\n")
            with connection.makefile("rb") as stream:
                reply = stream.readline(response_limit + 1)
        if not reply.endswith(b"\n") or len(reply) > response_limit:
            raise ValueError
        result = json.loads(reply)
        if isinstance(result, dict) and type(result.get("ok")) is bool:
            return result
    except (OSError, ValueError):
        pass
    return {"ok": False, "error": "unavailable", "message": "Console service unavailable."}


def broker_request(payload):
    return exchange(SOCKET, payload, 6 if payload.get("op") == "reset" else 3, 3145728)


def control_request(payload):
    return exchange(CONTROL, payload, 115, 131072)


def reply(result):
    return jsonify(result), 200 if result["ok"] else ERROR_STATUS.get(result["error"], 503)


def failure(error, message):
    return reply({"ok": False, "error": error, "message": message, "seq_consumed": False})


def clean_text(value, limit):
    return isinstance(value, str) and len(value) <= limit and not any(
        unicodedata.category(char).startswith("C") for char in value
    )


def create_app(database=None, broker=broker_request, control=control_request):
    app = Flask(__name__, static_folder="assets", static_url_path="/assets")
    directory = Path(os.environ.get("STATE_DIRECTORY", "/var/lib/cmprovision-console-web"))
    accounts = Accounts(database or directory / "console.sqlite")
    app.config.update(
        SECRET_KEY=accounts.secret(), SESSION_COOKIE_NAME="cmconsole",
        SESSION_COOKIE_SECURE=True, SESSION_COOKIE_HTTPONLY=True, SESSION_COOKIE_SAMESITE="Strict",
        MAX_CONTENT_LENGTH=BODY_LIMIT, MAX_FORM_MEMORY_SIZE=65536,
    )

    def owner():
        return digest(session["token"])

    def confirmed():
        return session.get("confirmed", 0) > time.time() - 900

    def login(name):
        session.clear()
        session.update(token=accounts.open_session(name), csrf=random_token(), confirmed=int(time.time()))

    def credentials_page(kind, error=None):
        return render_template("credentials.html", kind=kind, error=error)

    @app.before_request
    def authorize():
        if request.endpoint == "static":
            return
        g.user = accounts.user(session["token"]) if "token" in session else None
        session.setdefault("csrf", random_token())
        if request.method == "POST":
            origin = request.headers.get("Origin")
            if request.headers.get("Sec-Fetch-Site") == "cross-site" or (origin and origin != request.host_url.rstrip("/")):
                abort(403)
            token = request.headers.get("X-CSRF-TOKEN") if request.is_json else request.form.get("csrf")
            if not token or not token.isascii() or not secrets.compare_digest(session["csrf"], token):
                abort(403)
        if request.endpoint == "signin":
            return
        if not g.user:
            if request.is_json or request.endpoint in {"ports", "label", "operation"}:
                abort(401)
            return redirect(url_for("signin"))
        if request.endpoint == "remote" and g.user[1] != "admin":
            abort(403)
        if request.endpoint == "remote" and not confirmed():
            return redirect(url_for("confirm", next="remote"))

    @app.after_request
    def security(response):
        response.headers.update({
            "Cache-Control": "no-store, private", "X-Content-Type-Options": "nosniff",
            "X-Frame-Options": "DENY", "Referrer-Policy": "same-origin",
            "Content-Security-Policy": "default-src 'self'; style-src 'self' 'unsafe-inline'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'",
        })
        return response

    @app.route("/login", methods=("GET", "POST"))
    def signin():
        if g.user:
            return redirect(url_for("console"))
        first = accounts.needs_admin()
        kind = "setup" if first else "login"
        if request.method == "POST":
            bucket = "login:" + (request.remote_addr or "local")
            name, password = request.form.get("name", ""), request.form.get("password", "")
            if not accounts.allow_attempt(bucket):
                return credentials_page(kind, "Try again in five minutes."), 429
            if first:
                try:
                    accounts.register(name, password, request.form.get("code", ""))
                except ValueError as exc:
                    return credentials_page(kind, str(exc)), 422
            elif not accounts.verify(name, password):
                return credentials_page(kind, "Invalid account name or password."), 401
            login(name)
            accounts.reset_attempts(bucket)
            return redirect(url_for("console"))
        return credentials_page(kind)

    @app.route("/confirm", methods=("GET", "POST"))
    def confirm():
        if request.method == "POST":
            bucket = "confirm:" + g.user[0]
            if not accounts.allow_attempt(bucket):
                return credentials_page("confirm", "Try again in five minutes."), 429
            if not accounts.verify(g.user[0], request.form.get("password", "")):
                return credentials_page("confirm", "Invalid password."), 401
            accounts.reset_attempts(bucket)
            session["confirmed"] = int(time.time())
            return redirect(url_for("remote" if request.args.get("next") == "remote" else "console"))
        return credentials_page("confirm")

    @app.post("/logout")
    def logout():
        accounts.close_session(session["token"])
        broker({"op": "close_owner", "owner": owner()})
        session.clear()
        return redirect(url_for("signin"))

    def inventory():
        result = broker({"op": "ports"})
        if result["ok"]:
            preferences = accounts.preferences()
            for entry in result["ports"]:
                label, scope = preferences.get(entry["id"], ("", ""))
                entry.update(label=label, wake_on_connect=scope != "" and scope == entry.get("wake_scope"))
        return result

    @app.get("/")
    @app.get("/console")
    def console():
        network = control({"action": "status"}) if g.user[1] == "admin" and confirmed() else {}
        return render_template("console.html", network=network.get("result"))

    @app.get("/console/ports")
    def ports():
        result = inventory()
        for entry in result.get("ports", []):
            entry.pop("wake_scope", None)
        return reply(result)

    @app.post("/console/ports/reset")
    def reset_port():
        if g.user[1] != "admin":
            abort(403)
        if not confirmed():
            abort(423)
        data = request.get_json()
        if (request.args or not isinstance(data, dict) or set(data) != {"port", "generation"}
                or not clean_text(data["port"], 263) or not data["port"].startswith(("by-id/", "by-path/"))
                or not isinstance(data["generation"], str) or not re.fullmatch("[0-9a-f]{64}", data["generation"])):
            return failure("invalid", "Invalid USB adapter.")
        return reply(broker({**data, "op": "reset", "owner": owner()}))

    @app.post("/console/ports/label")
    def label():
        data = request.get_json()
        if (not isinstance(data, dict) or set(data) - {"port", "generation", "label", "wake_on_connect"}
                or not {"label", "wake_on_connect"} & set(data) or not confirmed()
                or ("label" in data and not clean_text(data["label"], 64))
                or ("wake_on_connect" in data and type(data["wake_on_connect"]) is not bool)):
            return failure("invalid", "Invalid adapter preference.")
        result = inventory()
        if not result["ok"]:
            return reply(result)
        match = next((entry for entry in result["ports"]
                      if (entry["id"], entry["generation"]) == (data.get("port"), data.get("generation"))), None)
        if not match:
            return failure("conflict", "USB connection changed.")
        scope = None
        if "wake_on_connect" in data:
            scope = match.get("wake_scope", "") if data["wake_on_connect"] else ""
            if data["wake_on_connect"] and not scope:
                return failure("unavailable", "Wake is unavailable for this adapter.")
        accounts.set_preferences(match["id"], data.get("label"), scope)
        return reply({"ok": True})

    @app.post("/console/session/<operation>")
    def operation(operation):
        if operation not in OPERATIONS:
            abort(404)
        data = request.get_json()
        if not isinstance(data, dict) or request.args:
            return failure("invalid", "Invalid console request.")
        if operation == "open":
            if not confirmed():
                abort(423)
            if data.get("wake") is True:
                result = inventory()
                if not result["ok"]:
                    return reply(result)
                data["wake"] = data.get("mode") == "connect" and any(
                    (entry["id"], entry["generation"]) == (data.get("port"), data.get("generation"))
                    and entry["wake_on_connect"] for entry in result["ports"]
                )
        return reply(broker({**data, "op": operation, "owner": owner()}))

    @app.route("/console/remote-access", methods=("GET", "POST"))
    def remote():
        status = control({"action": "status"})
        problem = None
        if status["ok"] and request.method == "POST":
            here = "console" if request.form.get("return_to") == "console" else "remote"
            try:
                change = remote_change(request.form, status["result"])
                result = control(change)
                if result["ok"]:
                    return redirect(url_for(here))
                problem = result.get("message", result["error"])
            except ValueError as exc:
                problem = str(exc)
            except (KeyError, TypeError, IndexError):
                problem = "Choose a valid interface, adapter and port."
        network = status.get("result")
        ports = ((network or {}).get("config") or {}).get("ports", [])
        assigned = {port["adapter"] for port in ports}
        attached = {}
        candidates = []
        for cable in inventory().get("ports", []):
            if not cable["id"].startswith(("by-id/", "by-path/")):
                continue
            aliases = cable.get("aliases", [cable["id"]])
            for alias in aliases:
                attached[alias] = {**cable, "id": alias}
            if assigned.isdisjoint(aliases):
                candidates.append(cable)
        number = 17701
        used = {port["port"] for port in ports}
        while number in used:
            number += 1
        return render_template("remote.html", network=network, ports=ports, attached=attached, candidates=candidates,
                               next_port=number, error=problem or status.get("error"))

    return app


def split_pair(text):
    interface, address = text.split("|", 1)
    return {"interface": interface, "address": address}


def remote_change(form, status):
    action = form["action"]
    revision = form["revision"]
    if revision != status["revision"]:
        raise ValueError("Console settings changed.")
    if action == "set-binding":
        choice = form.getlist("choice")[-1]
        return dict(action=action, revision=revision, choice="web_only" if choice == "web_only" else split_pair(choice))
    if action == "disable":
        return dict(action=action, revision=revision)
    if action in ("publish-web", "local-web"):
        if form["web_revision"] != status["web"]["revision"]:
            raise ValueError("The web listener settings changed.")
        choice = split_pair(form["bind"]) if action == "publish-web" else None
        return dict(action="set-web", revision=form["web_revision"], pair=choice)
    if action not in ("save", "save-network", "save-port", "remove-port"):
        raise ValueError("Unknown settings action.")
    config = status.get("config") or {"ports": []}
    ports = []
    for saved in config["ports"]:
        port = dict(saved)
        port["keep_password"] = port.pop("has_password", False)
        ports.append(port)
    if action in ("save-network", "remove-port") and not ports:
        raise ValueError("Add the first console port to save its network settings.")
    network_change = action in ("save-network", "save") or not ports
    if network_change:
        client_text = form["clients"]
        if len(client_text) > 2048:
            raise ValueError("The client IPv4 list is limited to 2048 characters.")
        clients = re.sub(r"[ \t]*-[ \t]*", "-", client_text).replace(",", " ").split()
        choice = split_pair(form["bind"])
        enabled = form.get("enabled") == "1"
    if action == "save-network":
        return dict(action="save", revision=revision, enabled=enabled, config={**choice, "clients": clients, "ports": ports})

    original = form.get("saved_adapter", "")
    ids = [port["adapter"] for port in ports]
    if original and original not in ids:
        raise ValueError("Select a configured console port.")
    index = ids.index(original) if original else len(ports)
    if action == "remove-port":
        if not original or len(ports) < 2:
            raise ValueError("To stop the last port, disable network access.")
        del ports[index]
    else:
        entry = dict(adapter=form["adapter"], port=int(form["port"]), baud=int(form["baud"]), frame=form["frame"],
                     protocol=form["protocol"], idle_timeout_minutes=int(form["idle_timeout_minutes"]))
        if entry["protocol"] == "ssh":
            entry.update(ssh_keys=form["keys"].splitlines(), password=form["password"],
                         keep_password=original == entry["adapter"] and form.get("keep_password") == "1" and not form["password"])
        ports[index:index + 1] = [entry]
    if not network_change:
        return dict(action="save-ports", revision=revision, ports=ports)
    return dict(action="save", revision=revision, enabled=enabled, config={**choice, "clients": clients, "ports": ports})
