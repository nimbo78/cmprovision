"""B1 artwork in native printer dots, including the unprintable tape edges."""
from functools import lru_cache
from pathlib import Path
import re
from PIL import Image, ImageDraw, ImageFont
import qrcode

FONTS = Path(__file__).resolve().parents[1] / 'public/fonts'
if not FONTS.is_dir():
    FONTS = Path('/var/lib/cmprovision/public/fonts')

# Shared 24-unit grid. Keep the 2-dot gaps open on a direct thermal head.
GLYPHS = {
    'lan': [[(2, 3), (22, 3), (22, 16), (17, 16), (17, 21), (7, 21), (7, 16), (2, 16), (2, 3)],
            *[[(x, 3), (x, 6)] for x in (6, 10, 14, 18)], [(5, 12), (8, 12), (10, 9), (13, 14), (15, 11), (19, 11)]],
    'chip': [[(5, 5), (19, 5), (19, 19), (5, 19), (5, 5)], [(12, 8), (12, 12)], [(12, 15), (12, 16)],
             *[[(x, y), (x, z)] for x in (7, 12, 17) for y, z in ((2, 5), (19, 22))],
             *[[(y, x), (z, x)] for x in (7, 12, 17) for y, z in ((2, 5), (19, 22))]],
    'storage': [[(4, 8), (10, 2), (20, 2), (20, 22), (4, 22), (4, 8)],
                *[[(x, 3), (x, 7)] for x in (11, 14, 17)], [(9, 12), (15, 18)], [(9, 18), (15, 12)]],
    'image': [[(5, 2), (14, 2), (20, 8), (20, 22), (5, 22), (5, 2)], [(14, 2), (14, 8), (20, 8)],
              [(9, 12), (15, 18)], [(9, 18), (15, 12)]],
    'verify': [[(12, 2), (21, 6), (20, 15), (12, 22), (4, 15), (3, 6), (12, 2)],
               [(9, 8), (15, 14)], [(9, 14), (15, 8)]],
    'network': [[(3, 3), (3, 14), (7, 14), (7, 19), (11, 19)], [(7, 3), (21, 3), (21, 14), (19, 14)],
                [(9, 4), (9, 7)], [(13, 4), (13, 7)], [(17, 4), (17, 7)], [(2, 2), (22, 22)]],
    'usb': [[(6, 8), (18, 8), (18, 17), (6, 17), (6, 8)], [(8, 8), (8, 2), (16, 2), (16, 8)], [(12, 17), (12, 22)]],
    'system': [[(2, 3), (22, 3), (22, 17), (2, 17), (2, 3)], [(6, 7), (9, 10), (6, 13)],
               [(12, 13), (17, 13)], [(12, 17), (12, 21)], [(6, 21), (18, 21)]],
    'warning': [[(12, 2), (22, 21), (2, 21), (12, 2)], [(12, 9), (12, 13)], [(12, 16), (12, 17)]],
}


@lru_cache(maxsize=64)
def font(size, mono):
    name = 'jetbrains-mono-800' if mono else 'nunito-v16-latin-700'
    return ImageFont.truetype(str(FONTS / (name + '.woff2')), size)


# TZe at 180 dpi. Full tape height, usable pins. 40 mm includes both 2 mm margins.
TAPE = {24: (170, 128), 18: (128, 112)}
LENGTH, MARGIN = 283, 14


def render(data, tape=None):
    number, kind = data['id'], data['kind']
    tag = data.get('team_tag', '')
    if not isinstance(tag, str) or (tag and not re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9_.-]{0,15}', tag)):
        raise ValueError('Invalid team tag')
    if not re.fullmatch('[0-9a-f]{12}', number) or kind not in ('case', 'box', 'fault'):
        raise ValueError('Invalid label')
    if kind != 'fault':
        host = data['host']
        if not re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9_.-]{0,63}', host) and host != 'WLAN Pi':
            raise ValueError('Invalid hostname')
    width, height = (LENGTH - 2*MARGIN, TAPE[tape][1]) if tape is not None else (320, 160)
    image = Image.new('L', (width, height), 255)
    pen = ImageDraw.Draw(image)

    def text(value, x, y, width, size, mono=True, center=False, color=0):
        for px in range(size, 10, -1):
            face = font(px, mono)
            left, top, right, bottom = face.getbbox(value)
            if right - left <= width:
                shift = (width - right + left) // 2 if center else 0
                pen.text((x - left + shift, y - (top + bottom) // 2), value, font=face, fill=color)
                return
        raise ValueError('Label text too long')

    def icon(name, x, y, size, color=0):
        for path in GLYPHS[name]:
            points = [(x + round(a * size / 24), y + round(b * size / 24)) for a, b in path]
            pen.line(points, fill=color, width=2 if size < 26 else 3, joint='curve')
            if size >= 26:
                for a, b in points:
                    pen.ellipse((a-1, b-1, a+1, b+1), fill=color)

    def qr(x, y, scale):
        code = qrcode.QRCode(version=1, box_size=scale, border=4, error_correction=qrcode.constants.ERROR_CORRECT_M)
        code.add_data(number, optimize=0)
        code.make(fit=False)
        bitmap = code.make_image().get_image()
        if image.crop((x, y, x + bitmap.width, y + bitmap.height)).getextrema() != (255, 255):
            raise ValueError('QR quiet zone is not clear')
        image.paste(bitmap, (x, y))

    def diagnosis(x, y, space, limit):
        for size in range(22, 10, -1):
            face = font(size, False)
            rows = ['']
            for word in data['cause'].split():
                value = (rows[-1] + ' ' + word).strip()
                if face.getlength(value) <= space:
                    rows[-1] = value
                else:
                    rows.append(word)
            if len(rows) <= 3 and all(face.getlength(row) <= space for row in rows) and len(rows)*(size+3) <= limit:
                break
        else:
            raise ValueError('Diagnosis too long')
        for i, row in enumerate(rows):
            text(row, x, round(y+(i-(len(rows)-1)/2)*(size+3)), space, size, False)

    if 'qr' in data or tag:
        # Share the right column between the code and the team tag. Only blank
        # modules may extend into the unprintable tape margins.
        payload = data.get('qr', number)
        if 'qr' in data and not re.fullmatch(r'https://[a-z0-9.-]{1,63}/dcim/devices/\?serial=' + number, payload):
            raise ValueError('Invalid NetBox label URL')
        code = qrcode.QRCode(border=4, error_correction=qrcode.constants.ERROR_CORRECT_M)
        code.add_data(payload, optimize=0)
        code.make(fit=True)
        paper = TAPE[tape][0] if tape else height
        pad = 0 if tape else 12
        bottom = height - (0 if tape else 8)
        if tag:
            band = 17 if tape else 22
            column = 118 if tape else 140
            left = width - pad - column
            room = bottom - band
            for scale in range(3 if 'qr' in data else 4, 1, -1):
                if (code.modules_count + 8)*scale <= room + min(4*scale, (paper-height)//2):
                    break
            else:
                raise ValueError('QR code too large')
            code.box_size = scale
            pen.rounded_rectangle((left, room, left+column-1, bottom-1), radius=3, fill=0)
            text(tag, left+4, room+band//2, column-8, band-3, center=True, color=255)
        else:
            code.box_size = min(3, paper // (code.modules_count + 8))
        if code.box_size < 2:
            raise ValueError('QR code too large')
        bitmap = code.make_image().get_image()
        if tag:
            x = left + (column - bitmap.width)//2
            y = min((room - bitmap.height)//2, room - bitmap.height)
            space = min(x, left) - pad - 4
        else:
            x = width - bitmap.width + (4 * code.box_size if tape else 0)
            y = (height - bitmap.height)//2
            space = x - pad - 2
        image.paste(bitmap, (x, y))
        if kind == 'fault':
            top = 0 if tape else 9
            pen.rounded_rectangle((pad, top, pad+space-1, top+23), radius=4, fill=0)
            icon(data['icon'], pad+3, top+2, 20, 255)
            text('FAILED', pad+26, top+12, space-(77 if tag else 71), 20, color=255)
            text(number[-4:], pad+space-43, top+12, 42, 17, color=255)
            end = bottom-23
            if data.get('code'):
                text(data['code'], pad, end-8, space, 14)
                end -= 17
            diagnosis(pad, (top+24+end)//2, space, end-top-24)
        else:
            if kind == 'box' and data.get('spec'):
                spec = data['spec']
                lines = ['  /  '.join(spec[:2]), *spec[2:]]
                if len(spec) == 2 and font(11, False).getlength(lines[0]) > space:
                    lines = spec
                for i, line in enumerate(lines[:2]):
                    text(line, pad, bottom-21+14*i, space, 14, False)
                bottom -= 30
                pen.line((pad, bottom, pad+space-1, bottom), 0, 1)
            top = 0 if tape else 8
            if font(12, False).getlength(host) <= space-26:
                icon('lan', pad, top+1, 21)
                text(host, pad+25, top+12, space-25, 20, False)
                top += 24
            else:
                # Preserve the hostname suffix even on the narrowest cassette.
                length = space // 7
                for start in range(0, len(host), length):
                    text(host[start:start+length], pad, top+6, space, 11)
                    top += 12
            text(number[-4:], pad, (top+bottom-21)//2, space, min(64, bottom-top-19))
        text(number, pad, bottom-11, space, 22)
    elif tape is not None:
        # Compose directly on the print head grid. Never scale the QR or its quiet zone.
        if kind == 'fault':
            pen.rounded_rectangle((0, 0, width-1, 24), radius=4, fill=0)
            icon(data['icon'], 5, 2, 20, 255)
            text('FAILED', 30, 12, 79, 20, color=255)
            text(data.get('code', ''), 110, 12, 77, 14, center=True, color=255)
            text(number[-4:], 198, 12, 52, 20, color=255)
            diagnosis(1, (height+5)//2, 164, height-51)
            text(number, 1, height-11, 164, 22)
            qr(width-87, (height+25-87)//2, 3)
        else:
            box = kind == 'box'
            body = height - (25 if box else 0)
            scale = 4 if not box and tape == 24 and len(host) <= 16 else 3
            left = width - 29*scale - 2
            qr(width-29*scale, (body-29*scale)//2, scale)
            icon('lan', 0, 1, 22)
            if font(15, False).getlength(host) <= left-26:
                text(host, 26, 12, left-26, 20, False)
                header = 24
            else:
                # Up to 64 hostname characters, including the distinguishing suffix.
                lines = 2 if len(host) <= 40 else 3
                span = (len(host) + 1) // lines
                for row in range(lines):
                    x = 25 if row < 2 else 1
                    end = None if row == lines-1 else (row+1)*span
                    text(host[row*span:end], x, 6+row*13, left-x, 12)
                header = lines*13
            text(number[-4:], 0, (header+body-21)//2, left, min(59, body-header-20))
            text(number, 1, body-11, left-1, 22)
            if box and data.get('spec'):
                pen.line((1, body+1, width-2, body+1), 0, 2)
                text('  |  '.join(data['spec']), 0, height-10, width, 16, False, True)
    elif kind == 'fault':
        pen.rounded_rectangle((14, 9, 305, 43), radius=5, fill=0)
        icon(data['icon'], 20, 12, 28, 255)
        text('FAILED', 57, 27, 105, 24, color=255)
        text(number[-4:], 233, 27, 65, 24, color=255)
        if data.get('code'):
            text(data['code'], 151, 27, 75, 15, center=True, color=255)
        diagnosis(16, 83, 176, 71)
        text(number, 16, 135, 178, 23)
        qr(204, 44, 4)
    else:
        box = kind == 'box'
        wide = font(17, False).getlength(host) > (145 if box else 120)
        icon('lan', 15, 9 if wide or box else 12, 27)
        if wide and font(16, False).getlength(host) > 250:
            mid = min(range(max(1, len(host)-32), min(32, len(host)-1)+1),
                      key=lambda p: abs(p-len(host)/2) + (0 if host[p-1] in '-_.' else 4))
            text(host[:mid], 49, 14, 255, 14)
            text(host[mid:], 49, 31, 255, 14)
        else:
            text(host, 49, 23 if wide or box else 26, 255 if wide else (145 if box else 120), 24, False)
        if not box:
            text(number[-4:], 15, 81, 157, 63)
            text(number, 16, 132, 156, 21)
        else:
            text(number[-4:], 16, 66, 172, 54)
            text(number, 16, 105, 174, 23)
            spec = data.get('spec', [])
            if spec:
                if wide:
                    pen.line((16, 119, 190, 119), 0, 2)
                    text('  /  '.join(spec[:2]), 16, 131, 175, 15, False)
                    if len(spec) > 2:
                        text(spec[2], 16, 146, 175, 15, False)
                else:
                    pen.line((16, 126, 303, 126), 0, 2)
                    text('   |   '.join(spec), 16, 141, 288, 17, False, True)
        if wide:
            qr(204, 44, 4)
        elif box:
            qr(202, 9, 4)
        else:
            qr(175, 8, 5)
    if tape is not None:
        preview = Image.new('L', (LENGTH, TAPE[tape][0]), 255)
        preview.paste(image, (MARGIN, (preview.height-height)//2))
        image = preview
    return image.point(lambda value: 255 if value >= 154 else 0, mode='1')
