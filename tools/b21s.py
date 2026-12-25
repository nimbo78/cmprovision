"""NIIMBOT B21S, top-fed 40x20 mm. Never replay a page on an ambiguous reply."""
import asyncio
from contextlib import asynccontextmanager
import fcntl
import json
import os
from pathlib import Path
import re
import select
import stat
import struct
import sys
import termios
import tty

sys.path.insert(0, str(Path(__file__).resolve().parent))
from sensor_label import render

CHANNEL = 'bef8d6c9-9c21-4c9e-b632-bd58c1009f9f'
MODEL = 777


class PrinterError(Exception):
    pass


def frame(command, payload):
    body = bytes([command, len(payload)]) + payload
    check = 0
    for byte in body:
        check ^= byte
    return b'\x55\x55' + body + bytes([check, 0xaa, 0xaa])


def rows(image):
    if image.size != (320, 160) or image.mode != '1':
        raise ValueError('Wrong stock')
    data = bytes(v ^ 255 for v in image.tobytes())  # printer bits are black, MSB first
    y = 0
    while y < 160:
        bitmap = data[40*y:40*y+40]
        end = y+1
        while end < 160 and data[40*end:40*end+40] == bitmap:
            end += 1
        pos = struct.pack('>H', y)
        if any(bitmap):
            # Three 128-dot parts of the print head.
            counts = bytes(sum(b.bit_count() for b in bitmap[i:i+16]) for i in (0, 16, 32))
            yield frame(0x85, pos + counts + bytes([end-y]) + bitmap)
        else:
            yield frame(0x84, pos + bytes([end-y]))
        y = end


def usb_device():
    candidates = []
    for dev in Path('/sys/class/tty').glob('ttyACM*'):
        try:
            usb = next(p for p in (dev / 'device').resolve(strict=True).parents if (p / 'idVendor').is_file())
            vendor = (usb / 'idVendor').read_text().strip().lower()
            manufacturer = (usb / 'manufacturer').read_text().strip().lower() if (usb / 'manufacturer').exists() else ''
            if vendor == '3513' or 'niimbot' in manufacturer:
                candidates.append(dev)
        except (OSError, StopIteration):
            continue
    if len(candidates) != 1:
        raise PrinterError('Connect exactly one NIIMBOT USB printer using a data cable.')
    return candidates[0]


@asynccontextmanager
async def usb_link():
    dev = usb_device()
    identity = dev.resolve(strict=True)
    fd = os.open('/dev/' + dev.name, os.O_RDWR | os.O_NOCTTY | os.O_NONBLOCK | os.O_NOFOLLOW)
    try:
        # Never probe a USB console cable, even if a port was hot-swapped.
        info = os.fstat(fd)
        if not stat.S_ISCHR(info.st_mode) or dev.resolve(strict=True) != identity or usb_device() != dev or (
                os.major(info.st_rdev), os.minor(info.st_rdev)) != tuple(map(int, (dev / 'dev').read_text().split(':'))):
            raise PrinterError('Printer changed. Check USB.')
        fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        tty.setraw(fd)
        attr = termios.tcgetattr(fd)
        attr[2] &= ~(termios.CRTSCTS | termios.CSTOPB | termios.PARENB)
        attr[2] |= termios.CLOCAL | termios.CREAD
        attr[4] = attr[5] = termios.B115200
        termios.tcsetattr(fd, termios.TCSAFLUSH, attr)

        async def send(blob):
            while blob:
                if not select.select([], [fd], [], 1)[1]:
                    raise TimeoutError
                count = os.write(fd, blob)
                if not count:
                    raise OSError
                blob = blob[count:]

        async def receive():
            if not select.select([fd], [], [], 1)[0]:
                await asyncio.sleep(0)
                return b''
            chunk = os.read(fd, 1024)
            if not chunk:
                raise OSError
            return chunk
        yield send, receive
    finally:
        os.close(fd)


async def discover():
    """Return only printer candidates, never a list of unrelated nearby devices."""
    try:
        from bleak import BleakScanner
    except ImportError:
        return {'error': 'missing'}
    try:
        found = await BleakScanner.discover(timeout=5, return_adv=True)
    except Exception:
        return {'error': 'radio'}
    candidates = []
    for device, adv in found.values():
        name = (adv.local_name or device.name or '').upper()
        address = device.address.upper()
        if not re.fullmatch(r'(?:[A-F0-9]{2}:){5}[A-F0-9]{2}', address):
            continue
        # Advertisements are hints. The actual BLE connection checks the service and model.
        if 'B21S' in name or name.startswith('NIIMBOT'):
            candidates.append({'address': address, 'model': 'B21S' if 'B21S' in name else 'NIIMBOT'})
    return {'devices': candidates[:16]}


@asynccontextmanager
async def ble_link(address):
    if not re.fullmatch(r'(?:[0-9a-fA-F]{2}:){5}[0-9a-fA-F]{2}', address):
        raise PrinterError('Invalid printer Bluetooth address.')
    try:
        from bleak import BleakClient
    except ImportError:
        raise PrinterError('Bluetooth printing requires python3-bleak and BlueZ.')
    packets = asyncio.Queue(maxsize=256)

    def incoming(_, data):
        if not packets.full():
            packets.put_nowait(bytes(data))

    async with BleakClient(address, timeout=9) as client:
        channel = client.services.get_characteristic(CHANNEL)
        if not channel:
            raise PrinterError('No NIIMBOT service at this Bluetooth address.')
        await client.start_notify(channel, incoming)

        async def send(blob):
            limit = channel.max_write_without_response_size
            for i in range(0, len(blob), limit):
                await client.write_gatt_char(channel, blob[i:i+limit], response=False)
        yield send, packets.get


class Printer:
    def __init__(self, send, receive):
        self.send, self.receive = send, receive
        self.buffer = bytearray()
        self.started = False
        self.completed = 0

    async def packet(self):
        while True:
            while len(self.buffer) >= 4:
                if self.buffer[:2] != b'\x55\x55':
                    del self.buffer[0]
                    continue
                size = self.buffer[3] + 7
                if len(self.buffer) < size:
                    break
                data = bytes(self.buffer[:size])
                del self.buffer[:size]
                if data != frame(data[2], data[4:-3]):
                    raise PrinterError('Corrupt response from B21S.')
                if data[2] == 0xdb:
                    raise PrinterError('Printer reported a fault. Check cover, paper and power.')
                return data[2], data[4:-3]
            self.buffer.extend(await self.receive())

    async def request(self, cmd, reply, payload=b'\x01'):
        await asyncio.sleep(.01)
        await self.send((b'\x03' if cmd == 0xc1 else b'') + frame(cmd, payload))
        async with asyncio.timeout(4):
            while True:
                code, result = await self.packet()
                if code == reply:
                    if cmd in (0x03, 0xe3, 0xf3) and result[:1] != b'\x01':
                        raise PrinterError('Printer refused the page. Check the roll.')
                    return result

    async def identify(self):
        answer = await self.request(0xc1, 0xc2)
        if answer not in (b'\x01', b'\x02', b'\x03'):
            raise PrinterError('NIIMBOT handshake failed.')
        if answer == b'\x03':
            await self.request(0xa5, 0xb5)
        model = await self.request(0x40, 0x48, b'\x08')
        if model != struct.pack('>H', MODEL):
            raise PrinterError('This printer is not a B21S (model 777).')
        for key in (11, 13, 10, 7, 3, 12, 9):
            result = await self.request(0x40, 0x40+key, bytes([key]))
        if len(result) != 2:
            raise PrinterError('Missing firmware version.')
        await self.request(0xdc, 0xd9, b'\x04')
        return 'B21S, firmware %d.%02d' % tuple(result)

    async def print_page(self, image):
        # Seven-byte start / six-byte page size, B1 (V4) profile.
        await self.request(0x21, 0x31, b'\x03')
        await self.request(0x23, 0x33)
        self.started = True
        await self.request(0x01, 0x02, struct.pack('>H5x', 1))
        await self.request(0x03, 0x04)
        await self.request(0x13, 0x14, struct.pack('>HHH', image.height, image.width, 1))
        for line in rows(image):
            await asyncio.sleep(.01)
            await self.send(line)
        await self.request(0xe3, 0xe4)
        async with asyncio.timeout(15):
            while True:
                status = await self.request(0xa3, 0xb3)
                if len(status) < 4 or (len(status) == 10 and status[6]):
                    raise PrinterError('Invalid print status.')
                if status[:2] == b'\x00\x01':
                    break
                await asyncio.sleep(.15)
        await self.request(0xf3, 0xf4)
        self.completed += 1
        self.started = False


async def run(request):
    printer = None
    try:
        pages = request['pages']
        if len(pages) > 2:
            raise ValueError
        images = [render(page) for page in pages]
        if request['mode'] == 'usb':
            link = usb_link()
        elif request['mode'] == 'ble':
            link = ble_link(request['address'])
        else:
            raise PrinterError('Printer is disabled.')
        async with asyncio.timeout(48), link as channel:
            printer = Printer(*channel)
            model = await printer.identify()
            for image in images:
                await printer.print_page(image)
        return dict(state='sent', note=model, completed=printer.completed)
    except Exception as error:
        ambiguous = printer and printer.started
        message = str(error) if isinstance(error, PrinterError) else 'Check printer connection, roll and power.'
        return dict(state='unknown' if ambiguous else 'failed', note=message, completed=printer.completed if printer else 0)


if __name__ == '__main__':
    data = json.loads(sys.stdin.buffer.read(8192))
    if sys.argv[1:] == ['preview']:
        image = render(data)
        if data.get('raster') is True:
            sys.stdout.buffer.write(image.tobytes())
        else:
            image.save(sys.stdout.buffer, 'PNG', dpi=(203, 203))
    elif sys.argv[1:] == ['discover']:
        print(json.dumps(asyncio.run(discover())))
    elif sys.argv[1:] == ['send']:
        print(json.dumps(asyncio.run(run(data))))
    else:
        sys.exit(2)
