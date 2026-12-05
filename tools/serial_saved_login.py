"""One manager-approved login on a fresh, exclusive physical console session."""
import re
import secrets

from serial_transfer import screen_lines
from switch_inventory_reader import InventoryRead, user_prompt


LOGIN = re.compile(r"(username|login|password):[ \t]*", re.I | re.ASCII)
PROMPT_QUIET = 0.5
CHANGE = re.compile(r"(?:change|set|initial|new|old|current|confirm|repeat|re-enter|expired|expire).{0,30}password"
                    r"|password.{0,30}(?:changed|change|expired|expire|first login)", re.I)


def has_earlier_prompt(lines):
    return any(LOGIN.fullmatch(line.strip(" ")) or user_prompt(line.strip(" ")) for line in lines[:-1])


class SavedLogin:
    def __init__(self):
        self.tail = bytearray()
        self.challenge = self.kind = self.account = self.redeem = self.reader = self.result = None
        self.expires = 0
        self.ready_at = 0
        self.stage = None
        self.family = None
        self.eligible = True
        self.username = ""

    def manual(self, payload):
        self.challenge = self.kind = None
        self.tail.clear()
        # A later "Password:" can be part of a pasted command, its output or
        # a configuration change. Require a fresh lease after manual input.
        if payload not in (b"\r", b"\n", b"\r\n"):
            self.eligible = False

    def observe(self, data, now):
        self.challenge = self.kind = None
        if not self.eligible or self.stage:
            return
        self.tail.extend(data)
        if len(self.tail) > 8192 or CHANGE.search(self.tail.decode("ascii", "ignore")):
            self.eligible = False
            self.tail.clear()
            return
        lines = screen_lines(bytes(self.tail))
        if has_earlier_prompt(lines):
            self.eligible = False
            return
        last = lines[-1]
        challenge = LOGIN.fullmatch(last)
        prompt = user_prompt(last.strip(" "))
        if challenge or prompt:
            self.kind = challenge[1].lower() if challenge else "inventory"
            self.challenge = secrets.token_hex(32)
            self.ready_at = now + PROMPT_QUIET
            self.expires = now + 60

    def offer(self, now):
        if not self.challenge or not self.ready_at <= now < self.expires:
            return None
        return dict(challenge=self.challenge, kind=self.kind)

    def start(self, nonce, redeem, now, username=""):
        if not self.offer(now) or not secrets.compare_digest(nonce, self.challenge):
            raise ValueError("The device prompt changed. Reopen the console.")
        self.challenge = None
        self.eligible = False
        prompt = user_prompt(screen_lines(bytes(self.tail))[-1].strip(" "))
        self.tail.clear()
        if self.kind == "inventory" and prompt:
            return self.inventory(prompt, now)
        self.redeem = redeem
        self.expires = now + 10
        if self.kind == "password":
            self.stage = "await_prompt"
            return self._password()
        if not username:
            self.close()
            raise ValueError("Select an account with a username.")
        self.stage = "await_password"
        self.username = username
        return (username + "\r").encode()

    def _password(self):
        # A lock or account replacement after the username was sent revokes
        # the ticket before the password can leave the vault.
        self.account = self.redeem()
        self.redeem = None
        return (self.account["password"] + "\r").encode()

    def inventory(self, prompt, now):
        self.challenge = None
        self.eligible = False
        self.stage = "inventory"
        self.expires = now + 45
        self.reader = InventoryRead(prompt, self.family)
        return self.reader.send()

    def private_rx(self, data, now):
        if now >= self.expires:
            raise ValueError("The device did not complete the inventory exchange.")
        if self.stage == "settling_password":
            if data and not data.strip(b" \t") and len(self.tail) + len(data) <= 8192:
                self.tail.extend(data)
                self.ready_at = now + PROMPT_QUIET
                return b""
            raise ValueError("Device continued its password prompt.")
        if self.stage == "inventory":
            tx = self.reader.feed(data)
            if self.reader.command is None:
                result = self.reader.result
                if self.account and any(self.account["password"] in str(v) for v in result.values() if v):
                    raise ValueError("Device returned an unsafe inventory response.")
                self.result = result
                self.close()
            return tx
        self.tail.extend(data)
        if len(self.tail) > 8192 or CHANGE.search(self.tail.decode("ascii", "ignore")):
            raise ValueError("Device requested an unexpected login exchange.")
        lines = screen_lines(bytes(self.tail))
        if has_earlier_prompt(lines):
            raise ValueError("Unexpected intermediate login prompt.")
        last = lines[-1]
        challenge = LOGIN.fullmatch(last)
        if challenge:
            if self.stage != "await_password" or challenge[1].lower() != "password":
                raise ValueError("Device repeated or changed its login challenge.")
            if any(line.strip() not in ("", self.username) for line in lines[:-1]):
                raise ValueError("Unexpected device response after username.")
            self.tail.clear()
            self.stage = "settling_password"
            self.ready_at = now + PROMPT_QUIET
            return b""
        prompt = user_prompt(last.strip(" "))
        if prompt:
            if self.stage != "await_prompt":
                raise ValueError("Unexpected device prompt.")
            if re.search(r"\b(?:failed|denied|incorrect|invalid password|bad password)\b", "\n".join(lines[:-1]), re.I):
                raise ValueError("Device rejected the login.")
            self.tail.clear()
            return self.inventory(prompt, now)
        return b""

    def settled(self, now):
        if self.stage != "settling_password" or now < self.ready_at:
            return b""
        if now >= self.expires:
            raise ValueError("Device password prompt expired.")
        self.stage = "await_prompt"
        self.expires = now + 10
        return self._password()

    def close(self):
        self.tail.clear()
        self.stage = self.challenge = self.account = self.redeem = self.reader = None
        self.username = ""
        self.eligible = False
