from pathlib import Path
import sys
import tempfile
import unittest

sys.path.insert(0, str(Path(__file__).resolve().parents[2]/'tools'))
from display_management import setup_url


class FirstLoginAddressTest(unittest.TestCase):
    def test_only_the_published_https_origin_supplies_a_display_link(self):
        with tempfile.TemporaryDirectory() as name:
            path = Path(name)/'management-origin'
            self.assertIsNone(setup_url(path))
            path.write_text('http://station.local:8443\n')
            self.assertIsNone(setup_url(path))
            path.write_text('https://station.local:8443\n')
            self.assertEqual(setup_url(path), 'https://station.local:8443/setup')
