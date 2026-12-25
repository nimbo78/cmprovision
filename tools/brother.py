"""Brother P-touch Raster B1 jobs. PT-P700 (USB) and PT-E550W (USB, RAW 9100)."""
from contextlib import contextmanager, suppress
from html import unescape
from http.client import HTTPConnection, HTTPException
from ipaddress import IPv4Address, IPv4Network
import json
from pathlib import Path
import re
import socket
import struct
import sys
import time
from PIL import Image

sys.path.insert(0, str(Path(__file__).resolve().parent))
from sensor_label import LENGTH, MARGIN, TAPE, render

# Brother Raster Command References, ch. 3-5 + Appendix A. The raster opcodes
# differ in case. P700 has ESC i S, E550W only supports unsolicited status.
USB = {'p700': 0x2061, 'e550w': 0x2060}
LAN = tuple(map(IPv4Network, ('10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16')))
START = bytes(100) + b'\x1b@'


class PrinterError(Exception):
    pass


def printer_ip(address):
    ip = IPv4Address(address)
    if not any(ip in net for net in LAN):
        raise PrinterError('Use the private IPv4 address of your PT-E550W.')
    return str(ip)


def wifi_fields(address, *, information=False):
    """Only the E550W's two public pages. No proxies, redirects or credentials."""
    conn = HTTPConnection(printer_ip(address), 80, timeout=3)
    try:
        path = '/general/information.html' if information else '/general/status.html'
        conn.request('GET', path, headers={'Connection': 'close'})
        response = conn.getresponse()
        if response.status != 200:
            return {}
        data = response.read(65537)
    except (OSError, HTTPException):
        return {}
    finally:
        conn.close()
    if len(data) > 65536:
        return {}
    status_page = unescape(data.decode('ascii', 'replace'))
    if not re.search(r'<(?:title|h1)>\s*Brother\s+PT-E550W\s*</(?:title|h1)>', status_page, re.I):
        if information:
            return {}
        raise PrinterError('Cannot confirm PT-E550W at this address. Check the printer IP.')
    # Device Status is nested in a div and a span. Keep only the field text.
    pairs = re.findall(r'<dt\b[^>]{0,128}>([^<]{1,60})</dt>\s*<dd\b[^>]{0,128}>(.{0,512}?)</dd>',
                       status_page, re.I | re.S)
    return {k.strip().lower(): re.sub(r'<[^>]*>', '', v).strip() for k, v in pairs}


def wifi_counter(address):
    fields = wifi_fields(address, information=True)
    serial = fields.get('serial no.')
    cm = fields.get('total print length(cm)', '')
    if serial and re.fullmatch(r'[0-9]{1,10}', cm):
        return serial, int(cm)
    return None


def wifi_tape(address):
    return tape_width(wifi_fields(address))


def tape_width(fields):
    if fields.get('media status', '').lower() in ('empty', 'no media', 'no tape'):
        raise PrinterError('No tape installed.')
    media = re.match(r'^(\d{1,2})\s*mm\b', fields.get('media type', ''), re.I)
    if not media:
        return None
    width = int(media[1])
    if width not in TAPE:
        raise PrinterError(f'{width} mm tape detected. Load 18 or 24 mm tape.')
    return width


def page(image, tape, model, first, last):
    """Slice the full-size preview into 128-pin columns. The feed supplies both ends."""
    height = TAPE[tape][0]
    if image.size != (LENGTH, height) or image.mode != '1':
        raise ValueError('Unexpected label geometry')
    offset = (height - 128) // 2
    head = image.crop((MARGIN, offset, LENGTH-MARGIN, offset+128))
    # Top pin first, black = 1. TIFF PackBits, one literal run or Z per column.
    dots = head.transpose(Image.Transpose.TRANSPOSE).tobytes('raw', '1;I')
    # Select raster mode for every page. Require laminated media, width and continuous length.
    data = bytearray(b'\x1bia\x01\x1biz' + struct.pack('<BBBBIBB', 0x0e, 1, tape, 0, head.width, int(not first), 0))
    data += b'\x1biM\x40'  # Auto-cut, no mirror
    if model == 'e550w':
        data += b'\x1biA\x01'  # Cut each label
    # One multi-page job. Feed and cut at the end, never leave the last label in the machine.
    data += b'\x1biK\x08\x1bid' + struct.pack('<H', MARGIN) + b'M\x02'
    literal = (b'g' if model == 'p700' else b'G') + b'\x11\x00\x0f'
    for pos in range(0, len(dots), 16):
        column = dots[pos:pos+16]
        data += literal + column if any(column) else b'Z'
    data += b'\x1a' if last else b'\x0c'
    return bytes(data)


@contextmanager
def usb_link(model):
    import usb.core
    import usb.util

    devices = list(usb.core.find(find_all=True, idVendor=0x04f9, idProduct=USB[model]))
    if len(devices) != 1:
        raise PrinterError('Connect exactly one selected Brother model. On PT-P700 switch off Editor Lite.')
    dev = devices[0]
    detached = False
    try:
        if dev.is_kernel_driver_active(0):
            dev.detach_kernel_driver(0)
            detached = True
        usb.util.claim_interface(dev, 0)
        yield dev
    finally:
        with suppress(usb.core.USBError):
            usb.util.release_interface(dev, 0)
        if detached:
            with suppress(usb.core.USBError):
                dev.attach_kernel_driver(0)
        usb.util.dispose_resources(dev)


def write(dev, data):
    if dev.write(0x02, data, timeout=3000) != len(data):
        raise PrinterError('Incomplete USB transfer.')


def status_type(frame, model, tape):
    if frame[:4] != b'\x80\x20B0' or frame[4] != (0x67 if model == 'p700' else 0x66):
        raise PrinterError('Unexpected Brother status. Check the printer model.')
    if frame[8] & 1:
        raise PrinterError('No tape installed.')
    if frame[8] & 4:
        raise PrinterError('Check the cutter for a jam.')
    if frame[9] & 16:
        raise PrinterError('Close the tape cover.')
    if frame[9] & 1 or (frame[18] == 0 and frame[10:12] != bytes([tape, 1])):
        raise PrinterError(f'Load {tape} mm laminated TZe tape.')
    if frame[8] or frame[9] or frame[18] in (2, 4):
        raise PrinterError('Check Brother printer power and tape.')
    return frame[18]


def status(dev, model, tape, expected):
    end = time.monotonic() + (3 if expected == 0 else 15)
    packet = bytearray()
    while time.monotonic() < end:
        packet.extend(dev.read(0x81, 64, timeout=max(1, int((end-time.monotonic())*1000))))
        while len(packet) >= 32:
            frame, packet = packet[:32], packet[32:]
            if status_type(frame, model, tape) == expected:
                return
    raise PrinterError('No printer acknowledgement.')


def check_printer(dev, model, tape):
    if model == 'e550w':
        return f'PT-E550W connected. Check {tape} mm tape manually.'
    write(dev, b'\x1biS')
    status(dev, model, tape, 0)
    return f'PT-P700 connected. {tape} mm laminated tape.'


WIFI_FAULT = re.compile(r'ERROR|OPEN|JAM|EMPTY|OFFLINE|FAULT|NO TAPE')


def wifi_result(sock, address, tape, count, before):
    """Only an unsolicited completion frame can acknowledge an individual page."""
    deadline = time.monotonic() + min(38, 5 + 10 * count)
    packet = bytearray()
    completed = 0
    printing = False
    listening = True
    unsettled = None
    sock.settimeout(0.8)
    try:
        while (listening or before) and time.monotonic() < deadline:
            if listening:
                try:
                    chunk = sock.recv(256)
                except TimeoutError:
                    chunk = None
                if chunk == b'':
                    listening = False
                if chunk:
                    packet.extend(chunk)
                    while len(packet) >= 32:
                        frame, packet = packet[:32], packet[32:]
                        if status_type(frame, 'e550w', tape) == 1:
                            completed += 1
                            if completed == count:
                                return dict(state='sent', note='Printer acknowledged.', completed=count)
                    continue
            else:
                time.sleep(0.8)
            if not before:
                continue
            fields = wifi_fields(address)
            phase = fields.get('device status', '').upper()
            width = tape_width(fields)
            if (width is not None and width != tape) or WIFI_FAULT.search(phase):
                raise PrinterError('Check printer status and tape.')
            if not width or phase not in ('READY', 'PRINTING'):
                # The E550W can return an incomplete status page while cutting. Only
                # re-read telemetry. Never resend raster data or infer an acknowledgement.
                if unsettled is None:
                    unsettled = time.monotonic()
                elif time.monotonic() - unsettled >= 8:
                    if phase:
                        raise PrinterError('Printer status did not settle.')
                    before = None
                if not phase:
                    printing = False
                continue
            unsettled = None
            if phase == 'PRINTING':
                printing = True
            elif printing and not completed and not packet:
                # READY may occur between cuts. Each B1 label consumes 4 cm plus the shared leader.
                after = wifi_counter(address)
                if after and after[0] == before[0] and after[1] - before[1] >= 4 * count:
                    return dict(state='observed', note=f'+{after[1]-before[1]} cm', completed=0)
                if count > 1 and (after is None or (after[0] == before[0] and before[1] <= after[1])):
                    continue
                before = None
    except (OSError, PrinterError) as error:
        note = str(error) if isinstance(error, PrinterError) else 'Connection lost after sending.'
        return dict(state='unknown', note=note, completed=completed)
    if completed:
        return dict(state='unknown', note='Missing printer acknowledgement.', completed=completed)
    return dict(state='submitted', note='Sent over Wi-Fi. Check the printout.', completed=0)


def run(request):
    completed = 0
    started = False
    try:
        mode, tape, pages = request['mode'], request['tape'], request['pages']
        wifi = mode == 'e550w-wifi'
        model = 'e550w' if wifi else mode
        if model not in USB or tape not in TAPE or len(pages) > 6:
            raise PrinterError('Invalid Brother printer settings.')
        data = [page(render(item, tape), tape, model, n == 0, n == len(pages)-1)
                for n, item in enumerate(pages)]
        if wifi:
            ip = printer_ip(request['address'])
            fields = wifi_fields(ip)
            actual = tape_width(fields)
            if actual and actual != tape:
                raise PrinterError(f'PT-E550W has {actual} mm tape. Select {actual} mm or load {tape} mm tape.')
            phase = fields.get('device status', '').upper()
            if WIFI_FAULT.search(phase):
                raise PrinterError('Check printer status and tape.')
            if data and phase == 'PRINTING':
                raise PrinterError('Printer busy. Wait until it is ready.')
            before = wifi_counter(ip) if data and actual and phase == 'READY' else None
            with socket.create_connection((ip, 9100), timeout=5) as sock:
                if not data:
                    note = f'PT-E550W reachable. {actual} mm tape detected.' if actual else 'TCP 9100 reachable. Model and tape not verified.'
                    return dict(state='sent', note=note, completed=0)
                started = True
                sock.sendall(START + b''.join(data))
                return wifi_result(sock, ip, tape, len(data), before)
        with usb_link(model) as dev:
            note = check_printer(dev, model, tape)
            for block in data:
                if completed:
                    check_printer(dev, model, tape)
                else:
                    write(dev, START)
                started = True
                write(dev, block)
                status(dev, model, tape, 1)
                completed += 1
                started = False
        return dict(state='sent', note=note, completed=completed)
    except Exception as error:
        note = str(error) if isinstance(error, PrinterError) else 'Check the Brother printer, cable and connection.'
        return dict(state='unknown' if started else 'failed', note=note, completed=completed)


if __name__ == '__main__':
    data = json.loads(sys.stdin.buffer.read(8192))
    if sys.argv[1:] == ['preview']:
        image = render(data, data['tape'])
        if data.get('raster') is True:
            sys.stdout.buffer.write(image.tobytes())
        else:
            image.save(sys.stdout.buffer, 'PNG', dpi=(180, 180))
    elif sys.argv[1:] == ['tape']:
        try:
            print(json.dumps({'width': wifi_tape(data['address'])}))
        except PrinterError as error:
            print(json.dumps({'error': str(error)}))
    elif sys.argv[1:] == ['send']:
        print(json.dumps(run(data)))
    else:
        sys.exit(2)
