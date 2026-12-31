"""Pillow renderer for the HDMI stand display. All drawing is in memory."""
import math
import re
import time
from bisect import bisect_right
from functools import lru_cache
from pathlib import Path

from PIL import Image, ImageColor, ImageDraw, ImageFont

from hdmi_port_info import industrial_columns, link_reading, port_endpoint, power_reading
from display_marquee import Marquee
import display_details as details
from hdmi_rotation import device_cards, passports, unrecognized


PUBLIC = Path(__file__).resolve().parent.parent / "public"
if not (PUBLIC / "fonts").is_dir():
    PUBLIC = Path("/var/lib/cmprovision/public")

FONTS = {"regular": "nunito-v16-latin-regular.woff", "bold": "nunito-v16-latin-700.woff",
         "mono": "jetbrains-mono-700.woff2"}
DARK = dict(bg="#161412", surface="#211e1b", raised="#2c2824", line="#403a34", fg="#faf4ec",
            muted="#b6a99b", accent="#ffa565", tint="#3e2b1e", good="#8ad4ad", green="#23392e",
            run="#a0c8f6", blue="#263444", verify="#63dce2", teal="#15393d",
            warn="#ebbf72", amber="#3b3121", bad="#faa69a", red="#422a27")
LIGHT = dict(bg="#f8f5f0", surface="#fffdfa", raised="#f4ede4", line="#ded6cc", fg="#29241f",
             muted="#6e655b", accent="#a94812", tint="#fbe7d5", good="#216747", green="#e1f1e7",
             run="#285f9b", blue="#e4eef9", verify="#006b74", teal="#d9f4f3",
             warn="#8a5b12", amber="#faeac6", bad="#a33931", red="#f8e2df")
NEUTRAL_DARK = dict(bg="#121214", surface="#1c1c20", raised="#25252b", line="#45454d", fg="#f7f7fa",
                    muted="#b1b1bc", accent="#a5b4fc", tint="#292941")
NEUTRAL_LIGHT = dict(bg="#f5f5f7", surface="#ffffff", raised="#eeeef1", line="#d9d9df", fg="#27272b",
                     muted="#62626c", accent="#484ba0", tint="#ededfc")
TINT = dict(muted="raised", fg="raised", good="green", run="blue", warn="amber", bad="red",
            verify="teal", accent="tint", local="local_tint")
STATE = dict(ok="good", run="run", verify="verify", fail="bad", stale="warn", recognized="accent", unrecognized="warn")
VIEWS = dict(desk="Stand console", map="Full switch map", flow="All device cards", engineer="Device diagnostics")


def clean(value):
    """Keep printable station/device names and keep control characters out of text metrics."""
    return "".join(ch if ch.isprintable() else " " for ch in str(value if value is not None else "")[:512])


@lru_cache(maxsize=160)
def face(px, weight):
    try:
        return ImageFont.truetype(str(PUBLIC / "fonts" / FONTS[weight]), px, layout_engine=ImageFont.Layout.BASIC)
    except OSError:
        return ImageFont.load_default(size=px)


@lru_cache(maxsize=1024)
def dashboard_width(text, px, weight):
    return face(px,weight).getlength(text)


@lru_cache(maxsize=256)
def dashboard_mask(text, px, weight, anchor):
    """Cache coverage, independent of colors. At most 8 MiB of 8-bit glyph masks."""
    font = face(px,weight)
    left, top, right, bottom = font.getbbox(text, anchor=anchor)
    width, height = right-left, bottom-top
    if width*height > 32768 or not width or not height:
        return None
    mask = Image.new("L",(width,height))
    ImageDraw.Draw(mask).text((-left,-top),text,font=font,fill=255,anchor=anchor)
    return mask, left, top


@lru_cache(maxsize=32)
def brand(px, variant):
    # Reuse the actual packaged monogram's antialiased ink. The gradient changes
    # with the display mode, while the neighbouring station has a neutral tile.
    start, end, ink = {
        "dark": ("#ffe3b8", "#e9a661", "#2a1a0c"),
        "light": ("#ffd37a", "#e2681c", "#2a1a0c"),
        "peer": ("#afaaa4", "#89847f", "#282523"),
    }[variant]
    with Image.open(PUBLIC / "apple-touch-icon.png") as source:
        mask = source.convert("RGB").getchannel("R").point(lambda red: max(0, min(255, (220-red)*255//178)))
    side = mask.width
    tile = Image.new("RGB", (side, side))
    draw = ImageDraw.Draw(tile)
    a, b = ImageColor.getrgb(start), ImageColor.getrgb(end)
    for i in range(side * 2):
        ratio = min(1, i / (2 * side - 2))
        draw.line((i, 0, 0, i), fill=tuple(round(x+(y-x)*ratio) for x, y in zip(a, b)))
    tile.paste(ink, (0, 0, side, side), mask)
    edge = Image.new("L", tile.size)
    ImageDraw.Draw(edge).rounded_rectangle((0, 0, side-1, side-1), radius=side*13//44, fill=255)
    tile.putalpha(edge)
    return tile.resize((px, px), Image.Resampling.LANCZOS)


@lru_cache(maxsize=100)
def icon(name, px):
    """Monoline symbols from the display design on a 24-unit grid."""
    mask = Image.new("L", (72, 72))
    draw = ImageDraw.Draw(mask)

    def path(*points):
        draw.line([(round(x*3), round(y*3)) for x, y in points], fill=255, width=5, joint="curve")

    def box(box, radius=1):
        draw.rounded_rectangle(tuple(v*3 for v in box), radius=3*radius, outline=255, width=5)

    if name == "chip":
        box((5, 5, 19, 19), 3)
        box((9, 9, 15, 15))
        for n in (9, 15):
            for a, b in ((1, 5), (19, 23)):
                path((n, a), (n, b))
                path((a, n), (b, n))
    elif name == "switch":
        box((1, 5, 23, 19), 3)
        for n in (5, 11, 17):
            path((n, 10), (n+3, 10))
            path((n, 15), (n+1, 15))
    elif name in ("rj", "sfp", "sfp+"):
        details.draw_connector(path, name)
    elif name == "link":
        path((10, 7), (14, 3), (18, 3), (21, 6), (21, 10), (17, 14))
        path((14, 17), (10, 21), (6, 21), (3, 18), (3, 14), (7, 10))
        path((8, 16), (16, 8))
    elif name == "bolt":
        path((14, 2), (4, 14), (11, 14), (10, 22), (20, 10), (13, 10), (14, 2))
    elif name == "monitor":
        box((2, 3, 22, 17), 2)
        path((12, 17), (12, 21))
        path((7, 21), (17, 21))
    elif name == "wifi":
        for offset in (0, 5, 10):
            draw.arc((3*(offset-3), 3*(3+offset), 3*(27-offset), 3*(31-offset)),
                     222, 318, fill=255, width=5)
        draw.ellipse((32, 55, 40, 63), fill=255)
    elif name == "warn":
        path((12, 2), (23, 21), (1, 21), (12, 2))
        path((12, 8), (12, 14))
        path((12, 17), (12, 18))
    elif name == "done":
        path((3, 12), (9, 18), (21, 5))
    elif name == "run":
        path((1, 13), (7, 13), (10, 5), (14, 19), (17, 12), (23, 12))
    elif name == "shield":
        path((12, 2), (20, 5), (20, 12), (18, 16), (12, 22), (6, 16), (4, 12), (4, 5), (12, 2))
        path((8, 11), (11, 14), (16, 9))
    elif name == "lock":
        box((4, 10, 20, 21), 2)
        draw.arc((23, 5, 49, 38), 180, 360, fill=255, width=5)
        path((8, 7), (8, 11))
        path((16, 7), (16, 11))
    elif name == "time":
        draw.ellipse((5, 5, 67, 67), outline=255, width=5)
        path((12, 6), (12, 12), (17, 15))
    return mask.resize((px, px), Image.Resampling.LANCZOS)


class Painter:
    """A 900-unit-high workspace; ultrawide displays gain columns at the same reading distance."""
    def __init__(self, size, palette, now, cache_text=True, *, motion=None, monotonic=None, scene=None, slide=0):
        self.usb_waiting = []
        self.scale = min(size[0]/1536, size[1]/900)
        self.w, self.h = (value/self.scale for value in size)
        self.light = palette.endswith("-light")
        base = LIGHT if self.light else DARK
        self.c = dict(base, local=base["accent"], local_tint=base["tint"])
        if palette.startswith("neutral"):
            self.c.update(NEUTRAL_LIGHT if self.light else NEUTRAL_DARK)
        self.image = Image.new("RGB", size, self.c["bg"])
        self.draw = ImageDraw.Draw(self.image)
        self.now = now
        self.cache_text = cache_text
        self.motion = motion if motion is not None else Marquee()
        self.motion.begin(self.image, now if monotonic is None else monotonic, scene,
                          start=0 if motion is None else None, slide=slide)

    def px(self, value):
        return round(self.scale*value)

    def measure(self, text, size=18, weight="regular"):
        return self.text_width(text,max(1,self.px(size)),weight)/self.scale

    def text_width(self, text, px, weight):
        if self.cache_text and len(text) <= 512:
            return dashboard_width(text,px,weight)
        return face(px,weight).getlength(text)

    def paint_label(self, xy, text, px, weight, ink, anchor):
        if self.cache_text:
            cached = dashboard_mask(text,px,weight,anchor)
            if cached is not None:
                mask, left, top = cached
                self.draw.bitmap((xy[0]+left,xy[1]+top),mask,fill=self.c[ink])
                return
        self.draw.text(xy,text,font=face(px,weight),fill=self.c[ink],anchor=anchor)

    def label(self, x, y, value, size=18, ink="fg", weight="regular", width=None, align="left",
              scroll=False, indicate_start=False, hostname=False):
        text = clean(value)
        if not text:
            return
        px = max(1, self.px(size))
        anchor = {"left":"lm","right":"rm","center":"mm"}[align]
        if hostname and width is not None and self.motion.label(
                (self.px(x), self.px(y)), text, face(px, weight), self.c[ink], self.px(width), anchor):
            return
        if width is not None and self.text_width(text,px,weight) > self.px(width):
            # Clip at a character boundary. Long operational values move within
            # their own column; compact overview chips retain their numeric IDs.
            ellipsis = self.text_width("…",px,weight)
            available = self.px(width)-ellipsis
            if available < 1:
                return
            start = 0
            if scroll:
                low, high = 0, len(text)
                while low < high:
                    mid = (low+high)//2
                    if self.text_width(text[mid:],px,weight) > available:
                        low = mid+1
                    else:
                        high = mid
                step = int(self.now*2) % (low+10)
                start = max(0, min(low, step-4))
            prefix = "…" if start and indicate_start else ""
            if prefix and self.text_width(text[start:],px,weight) > available:
                available -= ellipsis
            lo, hi = start, len(text)
            while lo < hi:
                mid = (lo+hi+1)//2
                if self.text_width(text[start:mid],px,weight) <= available:
                    lo = mid
                else:
                    hi = mid-1
            tail = "…" if lo < len(text) else ""
            text = prefix + text[start:lo] + tail if lo > start else "…"
        self.paint_label((self.px(x),self.px(y)),text,px,weight,ink,anchor)

    def rect(self, x, y, w, h, fill="surface", line=None, radius=0, stroke=1):
        if w <= 0 or h <= 0:
            return
        bounds = (self.px(x), self.px(y), self.px(x+w), self.px(y+h))
        self.draw.rounded_rectangle(bounds, radius=self.px(radius), fill=self.c[fill] if fill else None,
                                    outline=self.c[line] if line else None, width=max(1, self.px(stroke)))

    def line(self, x, y, x2, y2, color="line"):
        self.draw.line(tuple(self.px(v) for v in (x,y,x2,y2)), fill=self.c[color], width=max(1,self.px(1)))

    def symbol(self, name, x, y, size, ink="muted"):
        mask = icon(name, max(1, self.px(size)))
        self.draw.bitmap((self.px(x), self.px(y)), mask, fill=self.c[ink])

    def mark(self, x, y, size, peer=False):
        tile = brand(max(1, self.px(size)), "peer" if peer else ("light" if self.light else "dark"))
        self.image.paste(tile, (self.px(x), self.px(y)), tile)

    def chip(self, x, y, value, tone="muted", size=16, symbol=None, outlined=False):
        padding, image_w = 9, size+6 if symbol else 0
        width, height = self.measure(value, size, "bold")+2*padding+image_w, size+10
        self.rect(x, y-height/2, width, height, "surface" if outlined else TINT[tone],
                  "line" if outlined else None, radius=6)
        if symbol:
            self.symbol(symbol, x+padding, y-size/2, size, tone)
        self.label(x+padding+image_w, y, value, size, tone, "bold")
        return width

    def icon_box(self, name, x, y):
        self.rect(x, y, 39, 39, "raised", "line", 9)
        self.symbol(name, x+8, y+8, 23)

    def bar(self, x, y, width, percent, tone):
        self.rect(x, y, width, 6, "line", radius=3)
        if isinstance(percent, (int,float)) and percent > 0:
            self.rect(x, y, width*min(percent,100)/100, 6, tone, radius=3)

    def paragraph(self, x, y, text, width, rows=2, size=18, ink="fg"):
        words = clean(text).split()
        for row in range(rows):
            if not words:
                break
            end = 1
            while end < len(words) and self.measure(" ".join(words[:end+1]), size) <= width:
                end += 1
            if row == rows-1:
                end = len(words)
            self.label(x, y+row*(size+5), " ".join(words[:end]), size, ink, width=width, scroll=row == rows-1)
            words = words[end:]


def object_rows(values):
    return [row for row in values if isinstance(row, dict)] if isinstance(values, (list, tuple)) else []


class PortMap:
    """Front-panel pages retain physical columns and carry the owning switch for every port."""
    def __init__(self, switches, cards, columns, *, host=None, observed=()):
        self.switches = object_rows(switches)
        self.online = [i for i, sw in enumerate(self.switches) if sw.get("answering") is not False]
        self.host = host
        self.pages = []
        self.by_serial = {}
        self.by_label = {}
        self.by_id = {}
        self.port_rows = {}
        self.show_rate_key = False
        self.modules = {m["serial"]:m for m in cards if m.get("serial")}
        columns = max(1, columns)
        for index in self.online:
            switch = self.switches[index]
            industrial = industrial_columns(switch)
            groups, used = [], 0
            blocks = object_rows(switch.get("blocks"))
            for i, block in enumerate(blocks):
                rows = block["rows"] if industrial else (2 if block.get("rows") in (2,"2") else 1)
                ports = object_rows(block.get("ports"))
                # Keep the paired STACK column with the SFP+ bank across desk page breaks.
                paired = (switch.get("model") == "S5735-S48P4XE-V2" and block.get("label") == "SFP+" and
                          i+1 < len(blocks) and blocks[i+1].get("label") == "STACK" and columns >= 3)
                for offset in range(0, len(ports), columns*rows):
                    chunk = ports[offset:offset+columns*rows]
                    needed = math.ceil(len(chunk)/rows)
                    if groups and used+needed+int(paired) > columns and not industrial:
                        self.pages.append((index, groups))
                        groups, used = [], 0
                    groups.append(dict(label=clean(block.get("label")) or "Ports", rows=rows, ports=chunk))
                    used += needed
                    for port in chunk:
                        name = port.get("name") or ""
                        location = (index, name, len(self.pages))
                        self.port_rows[index, name] = port
                        if port.get("port_id"):
                            self.by_id[port["port_id"]] = location
                        label = (clean(switch.get("name"))+" "+name).strip()
                        # When two switches report the same name, only the serial
                        # can disambiguate identical interface names.
                        self.by_label[label] = None if label in self.by_label else location
                        for serial in port.get("serials") or []:
                            self.by_serial[serial] = location
            self.pages.append((index, groups))
        self.observed = {}
        for item in observed:
            location = self.location(item)
            if location:
                socket = location[:2]
                self.observed[socket] = None if socket in self.observed else item

    def location(self, card):
        if not card:
            return None
        if card.get("port_id"):
            return self.by_id.get(card["port_id"])
        return self.by_serial.get(card.get("serial")) or self.by_label.get(card.get("port"))

    def owner(self, card):
        location = self.location(card)
        return location[:2] if location else None

    def card_port(self, card):
        owner = self.owner(card)
        if owner is None:
            return clean(card.get("port") or "Port unknown")
        index, name = owner
        return ("#%d · " % (index+1) if len(self.switches)>1 else "") + clean(self.switches[index].get("name"))+" "+clean(name)

    def draw_location(self, p, card, x, y, width, size=15, ink="muted"):
        text = self.card_port(card)
        owner = self.owner(card)
        if not owner or p.measure(text,size,"mono") <= width:
            p.label(x,y,text,size,ink,"mono",width,scroll=True)
            return
        index, port = owner
        # Keep an unambiguous switch and port visible even when the hostname is
        # much longer than the card. Only the switch name moves.
        anchor = "#%d · %s" % (index+1,port)
        pinned = min(width,p.measure(anchor,size,"mono")+2)
        p.label(x,y,anchor,size,ink,"mono",pinned)
        p.label(x+pinned+9,y,self.switches[index].get("name"),size,ink,"mono",width-pinned-9,hostname=True)

    def page(self, card, card_count, tick, offset, whole=()):
        if not self.pages:
            return None
        # First accompany every selected device; then tour the entire bench,
        # including uncabled banks and switches without a saved front panel.
        stops = range(len(self.pages))
        if whole:
            stops = [i for i,(sw,_) in enumerate(self.pages)
                     if sw not in whole or i == 0 or self.pages[i-1][0] != sw]
        phase = tick % (card_count+len(stops))
        location = self.location(card)
        if phase < card_count:
            stop = bisect_right(stops, location[2])-1 if location else tick
        else:
            stop = phase-card_count
        page = stops[(stop+offset) % len(stops)]
        # A fallback console on the current switch can still show the selected card's bank.
        if location and location[0] in whole and self.pages[page][0] == location[0]:
            return location[2]
        return page


# Validate the column order supplied by SwitchFrontPanel. Never reorder the port data here.
HUAWEI_RACKS = {
    "S5731-S48P4X": {"RJ45": (2, 1), "SFP+": (2, 1), "MGMT": "MEth0/0/1"},
    "S5735-S48P4XE-V2": {"RJ45": (1, 2), "SFP+": (1, 2), "STACK": (5, 6)},
}


def supports_full_map(switch):
    """SwitchFrontPanel verified the hardware. Check geometry before laying out every reported connector."""
    if switch.get("answering") is False or switch.get("verified_layout") is not True:
        return False
    if industrial_columns(switch):
        return True
    name = clean(switch.get("model"))
    model = re.fullmatch(r"C9200L-(24|48)[PT]-4([GX])(?:-[AE])?", name)
    rack = HUAWEI_RACKS.get(name)
    if not (model or rack):
        return False
    banks = 4 if rack else int(model[1])//12
    blocks = switch.get("blocks")
    if rack and "STACK" in rack and isinstance(blocks, list) and len(blocks) == 6:
        stack = details.record(blocks[-1])
        ports = stack.get("ports")
        if (stack.get("rows") != 2 or stack.get("label") != "STACK" or
                not isinstance(ports, list) or len(ports) != 2):
            return False
        for port, number in zip(ports, rack["STACK"]):
            if details.record(port).get("name") != f"10GE1/0/{number}" or str(port.get("number")) != str(number):
                return False
        blocks = blocks[:-1]
    if rack and "MGMT" in rack and isinstance(blocks, list) and len(blocks) == 6:
        management = details.record(blocks[-1])
        ports = management.get("ports")
        expected = rack["MGMT"]
        if (management.get("rows") != 1 or management.get("label") != "MGMT" or
                not isinstance(ports, list) or len(ports) != 1 or
                details.record(ports[0]).get("name") != expected or ports[0].get("number") != "M"):
            return False
        blocks = blocks[:-1]
    if not isinstance(blocks, list) or len(blocks) != banks+1:
        return False
    fiber = "SFP+" if rack or model[2] == "X" else "SFP"
    names = set()
    for i, block in enumerate(blocks):
        copper = i < banks
        if not isinstance(block, dict) or block.get("label") != ("RJ45" if copper else fiber) or block.get("rows") != (2 if copper or rack else 1):
            return False
        ports = block.get("ports")
        if not isinstance(ports, list) or len(ports) != (12 if copper else 4):
            return False
        offset = i*12 if copper else 0
        for j, port in enumerate(ports):
            if not isinstance(port, dict):
                return False
            number = offset + j + 1
            if rack:
                column, row = divmod(j, 2)
                number = offset + column*2 + rack[block["label"]][row]
            name = port.get("name")
            if not isinstance(name, str) or not name or name in names or str(port.get("number")) != str(number):
                return False
            names.add(name)
    return True


def tour_stops(switches, size, *, full_maps=True):
    scale = min(size[0]/1536, size[1]/900)
    left = (size[0]/scale-100)*.616
    stand = PortMap(switches, [], max(1, int((left-30)/86)))
    if not full_maps:
        return len(stand.pages)
    whole = {i for i, sw in enumerate(stand.switches) if supports_full_map(sw)}
    return sum(i not in whole or j == 0 or stand.pages[j-1][0] != i for j, (i, _) in enumerate(stand.pages))


def tone(m):
    if (m.get("slow") or m.get("slow_write")) and m.get("state") == "run":
        return "warn"
    return STATE.get(details.display_state(m), "muted")


def phase(board, m):
    raw = board.phase(m)
    return {"WRITE":"Writing", "VERIFY":"Verifying", "FIRSTBOOT":"First boot", "NO REPORT":"No report",
            "OUR SENSOR":"Our sensor"}.get(raw, raw.capitalize())


def phase_icon(m):
    if m.get("slow_write"):
        return "warn"
    return {"run":"shield" if m.get("phase") == "verify" else "run", "ok":"done", "recognized":"shield",
            "fail":"warn", "stale":"warn", "port":"rj", "unrecognized":"warn",
            "quiet":"time", "unknown":"chip"}.get(m.get("state"))


def device_icon(m):
    return {"recognized":"shield", "unrecognized":"warn"}.get((m or {}).get("state"), "chip")


def identity(board, m):
    parts = [board.identity(m)]
    if m.get("hostname") and m.get("serial"):
        parts.append("S/N "+clean(m["serial"]))
    return " · ".join(v for v in parts if v)


def result(board, m):
    if m.get("state") in ("unrecognized", "quiet"):
        return m.get("detail") or m.get("mac") or ""
    if m.get("state") in ("fail","stale","recognized"):
        return details.failure_summary(m) or m.get("detail") or phase(board, m)
    return board.progress_text(m) or ((m.get("detail") or "Cycle "+board.duration(m.get("cycle"))) + board.slow_suffix(m))


def snapshot_note(board, m, now):
    diag = m.get("diagnostics") or {}
    if not diag:
        return "No diagnostic snapshot yet"
    return "Saved snapshot · %s · %s" % (clean(diag.get("source") or "Unknown source"), board.age(diag.get("received_at"), now))


def header(p, board, data, stale):
    p.usb_waiting = details.usb_waiting(data, p.now)
    margin, right = 42, p.w-42
    p.rect(0, 0, p.w, 65)
    p.line(0, 65, p.w, 65)
    p.mark(margin, 13, 39)
    p.label(97, 33, "cmprovision", 26, weight="bold")
    p.line(247, 21, 247, 45)
    p.label(266, 33, data.get("host"), 18, "muted", "mono", width=p.w*.36, hostname=True)
    clock = clean(data.get("clock"))
    if len(clock) >= 11 and clock[4:5] == "-":
        clock = clock[11:]
    width = p.measure(clock, 16, "mono")
    p.label(right, 33, clock, 16, "fg", "mono", align="right")
    bar = right-width-18
    p.line(bar, 21, bar, 45)
    dot = bar-19
    p.rect(dot-4, 29, 8, 8, "bad" if stale else "good", radius=4)
    p.line(dot-19, 21, dot-19, 45)
    p.symbol("monitor", dot-111, 23, 20)
    p.label(dot-85, 33, "HDMI", 17, "muted")

    counts = data.get("counts") or {}
    counters = (("Local", len(data.get("modules") or []), "fg"), ("Ours",len(data.get("recognized") or []),"accent"),
                ("Done",counts.get("done",0),"good"), ("Running",counts.get("running",0),"run"),
                ("Failed",counts.get("failed",0),"bad"), ("Silent",counts.get("stale",0),"warn"))
    if count := len(unrecognized(data)):
        counters += (("UNR", count, "warn"),)
    counter_start = right-len(counters)*84
    p.label(margin, 105, "Provisioning stand", 38, weight="bold")
    if caption := details.usb_prep_label(data, p.now, wide=True):
        x = margin + p.measure("Provisioning stand", 38, "bold") + 18
        # The bundled Nunito subset has no arrow glyph. Measure with the same face we draw.
        if x + p.measure(caption, 17, "mono") + 36 > counter_start:
            caption = details.usb_prep_label(data, p.now)
        if x + p.measure(caption, 17, "mono") + 36 > counter_start:
            caption = details.usb_prep_label(data, p.now, compact=True)
        w = p.measure(caption, 17, "mono") + 24
        p.rect(x, 91, w, 28, "amber", radius=7)
        p.label(x + 12, 105, caption, 17, "warn", "mono")
    p.label(margin, 146, "Project", 17, "muted")
    project = clean(data.get("project") or "None active")
    project_width = min(p.w*.28, max(90,p.measure(project,17,"bold")))
    p.label(margin+59, 146, project, 17, weight="bold", width=project_width, scroll=True)
    rescue = board.rescue_banner(data)
    if rescue:
        x = margin+59+project_width+15
        p.line(x, 138, x, 154)
        p.symbol("wifi", x+12, 137, 18)
        state,_,more = rescue.removeprefix("AP ").partition(" / ")
        p.label(x+36,146,"Rescue AP · "+state.lower()+(" · "+more if more else ""),16,"muted",
                width=counter_start-x-53,scroll=True)
    for i, (name,value,color) in enumerate(counters):
        x = counter_start+84*i
        if i:
            p.line(x, 91, x, 146)
        p.label(x+14, 107, str(value), 31, color if value else "muted", "bold")
        p.label(x+14, 136, name, 16, "muted", "bold")

    connections(p,board,data)


def connections(p,board,data):
    margin, right = 42, p.w-42
    p.rect(margin, 171, right-margin, 49, "surface", "line", 10)
    segments, connected = board.network_segments(data)
    if not segments:
        segments = ["UPLINK / No network data"]
    # Extra interfaces stay accessible by scrolling the last segment while the
    # management and stand links keep their places.
    segments = segments[:2]+["   |   ".join(segments[2:])] if len(segments)>3 else segments
    entries = []
    for segment in segments:
        role, _, info = segment.partition(" ")
        fields = []
        if " | " not in info and " / " in info and not info.startswith("/ "):
            device, _, rest = info.partition(" / ")
            medium, _, address = rest.rpartition(" / ")
            fields.append((device,15,"fg","mono"))
            if medium.startswith("Wi-Fi"):
                wifi, _, signal = medium.rpartition(" / ")
                # The SSID can itself contain the delimiter.
                fields.append((wifi or medium,17,"fg","regular"))
                if wifi:
                    fields.append((signal,16,signal_quality(role,signal),"bold"))
            elif medium:
                fields.append((medium.replace("UP ", "Up · "),17,"fg","regular"))
            fields.append((address,15,"muted","mono"))
        else:
            fields.append((info.removeprefix("/ "),16,"fg","regular"))
        width = p.measure(role,13,"bold")+59+sum(p.measure(v,s,f)+10 for v,s,_,f in fields)
        entries.append((role,info,fields,width))
    room = right-margin-2
    shrink = min(1, room/sum(entry[-1] for entry in entries))
    x = margin+1
    for i, (role,info,fields,span) in enumerate(entries):
        w = span*shrink
        symbol = "wifi" if "Wi-Fi" in info else "rj"
        p.symbol(symbol, x+16, 185, 20, ("good" if connected else "warn") if i == 0 else "muted")
        p.label(x+45, 196, role, 13, "muted", "bold")
        detail_x = x+53+p.measure(role,13,"bold")
        if shrink == 1:
            for text, size, ink, weight in fields:
                p.label(detail_x,196,text,size,ink,weight)
                detail_x += p.measure(text,size,weight)+10
        else:
            p.label(detail_x,196,info.removeprefix("/ "),16,width=x+w-detail_x-12,scroll=True)
        x += w
        if i < len(entries)-1:
            p.line(x, 185, x, 207)


def signal_quality(role, signal):
    """Color measured management RSSI with the thresholds shared by WifiLink and HyperPixel."""
    if role != "UPLINK" or not signal.endswith(" dBm"):
        return "muted"
    strength = float(signal[:-4])   # link_summary formats this only from a valid numeric measurement
    if strength >= -67:
        return "good"
    return "warn" if strength >= -75 else "bad"


def switch_serial(p, switch, x, y, width):
    value = clean(switch.get("serial")).strip() or "unavailable"
    caption = "S/N " + value
    length = p.measure(caption, 15, "mono") + 1
    if length <= width:
        p.label(x, y, caption, 15, "muted", "mono")
        return length
    prefix = p.measure("S/N ", 15, "mono")
    p.label(x, y, "S/N", 15, "muted", "mono")
    p.label(x+prefix, y, value, 15, "muted", "mono", width-prefix, scroll=True, indicate_start=True)
    return width


def roster(p, stand, active, y, tick):
    offline = [sw for sw in stand.switches if sw.get("answering") is False]
    online = stand.online
    # Keep space for the working front panel. Larger outage lists rotate in groups.
    limit = 2 if online else 8
    if offline:
        start = (tick % math.ceil(len(offline)/limit))*limit
        for sw in offline[start:start+limit]:
            p.rect(42,y,p.w-84,27,"surface","line",5)
            p.label(55,y+14,"Offline",15,"bad","bold")
            p.label(141,y+14,sw.get("name") or sw.get("host") or "Unnamed switch",16,"fg","mono",p.w*.29,hostname=True)
            p.label(p.w*.41,y+14,sw.get("model") or sw.get("host") or "",15,"muted","bold",p.w*.27,scroll=True)
            switch_serial(p,sw,p.w*.70,y+14,p.w*.26)
            y += 32
    if len(online) < 2:
        return y
    start_x, gap = 157, 9
    capacity = min(len(online), max(2, int((p.w-start_x-42+gap)/270)))
    start = online.index(active)//capacity*capacity
    end = min(len(online), start+capacity)
    p.label(42, y+15, "Switches", 19, weight="bold")
    summary = "%d online" % len(online) if capacity == len(online) else "%d–%d of %d" % (start+1, end, len(online))
    p.label(42, y+36, summary, 14, "muted")
    width = (p.w-start_x-42-(capacity-1)*gap)/capacity
    for col, i in enumerate(online[start:end]):
        switch = stand.switches[i]
        x = start_x+col*(width+gap)
        ink = "accent" if i == active else "muted"
        p.rect(x, y, width, 48, "tint" if i == active else "surface", ink if i == active else "line", 9, 2)
        number = "#%d" % (i+1)
        p.label(x+13, y+14, number, 16, ink, "mono")
        nx = x+23+p.measure(number,16,"mono")
        p.label(nx, y+14, switch.get("name") or "Unnamed switch", 16, weight="mono",
                width=x+width-92-nx, hostname=True)
        p.rect(x+width-78, y+11, 6, 6, "good", radius=3)
        p.label(x+width-65, y+14, "Online", 15, "good", "bold")
        switch_serial(p, switch, x+13, y+35, width-26)
    return y+62


def switch_details(p, switch, x, y, width):
    identity = details.switch_identity(switch)
    for i, (label, value) in enumerate(identity):
        caption = value if label == "Model" else f"{label} {value}"
        weight = "bold" if label == "Model" else "mono"
        remaining = len(identity)-i
        space = min(p.measure(caption, 15, weight)+1, (width-16*(remaining-1))/remaining)
        p.label(x, y, caption, 15, "muted", weight, space, scroll=True)
        x += space+16
        width -= space+16


def switch_name(p, switch, index, x, y, width, size=21):
    details.draw_indicator(p.draw, p.px(x+5), p.px(y), max(2, p.px(5)), details.switch_poll(switch), p.c)
    p.label(x+20, y, switch.get("name") or f"Switch {index+1}", size, weight="mono", width=width-20, hostname=True)


def switch_panel(p, board, stand, page_idx, card, x, y, w, h, map_fallback=False):
    p.rect(x, y, w, h, "surface", "line", 14)
    p.icon_box("switch", x+20, y+16)
    if page_idx is None:
        p.label(x+70, y+36, "Switch ports", 23, weight="bold")
        if map_fallback:
            p.label(x+w-20, y+36, "Full map unavailable", 15, "muted", align="right")
        p.label(x+w/2, y+h/2, "No managed switch configured", 21, "muted", "bold", align="center")
        p.label(x+w/2, y+h/2+32, "Cards use recent module reports.", 17, "muted", align="center")
        return
    index, groups = stand.pages[page_idx]
    switch = stand.switches[index]
    sibling_pages = [n for n,(i,_) in enumerate(stand.pages) if i == index]
    badges = []
    if map_fallback:
        badges.append("Full map unavailable")
    if len(stand.online)>1:
        badges.append("Online %d / %d" % (stand.online.index(index)+1, len(stand.online)))
    if len(sibling_pages)>1:
        badges.append("Bank %d / %d" % (sibling_pages.index(page_idx)+1, len(sibling_pages)))
    chip_x = x+w-20
    if badges:
        page_name = " · ".join(badges)
        chip_x = x+w-38-p.measure(page_name,14,"bold")
        p.chip(chip_x, y+27, page_name, size=14, outlined=True)
    switch_name(p, switch, index, x+71, y+27, chip_x-x-84)
    switch_details(p, switch, x+71, y+51, w-91)
    top = y+65
    facts = dict(details.switch_rows(switch))
    for keys in (("Software", "Patch"), ("CPU", "RAM", "Temp", "PoE")):
        line = " · ".join(f"{label} {facts[label]}" for label in keys if label in facts)
        if line:
            p.label(x+21, top+9, line, 15, "fg", width=w-42, scroll=True)
            top += 20
    p.line(x+20, top+2, x+w-20, top+2)
    top += 6
    legend_y = y+h-40
    if industrial_columns(switch):
        industrial_panel(p, board, stand, index, groups, card, x+20, top, w-40, legend_y-top-7)
    elif groups:
        columns = [math.ceil(len(b["ports"])/b["rows"]) for b in groups]
        inner = w-42
        gaps = (len(groups)-1)*16+(sum(columns)-len(groups))*6
        tile_w = min(186, (inner-gaps)/sum(columns))
        rows = max(b["rows"] for b in groups)
        available = legend_y-8-top
        tile_h = min(102, (available-24-(rows-1)*6)/rows)
        top += (available-(24+rows*tile_h+(rows-1)*6))/2
        gx = x+21
        owner = stand.owner(card)
        for group, count in zip(groups,columns):
            group_w = count*tile_w+(count-1)*6
            p.label(gx, top+9, group["label"], 16, "muted", "bold", width=group_w)
            for j, port in enumerate(group["ports"]):
                tx = gx+(j//group["rows"])*(tile_w+6)
                ty = top+24+(rows-group["rows"]+j%group["rows"])*(tile_h+6)
                selected = owner == (index,port.get("name"))
                port_tile(p, board, stand, index, port, group["label"], tx, ty, tile_w, tile_h, selected,
                          show_poe=group["label"] not in ("SFP+", "STACK", "MGMT") or clean(switch.get("model")) not in HUAWEI_RACKS)
            gx += group_w+16
    else:
        p.label(x+w/2, y+h/2, "No port data available", 20, "muted", align="center")
    p.line(x, legend_y, x+w, legend_y)
    lx = x+21
    for mark, label in (("rj", "Ethernet link"), ("bolt", "PoE"), (None, "? No reading"),
                        (None, "— No device seen"), ("local", "This station"), ("peer", "Other station")):
        if mark in ("local", "peer"):
            p.mark(lx, legend_y+11, 18, peer=mark=="peer")
        elif mark:
            p.symbol(mark, lx, legend_y+11, 18, "warn" if mark == "bolt" else "muted")
        if mark:
            lx += 24
        p.label(lx, legend_y+21, label, 15, "muted")
        lx += p.measure(label, 15)+20
    if stand.show_rate_key:
        rate_key(p, x+w-21, legend_y+21)


def rate_key(p, right, y):
    label = "M = MiB/s"
    x = right-p.measure(label, 15)
    p.symbol("run", x-44, y-9, 18, "run")
    p.symbol("shield", x-22, y-9, 18, "verify")
    p.label(right, y, label, 15, "muted", align="right")


def port_label_size(p, value, width):
    return next((size for size in (16, 15) if p.measure(value, size, "bold") <= width), 14)


def endpoint_label(p, x, y, endpoint, width, ink):
    # When the first name scrolls, keep the other-device count in view.
    size = port_label_size(p, endpoint, width)
    name, separator, count = endpoint.rpartition(" +")
    if separator and count.isdecimal() and p.measure(endpoint, size, "bold") > width:
        tail = "+" + count
        tail_w = min(width/2, p.measure(tail, size, "bold")+1)
        p.label(x+width, y, tail, size, ink, "bold", tail_w, align="right")
        width -= tail_w+4
        endpoint = name
    p.label(x, y, endpoint, size, ink, "bold", width, hostname=True)


def industrial_panel(p, board, stand, index, groups, card, x, y, w, h):
    gap = 7
    # With the DIN switch on its side, panel_y runs left to right. A socket
    # takes two half-pitches and the last one starts at half-pitch 15.
    half_pitch = min((186+gap)/2, (w+gap)/17)
    tile_w = 2*half_pitch-gap
    tile_h = min(104, tile_w*.85, (h-gap)/2)
    grid_w = 15*half_pitch+tile_w
    left = x+(w-grid_w)/2
    top = y+(h-2*tile_h-gap)/2
    owner = stand.owner(card)
    copper, fiber = groups
    for i, (label, state) in enumerate(details.switch_supplies(stand.switches[index])):
        led_x, led_y = left+7, top+tile_h/2-11+i*22
        details.draw_indicator(p.draw, p.px(led_x), p.px(led_y), max(2, p.px(5)), state, p.c)
        p.label(led_x+12, led_y, label, 14, "muted", "bold")
    for group in (fiber, copper):
        for port in group["ports"]:
            tx = left+details.landscape_pitch(port)*half_pitch
            port_tile(p, board, stand, index, port, group["label"], tx, top, tile_w, tile_h,
                      owner == (index,port.get("name")), compact=tile_h < 90, industrial=True,
                      show_poe=group["label"] == "RJ45")
        top += tile_h+gap


def port_tile(p, board, stand, index, port, group, x, y, w, h, selected, *, compact=False, industrial=False, show_poe=True):
    members = [stand.modules[s] for s in port.get("serials") or [] if s in stand.modules]
    mark, old_ink = board.port_mark(port, [m for m in members if m.get("state") in ("fail","stale","run","unknown","ok")])
    tag = port.get("state")
    local = tag == "uplink" and port.get("server")
    peer = tag == "uplink" and bool(port.get("station")) and not local
    link, link_ink = link_reading(port)
    power, power_ink = power_reading(port)
    powered = show_poe and power_ink == "good"
    ink = {"accent":"accent","good":"good","run":"run","verify":"verify","fail":"bad","warn":"warn"}.get(old_ink, "muted")
    if local:
        ink, mark = "local", "Local"
    elif peer:
        ink, mark = "muted", "Peer"
    else:
        mark = {"UP":"Uplink","DONE":"Done","WAIT":"Silent","FAIL":"Failed","BOOT":"Boot","LNK":"Quiet","OURS":"Ours",
                "UNR":"UNR","?":"Module" if tag == "module" else "?"}.get(mark, mark)
    edge = ink if mark else ("good" if link_ink == "good" else "warn" if powered else "line")
    verified = stand.switches[index].get("verified_layout") is True or industrial
    connector = details.port_connector(port, group if verified else None)
    optical = connector in ("SFP", "SFP+")
    if optical and not show_poe and h > 92:
        y += (h-92)/2
        h = 92
    idle = port.get("idle") is True
    fill = "bg" if idle else TINT[ink] if mark else "surface"
    p.rect(x, y, w, h, fill, edge, 2 if optical else 8, 2 if selected else 1)
    if optical:
        bar_width = min(32, round(w * .65))
        p.rect(x + (w - bar_width) / 2, y+h-6, bar_width-1, 2, "muted")
    if selected:
        p.rect(x+2,y+2,w-4,h-4,None,edge,6)
    number = details.faceplate_port_label(port, stand.switches[index].get("model"))
    observed = stand.observed.get((index, port.get("name")))
    endpoint = port_endpoint(port, stand.host, modules=members, observed=observed)
    padding = 6 if w < 110 else 8
    ix, inner = x+padding, w-2*padding
    short_industrial = compact and industrial
    number_y = y+(12 if short_industrial else 15)
    badge_size = 16 if short_industrial else 20
    bottom = y+h-(10 if compact else 13) - (2 if optical else 0)
    reading_step = 16 if compact else 21
    number_size, mark_size = 17, 14
    if short_industrial and show_poe and not (local or peer):
        if p.measure(number, 17, "mono")+p.measure(mark, 14, "bold")+4 > inner:
            number_size, mark_size = 14, 12
    mark_w = badge_size if local or peer else min(inner*.57, p.measure(mark, mark_size, "bold")+1)
    if industrial and not (local or peer):
        available = max(0, inner-p.measure(number, number_size, "mono")-4)
        if not show_poe and mark_w > available:
            # A narrow SFP+ tile has a spare line between its endpoint and link.
            p.label(ix, bottom-reading_step, mark, 14, ink, "bold", inner)
            mark_w = 0
        else:
            mark_w = min(mark_w, available)
    p.label(ix, number_y, number, number_size, "muted" if idle else "fg", "mono", width=inner-mark_w-3, scroll=True)
    if local or peer:
        p.mark(x+w-8-badge_size, number_y-badge_size/2, badge_size, peer=peer)
    elif mark and mark_w:
        p.label(x+w-8, number_y, mark, mark_size, ink, "bold", mark_w, align="right")

    ey = y+28 if compact else y+h*.39
    if endpoint:
        endpoint_label(p, ix, ey, clean(endpoint), inner, "local" if local else "fg")
    else:
        occupied = tag not in (None, "free") or link_ink == "good" or powered
        p.label(ix, ey, "No ID" if occupied else "—", 16, "muted", "bold", inner)
    rate = details.transfer_rate(members[0], port=port) if members else ""
    spacing, icon_size = (18 if w < 110 else 22), 16
    if rate and w < 100:
        # Keep a 100M link and a slow write side by side on the 48-port map.
        ix, inner, spacing, icon_size = x+4, w-8, 14, 12
    # The shallow rack uplink strip needs one line. Taller tiles have room to
    # keep link and power on separate lines, including two-digit watt readings.
    inline_readings = compact and h < 64 and show_poe
    span = inner/2 if inline_readings else inner
    link_y = bottom
    if show_poe and not inline_readings:
        link_y -= reading_step
    link_symbol = {"RJ45": "rj", "SFP": "sfp", "SFP+": "sfp+"}.get(connector, "link")
    readings = [(ix, link_y, link_symbol, link, link_ink)]
    if show_poe:
        readings.append((ix+span if inline_readings else ix, bottom, "bolt",
                         power, "warn" if powered else power_ink))
    for cx, cy, symbol, value, color in readings:
        p.symbol(symbol, cx, cy-icon_size/2, icon_size, color)
        size = port_label_size(p, value, span-spacing)
        if rate and symbol == link_symbol:
            # Fit the pair together, keeping the complete link and PoE readings.
            for candidate in (16, 14, 12):
                if p.measure(link, candidate, "bold")+4+p.measure(rate, candidate, "bold") <= span-spacing:
                    size = candidate
                    p.label(cx+span, cy, rate, size, ink, "bold", align="right")
                    stand.show_rate_key = True
                    break
        p.label(cx+spacing, cy, value, size, color, "bold", span-spacing)


def card_title(p, board, m, x, y, w, size=24):
    status = phase(board, m)
    symbol = phase_icon(m)
    chip_w = p.measure(status,15,"bold")+18+(21 if symbol else 0)
    p.chip(x+w-chip_w, y, status, tone(m), 15, symbol)
    p.label(x, y, m.get("name") or m.get("mac") or m.get("serial") or "Unknown device", size, "fg", "mono",
            width=w-chip_w-14, hostname=True)


def metric(board, m):
    if m.get("state") == "unrecognized":
        return m.get("mac") or "No MAC reported", "MAC address"
    if m.get("state") == "recognized":
        mark = m.get("flashed_by") or {}
        return clean(mark.get("station") or "Our sensor"), "Provisioning station"
    if m.get("state") in ("fail","stale"):
        return phase(board,m), details.failure_summary(m)
    progress = board.progress_text(m)
    if progress:
        percent, _, timing = progress.partition(" / ")
        return percent, timing.replace(" / "," · ")
    if m.get("cycle") is not None:
        return board.duration(m["cycle"]), "Cycle time"
    return phase(board,m), m.get("detail") or ""


def device_card(p, board, m, stand, index, total, x, y, w, h):
    p.rect(x,y,w,h,"surface","line",14)
    p.icon_box(device_icon(m),x+20,y+13)
    p.label(x+71,y+33,"Device card",24,weight="bold")
    position = "USB" if not m and p.usb_waiting else "%d / %d" % (index+1 if m else 0, total)
    p.label(x+w-20,y+33,position,15,"muted",align="right")
    p.line(x,y+65,x+w,y+65)
    if not m:
        usb_or_empty(p, x+w/2, y+h/2+7, w, "Waiting for a connected module")
        return
    ix, inner = x+20, w-40
    card_title(p,board,m,ix,y+91,inner)
    stand.draw_location(p,m,ix,y+118,inner,ink="fg")
    port = stand.port_rows.get(stand.owner(m), {})
    readings = "Link "+link_reading(port)[0]+"   ·   PoE "+power_reading(port)[0] if port else ""
    p.label(ix,y+141,readings or identity(board,m),15,"muted","mono",inner,scroll=True)
    if m.get("state") == "unrecognized":
        p.line(ix, y+165, ix+inner, y+165)
        p.label(ix, y+192, "MAC address", 15, "muted", "bold")
        p.label(ix, y+220, m.get("mac") or "Not reported", 20, "fg", "mono", inner)
        if m.get("detail") != m.get("mac"):
            p.label(ix, y+254, m.get("detail"), 16, width=inner, scroll=True)
        return
    big,secondary = metric(board,m)
    by = y+171
    big_width = min(inner*.57,p.measure(big,30,"bold"))
    p.label(ix,by,big,30,tone(m),"bold",big_width+2,scroll=True)
    p.label(ix+inner,by+3,secondary,15,tone(m),"bold",inner-big_width-15,align="right",scroll=True)
    if m.get("percent") is not None and m.get("state") == "run":
        p.bar(ix,by+22,inner,m["percent"],tone(m))
    fy = y+h-59
    detail = details.failure_summary(m) or m.get("detail") or result(board,m)
    if detail == secondary:
        detail = m.get("reason") or m.get("advice") or m.get("project") or ""
    p.label(ix,(by+28+fy)/2+1,detail,17,width=inner,scroll=True)
    p.line(ix,fy,ix+inner,fy)
    hardware = board.hardware_lines(m)
    if hardware:
        ink = details.emmc_badge(m, orange="local")
        if ink:
            offset = p.chip(ix,fy+18,"eMMC",ink,14) + 8
        else:
            p.symbol("chip",ix,fy+9,17)
            offset = 24
        p.label(ix+offset,fy+18," · ".join(hardware[:3]).replace(" / "," · "),14,
                "muted",width=inner-offset,scroll=True)
        note = hardware[-1]+" · "+identity(board,m)
    elif m.get("state") == "recognized":
        p.label(ix,fy+18,"Verified sensor",15,"accent","bold")
        note = m.get("detail")
    else:
        p.label(ix,fy+18,"Hardware not reported",15,"muted")
        note = snapshot_note(board,m,p.now)
    p.label(ix,fy+40,note,14,"muted",width=inner,scroll=True)


def usb_or_empty(p, x, y, width, empty):
    if p.usb_waiting:
        first = p.usb_waiting[0]
        p.label(x, y-18, first["identity"], 18, "fg", "mono", width-28, align="center")
        p.label(x, y+18, first["detail"], 20, "warn", width=width-28, align="center")
    else:
        p.label(x, y, empty, 20, "muted", align="center")


def device_table(p, board, stand, cards, unknown, selected, tick, x, y, w, h):
    p.rect(x,y,w,h,"surface","line",14)
    rows = cards + [row for row in details.entries(unknown) if row.get("state") == "quiet"]
    total = len(rows) + len(p.usb_waiting)
    p.label(x+20,y+21,"Devices on the stand",21,weight="bold")
    p.rect(x+1,y+44,w-2,27,"raised")
    a,b,c = x+20,x+w*.385,x+w*.57
    for label, pos in (("Port / device",a),("Phase",b),("Progress / result",c)):
        p.label(pos,y+58,label,14,"muted","bold")
    capacity = max(1,int((h-74)/33))
    pages = max(1,math.ceil(total/capacity))
    rotation = tick%(len(cards)+pages)
    page = selected//capacity if rotation<len(cards) else rotation-len(cards)
    page = page%pages
    devices = len(cards) + len(p.usb_waiting)
    count = "%d %s" % (devices, "device" if devices==1 else "devices")
    if len(rows) > len(cards):
        count += " · %d link only" % (len(rows)-len(cards))
    if p.usb_waiting:
        count += " · %d USB" % len(p.usb_waiting)
    if pages>1:
        count += " · Page %d / %d" % (page+1,pages)
    p.label(x+w-20,y+21,count,16,"muted",align="right")
    if not total:
        p.label(a,y+99,"No devices currently on the stand.",17,"muted")
    row_h = min(39,(h-74)/capacity)
    for row, idx in enumerate(range(page*capacity,min(total,(page+1)*capacity))):
        ry = y+71+row*row_h
        cy = ry+row_h/2
        p.line(x+1,ry,x+w-1,ry)
        if idx >= len(rows):
            usb = p.usb_waiting[idx-len(rows)]
            p.label(a,cy,usb["identity"],15,"fg","mono",width=b-a-12,scroll=True)
            p.chip(b,cy,"USB","warn",14)
            p.label(c,cy,usb["detail"],17,"warn",width=x+w-c-21,scroll=True)
            continue
        m = rows[idx]
        location, name = stand.card_port(m), clean(m.get("name") or "Unknown device")
        status, result_text, color = phase(board,m), result(board,m), tone(m)
        symbol = phase_icon(m)
        percent = m.get("percent") if m.get("state") == "run" else None
        if idx == selected and idx < len(cards):
            p.rect(x+1,ry+1,3,row_h-2,"accent")
        location_w = min(p.measure(location,14,"mono")+12,(b-a)*.56)
        stand.draw_location(p,m,a,cy,location_w-6,14)
        name_width = b-a-location_w-15
        ink = details.emmc_badge(m, orange="local")
        if ink:
            badge_w = p.measure("eMMC",14,"bold")+18
            p.chip(b-15-badge_w,cy,"eMMC",ink,14)
            name_width -= badge_w+8
        p.label(a+location_w,cy,name,17,"fg","mono",name_width,hostname=True)
        chip_width = p.chip(b,cy,status,color,14,symbol)
        value_x = max(c, b+chip_width+8)
        if percent is not None:
            p.bar(value_x,cy-2,74,percent,color)
            value_x += 84
        p.label(value_x,cy,clean(result_text).replace(" / "," · "),17,width=x+w-value_x-21,scroll=True)


def desk(p, board, data, stand, cards, selected, tick, page, map_fallback=False, show_device_card=True):
    x, y, w, bottom = 42, 237, p.w-84, p.h-80
    left = (w-16)*.616
    m = cards[selected] if cards and show_device_card else None
    if stand.switches:
        active = stand.pages[page][0] if page is not None else None
        y = roster(p,stand,active,y,tick)
        if page is None:
            height = bottom-y
            device_table(p,board,stand,cards,data.get("unknown") or [],selected,tick,
                         x,y,left if m else w,height)
            if m:
                device_card(p,board,m,stand,selected,len(cards),x+left+16,y,w-left-16,height)
            return
    available = bottom-y-15
    height = max(280,min(445,available*.65,available-175))
    switch_panel(p,board,stand,page,m,x,y,left if show_device_card else w,height,map_fallback)
    if show_device_card:
        device_card(p,board,m,stand,selected,len(cards),x+left+16,y,w-left-16,height)
    table_y = y+height+15
    device_table(p,board,stand,cards,data.get("unknown") or [],selected,tick,x,table_y,w,bottom-table_y)


def huawei_uplinks(p, board, stand, index, owner, x, y, tile_w, tile_h, tier_h, gap):
    """Keep the optical banks together. Only the S5731 has a management jack below."""
    switch = stand.switches[index]
    blocks = switch["blocks"]
    width = 0
    for bank in blocks[4:]:
        if bank["label"] == "MGMT":
            break
        if width:
            width += 2*gap
        p.label(x+width, y+3, bank["label"], 15, "muted", "bold")
        for j, port in enumerate(bank["ports"]):
            tx, ty = x+width+(j//2)*(tile_w+gap), y+17+(j%2)*(tile_h+gap)
            port_tile(p, board, stand, index, port, bank["label"], tx, ty, tile_w, tile_h,
                      owner == (index, port["name"]), show_poe=False)
        width += (len(bank["ports"])//2)*(tile_w+gap)-gap

    y += tier_h
    for i, (label, state) in enumerate(details.switch_supplies(switch)[:3]):
        led_x = x+6+i*width/3
        details.draw_indicator(p.draw, p.px(led_x), p.px(y+5), max(2, p.px(5)), state, p.c)
        p.label(led_x+10, y+5, label, 14, "muted", "bold")
    facts = dict(details.switch_rows(switch))
    line_y = y+30
    for keys in (("Software", "Patch"), ("CPU", "RAM"), ("Temp",), ("PoE",)):
        line = " · ".join((facts[k] if k in ("Software", "Patch") else f"{k} {facts[k]}") for k in keys if k in facts)
        if line:
            p.label(x, line_y, line, 15, "fg", width=width, scroll=True)
            line_y += 21
    if blocks[-1]["label"] == "MGMT":
        port = blocks[5]["ports"][0]
        top = y+tier_h-73
        p.label(x, top-12, "MGMT", 14, "muted", "bold")
        port_tile(p, board, stand, index, port, "RJ45", x, top, width, 61,
                  owner == (index, port["name"]), compact=True, show_poe=False)


def full_switch_map(p, board, data, stand, index, cards, selected, tick, show_device_card=True):
    switch = stand.switches[index]
    card = cards[selected] if cards and show_device_card else None
    owner = stand.owner(card)
    x, right, y = 42, p.w-42, 237
    if len(stand.switches)>1:
        y = roster(p, stand, index, y, tick)
    if industrial_columns(switch):
        width = right-x
        height = min(465,p.h-y-228)
        page = next(i for i, (sw, _) in enumerate(stand.pages) if sw == index)
        switch_panel(p,board,stand,page,card,x,y,width,height)
        table_y = y+height+13
        device_table(p,board,stand,cards,data.get("unknown") or [],selected,tick,x,table_y,width,p.h-80-table_y)
        return
    rack = clean(switch.get("model")) in HUAWEI_RACKS
    copper = switch["blocks"][:4] if rack else switch["blocks"][:-1]
    gx, width = x+17, right-x
    tiers = len(copper)//2
    gap, between = 5, 22
    stack = rack and switch["blocks"][-1]["label"] == "STACK"
    columns = 15 if stack else 14 if rack else 12
    spacing = (2*between+11*gap if rack else between+10*gap) + (2*gap if stack else 0)
    tile_w = (width-34-spacing)/columns
    group_w = 6*tile_w+5*gap
    group_y = y+64
    # Two 12-port physical banks per tier. Both 48-port tiers, the fiber strip
    # and the standard status/keyboard footer fit inside the 900-unit canvas.
    strip = 0 if rack else 70
    tile_h = min(92 if rack else 87, (p.h-72-group_y-strip-tiers*31)/(tiers*2))
    tier_h = 2*tile_h+31
    fiber_y = group_y+tiers*tier_h
    bottom = fiber_y+strip
    p.rect(x,y,width,bottom-y,"surface","line",14)
    p.icon_box("switch",x+17,y+12)
    switch_name(p, switch, index, x+71, y+22, width-530, 22)
    switch_details(p,switch,x+71,y+46,width-421)
    count = 12*len(copper)
    order = "1–24 above 25–48" if count == 48 else "Odd ports above even ports"
    p.label(right-18,y+22,order,17,"fg","bold",align="right")
    lx = right-308
    for icon, label, ink in (("rj","Ethernet link","good"), ("bolt","PoE","warn")):
        p.symbol(icon,lx,y+38,16,ink)
        p.label(lx+21,y+46,label,14,"muted")
        lx += 40+p.measure(label,14)
    p.label(right-18,y+46,"? No reading",14,"muted",align="right")
    for i, group in enumerate(copper):
        bx = gx+(i%2)*(group_w+between)
        by = group_y+(i//2)*tier_h
        ports = group["ports"]
        # On even-top panels the first and last tiles are inside the bank's range.
        numbers = [int(port["number"]) for port in ports]
        p.label(bx,by+3,f"RJ45  {min(numbers)}–{max(numbers)}",15,"muted","bold")
        for j, port in enumerate(ports):
            tx, ty = bx+(j//2)*(tile_w+gap), by+17+(j%2)*(tile_h+gap)
            port_tile(p,board,stand,index,port,"RJ45",tx,ty,tile_w,tile_h,owner == (index,port["name"]))

    if rack:
        huawei_uplinks(p, board, stand, index, owner, gx+2*(group_w+between), group_y, tile_w, tile_h, tier_h, gap)
    else:
        fiber = switch["blocks"][-1]
        p.line(x+1,fiber_y,right-1,fiber_y)
        p.label(gx,fiber_y+23,fiber["label"]+" uplinks",16,"fg","bold")
        p.label(gx,fiber_y+45,"Ports 1–4",14,"muted")
        sx = gx+131
        slot_w = min(183, (right-320-sx-3*7)/4)
        for port in fiber["ports"]:
            port_tile(p,board,stand,index,port,fiber["label"],sx,fiber_y+5,slot_w,59,
                      owner == (index,port["name"]),compact=True)
            sx += slot_w+7
    if stand.show_rate_key:
        rate_key(p, right-38-p.measure(order, 17, "bold"), y+22)
    if rack:
        return
    if owner and owner[0] == index:
        name = card.get("name") or card.get("mac") or card.get("serial") or "Unknown device"
        p.label(right-18,fiber_y+25,owner[1]+"  ·  "+clean(name),17,"fg","mono",right-sx-28,
                align="right",hostname=True)
        p.label(right-18,fiber_y+49,details.failure_summary(card) or phase(board,card),15,tone(card),"bold",
                right-sx-28,align="right",scroll=True)
    elif show_device_card:
        p.label(right-18,fiber_y+35,"No selected card on this switch",15,"muted",width=right-sx-28,align="right")
    if tiers == 1:
        table_y = bottom+12
        device_table(p,board,stand,cards,data.get("unknown") or [],selected,tick,x,table_y,width,p.h-80-table_y)


def flow(p, board, data, stand, cards, selected):
    x,y,w = 42,237,p.w-84
    columns = 3 if p.w/p.h >= 2.05 else 2
    capacity = columns*2
    page = selected//capacity
    p.label(x,y+17,"All device cards",25,weight="bold")
    center = p.w/2-182
    for sym,label in (("monitor","Provisioner"),("switch","Switch / PoE"),("chip","Modules")):
        p.symbol(sym,center,y+6,21)
        p.label(center+30,y+17,label,17,weight="bold")
        center += 48+p.measure(label,17,"bold")
        if sym != "chip":
            p.line(center-5,y+17,center+9,y+17,"muted")
            p.line(center+5,y+13,center+9,y+17,"muted")
            p.line(center+5,y+21,center+9,y+17,"muted")
            center += 23
    page_text = "Page %d / %d" % (page+1,max(1,math.ceil(len(cards)/capacity)))
    p.chip(x+w-p.measure(page_text,15,"bold")-18,y+17,page_text,size=15,outlined=True)
    gy = y+47
    ch = (p.h-80-gy-15)/2
    cw = (w-(columns-1)*15)/columns
    if not cards:
        p.rect(x,gy,w,p.h-80-gy,"surface","line",14)
        usb_or_empty(p, p.w/2, (gy+p.h-80)/2, w, "Waiting for connected modules")
    for i, m in enumerate(cards[page*capacity:(page+1)*capacity]):
        cx,cy = x+(i%columns)*(cw+15), gy+(i//columns)*(ch+15)
        p.rect(cx,cy,cw,ch,"surface","accent" if i+page*capacity==selected else "line",14)
        cx += 21
        inner = cw-42
        card_title(p,board,m,cx,cy+32,inner)
        stand.draw_location(p,m,cx,cy+62,inner)
        center_y = cy+(ch+2)/2
        p.rect(cx,center_y-27,55,55,"raised",radius=12)
        p.symbol(device_icon(m),cx+12,center_y-15,31,tone(m))
        big, detail = metric(board,m)
        p.label(cx+71,center_y-12,big,31,tone(m),"bold",inner-71,scroll=True)
        p.label(cx+71,center_y+18,detail,17,width=inner-71,scroll=True)
        if m.get("percent") is not None and m.get("state") == "run":
            p.bar(cx,cy+ch-62,inner,m["percent"],tone(m))
        p.line(cx,cy+ch-45,cx+inner,cy+ch-45)
        if m.get("state") == "unrecognized":
            note = m.get("detail")
            p.label(cx, cy+ch-24, note if note and note != m.get("mac") else "No provisioning run",
                    16, "muted", width=inner, scroll=True)
            continue
        p.label(cx,cy+ch-24,board.identity(m),15,"muted","mono",inner*.48,scroll=True)
        note = m.get("detail") if m.get("state") == "recognized" else "Cycle "+board.duration(m.get("cycle"))
        p.label(cx+inner,cy+ch-24,note,16,width=inner*.50,align="right",scroll=True)


def engineer(p, board, stand, m):
    x,y,w,bottom = 42,237,p.w-84,p.h-80
    if not m:
        p.rect(x,y,w,bottom-y,"surface","line",14)
        usb_or_empty(p, p.w/2, (y+bottom)/2, w, "Waiting for a connected module")
        return
    name = clean(m.get("name") or m.get("mac") or "Unknown device")
    observed = m.get("state") in ("recognized", "unrecognized", "quiet", "port")
    name_x = x
    if not observed:
        p.symbol("chip", x, y+7, 26, "fg")
        name_x += 38
    title_width = min(p.measure(name,27,"mono"), w*.40)
    p.label(name_x,y+20,name,27,"fg","mono",title_width+1,hostname=True)
    stand.draw_location(p,m,name_x+title_width+14,y+21,w-title_width-215-(name_x-x),17)
    p.chip(x+w-18-p.measure("Device diagnostics",15,"bold"),y+18,"Device diagnostics",size=15,outlined=True)
    cy = y+53
    port = stand.port_rows.get(stand.owner(m), {})
    if observed:
        p.rect(x,cy,w,bottom-cy,"surface","line",14)
        ours = m.get("state") == "recognized"
        title = phase(board, m) if m.get("state") != "port" else (m.get("phase") or "Network observation")
        station_kind = m.get("station_kind")
        if station_kind:
            p.mark(x+25,cy+18,39,peer=station_kind == "peer")
        else:
            p.icon_box("shield" if ours else "rj", x+25,cy+18)
        color = "warn" if m.get("state") == "unrecognized" else "accent" if ours or port.get("server") else "fg"
        p.label(x+78,cy+40,title,28,color,"bold")
        subtitle = m.get("detail") or ("No provisioning run" if m.get("state") == "unrecognized" else "No device identified")
        if subtitle != title:
            p.label(x+26,cy+86,subtitle,21,width=w-52,scroll=True)
        split = w*.48
        fields = details.observed_rows(m,port)
        station = details.record(port.get("station")) if port.get("state") != "free" and port.get("link_up") is not False else {}
        fields += details.rows(("Address", station.get("address")), ("Version", station.get("version")))
        owner = stand.owner(m)
        switch = stand.switches[owner[0]] if owner else {}
        physical = [("Link", link_reading(port)[0]), ("PoE", power_reading(port)[0])] + details.physical_rows(port,switch)
        columns = [(x+26,"Device",fields)] if fields else []
        columns.append((x+26+split if fields else x+26,"Port info",physical))
        offset = 42 if subtitle == title else 0
        for left, heading, values in columns:
            p.label(left,cy+142-offset,heading,21,"muted","bold")
            for i,(label,value) in enumerate(values[:7]):
                yy = cy+187-offset+i*37
                p.label(left,yy,label,16,"muted",width=142)
                p.label(left+155,yy,value,18,width=split-193,scroll=True)
        return
    split = (w-16)*.363
    step_y = bottom-162
    panel_h = step_y-15-cy
    p.rect(x,cy,split,panel_h,"surface","line",14)
    p.icon_box("chip",x+25,cy+19)
    p.label(x+76,cy+39,"Hardware",22,weight="bold")
    hardware = m.get("hardware") or {}
    if hardware:
        for i,(key,label) in enumerate((("model","Model"),("revision","Revision"),("ram","RAM"),("emmc","eMMC"),
                                        ("wifi","Wi-Fi"),("sku","SKU"))):
            row_y = cy+85+i*31
            ink = details.emmc_badge(m, orange="local") if key == "emmc" else None
            if ink:
                p.chip(x+25,row_y,label,ink,16)
            else:
                p.label(x+25,row_y,label,19,"muted")
            value = details.emmc_label(hardware) if key == "emmc" else hardware.get(key)
            value = clean(value or "Unknown").removeprefix("Raspberry Pi ")
            p.label(x+150,row_y,value,19,ink or "fg","bold",split-172,scroll=True)
    else:
        p.symbol("chip",x+split/2-41,cy+panel_h/2-38,82)
        p.label(x+split/2,cy+panel_h/2+73,"Hardware not reported",18,"muted",align="center")
    if port:
        owner = stand.owner(m)
        chassis = clean(stand.switches[owner[0]].get("serial"))
        p.line(x+25,cy+panel_h-63,x+split-24,cy+panel_h-63)
        p.label(x+25,cy+panel_h-43,"Link "+link_reading(port)[0]+"   ·   PoE "+power_reading(port)[0],
                16,"fg",width=split-50)
        if chassis:
            p.label(x+25,cy+panel_h-19,"Switch S/N "+chassis,15,"muted","mono",split-50,scroll=True)
    dx, dw = x+split+16, w-split-16
    p.rect(dx,cy,dw,panel_h,"surface","line",14)
    dx += 24
    inner = dw-48
    local_run = details.has_run(m)
    p.label(dx,cy+30,"Provisioning phase" if local_run else "Diagnostic observation",17,"muted","bold")
    status = phase(board,m)
    p.label(dx,cy+79,status,48,tone(m),"bold",inner)
    symbol = phase_icon(m)
    if symbol:
        p.symbol(symbol,dx+inner-24,cy+18,23,tone(m))
    progress = board.progress_text(m) if m.get("state") == "run" else None
    identity_y = cy+129
    if progress:
        p.label(dx,cy+121,progress.replace(" / "," · "),17,tone(m),"bold",inner,scroll=True)
        identity_y = cy+149
    p.label(dx,identity_y,identity(board,m),16,"muted","mono",inner,scroll=True)
    diag = m.get("diagnostics") or {}
    p.label(dx,identity_y+32,m.get("cause") or diag.get("title") or m.get("detail") or "No diagnostic snapshot yet.",
            19,width=inner,scroll=True)
    status_y = identity_y+50
    p.line(dx,status_y,dx+inner,status_y)
    facts = diag.get("facts") or {}
    facts_text = []
    try:
        if facts.get("temperature_mc") is not None:
            facts_text.append("%.1f °C" % (float(facts["temperature_mc"])/1000))
    except (TypeError,ValueError,OverflowError):
        pass
    if facts.get("throttled") is not None:
        facts_text.append("Power "+clean(facts["throttled"]))
    p.label(dx,status_y+21,"   ·   ".join([snapshot_note(board,m,p.now)]+facts_text),16,"muted",width=inner,scroll=True)
    run_info = details.rows(("Project",m.get("project")),("Image",m.get("image")),("OS check",m.get("os_state")))
    for i,(label,value) in enumerate(run_info):
        p.label(dx,status_y+52+i*26,label,15,"muted",width=86)
        p.label(dx+90,status_y+52+i*26,value,17,width=inner-93,scroll=True)
    p.rect(x,step_y,w,bottom-step_y,"surface","line",14)
    p.label(x+23,step_y+24,"Reported steps" if local_run else "Diagnostic report",21,weight="bold")
    phases = (("preinstall","Preinstall"),("write","Write"),("verify","Verify"),
              ("postinstall","Postinstall"),("firstboot","First boot"))
    reported = [step for step in m.get("steps") or [] if step in dict(phases)]
    sx = x+24
    if not local_run:
        p.label(x+23,step_y+62,diag.get("title") or "No provisioning run",20,width=w-46,scroll=True)
    for key,label in phases if local_run else ():
        last = reported and key == reported[-1]
        color = tone(m) if last and m.get("state") in ("fail","stale","run") else ("good" if key in reported else "muted")
        p.rect(sx,step_y+51,21,21,None,color,11)
        if key in reported:
            mark = (phase_icon(m) or "done") if last else "done"
            p.symbol(mark,sx+4,step_y+55,13,color)
        p.label(sx+28,step_y+62,label,18,color,"bold")
        sx += p.measure(label,18,"bold")+42
        if key != "firstboot":
            p.line(sx,step_y+62,sx+36,step_y+62)
            sx += 52
    p.line(x+23,step_y+88,x+w-23,step_y+88)
    issues = diag.get("issues") or []
    issue = issues[0] if issues else {}
    evidence = (m.get("reason") or issue.get("evidence") or details.failure_summary(m) or m.get("detail")
                or "No recognized warning in the saved snapshot.")
    for i,(label,value,color) in enumerate((("EVIDENCE",evidence,"muted"),board.diagnostic_result(m))):
        gx = x+23+i*(w-34)/2
        p.label(gx,step_y+107,label,14,color,"bold")
        p.paragraph(gx,step_y+132,value,(w-78)/2,2,16)


def footer(p, board, data, stand, cards, selected, tick, actual, paused, stale, switch_only=False,
           show_device_card=True):
    y, right = p.h-65, p.w-42
    p.rect(0,y,p.w,65)
    p.line(0,y,p.w,y)
    generated = data.get("generated_at") or 0
    problems = [m for m in cards if m.get("state") in ("fail","stale")]
    offline = [] if actual in ("map", "desk") else [sw for sw in stand.switches if sw.get("answering") is False]
    if stale:
        message, tone = "Data stale · "+("last snapshot "+board.age(generated,p.now) if generated else "waiting for the first snapshot"), "bad"
    elif problems:
        m = problems[tick%len(problems)]
        message, tone = stand.card_port(m)+" · "+clean(result(board,m)), "bad" if m["state"] == "fail" else "warn"
    elif offline:
        lost = offline[tick%len(offline)]
        name = clean(lost.get("name") or lost.get("host") or "Switch")
        message = name+" offline" if len(offline) == 1 else f"{len(offline)} switches offline · {name}"
        tone = "bad"
    elif data.get("unknown"):
        counts = [(len(unrecognized(data)), "unrecognized"),
                  (sum(r.get("state") == "quiet" for r in details.entries(data["unknown"])), "link only")]
        summary = " · ".join(f"{n} {label}" for n, label in counts if n)
        message, tone = summary + " · See Ports in the web UI", "warn"
    else:
        message, tone = "Read only", "muted"
    p.symbol("lock" if tone=="muted" else "warn",42,y+11,16,tone)
    p.label(66,y+19,message,15,tone,"bold",p.w-580,scroll=True)
    color_mode = "Auto" if data.get("hdmi_auto_mode") else ("Light" if p.light else "Dark")
    mode_text = "Color mode · "+color_mode
    p.label(right,y+19,mode_text,15,"muted",align="right")
    mode_width = p.measure(mode_text,15)
    p.symbol("time",right-mode_width-22,y+11,15)
    if offline and (stale or problems):
        count = "%d switch%s offline" % (len(offline), "es" if len(offline)!=1 else "")
        p.chip(right-mode_width-67-p.measure(count,14,"bold"),y+19,count,"bad",14)
    state = "Paused" if paused else "Auto rotation"
    if actual == "empty":
        current, keys = state, []
    elif actual in ("desk", "map") and not show_device_card:
        current, keys = state+"   ·   Switch map", []
    else:
        position = "USB" if not cards and p.usb_waiting else "Card %d / %d" % (selected+1 if cards else 0, len(cards))
        current = "%s   ·   %s   ·   %s" % (state, position, VIEWS[actual])
        keys = [("← →","Card")]
    if actual in ("desk", "map"):
        switch_pages = switch_only or actual == "map"
        if len(stand.online if switch_pages else stand.pages) > 1:
            keys.append(("[ ]", "Switch" if switch_pages else "Switch / bank"))
    keys += [("Space","Pause"),("V","View"),("Alt+F1","Console"),("Alt+F8","Board")]
    key_widths = [p.measure(key,12,"mono")+12+p.measure(caption,15)+19 for key,caption in keys]
    kx = right-sum(key_widths)+12
    p.label(42,y+46,current,15,"muted",width=kx-60)
    for (key,caption),span in zip(keys,key_widths):
        kw = p.measure(key,12,"mono")+9
        p.rect(kx,y+36,kw,19,"surface","line",4)
        p.label(kx+kw/2,y+46,key,12,"fg","mono",align="center")
        p.label(kx+kw+5,y+46,caption,15,"muted")
        kx += span


def private_frame(p, access, setup, remaining):
    """Paint an isolated card: ordinary stand records never enter this function."""
    x, right = 42, p.w-42
    p.rect(0,0,p.w,65)
    p.line(0,65,p.w,65)
    p.mark(x,13,39)
    p.label(x+55,33,"cmprovision",26,weight="bold")
    p.label(right,33,"Station access",17,"muted",align="right")
    middle = p.h/2
    if access is not None:
        matrix = access["matrix"]  # The publisher supplied the four-module white border.
        area = min(360,p.w*.25)
        cell = max(1,p.px(area)//len(matrix))
        side = cell*len(matrix)
        left, top = p.px(p.w*.16), p.px(middle)-side//2
        p.draw.rectangle((left,top,left+side-1,top+side-1), fill="white")
        for row, cells in enumerate(matrix):
            for col, black in enumerate(cells):
                if black:
                    a,b = left+col*cell,top+row*cell
                    p.draw.rectangle((a,b,a+cell-1,b+cell-1),fill="black")
        tx = (left+side)/p.scale+62
        info_w = min(p.w-tx-70,860)
        p.symbol("wifi",tx,middle-181,30,"accent")
        p.label(tx,middle-123,"Rescue Wi-Fi",46,weight="bold")
        p.label(tx,middle-78,"Scan to connect",23,"muted")
        p.label(tx,middle-28,"SSID",15,"muted","bold")
        p.label(tx,middle+4,access["ssid"],26,"fg","mono",info_w,scroll=True)
        p.label(tx,middle+53,"PASSWORD",15,"muted","bold")
        password = access["password"]
        # Preserve all characters, including spaces, and wrap at a known
        # monospace character width so a manual login works without scrolling.
        stride = max(1,int(info_w/p.measure("W",24,"mono")))
        for i,first in enumerate(range(0,len(password),stride)):
            p.label(tx,middle+86+i*31,password[first:first+stride],24,"fg","mono")
        p.chip(tx,middle+186,"Closes in %d s" % (remaining or 0),"accent",16)
        note = "FPMS KEY2 closes this card"
    else:
        p.mark(p.w/2-37,middle-219,74)
        p.label(p.w/2,middle-98,"Set up this station",47,weight="bold",align="center")
        p.label(p.w/2,middle-46,setup["url"] or "Configure HTTPS from the local console or SSH",27,"fg","mono",p.w-100,align="center")
        p.label(p.w/2,middle+12,"Setup code",18,"muted","bold",align="center")
        cw, gap = 160,12
        for i in range(4):
            gx = (p.w-4*cw-3*gap)/2+i*(cw+gap)
            p.rect(gx,middle+41,cw,85,"tint","line",13)
            p.label(gx+cw/2,middle+84,setup["code"][i*4:i*4+4],47,"accent","mono",align="center")
        p.label(p.w/2,middle+176,"Create your first web administrator",20,"muted",align="center")
        note = "First administrator setup"
    p.line(0,p.h-50,p.w,p.h-50)
    p.symbol("lock",x,p.h-34,18)
    p.label(x+26,p.h-25,note,16,"muted")
    return p.image


def render_frame(board, data, size, *, selected=0, tick=0, view="auto", paused=False, palette="warm",
                 now=None, switch_offset=0, access=None, setup=None, remaining=None, motion=None, monotonic=None,
                 show_device_card=True):
    """Render one RGB frame at the output backend's bounded working resolution."""
    data = data or {}
    now = time.time() if now is None else now
    private = access is not None or setup is not None
    p = Painter(size,board.resolved_palette(palette,data),now,cache_text=not private,
                motion=None if private else motion, monotonic=monotonic, scene=(view, switch_offset), slide=tick)
    if private:
        return private_frame(p,access,setup,remaining)
    cards = passports(data, include_stations=paused) if view == "engineer" else device_cards(data)
    selected = selected%len(cards) if cards else 0
    m = cards[selected] if cards else None
    if view == "auto" and m and m.get("state") in ("fail","stale"):
        view = "engineer"
    if view == "tour":
        view = "auto"
    if view not in ("auto", "empty") and view not in VIEWS:
        view = "desk"
    left = (p.w-100)*.616
    observed = list(data.get("recognized") or []) + list(data.get("unknown") or [])
    stand = PortMap(data.get("switches") or [], cards, max(1,int((left-30)/86)),
                    host=data.get("host"), observed=observed)
    stale = board.snapshot_stale(data, now)
    header(p,board,data,stale)
    switch_only = view == "map"
    if view == "flow":
        flow(p,board,data,stand,cards,selected)
    elif view == "engineer":
        engineer(p,board,stand,m)
    elif view == "empty":
        engineer(p,board,stand,None)
    else:
        full = set()
        if view in ("auto", "map"):
            full = {i for i,sw in enumerate(stand.switches) if supports_full_map(sw)}
        whole = range(len(stand.switches)) if switch_only else full
        page = stand.page(m if show_device_card else None,len(cards),tick,switch_offset,whole)
        index = stand.pages[page][0] if page is not None else None
        if index in full:
            view = "map"
            full_switch_map(p,board,data,stand,index,cards,selected,tick,show_device_card)
        else:
            view = "desk"
            desk(p,board,data,stand,cards,selected,tick,page,map_fallback=switch_only,show_device_card=show_device_card)
    footer(p,board,data,stand,cards,selected,tick,view,paused,stale,switch_only,show_device_card)
    return p.image
