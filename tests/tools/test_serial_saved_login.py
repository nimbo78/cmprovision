import sys
from pathlib import Path
import unittest
from unittest.mock import Mock

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "tools"))
from serial_saved_login import SavedLogin


class SavedLoginTest(unittest.TestCase):
    def setUp(self):
        self.login = SavedLogin()
        self.account = Mock(return_value=dict(username="operator", password="sample-secret"))

    def test_password_only_fresh_click_echo_and_inventory(self):
        s = self.login
        s.observe(b"User Access Verification\r\nPaSs", 1)
        self.assertIsNone(s.offer(1))
        s.observe(b"WoRd:", 2)
        self.assertIsNone(s.offer(2.2))
        nonce = s.offer(2.6)["challenge"]
        self.assertEqual(s.start(nonce, self.account, 2.6), b"sample-secret\r")
        self.assertEqual(s.private_rx(b"sample-", 3), b"")
        self.assertEqual(s.private_rx(b"secret\r\n<rack>", 3), b"display version\r")
        version = (b"display version\r\nHuawei YunShan OS\r\nS5735I-S8U4XN-V2 uptime is 1 day\r\n"
                   b"Version V600R025C00SPC500\r\n<rack>")
        self.assertEqual(s.private_rx(version, 4), b"display device esn\r")
        self.assertEqual(s.private_rx(b"display device esn\r\n ESN of slot 1: TEST001\r\n<rack>", 5), b"")
        self.assertEqual(s.result["device_serial"], "TEST001")
        self.assertNotIn("sample-secret", str(s.result))
        self.account.assert_called_once()

    def test_username_then_password_once(self):
        s = self.login
        s.observe(b"LOGIN:", 1)
        self.assertEqual(s.start(s.offer(1.6)["challenge"], self.account, 2, "operator"), b"operator\r")
        self.account.assert_not_called()
        self.assertEqual(s.private_rx(b"operator\r\nPASSword:", 3), b"")
        self.account.assert_not_called()
        self.assertEqual(s.settled(3.1), b"")
        self.assertEqual(s.settled(3.8), b"sample-secret\r")
        with self.assertRaises(ValueError):
            s.private_rx(b"\r\nPassword:", 4)

    def test_lock_between_username_and_password_cancels_the_approved_login(self):
        s = self.login
        s.observe(b"Username:", 1)
        redeem = Mock(side_effect=ValueError("Vault locked"))
        self.assertEqual(s.start(s.offer(1.6)["challenge"], redeem, 2, "ops"), b"ops\r")
        redeem.assert_not_called()
        s.private_rx(b"\r\nPassword:", 3)
        with self.assertRaisesRegex(ValueError, "Vault locked"):
            s.settled(3.8)

    def test_password_prefix_followed_by_more_text_never_redeems(self):
        s = self.login
        s.observe(b"Username:", 1)
        s.start(s.offer(1.6)["challenge"], self.account, 2, "operator")
        s.private_rx(b"operator\r\nPassword:", 3)
        self.assertEqual(s.settled(3.1), b"")
        with self.assertRaises(ValueError):
            s.private_rx(b" enter a new password", 3.2)
        self.account.assert_not_called()

    def test_fragmented_trailing_space_is_safe_but_explicit_rejection_stops(self):
        s = self.login
        s.observe(b"Username:", 1)
        s.start(s.offer(1.6)["challenge"], self.account, 2, "ops")
        s.private_rx(b"ops\r\nPassword:", 3)
        s.private_rx(b" \t", 3.4)
        self.assertEqual(s.settled(3.6), b"")
        self.assertEqual(s.settled(4), b"sample-secret\r")
        with self.assertRaises(ValueError):
            s.private_rx(b"\r\nAccess denied\r\n<rack>", 5)
        denied = SavedLogin()
        denied.observe(b"Username:", 1)
        denied.start(denied.offer(1.6)["challenge"], self.account, 2, "ops")
        with self.assertRaises(ValueError):
            denied.private_rx(b"ops\r\nAuthentication failed\r\nPassword:", 3)
        self.account.assert_called_once()

    def test_stale_replaced_and_command_output_prompts_send_nothing(self):
        s = self.login
        s.observe(b"Password:", 1)
        nonce = s.offer(1.6)["challenge"]
        s.observe(b" change required", 2)
        with self.assertRaises(ValueError):
            s.start(nonce, self.account, 2)
        s.observe(b"\r\nPassword:", 3)
        self.assertIsNone(s.offer(100))
        s.manual(b"show logging\r")
        s.observe(b"\r\nPassword:", 4)
        self.assertIsNone(s.offer(4))
        self.account.assert_not_called()

    def test_already_authenticated_never_redeems_password(self):
        s = self.login
        s.observe(b"<rack>", 1)
        self.assertEqual(s.start(s.offer(1.6)["challenge"], self.account, 2), b"display version\r")
        self.account.assert_not_called()

    def test_multiple_prompts_in_one_or_several_reads_cannot_authorize_login(self):
        for fragments in ((b"\r\nUsername:\r\nPassword:",), (b"\r\nUser", b"name:\r\nPass", b"word:"),
                          (b"\r\n<other-switch>\r\nPassword:",)):
            s = SavedLogin()
            s.observe(b"Username:", 1)
            s.start(s.offer(1.6)["challenge"], self.account, 2, "operator")
            with self.assertRaises(ValueError):
                for part in fragments:
                    s.private_rx(part, 3)
            self.account.assert_not_called()
        s = SavedLogin()
        s.observe(b"switch-a#\r\nPassword:", 1)
        self.assertIsNone(s.offer(1))
