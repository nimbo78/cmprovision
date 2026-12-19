import contextlib
import fcntl
import io
from pathlib import Path
import runpy
import tempfile
import unittest
from unittest.mock import MagicMock, patch


dispatch = runpy.run_path(str(Path(__file__).resolve().parents[2] / 'tools/stand-ntp-admin'))['dispatch']


class ReconcileLockTest(unittest.TestCase):
    def setUp(self):
        self.lock = self.enterContext(tempfile.NamedTemporaryFile())
        fcntl.flock(self.lock, fcntl.LOCK_SH)
        self.controller = MagicMock()
        self.controller.status.return_value = dict(provider='chrony', ntp_active=True, ntp_enabled=True)
        self.enterContext(patch('os.geteuid', return_value=0))
        self.enterContext(patch.object(dispatch.__globals__['time_control'], 'Controller', return_value=self.controller))
        self.enterContext(patch.dict(dispatch.__globals__, {'open': lambda name, mode: open(self.lock.name, mode)}))
        self.sleep = self.enterContext(patch('time.sleep'))

    def test_short_shared_lock_retries_then_reconciles_once(self):
        self.sleep.side_effect = lambda _: fcntl.flock(self.lock, fcntl.LOCK_UN)
        dispatch('reconcile')
        self.sleep.assert_called_once()
        self.controller.stand.reconcile.assert_called_once_with('chrony', True)

    def test_long_lock_defers_without_touching_time_or_dhcp_then_recovers(self):
        with contextlib.redirect_stderr(io.StringIO()) as log:
            dispatch('reconcile')
        self.assertIn('deferred', log.getvalue())
        self.assertLessEqual(sum(call.args[0] for call in self.sleep.call_args_list), 1.01)
        self.controller.lock.assert_not_called()
        self.controller.stand.reconcile.assert_not_called()
        fcntl.flock(self.lock, fcntl.LOCK_UN)
        dispatch('reconcile')
        self.controller.stand.reconcile.assert_called_once_with('chrony', True)

    def test_explicit_withdraw_still_fails_immediately_on_contention(self):
        with self.assertRaises(BlockingIOError):
            dispatch('withdraw')
        self.sleep.assert_not_called()
        self.controller.stand.close.assert_not_called()

    def test_unrelated_failures_are_not_treated_as_contention(self):
        with patch('fcntl.flock', side_effect=PermissionError()):
            with self.assertRaises(PermissionError):
                dispatch('reconcile')
        fcntl.flock(self.lock, fcntl.LOCK_UN)
        self.controller.stand.reconcile.side_effect = BlockingIOError()
        with self.assertRaises(BlockingIOError):
            dispatch('reconcile')
        self.sleep.assert_not_called()
