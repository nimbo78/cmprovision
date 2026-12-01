"""Accounts, revocable sessions and adapter preferences for the standalone panel."""
from contextlib import contextmanager
import hashlib
import secrets
import sqlite3
import time

from werkzeug.security import check_password_hash, generate_password_hash


SCHEMA = """
CREATE TABLE IF NOT EXISTS state (key TEXT PRIMARY KEY, value TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS accounts (name TEXT PRIMARY KEY, password TEXT NOT NULL, role TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS sessions (token TEXT PRIMARY KEY, name TEXT NOT NULL, expires INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS attempts (bucket TEXT PRIMARY KEY, started INTEGER NOT NULL, count INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS adapters (port TEXT PRIMARY KEY, label TEXT NOT NULL, wake_scope TEXT NOT NULL);
"""


def random_token():
    return secrets.token_urlsafe(32)


def digest(value):
    return hashlib.sha256(value.encode()).hexdigest()


class Accounts:
    def __init__(self, path):
        self.path = path
        with self.db() as conn:
            conn.executescript(SCHEMA)
            conn.execute("INSERT OR IGNORE INTO state VALUES ('secret', ?)", (random_token(),))

    @contextmanager
    def db(self, write=False):
        conn = sqlite3.connect(self.path, timeout=5)
        try:
            if write:
                conn.execute("BEGIN IMMEDIATE")
            with conn:
                yield conn
        finally:
            conn.close()

    @staticmethod
    def get(conn, key):
        row = conn.execute("SELECT value FROM state WHERE key=?", (key,)).fetchone()
        return row[0] if row else None

    @staticmethod
    def set(conn, key, value):
        conn.execute("INSERT OR REPLACE INTO state VALUES (?, ?)", (key, value))

    def secret(self):
        with self.db() as conn:
            return self.get(conn, "secret")

    def needs_admin(self):
        with self.db() as conn:
            return self.get(conn, "initialized") is None

    def bootstrap(self):
        code = random_token()
        with self.db(write=True) as conn:
            if self.get(conn, "initialized"):
                raise ValueError("An administrator already exists.")
            expires = int(time.time()) + 900
            self.set(conn, "bootstrap", digest(code))
            self.set(conn, "bootstrap_expires", str(expires))
        return {"code": code, "expires": expires}

    @staticmethod
    def credentials(name, password):
        if not (1 <= len(name) <= 64 and name.isascii()
                and all(c.isalnum() or c in ".-_" for c in name) and 12 <= len(password) <= 256):
            raise ValueError("Use a valid account name and a password of 12 to 256 characters.")

    def register(self, name, password, code):
        self.credentials(name, password)
        # Check before computing a password hash, then consume the code atomically.
        with self.db() as conn:
            self.check_code(conn, code)
        hashed = generate_password_hash(password)
        with self.db(write=True) as conn:
            self.check_code(conn, code)
            conn.execute("INSERT INTO accounts VALUES (?, ?, 'admin')", (name, hashed))
            self.set(conn, "initialized", "1")
            conn.execute("DELETE FROM state WHERE key IN ('bootstrap', 'bootstrap_expires')")

    def check_code(self, conn, code):
        stored = self.get(conn, "bootstrap")
        if (not stored or self.get(conn, "initialized")
                or int(self.get(conn, "bootstrap_expires")) <= time.time()
                or not secrets.compare_digest(stored, digest(code))):
            raise ValueError("The setup code is invalid or expired.")

    def put_user(self, name, password, role):
        self.credentials(name, password)
        if role not in ("admin", "operator"):
            raise ValueError("Choose admin or operator.")
        hashed = generate_password_hash(password)
        with self.db(write=True) as conn:
            if not self.get(conn, "initialized"):
                raise ValueError("Create the first administrator in the browser.")
            conn.execute("INSERT OR REPLACE INTO accounts VALUES (?, ?, ?)", (name, hashed, role))
            conn.execute("DELETE FROM sessions WHERE name=?", (name,))

    def allow_attempt(self, bucket):
        now = int(time.time())
        with self.db(write=True) as conn:
            conn.execute("DELETE FROM attempts WHERE started <= ?", (now - 300,))
            row = conn.execute("SELECT count FROM attempts WHERE bucket=?", (bucket,)).fetchone()
            if row:
                if row[0] >= 10:
                    return False
                conn.execute("UPDATE attempts SET count=count+1 WHERE bucket=?", (bucket,))
            else:
                conn.execute("INSERT INTO attempts VALUES (?, ?, 1)", (bucket, now))
        return True

    def reset_attempts(self, bucket):
        with self.db(write=True) as conn:
            conn.execute("DELETE FROM attempts WHERE bucket=?", (bucket,))

    def verify(self, name, password):
        if len(name) > 64 or len(password) > 256:
            return False
        with self.db() as conn:
            row = conn.execute("SELECT password FROM accounts WHERE name=?", (name,)).fetchone()
        return bool(row and check_password_hash(row[0], password))

    def open_session(self, name):
        token = random_token()
        now = int(time.time())
        with self.db(write=True) as conn:
            conn.execute("DELETE FROM sessions WHERE expires <= ?", (now,))
            conn.execute("INSERT INTO sessions VALUES (?, ?, ?)", (digest(token), name, now + 28800))
        return token

    def user(self, token):
        with self.db() as conn:
            return conn.execute(
                """SELECT accounts.name, accounts.role FROM sessions
                   JOIN accounts USING (name) WHERE token=? AND expires>?""",
                (digest(token), time.time()),
            ).fetchone()

    def close_session(self, token):
        with self.db(write=True) as conn:
            conn.execute("DELETE FROM sessions WHERE token=?", (digest(token),))

    def preferences(self):
        with self.db() as conn:
            return {port: (label, wake) for port, label, wake
                    in conn.execute("SELECT port, label, wake_scope FROM adapters")}

    def set_preferences(self, port, label, wake_scope):
        with self.db(write=True) as conn:
            conn.execute("INSERT OR IGNORE INTO adapters VALUES (?, '', '')", (port,))
            if label is not None:
                conn.execute("UPDATE adapters SET label=? WHERE port=?", (label.strip(), port))
            if wake_scope is not None:
                conn.execute("UPDATE adapters SET wake_scope=? WHERE port=?", (wake_scope, port))
