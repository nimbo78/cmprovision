"""One local, previewed label at a time. Only the station queue talks to hardware."""
from base64 import b64decode
import re
import subprocess

from PIL import Image

from .cmprovision_touch_style import font, wrap


PENDING = ("queued", "printing")
RESULTS = {
    "queued": ("Queued", "Waiting for the printer.", "accent"),
    "printing": ("Printing", "Waiting for a response.", "accent"),
    "sent": ("Acknowledged", "The printer acknowledged this label.", "good"),
    "observed": ("Print cycle detected", "Check the label at the printer.", "good"),
    "submitted": ("Sent over Wi-Fi", "No confirmation. Check the printout.", "warn"),
    "unknown": ("No confirmation", "Check the printout before trying again.", "warn"),
    "failed": ("Printing failed", "Check the printer, tape and connection.", "bad"),
    "skipped": ("Not sent", "Device or settings changed. Open a new preview.", "warn"),
}
KINDS = {"case": "Case", "box": "Box", "fault": "Fault"}
# One bit per dot, each row padded to a full byte. Never decode a file in the display process.
SIZES = {36*170: (283, 170), 36*128: (283, 128), 40*160: (320, 160)}


def print_button(menu, box, title, action, primary=False):
    menu.button(box, "", ("label", action), primary)
    color = "accent" if primary else "fg"
    x = (box[0]+box[2]-round(font(18, "bold").getlength(title))-30)//2
    y = (box[1]+box[3])//2-10
    ink = menu.c[color]
    menu.draw.line([(x+4,y+6), (x+4,y), (x+16,y), (x+16,y+6)], fill=ink, width=2)
    menu.draw.rounded_rectangle((x,y+5,x+20,y+15), radius=3, outline=ink, width=2)
    menu.draw.rectangle((x+4,y+11,x+16,y+20), fill=menu.c["tint" if primary else "raised"],
                        outline=ink, width=2)
    menu.draw.point((x+16,y+8), fill=ink)
    menu.label(x+31, y+3, title, 18, color, box[2]-x-33, "bold")


class LabelMenu:
    def __init__(self, menu):
        self.menu = menu
        self.panel = menu.panel
        self.close()

    def close(self):
        self.stage = self.ref = self.kind = self.token = self.image = self.port = None
        self.message = ""
        self.info = {}

    def offer(self, row, box, long=False):
        ref = row.get("label_ref")
        if (not self.panel.power_menu or not self.panel.enabled or not isinstance(ref, str)
                or not re.fullmatch(r"[1-9][0-9]{0,17}:[0-9a-f]{64}", ref)
                or row.get("phase") not in ("done", "failed")):
            return False
        kind = "fault" if row["phase"] == "failed" else "case"
        caption = "Fault label" if kind == "fault" else "Print label"
        print_button(self.menu, box, caption if long else "Print", (ref, kind))
        return True

    def current(self):
        p = self.panel
        if not p.detail or p.problem or p.age is None or p.age > 30:
            return False
        if p.detail[0] == "port":
            port = self.menu.port_row()
            devices = self.menu.port_devices(port) if port else []
            row = devices[0] if len(devices) == 1 else None
        else:
            row = p.detail_row()
        if (not row or row.get("label_ref") != self.ref
                or row.get("phase") != ("failed" if self.kind == "fault" else "done")):
            return False
        port = (row.get("port_id"), row.get("port") or "")
        if self.port is None:
            self.port = port
        return port == self.port

    def reject(self, message):
        self.stage, self.message, self.token = "rejected", message, None

    def tap(self, value):
        if value == "close":
            self.close()
        elif value == "send":
            if self.stage != "preview":
                return
            self.refresh()
            if self.stage == "preview":
                self.deadline = self.panel.power_menu.clock()+90
                self.request("label-print", token=self.token)
        else:
            if self.stage == "preview" and value == (self.ref, self.kind):
                return
            self.ref, self.kind = value
            if not self.current():
                self.reject("Device changed or data is stale. Open the device again.")
                return
            self.request("label-preview", ref=self.ref, kind=self.kind)

    def request(self, operation, **args):
        bridge = self.panel.power_menu
        try:
            reply = bridge.client(dict(operation=operation, **args))
            if not isinstance(reply, dict):
                raise ValueError
            stage = reply["state"]
            if stage == "rejected":
                self.reject(str(reply["message"])[:180])
            elif operation == "label-preview":
                if (stage != "preview" or not re.fullmatch("[0-9a-f]{64}", reply["token"])
                        or not re.fullmatch("[0-9a-f]{12}", reply["mac"])
                        or not isinstance(reply["host"], str) or not isinstance(reply["printer"], str)
                        or not 1 <= reply["ttl"] <= 120):
                    raise ValueError
                pixels = b64decode(reply["raster"], validate=True)
                self.image = Image.frombytes("1", SIZES[len(pixels)], pixels)
                self.info, self.token, self.stage = reply, reply["token"], stage
                self.deadline = bridge.clock()+reply["ttl"]
            else:
                self.stage = stage if stage in RESULTS else "unknown"
                self.next_poll = bridge.clock()+2
        except (KeyError, OSError, RuntimeError, TypeError, ValueError, subprocess.SubprocessError):
            if operation == "label-preview":
                self.reject("Preview unavailable. Check the printer settings in Labels.")
            else:
                self.stage = "unknown"

    def refresh(self):
        if self.stage == "preview":
            if self.panel.power_menu.clock() >= self.deadline:
                self.reject("Preview expired. Open the device again.")
            elif not self.current():
                self.reject("Device changed or data is stale. Open the device again.")
        elif self.stage in PENDING:
            now = self.panel.power_menu.clock()
            if now >= self.deadline:
                self.stage = "unknown"
            elif now >= self.next_poll:
                self.request("label-status", token=self.token)

    def draw(self):
        m = self.menu
        if self.stage == "rejected":
            m.title("Not sent")
            m.card((18,128,781,365))
            for i, line in enumerate(wrap(self.message, font(21), 694)[:6]):
                m.label(48, 167+i*30, line, 21, "warn", 694)
            m.button((450,403,781,457), "Close", ("label", "close"))
            return
        preview = self.stage == "preview"
        m.title("Print label" if preview else "Print status")
        m.card((18,128,425,457))
        if preview and self.kind != "fault":
            for x, kind in ((34, "case"), (228, "box")):
                m.button((x,145,x+181,193), KINDS[kind], ("label", (self.ref, kind)), self.kind == kind)
        else:
            m.pill(37,156,KINDS[self.kind]+" label", "bad" if self.kind == "fault" else "muted")
        x, y = 222-self.image.width//2, 304-self.image.height//2
        m.draw.rectangle((x-1, y-1, x+self.image.width, y+self.image.height), outline=m.c["line"])
        m.image.paste(self.image, (x, y))
        m.label(38, 413, "QR · NetBox" if self.info.get("netbox") else "QR · MAC address", 17, "muted", 363)
        m.label(450,139, self.info["host"], 24, "fg", 326, "bold", hostname=True)
        m.label(450,179, self.info["mac"], 18, "muted", 326, "mono")
        m.draw.line((450,214,780,214), fill=m.c["line"])
        printer, _, connection = self.info["printer"].partition(" · ")
        m.label(450,231,printer,19,"fg",328,"bold")
        m.label(450,262,connection,17,"muted",328)
        if preview:
            if self.port[1]:
                m.draw.line((450,301,780,301), fill=m.c["line"])
                m.label(450,327,self.port[1],17,"fg",328,"mono",hostname=True)
            print_button(m, (450,403,781,457), "Print "+self.kind+" label", "send", True)
        else:
            title, message, ink = RESULTS[self.stage]
            m.label(450,303,title,21,ink,328,"bold")
            for i, line in enumerate(wrap(message, font(17), 328)[:2]):
                m.label(450,341+i*23,line,17,"muted",328)
            m.button((450,403,781,457), "Close", ("label", "close"))
