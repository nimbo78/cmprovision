import base64
import json
from pathlib import Path
import shutil
import subprocess
import sys
import unittest

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "tools"))
from device_vault import VaultError
from device_vault_envelope import BrowserForms


class FormTest(unittest.TestCase):
    @unittest.skipUnless(shutil.which("node"), "requires WebCrypto in Node")
    def test_browser_crypto_round_trip_bound_to_owner_operation_and_single_use(self):
        js = Path(__file__).resolve().parents[2] / "public/js/device-vault.js"
        script = ("globalThis.crypto=require('node:crypto').webcrypto; const fs=require('node:fs');"
                  "const {seal}=require(process.argv[1]); const f=JSON.parse(fs.readFileSync(0,'utf8'));"
                  "seal(f.spki,f.nonce,'unlock','synthetic-form-secret').then(x=>console.log(JSON.stringify(x)))")
        forms, owner = BrowserForms(), "a"*64
        def form():
            return json.loads(subprocess.check_output(["node", "-e", script, str(js)],
                input=json.dumps(forms.issue(owner)).encode(), timeout=6))
        value = form()
        self.assertNotIn("synthetic-form-secret", json.dumps(value))
        self.assertEqual(forms.open(owner, "unlock", value), "synthetic-form-secret")
        with self.assertRaises(VaultError):
            forms.open(owner, "unlock", value)
        with self.assertRaises(VaultError):
            forms.open("b"*64, "unlock", form())
        with self.assertRaises(VaultError):
            forms.open(owner, "profile", form())
        value = form()
        forms.clear()
        with self.assertRaises(VaultError):
            forms.open(owner, "unlock", value)
