"""Read-only field lists shared by HDMI and HyperPixel. All fields in older snapshots are optional."""
import re
import sys
import time


def landscape_pitch(port):
    # Older snapshots describe the same face in integer half-pitches.
    x = port.get("panel_x")
    return x / 3 if type(x) is int and 0 <= x <= 45 else port["panel_y"]


def faceplate_port_label(port, model):
    interface = port.get("portname") or port.get("name") or "?"
    number = port.get("number")
    if model == "S5735I-S8U4XN-V2":
        # The optical and copper banks both start at 1. GE/10GE identifies the bank even with link down.
        match = re.fullmatch(r"(10GE|GE)1/0/(\d+)", str(interface), re.I)
        if match:
            return match[1].upper() + str(number if number is not None else match[2])
    return str(number) if number is not None else str(interface)


# Highest priority first. The smallest FPMS header has space for eight characters.
USB_PENDING = {
    "stalled": ("USB TX!", "TX!", "TX stalled", "USB transmission stalled"),
    "timeout": ("USB ?", "no reply", "No reply", "No provisioning request"),
    "repeat": ("USB done", "done", "Already done", "Done in this batch · Flash again"),
    "retry": ("USB redo", "retry", "Awaiting retry", "Check error · Flash again"),
    "fallback": ("USB wait", "probe", "USB fallback", "Waiting for USB fallback"),
    "diagnosing": ("USB test", "test", "Reading", "Waiting for diagnostic report"),
    "utility": ("USB OS", "OS", "Utility OS", "Utility OS · Waiting for request"),
    "starting": ("USB init", "init", "Starting OS", "Waiting for Utility OS"),
    "boot": ("USB boot", "boot", "Boot ROM", "Boot ROM detected"),
}


def usb_mode(data, now=None):
    until = data.get("usb_prep_until")
    if data.get("usb_prep_batch_active") is True:
        return "USB → ETH"
    if data.get("usb_diag_active") is True:
        return "USB Diag"
    return "USB Prep" if type(until) is int and until > (time.time() if now is None else now) else ""


def usb_waiting(data, now=None):
    """Display-only rows. Never add to modules, touch targets, rotation or run counts."""
    if not usb_mode(data, now):
        return []
    devices = entries(data.get("usb_pending"))
    result = []
    for stage, (tiny, short, title, detail) in USB_PENDING.items():
        for d in devices:
            if d.get("stage") != stage:
                continue
            port, mac = d.get("port"), d.get("mac")
            port = "USB " + port if isinstance(port, str) and re.fullmatch(r"[0-9.-]{1,28}", port) else "USB"
            if not isinstance(mac, str) or not re.fullmatch(r"(?:[0-9a-f]{2}:){5}[0-9a-f]{2}", mac):
                mac = ""
            result.append(dict(port=port, mac=mac, tiny=tiny, short=short, title=title, detail=detail,
                               identity=port + (" · " + mac if mac else "")))
    return result


def usb_prep_label(data, now=None, *, compact=False, wide=False):
    """Keep the mode visible on larger screens, even before a provisioning run exists."""
    mode = usb_mode(data, now)
    devices = usb_waiting(data, now)
    if compact:
        return devices[0]["tiny"] if devices else mode.replace(" → ", "->")
    if devices:
        first = devices[0]
        if wide:
            return mode + " · " + first["title"] + (" · " + first["mac"][-5:] if first["mac"] else "")
        return mode + " · " + first["short"]
    return mode


def record(value):
    return value if isinstance(value, dict) else {}


def display_state(module):
    """Split the colour of an active verification without splitting the running count."""
    state = module.get("state")
    if state == "run" and module.get("phase") == "verify":
        return "verify"
    return state if isinstance(state, str) else ""


def port_connector(port, bank=None):
    """Use a verified faceplate or reported media. Link speed cannot identify a cage."""
    info = record(port.get("info"))
    known = info.get("connector")
    if known in ("RJ45", "SFP", "SFP+", "RJ45/SFP"):
        return known
    if bank in ("SFP", "SFP+"):
        return bank
    if bank in ("RJ45", "RJ45 uplinks", "PoE in"):
        return "RJ45"
    media = info.get("media")
    if isinstance(media, str):
        return {"copper": "RJ45", "sfp": "SFP", "combo": "RJ45/SFP"}.get(media)
    return None


def draw_connector(line, symbol):
    """24-unit faceplate glyphs shared by both Pillow displays."""
    if symbol == "rj":
        line((3, 4), (21, 4), (21, 15), (16, 15), (16, 20), (8, 20), (8, 15), (3, 15), (3, 4))
        for x in (7, 10, 13, 16):
            line((x, 5), (x, 9))
    else:
        line((2, 5), (22, 5), (22, 17), (2, 17), (2, 5))
        line((6, 20), (18, 20))
        if symbol == "sfp+":
            line((8, 11), (16, 11))
            line((12, 7), (12, 15))
        else:
            line((6, 12), (18, 12))


def entries(value):
    return [row for row in value if isinstance(row, dict)] if isinstance(value, list) else []


def rows(*pairs):
    return [(label, str(value)) for label, value in pairs if value is not None and value != ""]


def numeric(value):
    return type(value) in (int, float) and 0 <= value <= sys.float_info.max


def elapsed(value):
    if numeric(value):
        minutes, seconds = divmod(int(value), 60)
        return f"{minutes}:{seconds:02d}"
    return None


def emmc_ink(hw):
    """A shared single-line indicator also shows the more urgent spare-block warning."""
    hw = record(hw)
    if hw.get("wear_level") == "critical" or hw.get("reserve") == "Urgent":
        return "bad"
    if hw.get("wear_level") == "high":
        return "accent"
    if hw.get("wear_warning") or hw.get("wear_level") == "warning" or hw.get("reserve") == "Warning":
        return "warn"
    return {"normal": "good", "unknown": "muted"}.get(hw.get("wear_level"), "fg")


def emmc_badge(device, *, orange="accent"):
    """Omit the badge for snapshots without health data, even if capacity is known."""
    ink = emmc_ink(record(device).get("hardware"))
    if ink == "accent":
        return orange
    return None if ink == "fg" else ink


def emmc_label(hw):
    """Keep the original six hardware rows on compact displays."""
    capacity = str(hw.get("emmc") or "")
    if not (hw.get("wear_level") or hw.get("wear") or hw.get("flash") or hw.get("reserve") in ("Warning", "Urgent")):
        return capacity
    fields = [capacity.removesuffix(" (detected)")]
    if hw.get("wear"):
        fields.append(("last life used " if hw.get("wear_saved") else "life used ") + str(hw["wear"]))
    elif hw.get("wear_level") == "unknown":
        fields.append("wear unknown")
    if hw.get("flash"):
        fields.append(str(hw["flash"]).replace("MLC (inferred)", "~MLC"))
    if hw.get("reserve") in ("Warning", "Urgent"):
        fields.append("reserve " + hw["reserve"].lower())
    return " / ".join(filter(None, fields))


def hardware_rows(device):
    hw = record(device.get("hardware"))
    return rows(*[(label, emmc_label(hw) if key == "emmc" else hw.get(key)) for key, label in (
        ("model", "Model"), ("revision", "Revision"), ("ram", "RAM"), ("emmc", "eMMC"),
        ("wifi", "Wi-Fi"), ("sku", "SKU"))])


def switch_rows(switch):
    if switch.get("answering") is False:
        return []
    facts = record(switch.get("facts"))
    return rows(*[(label, facts.get(label)) for label in
                  ("Software", "Patch", "CPU", "RAM", "Temp", "PoE")
                  if isinstance(facts.get(label), str)])


def switch_identity(switch):
    host = switch.get("host")
    return rows(("Model", switch.get("model")), ("Mgmt", host if host != switch.get("name") else None),
                ("S/N", switch.get("serial")), ("MAC", switch.get("mac")))


def switch_supplies(switch):
    if switch.get("answering") is False:
        return []
    if isinstance(switch.get("power_inputs"), dict):
        return list(switch["power_inputs"].items())
    # Snapshots from older stations carry the reported inputs only in facts.
    facts = record(switch.get("facts"))
    return [(key, facts[key]) for key in ("PWR1", "PWR2", "PWR3", "PSU1", "PSU2") if isinstance(facts.get(key), str)]


def draw_indicator(draw, x, y, radius, state, colors):
    """Use a filled lamp, an empty ring, a half-lit lamp or a question mark, even in monochrome."""
    box = (x-radius, y-radius, x+radius, y+radius)
    if state in ("ok", "On"):
        draw.ellipse(box, fill=colors["good"])
    elif state in ("offline", "late", "No input", "Sleep"):
        color = colors["bad" if state == "offline" else "warn"]
        draw.ellipse(box, outline=color, width=max(1, radius//2))
        if state == "Sleep":
            draw.pieslice(box, 0, 180, fill=color)
    else:
        color = colors["muted"]
        draw.arc((x-radius+1, y-radius, x+radius, y+1), 180, 450, fill=color, width=max(1, radius//2))
        draw.point((x, y+radius), fill=color)


def switch_poll(switch):
    return switch.get("poll") or ("ok" if switch.get("answering") is True else "waiting")


def has_run(device):
    return device.get("registered") is not False and device.get("state") not in (
        "recognized", "unrecognized", "quiet") and bool(device.get("registered") or device.get("phase") or device.get("serial"))


def failure_summary(device):
    """Use the server's diagnosis. A saved hardware warning need not explain this failure."""
    if device.get("state") not in ("fail", "stale"):
        return ""
    cause = device.get("cause")
    if cause == "Failed":
        cause = None
    return next((s.strip() for s in (cause, device.get("reason"), device.get("detail"))
                 if isinstance(s, str) and s.strip()), "")


def transfer_rate(device, *, port=None):
    """Module bytes/s, compact only on a live port with one unambiguous owner."""
    if not device or device.get("state") not in (None, "run") or device.get("phase") not in ("write", "verify"):
        return ""
    speed = device.get("speed")
    if not numeric(speed) or not speed:
        return ""
    mib = speed / 1048576
    value = f"{mib:.1f}" if mib >= 0.05 else "<0.1"
    if port is None:
        return value + " MiB/s"
    # The switch's own speed is the Ethernet link in Mbit/s.
    if (device.get("state") != "run" or port.get("link_up") is not True or
            not device.get("serial") or port.get("serials") != [device["serial"]] or
            (device.get("port_id") and port.get("port_id") and device["port_id"] != port["port_id"])):
        return ""
    return f"{mib:.0f}M" if mib >= 100 else value + "M"


def run_summary(device, *, include_rate=False):
    if device.get("state") != "run":
        return ""
    percent = device.get("percent")
    eta = elapsed(device.get("eta"))
    parts = (f"{int(percent)}%" if numeric(percent) and percent <= 100 else "",
             transfer_rate(device) if include_rate else "", "ETA "+eta if eta else "")
    return " · ".join(filter(None, parts))


def run_rows(device):
    if not has_run(device):
        return []
    progress = device.get("percent")
    active = device.get("state") == "run" or (not device.get("state") and device.get("phase") in ("write", "verify"))
    return rows(("Project", device.get("project")), ("Image", device.get("image")),
                ("Phase", "Slow write" if device.get("slow_write") else device.get("step") or device.get("phase")),
                ("Progress", f"{progress}%" if numeric(progress) else None),
                ("Rate", transfer_rate(device)),
                ("ETA", elapsed(device.get("eta")) if active else None), ("Cycle", elapsed(device.get("cycle"))),
                ("OS check", device.get("os_state")), ("Started", device.get("started")), ("Finished", device.get("finished")))


def diagnostic_rows(device, now):
    report = record(device.get("diagnostics"))
    received = report.get("received_at")
    source = report.get("source")
    stamp = elapsed(max(0, now-received)) if numeric(received) and numeric(now) else None
    result = rows(("Report", " · ".join(str(v) for v in (source, stamp and stamp+" ago") if v)),
                  ("Finding", device.get("cause") or report.get("title") or failure_summary(device)),
                  ("Reason", device.get("reason")), ("Code", device.get("code")),
                  ("Next step", device.get("advice")))
    for issue in entries(report.get("issues"))[:4]:
        for pair in rows(("Finding", issue.get("title")), ("Evidence", issue.get("evidence")), ("Next step", issue.get("advice"))):
            if pair not in result:
                result.append(pair)
    facts = record(report.get("facts"))
    temp = facts.get("temperature_mc")
    result.extend(rows(("Temperature", f"{temp/1000:.1f} °C" if numeric(temp) else None),
                       ("Power flags", facts.get("throttled")), ("Kernel", facts.get("kernel"))))
    return result


def physical_rows(port, switch, *, connector=None):
    info = record(port.get("info"))
    macs = info.get("macs") or []
    if connector is None:
        connector = port_connector(port)
        if connector == "RJ45/SFP":
            connector = "RJ45 / SFP"
    fitted = info.get("transceiver")
    changed = elapsed(info.get("changed"))
    return rows(("Switch", switch.get("name")), ("Switch S/N", switch.get("serial")),
                ("Interface", port.get("portname") or port.get("name")), ("Alias", info.get("alias")),
                ("Connector", connector), ("Transceiver", ("Present" if fitted else "Empty") if isinstance(fitted, bool) else None),
                ("Last link change", changed and changed+" ago"),
                ("PoE class", info.get("poe_class")), ("Learned MACs", info.get("mac_count")),
                *(("MAC", mac) for mac in macs[:8] if isinstance(mac, str)))


def neighbor_rows(port):
    return discovery_rows(entries(record(port.get("info")).get("neighbors")))


def discovery_rows(neighbors):
    result = []
    for neighbor in neighbors:
        result.extend(rows(("Discovery", str(neighbor.get("protocol") or "").upper()), ("Neighbor", neighbor.get("name")),
                           ("Platform", neighbor.get("platform")), ("Remote port", neighbor.get("port")),
                           ("Management IP", neighbor.get("address")), ("Chassis", neighbor.get("chassis")),
                           ("Description", neighbor.get("description"))))
    return result


def observed_rows(device, port):
    mark = record(device.get("flashed_by"))
    boot, boots = mark.get("boot"), mark.get("boots")
    neighbors = entries(record(port.get("info")).get("neighbors"))
    mac = device.get("mac")
    matches = [n for n in neighbors if mac and mac in (n.get("mac"), n.get("port_mac"))]
    if not matches:
        matches = [n for n in neighbors if n.get("name") and n["name"] == device.get("name") and
                   not (mac and (n.get("mac") or n.get("port_mac")))]
    identity = rows(("MAC", device.get("mac")), ("Flashed by", mark.get("station")),
                    ("Signed boot", f"{boot} / {boots}" if boot is not None and boots is not None else None))
    return identity + (discovery_rows(matches) if len(matches) == 1 else [])
