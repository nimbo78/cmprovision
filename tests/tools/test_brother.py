"""Exercise the actual P-touch wire format without spending a cassette."""
from contextlib import nullcontext
from io import BytesIO
from pathlib import Path
import json
import shutil
import socket
import subprocess
import sys
import types
import unittest
from unittest.mock import Mock, patch

from PIL import Image

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / 'tools'))
import brother
from sensor_label import render

CASE = dict(kind='case', host='probe-lab-07', id='061b3c749f2a')
BOX = dict(CASE, kind='box', spec=['CM4', '4 GiB RAM', '32 GB eMMC'])
FAULT = dict(CASE, kind='fault', cause='SPI flash not detected', code='exit 1', icon='chip')


class PanelPreviewTest(unittest.TestCase):
    def test_partial_box_spec_uses_both_lines_when_the_model_is_unknown(self):
        for tape in (18, 24):
            data = dict(BOX, spec=['8 GiB RAM', '32 GB eMMC'], team_tag='test-team',
                        qr='https://inventory.example.org/dcim/devices/?serial='+BOX['id'])
            self.assertEqual(render(data, tape).size, render(BOX, tape).size)

    def test_team_tag_changes_the_artwork_but_not_the_identifier_or_qr(self):
        for tape in (None, 18, 24):
            for label in (CASE, dict(BOX, host='M'*64), dict(FAULT, cause='OS check interrupted by USB boot')):
                for domain in ('', 'netbox.example.org', 'x'*51 + '.example.org'):
                    data = dict(label)
                    if domain:
                        data['qr'] = 'https://' + domain + '/dcim/devices/?serial=' + label['id']
                    with self.subTest(tape=tape, kind=data['kind'], domain=domain):
                        original = render(data, tape)
                        self.assertEqual(original, render(dict(data, team_tag=''), tape))
                        tagged = render(dict(data, team_tag='Lab-team_01.test'), tape)
                        self.assertNotEqual(tagged, original)
                        self.assertEqual(tagged.size, original.size)
                        if tape:
                            job = brother.START + brother.page(tagged, tape, 'e550w', True, True)
                            self.assertEqual(unpack(job, 'e550w', tape, 1), [tagged])
                        if shutil.which('zbarimg'):
                            png = BytesIO()
                            tagged.save(png, 'PNG')
                            qr = subprocess.run(['zbarimg', '--quiet', '--raw', '-'], input=png.getvalue(),
                                                capture_output=True, check=True)
                            self.assertEqual(qr.stdout.decode().strip(), data.get('qr', data['id']))
        for tag in ('x'*17, '-team', 'bad tag', 'tag\n', 'tag<', None, 123):
            with self.assertRaises(ValueError):
                render(dict(CASE, team_tag=tag))

    def test_packed_pixels_match_web_previews_including_tape_margins(self):
        for driver, tape, size in [('brother.py', 24, (283, 170)), ('brother.py', 18, (283, 128)),
                                   ('b21s.py', None, (320, 160))]:
            with self.subTest(driver=driver, tape=tape):
                command = [sys.executable, '-IB', str(Path(brother.__file__).with_name(driver)), 'preview']
                data = dict(BOX, tape=tape, team_tag='lab-sensors', qr='https://example.org/dcim/devices/?serial='+BOX['id'])
                def preview(**args):
                    return subprocess.check_output(command, input=json.dumps(dict(data, **args)).encode())
                page = Image.open(BytesIO(preview()))
                self.assertEqual((page.mode, page.size), ('1', size))
                self.assertEqual(preview(raster=True), page.tobytes())


def reply(kind, model=0x67, tape=24, error=0):
    frame = bytearray(32)
    frame[:6] = b'\x80\x20B0' + bytes([model, 48])
    frame[9:12] = bytes([error, tape, 1])
    frame[18] = kind
    return frame


def unpack(job, model, tape, count):
    """Emulate the cutter, margins and pin offsets, independent of the renderer."""
    stream = BytesIO(job)
    images = []

    def expect(data):
        actual = stream.read(len(data))
        if actual != data:
            raise AssertionError((actual, data))

    expect(bytes(100) + b'\x1b@')
    for index in range(count):
        if model == 'p700' and index:
            expect(b'\x1biS')
        expect(b'\x1bia\x01\x1biz\x0e\x01' + bytes([tape, 0]))
        width = int.from_bytes(stream.read(4), 'little')
        expect(bytes([int(index > 0), 0]) + b'\x1biM\x40')
        if model == 'e550w':
            expect(b'\x1biA\x01')
        expect(b'\x1biK\x08\x1bid')
        margin = int.from_bytes(stream.read(2), 'little')
        expect(b'M\x02')
        height = {24: 170, 18: 128}[tape]
        image = Image.new('1', (width+2*margin, height), 1)
        for x in range(width):
            op = stream.read(1)
            if op == b'Z':
                continue
            if op != (b'g' if model == 'p700' else b'G'):
                raise AssertionError(op)
            expect(b'\x11\x00\x0f')
            for n, value in enumerate(stream.read(16)):
                for bit in range(8):
                    if value & (128 >> bit):
                        image.putpixel((x+margin, n*8+bit+(height-128)//2), 0)
        expect(b'\x1a' if index == count-1 else b'\x0c')
        images.append(image)
    if stream.read():
        raise AssertionError('Extra bytes after final cut')
    return images


class BrotherTest(unittest.TestCase):
    def test_netbox_qr_matches_the_serial_on_each_stock_and_in_print_rasters(self):
        for domain in ('netbox.example.org', 'netbox-branch01.example.org', 'x'*51 + '.example.org'):
            url = 'https://' + domain + '/dcim/devices/?serial=' + CASE['id']
            for tape in (None, 18, 24):
                for label in (CASE, dict(BOX, host='M'*64), FAULT):
                    page = dict(label, qr=url)
                    image = render(page, tape)
                    if tape:
                        job = brother.START + brother.page(image, tape, 'e550w', True, True)
                        self.assertEqual(unpack(job, 'e550w', tape, 1), [image])
                    self.assertNotEqual(image, render(label, tape))
                    if shutil.which('zbarimg'):
                        output = BytesIO()
                        image.save(output, 'PNG')
                        qr = subprocess.run(['zbarimg', '--quiet', '--raw', '-'], input=output.getvalue(),
                                            capture_output=True, check=True)
                        self.assertEqual(qr.stdout.decode().strip(), url)
        for invalid in (url[:-1] + '0', 'https://example.org/', 'http://example.org/?serial=' + CASE['id']):
            with self.assertRaises(ValueError):
                render(dict(CASE, qr=invalid), 18)

    def usb(self, model, tape, pages, responses):
        writes = []
        dev = Mock()
        dev.write.side_effect = lambda ep, block, timeout: writes.append((ep, block)) or len(block)
        dev.read.side_effect = responses
        with patch.object(brother, 'usb_link', return_value=nullcontext(dev)):
            result = brother.run(dict(mode=model, tape=tape, pages=pages))
        self.assertTrue(all(ep == 2 for ep, block in writes))
        self.assertTrue(all(call.args == (0x81, 64) for call in dev.read.call_args_list))
        return result, [block for ep, block in writes]

    def test_exact_usb_models_claim_and_restore_only_the_selected_printer(self):
        for model, pid in [('e550w', 0x2060), ('p700', 0x2061)]:
            core, util, dev = Mock(), Mock(), Mock()
            core.USBError = OSError
            fake = types.SimpleNamespace(core=core, util=util)
            with patch.dict(sys.modules, {'usb': fake, 'usb.core': core, 'usb.util': util}):
                for devices in ([], [dev, dev]):
                    core.find.return_value = devices
                    with self.assertRaises(brother.PrinterError), brother.usb_link(model):
                        self.fail('Ambiguous device')
                    dev.detach_kernel_driver.assert_not_called()
                core.find.return_value = [dev]
                with self.assertRaises(TimeoutError), brother.usb_link(model):
                    raise TimeoutError
                core.find.assert_called_with(find_all=True, idVendor=0x04f9, idProduct=pid)
                dev.detach_kernel_driver.assert_called_once_with(0)
                util.claim_interface.assert_called_once_with(dev, 0)
                util.release_interface.assert_called_once_with(dev, 0)
                dev.attach_kernel_driver.assert_called_once_with(0)

    def test_usb_probe_does_not_feed_or_request_unsupported_status(self):
        for model in ('p700', 'e550w'):
            result, writes = self.usb(model, 24, [], [reply(0)])
            self.assertEqual((result['state'], result['completed']), ('sent', 0))
            self.assertEqual(writes, [b'\x1biS'] if model == 'p700' else [])

    def test_p700_refuses_wrong_tape_model_or_error_before_printing(self):
        for frame in (reply(0, tape=18), reply(0, model=0x66), reply(2, error=16), bytes(32)):
            result, writes = self.usb('p700', 24, [CASE], [frame])
            self.assertEqual(result['state'], 'failed')
            self.assertEqual(writes, [b'\x1biS'])

    def test_usb_pair_matches_preview_and_waits_for_each_page(self):
        for model, code in [('e550w', 0x66), ('p700', 0x67)]:
            for tape in (18, 24):
                ack = reply(1, code, tape)
                responses = [reply(6, code, tape), ack[:7], ack[7:], reply(6, code, tape) + ack]
                if model == 'p700':
                    responses.insert(3, reply(0, code, tape))
                    responses.insert(0, reply(0, code, tape))
                result, blocks = self.usb(model, tape, [CASE, BOX], responses)
                self.assertEqual((result['state'], result['completed']), ('sent', 2), result)
                job = b''.join(blocks[int(model == 'p700'):])
                images = unpack(job, model, tape, 2)
                for image, label in zip(images, (CASE, BOX)):
                    self.assertEqual(image, render(label, tape))
                    self.assertEqual(image.size, (283, 170 if tape == 24 else 128))

    def test_disconnect_or_bad_status_never_replays_or_assumes_success(self):
        for n in (0, 1):
            result, writes = self.usb('e550w', 18, [CASE, BOX], [reply(1, 0x66, 18)]*n + [TimeoutError()])
            self.assertEqual((result['state'], result['completed']), ('unknown', n))
            self.assertEqual(len(writes), 2+n)
        result, writes = self.usb('e550w', 18, [CASE, BOX], [reply(2, 0x66, 24, error=1)])
        self.assertIn('18 mm', result['note'])
        self.assertEqual(len(writes), 2)

    def test_batch_has_one_initialization_and_only_one_final_feed(self):
        labels = [CASE, FAULT, BOX, CASE, BOX, FAULT]
        result, writes = self.usb('e550w', 24, labels, [reply(1, 0x66, 24)]*6)
        self.assertEqual((result['state'], result['completed']), ('sent', 6))
        self.assertEqual(unpack(b''.join(writes), 'e550w', 24, 6), [render(p, 24) for p in labels])

    def test_tape_change_after_case_stops_box(self):
        result, writes = self.usb('p700', 24, [CASE, BOX], [reply(0), reply(1), reply(0, tape=18)])
        self.assertEqual((result['state'], result['completed']), ('failed', 1))
        self.assertEqual(writes[-1], b'\x1biS')

    def test_read_only_tape_detection_and_no_raw_socket_on_mismatch(self):
        address = '10.244.33.17'
        request = dict(mode='e550w-wifi', address=address, tape=18, pages=[CASE])
        html = (b'<title>Brother PT-E550W</title><dt>Media&#32;Status</dt><dd>Not&#32;Empty</dd>'
                b'<dt>Media&#32;Type</dt><dd>24mm(0.94")</dd>')
        with patch.object(brother, 'HTTPConnection') as http, patch.object(socket, 'create_connection') as connect:
            response = http.return_value.getresponse.return_value
            response.status = 200
            response.read.return_value = html
            self.assertEqual(brother.wifi_tape(address), 24)
            http.assert_called_once_with(address, 80, timeout=3)
            http.return_value.request.assert_called_once_with('GET', '/general/status.html', headers={'Connection': 'close'})
            for content in [html, html.replace(b'24mm', b'12mm'), html.replace(b'Not&#32;Empty', b'Empty'),
                            html.replace(b'PT-E550W', b'PT-P750W')]:
                response.read.return_value = content
                self.assertEqual(brother.run(request)['state'], 'failed')
            connect.assert_not_called()
            response.read.return_value = html.replace(b'24mm', b'18 mm')
            self.assertEqual(brother.wifi_tape(address), 18)
            self.assertIn('18 mm tape detected', brother.run(request | {'pages': []})['note'])
            response.status = 302
            self.assertIsNone(brother.wifi_tape(address))
            response.status = 200
            response.read.return_value = html + (b' ' * 65536)
            self.assertIsNone(brother.wifi_tape(address))
            response.read.side_effect = TimeoutError()
            self.assertIsNone(brother.wifi_tape(address))
            http.reset_mock()
            with self.assertRaises(brother.PrinterError):
                brother.wifi_tape('127.0.0.1')
            http.assert_not_called()

    def wifi_job(self, states, counters, replies=(), pages=None):
        """One network job, with a scripted printer and no physical output."""
        address = '10.244.33.17'
        pages = [CASE] if pages is None else pages
        states, counters = iter(states), iter(counters)

        def request(method, path, headers):
            self.assertEqual(method, 'GET')
            if path == '/general/status.html':
                status = next(states, 'READY')
                if status is None:
                    raise TimeoutError()
                fields = (f'<dt class="label">Device&#32;Status</dt><dd><div><span class="moni">{status}   </span></div></dd>'
                          '<dt>Media Type</dt><dd>24mm</dd><dt>Media Status</dt><dd>Not Empty</dd>')
                if status == 'PARTIAL':
                    fields = '<dt>Device Status</dt><dd>PRINTING</dd><dt>Media Type</dt><dd>2'
                if status == 'CHANGED':
                    fields = '<dt>Device Status</dt><dd>PRINTING</dd><dt>Media Type</dt><dd>18mm</dd>'
            else:
                self.assertEqual(path, '/general/information.html')
                value = next(counters, None)
                if value is None:
                    raise TimeoutError()
                serial, cm = value
                fields = (f'<dt>Serial no.</dt><dd>{serial}</dd>'
                          f'<dt>Total Print Length(cm)</dt><dd>{cm}</dd>')
            response.read.return_value = ('<title>Brother PT-E550W</title>'+fields).encode()

        sock = Mock()
        sock.recv.side_effect = [*replies, b'']
        with patch.object(brother, 'HTTPConnection') as http, patch.object(brother.time, 'sleep'), \
                patch.object(brother.time, 'monotonic', side_effect=range(100)), \
                patch.object(socket, 'create_connection', return_value=nullcontext(sock)) as connect:
            response = http.return_value.getresponse.return_value
            response.status = 200
            http.return_value.request.side_effect = request
            result = brother.run(dict(mode='e550w-wifi', tape=24, pages=pages, address=address))
        if result['state'] == 'failed':
            connect.assert_not_called()
        else:
            connect.assert_called_once()
            sock.sendall.assert_called_once()
        return result

    def test_wifi_reported_fault_blocks_the_first_send(self):
        for fault in ['NO TAPE', 'COVER OPEN', 'TAPE JAM', 'ERROR', 'OFFLINE', 'EMPTY', 'FAULT']:
            with self.subTest(fault=fault):
                self.assertEqual(self.wifi_job([fault], [])['state'], 'failed')

    def test_wifi_observes_one_print_cycle_without_acknowledging_pages(self):
        result = self.wifi_job(['READY', 'PRINTING', 'PRINTING', 'READY'], [('demo', 120), ('demo', 126)])
        self.assertEqual((result['state'], result['completed']), ('observed', 0), result)
        self.assertIn('+6 cm', result['note'])
        pair = self.wifi_job(['READY', 'PRINTING', 'READY'], [('demo', 120), ('demo', 130)], pages=[CASE, BOX])
        self.assertEqual((pair['state'], pair['completed']), ('observed', 0))

    def test_wifi_batch_never_credits_an_intermediate_cut_or_short_counter(self):
        states = ['READY', 'PRINTING', 'READY', 'PRINTING', 'READY']
        counters = [('demo', 120), ('demo', 126), ('demo', 134)]
        result = self.wifi_job(states, counters, pages=[CASE, BOX, FAULT])
        self.assertEqual(result, dict(state='observed', note='+14 cm', completed=0))
        short = self.wifi_job(states[:3], counters[:2], pages=[CASE, BOX, FAULT])
        self.assertEqual(short['state'], 'submitted')

    def test_batch_waits_through_brief_status_gaps_but_never_ignores_a_real_fault(self):
        labels = [CASE, BOX, FAULT]
        for transition in ['PARTIAL', 'BUSY', 'CUTTING', None]:
            states = ['READY', 'PRINTING', transition, 'PRINTING', 'READY']
            result = self.wifi_job(states, [('demo', 120), ('demo', 134)], pages=labels)
            self.assertEqual(result, dict(state='observed', note='+14 cm', completed=0), transition)
        states = ['READY', 'PRINTING', 'CUTTING', 'CUTTING', 'PARTIAL', 'PARTIAL', 'PRINTING', 'READY']
        result = self.wifi_job(states, [('demo', 120), ('demo', 134)], pages=labels)
        self.assertEqual(result['state'], 'observed')
        for fault in ['COVER OPEN', 'TAPE JAM', 'CHANGED']:
            states = ['READY', 'PRINTING', fault, 'PRINTING', 'READY']
            result = self.wifi_job(states, [('demo', 120), ('demo', 134)], pages=labels)
            self.assertEqual(result['state'], 'unknown')
        stale = self.wifi_job(['READY', 'PRINTING']+['BUSY']*10, [('demo', 120)], pages=labels)
        self.assertEqual(stale['state'], 'unknown')

    def test_wifi_no_false_confirmation_when_telemetry_is_ambiguous(self):
        cycle = ['READY', 'PRINTING', 'READY']
        for states, before, after in [
                (['READY', 'READY'], ('demo', 120), ('demo', 126)),
                (cycle, None, None), (cycle, ('demo', 120), None),
                (cycle, ('demo', 120), ('demo', 120)), (cycle, ('demo', 120), ('demo', 1)),
                (cycle, ('demo', 120), ('other', 126)), (cycle, ('demo', 120), ('demo', 'bad')),
                (['READY', 'PRINTING', None], ('demo', 120), ('demo', 126))]:
            with self.subTest(states=states, after=after):
                result = self.wifi_job(states, [before, after])
                self.assertEqual((result['state'], result['completed']), ('submitted', 0), result)
        self.assertEqual(self.wifi_job(['PRINTING'], [])['state'], 'failed')

    def test_wifi_accepts_only_complete_brother_replies_and_never_resends(self):
        ack = reply(1, 0x66)
        result = self.wifi_job(['READY'], [], [ack[:15], ack[15:]+ack], pages=[CASE, BOX])
        self.assertEqual((result['state'], result['completed']), ('sent', 2))
        result = self.wifi_job(['READY'], [], [ack], pages=[CASE, BOX])
        self.assertEqual((result['state'], result['completed']), ('unknown', 1))
        for frame in [reply(2, 0x66, error=16), reply(1, 0x67)]:
            self.assertEqual(self.wifi_job(['READY'], [], [frame])['state'], 'unknown')
        delayed = self.wifi_job(['READY'], [], [TimeoutError(), TimeoutError(), ack])
        self.assertEqual((delayed['state'], delayed['completed']), ('sent', 1))
        stale = self.wifi_job(['READY'], [], [TimeoutError()] * 30 + [ack])
        self.assertEqual(stale['state'], 'submitted')
        empty = self.wifi_job(['READY', 'PRINTING', 'COVER OPEN'], [('demo', 120)])
        self.assertEqual(empty['state'], 'unknown')

    @patch.object(brother, 'wifi_fields', return_value={})
    def test_wifi_single_stream_and_probe_without_fabricated_ack(self, tape):
        for pages in ([], [FAULT], [CASE, BOX], [BOX, FAULT, CASE]):
            sock, printer = socket.socketpair()
            printer.shutdown(socket.SHUT_WR)
            with printer, patch.object(socket, 'create_connection', return_value=sock) as connect:
                result = brother.run(dict(mode='e550w-wifi', tape=18, pages=pages, address='10.244.33.17'))
                connect.assert_called_once_with(('10.244.33.17', 9100), timeout=5)
                printer.settimeout(2)
                job = b''.join(iter(lambda: printer.recv(2048), b''))
            self.assertEqual(result['completed'], 0)
            if not pages:
                self.assertEqual(job, b'')
                self.assertIn('not verified', result['note'])
            else:
                self.assertEqual(result['state'], 'submitted')
                self.assertEqual(unpack(job, 'e550w', 18, len(pages)), [render(p, 18) for p in pages])

    @patch.object(brother, 'wifi_fields', return_value={'media type': '24mm'})
    def test_wifi_refuses_arbitrary_endpoints_modes_and_bad_pages(self, tape):
        request = dict(mode='e550w-wifi', address='10.244.33.17', tape=24, pages=[CASE])
        invalid = [dict(address=s) for s in ('127.0.0.1', '::1', '192.0.2.1', 'printer.local', '10.0.0.1:22')]
        invalid += [dict(mode='p700-wifi'), dict(tape=20), dict(pages=[CASE]*7), dict(pages=[CASE, {}])]
        with patch.object(socket, 'create_connection') as connect:
            for override in invalid:
                self.assertEqual(brother.run(request | override)['state'], 'failed')
            connect.assert_not_called()
            connect.return_value.__enter__.return_value.sendall.side_effect = TimeoutError()
            self.assertEqual(brother.run(request)['state'], 'unknown')
            connect.assert_called_once()

    @unittest.skipUnless(shutil.which('zbarimg'), 'zbar-tools not installed')
    def test_qr_decodes_from_wire_on_both_tapes(self):
        for tape in (18, 24):
            for label in (CASE, BOX, FAULT):
                result, writes = self.usb('p700', tape, [label], [reply(0, tape=tape), reply(1, tape=tape)])
                self.assertEqual(result['state'], 'sent')
                image, = unpack(b''.join(writes[1:]), 'p700', tape, 1)
                data = BytesIO()
                image.save(data, format='PNG')
                scan = subprocess.run(['zbarimg', '--quiet', '--raw', '-'], input=data.getvalue(),
                                      capture_output=True, timeout=4, check=True)
                self.assertEqual(scan.stdout.strip().decode(), label['id'])

    def test_extreme_names_and_faults_keep_clear_margins(self):
        for tape in (18, 24):
            for label in CASE, BOX:
                for host in ('WLAN Pi', 'i'*64, 'W'*64, 'M'*41, 'M'*16, 'lab-'*15+'1234'):
                    image = render(dict(label, host=host), tape)
                    y = 8 if tape == 18 else 21
                    left, top, right, bottom = image.point(lambda v: 255-v).getbbox()
                    self.assertTrue(left >= 14 and top >= y and right <= 269 and bottom <= image.height-y)
            render(dict(FAULT, cause='OS check interrupted by USB boot', code='curl 123'), tape)
            render(dict(FAULT, code=''), tape)


if __name__ == '__main__':
    unittest.main()
