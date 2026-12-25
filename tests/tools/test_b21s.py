"""B21S on the bench without a printer. Reassemble the actual bits, not just job counts."""
import asyncio
from contextlib import asynccontextmanager
from functools import reduce
from operator import xor
from pathlib import Path
import struct
import sys
import types
import unittest
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / 'tools'))
import b21s
from sensor_label import GLYPHS, render

CASE = dict(kind='case', host='probe-lab-07', id='061b3c749f2a')
BOX = dict(CASE, kind='box', spec=['CM4', '4 GiB RAM', '32 GB eMMC'])
FAULT = dict(CASE, kind='fault', cause='SPI flash not detected', code='exit 1', icon='chip')


class DiscoveryTest(unittest.IsolatedAsyncioTestCase):
    async def test_only_bounded_niimbot_candidates_leave_the_station(self):
        async def scan(**kwargs):
            self.assertTrue(kwargs['return_adv'])
            found = {}
            for i, name in enumerate(('Nearby phone', 'B21S-123', 'NIIMBOT <user text>', 'B21S')):
                device = types.SimpleNamespace(name=name, address=f'06:00:00:00:00:0{i}' if i < 3 else 'invalid')
                found[i] = (device, types.SimpleNamespace(local_name=name if i != 2 else None))
            return found

        with patch.dict(sys.modules, bleak=types.SimpleNamespace(BleakScanner=types.SimpleNamespace(discover=scan))):
            self.assertEqual(await b21s.discover(), {'devices': [
                {'model': 'B21S', 'address': '06:00:00:00:00:01'},
                {'model': 'NIIMBOT', 'address': '06:00:00:00:00:02'}]})

    async def test_missing_dependency_is_actionable(self):
        with patch.dict(sys.modules, bleak=None):
            self.assertEqual(await b21s.discover(), {'error': 'missing'})


class SimulatedPrinter:
    def __init__(self, *, model=777, lose_page=0, corrupt=False):
        self.model = model
        self.lose_page = lose_page
        self.corrupt = corrupt
        self.commands = []
        self.pages = []
        self.incoming = asyncio.Queue()
        self.buffer = b''

    def exchange(self, chunk):
        self.buffer += chunk
        if not self.commands and self.buffer.startswith(b'\x03'):
            self.buffer = self.buffer[1:]
        if len(self.buffer) < 4 or len(self.buffer) < 7 + self.buffer[3]:
            return
        frame, self.buffer = self.buffer, b''
        assert len(frame) == 7 + frame[3]
        assert frame[:2] == b'UU' and frame[-2:] == b'\xaa\xaa' and not reduce(xor, frame[2:-2])
        cmd, data = frame[2], frame[4:-3]
        self.commands.append(cmd)
        answer = b'\x01'
        if cmd == 0x40:
            response = 0x40 + data[0]
            answer = {8: self.model.to_bytes(2, 'big'), 9: bytes([40, 36])}.get(data[0], answer)
        elif cmd in (0x84, 0x85):
            assert int.from_bytes(data[:2], 'big') == len(self.current)
            if cmd == 0x85:
                assert len(data) == 46
                bits = data[6:]
                assert list(data[2:5]) == [int.from_bytes(bits[i:i+16], 'big').bit_count() for i in (0, 16, 32)]
                self.current.extend([bytes(255-b for b in bits)] * data[5])
            else:
                self.current.extend([b'\xff'*40] * data[2])
            return
        else:
            response = {0xc1: 0xc2, 0xa5: 0xb5, 0xdc: 0xd9, 0x21: 0x31, 0x23: 0x33,
                        1: 2, 3: 4, 0x13: 0x14, 0xe3: 0xe4, 0xa3: 0xb3, 0xf3: 0xf4}[cmd]
            if cmd == 0xc1:
                answer = b'\x03'
            elif cmd == 1:
                assert data == b'\x00\x01' + bytes(5)
            elif cmd == 0x13:
                assert struct.unpack('>HHH', data) == (160, 320, 1)
                self.current = []
            elif cmd == 0xe3:
                assert len(self.current) == 160
                self.pages.append(b''.join(self.current))
                if self.lose_page == len(self.pages):
                    raise OSError('Disconnected after receiving the raster')
            elif cmd == 0xa3:
                answer = bytes([0, 1, 100, 100])
        body = bytes([response, len(answer)]) + answer
        return b'UU' + body + bytes([reduce(xor, body) ^ int(self.corrupt), 170, 170])

    @asynccontextmanager
    async def open(self):
        async def send(blob):
            response = self.exchange(blob)
            if response:
                for chunk in (response[:3], response[3:]):
                    await self.incoming.put(chunk)
        yield send, self.incoming.get


class PrintTests(unittest.IsolatedAsyncioTestCase):
    async def send(self, device, pages):
        with patch.object(b21s, 'usb_link', device.open):
            return await b21s.run(dict(mode='usb', pages=pages))

    async def test_case_then_box_all_dots_match_the_preview(self):
        device = SimulatedPrinter()
        status = await self.send(device, [CASE, BOX])
        self.assertEqual(status['state'], 'sent', status)
        self.assertEqual(status['completed'], 2)
        self.assertEqual(device.commands.count(0xc1), 1)
        self.assertEqual(device.commands.count(0xf3), 2)
        self.assertEqual(device.pages, [render(page).tobytes() for page in [CASE, BOX]])

    async def test_bluetooth_writes_split_at_gatt_limit(self):
        device = SimulatedPrinter()

        class Client:
            def __init__(self, address, timeout):
                self.services = self

            async def __aenter__(self):
                return self

            async def __aexit__(self, *exc):
                pass

            def get_characteristic(self, uuid):
                return types.SimpleNamespace(max_write_without_response_size=20)

            async def start_notify(self, channel, callback):
                self.callback = callback

            async def write_gatt_char(self, channel, data, response):
                assert not response and len(data) <= 20
                reply = device.exchange(data)
                if reply:
                    self.callback(channel, reply)
        with patch.dict(sys.modules, {'bleak': types.SimpleNamespace(BleakClient=Client)}):
            result = await b21s.run(dict(mode='ble', address='06:00:00:00:00:aa', pages=[FAULT]))
        self.assertEqual(result['state'], 'sent', result)
        self.assertEqual(device.pages, [render(FAULT).tobytes()])

    async def test_probe_spends_no_paper(self):
        device = SimulatedPrinter()
        status = await self.send(device, [])
        self.assertEqual(status['state'], 'sent')
        self.assertIn('B21S', status['note'])
        self.assertNotIn(1, device.commands)

    async def test_wrong_model_or_bad_checksum_stops_before_print_start(self):
        for device in [SimulatedPrinter(model=776), SimulatedPrinter(corrupt=True)]:
            status = await self.send(device, [CASE])
            self.assertEqual(status['state'], 'failed')
            self.assertNotIn(1, device.commands)

    async def test_lost_reply_is_ambiguous_never_retry_or_feed_next_label(self):
        for n in (1, 2):
            device = SimulatedPrinter(lose_page=n)
            status = await self.send(device, [CASE, BOX])
            self.assertEqual(status['state'], 'unknown')
            self.assertEqual(status['completed'], n-1)
            self.assertEqual(len(device.pages), n)

    def test_artwork_extremes_and_qr_margins(self):
        for page in CASE, BOX:
            for host in ['WLAN Pi', 'M'*64, 'node-' * 12 + '0123', 'n', 'W' * 13, 'i'*64]:
                bitmap = render(dict(page, host=host))
                self.assertEqual((bitmap.mode, bitmap.size), ('1', (320, 160)))
        for glyph in GLYPHS.keys() - {'lan'}:
            render(dict(FAULT, cause='OS check interrupted by USB boot', icon=glyph, code='curl 123'))
        for value in ('invalid', '06:1b:3c:74:9f:2a', '061B3C749F2A'):
            with self.assertRaises(ValueError):
                render(dict(CASE, id=value))


if __name__ == '__main__':
    unittest.main()
