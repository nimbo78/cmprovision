"""Short-lived write-only browser envelopes. Decryption never crosses the vault socket."""
import base64
import json
import re
import secrets
import time

from cryptography.hazmat.primitives import hashes, serialization
from cryptography.hazmat.primitives.asymmetric import padding, rsa
from cryptography.hazmat.primitives.ciphers.aead import AESGCM
from device_vault import VaultError, check


class BrowserForms:
    def __init__(self):
        self.clear()

    def clear(self):
        self.key = None
        self.tokens = {}

    def issue(self, owner):
        check(isinstance(owner, str) and re.fullmatch("[a-f0-9]{64}", owner), "Invalid web confirmation.")
        now = time.monotonic()
        self.tokens = {k: v for k, v in self.tokens.items() if v[1] > now}
        check(len(self.tokens) < 128, "Too many pending forms. Reopen this page later.")
        if self.key is None:
            self.key = rsa.generate_private_key(public_exponent=65537, key_size=2048)
        nonce = secrets.token_hex(32)
        self.tokens[nonce] = owner, now + 900
        spki = self.key.public_key().public_bytes(serialization.Encoding.DER, serialization.PublicFormat.SubjectPublicKeyInfo)
        return dict(nonce=nonce, spki=base64.b64encode(spki).decode())

    def open(self, owner, action, envelope):
        try:
            nonce = envelope["nonce"]
            token = self.tokens.pop(nonce, None)
            check(token and token[0] == owner and token[1] >= time.monotonic() and self.key, "Expired web form.")
            label = ("cmprovision/switch-vault/v1/"+nonce+"/"+action).encode("ascii")
            decode = lambda k: base64.b64decode(envelope[k], validate=True)
            wrapped, iv, text = decode("key"), decode("iv"), decode("box")
            check(len(wrapped) == 256 and len(iv) == 12 and len(text) <= 4608, "Invalid sealed form.")
            key = self.key.decrypt(wrapped, padding.OAEP(padding.MGF1(hashes.SHA256()), hashes.SHA256(), label))
            check(len(key) == 32, "Invalid sealed form.")
            payload = json.loads(AESGCM(key).decrypt(iv, text, label))
            password = payload["password"]
            if action == "initialize":
                check(password == payload["repeat"], "Master passphrases differ.")
            check(isinstance(password, str) and password, "A password is required.")
            return password
        except Exception:
            raise VaultError("Cannot open this password form. Reload the page and try again.") from None
