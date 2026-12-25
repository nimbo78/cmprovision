"""Port and device drill-downs for the 800 × 480 touch panel."""
import time
from . import display_details as fields
from .cmprovision import identity, text
from .cmprovision_new import STATE as COMPACT_STATE
from .cmprovision_touch_style import connector_icon, font, wrap

STATE = {**COMPACT_STATE, "unrecognized": ("warn", "Unrecognized"), "quiet": ("muted", "Link only")}


def facts(menu, pairs, top, empty, per_page=5):
    """Wrap values at their true font width. Page the wrapped lines, including long advice."""
    items = []
    for label, value in pairs:
        items.extend((label if i == 0 else "", line)
                     for i, line in enumerate(wrap(value, font(17), 545)))
    if not items:
        menu.label(39, top+24, empty, 20, "muted", 710)
        return
    menu.header_pager(len(items), per_page, 781, 66)
    count = min(per_page, len(items)-menu.offset)
    menu.card((18, top, 781, top+count*36+8))
    for i, (label, value) in enumerate(items[menu.offset:menu.offset+per_page]):
        y = top+12+i*36
        menu.label(35, y, label, 16, "muted", 166)
        menu.label(209, y, value, 17, width=550)
        if i+1 < count:
            menu.draw.line((34, y+25, 764, y+25), fill=menu.c["line"])


def status(row):
    if row.get("state") == "run":
        if row.get("slow_write"):
            return "warn", "Slow write"
        if row.get("phase") == "write":
            return "run", "WRITING"
    return STATE.get(fields.display_state(row), ("muted", "UNKNOWN"))


def activity(row):
    return fields.failure_summary(row) or fields.run_summary(row, include_rate=True)


def port(menu, row, switch, link, power):
    if menu.section == "switch" and switch.get("answering") is not False:
        fields.draw_indicator(menu.draw, 29, 90, 5, fields.switch_poll(switch), menu.c)
        menu.label(46, 77, switch.get("name") or switch.get("host"), 28, width=705, weight="bold", hostname=True)
        identifiers = "   ·   ".join(value if key == "Model" else f"{key} {value}"
                                     for key, value in fields.switch_identity(switch))
        menu.label(24, 117, identifiers, 16, "muted", 748, hostname=True)
        menu.card((18, 147, 781, 402))
        readings = dict(fields.switch_rows(switch))
        y = 165
        for group in (("Software", "Patch"), ("CPU", "RAM", "Temp", "PoE")):
            labels = [key for key in group if key in readings]
            for i, label in enumerate(labels):
                width = 728 // len(labels)
                x = 36 + i*width
                menu.label(x, y, label, 16, "muted", width-12)
                menu.label(x, y+26, readings[label], 21, "fg", width-12, "bold", hostname=True)
            if labels:
                y += 75
        for i, (label, state) in enumerate(fields.switch_supplies(switch)):
            x = 42 + i*86
            fields.draw_indicator(menu.draw, x, y+12, 5, state, menu.c)
            menu.label(x+13, y+5, label, 15, "muted", 62, "bold")
        if not readings and not fields.switch_supplies(switch):
            menu.label(36, y, "No switch telemetry reported", 18, "muted", 715)
        return
    menu.title(row.get("portname") or row.get("name"))
    menu.label(24, 116, switch.get("name"), 16, "muted", 377, hostname=True)
    chassis = switch.get("serial")
    if chassis:
        menu.label(418, 116, "S/N "+text(chassis), 16, "muted", 354, "mono")
    if switch.get("answering") is False:
        menu.label(35, 168, "Switch not responding", 22, "warn")
        return
    if menu.section is None and (fields.switch_identity(switch) or fields.switch_rows(switch) or fields.switch_supplies(switch)):
        menu.button((618, 90, 781, 115), "Switch info", ("section", "switch"))
    connector = row.get("panel_connector")
    readings = [(34, connector or "Link", connector_icon(connector), link)]
    if power[0] is not None:
        readings.append((295, "PoE", "bolt", power))
    if menu.section == "physical":
        pairs = [("Link" if connector and title == connector else title, reading[1])
                 for _, title, _, reading in readings]
        pairs += fields.physical_rows(row, switch, connector=connector) + fields.neighbor_rows(row)
        station = fields.record(row.get("station")) if row.get("state") != "free" and row.get("link_up") is not False else {}
        pairs += fields.rows(("Station address", station.get("address")), ("Station version", station.get("version")))
        facts(menu, pairs, 146, "No port readings", 7)
        return
    members = menu.port_devices(row)
    if menu.section == "members":
        menu.header_pager(len(members), 4, 781, 66)
        for i, device in enumerate(members[menu.offset:menu.offset+4]):
            box = (18, 148+i*60, 781, 202+i*60)
            menu.card(box)
            menu.label(35, box[1]+6, device.get("hostname") or device.get("name") or identity(device),
                       20, width=605, weight="bold", hostname=True)
            menu.label(35, box[1]+31, device.get("mac") or device.get("serial"), 15, "muted", 605, "mono")
            menu.mark(745, box[1]+17, "next", 16)
            menu.targets.append((box, ("port_device", identity(device))))
        if not members:
            menu.label(35, 168, "Devices no longer present", 20, "muted")
        return
    menu.card((18, 147, 781, 210))
    for x, title, sign, reading in readings:
        menu.mark(x, 162, sign, 20, reading[2])
        menu.label(x+28, 156, title, 14, "muted", 218)
        menu.label(x+28, 179, reading[1], 17, reading[2], 244, "bold")
    menu.label(625, 171, "Port info", 17, "accent", 114, "bold")
    menu.mark(745, 169, "next", 16)
    menu.targets.append(((18,147,781,210), ("section", "physical")))
    menu.card((18, 221, 781, 400))
    name, role, ink, device = menu.port_identity(row)
    menu.label(36, 236, "Connected device" if len(members) <= 1 else f"{len(members)} devices on this port",
               15, "muted", 435, "bold")
    end = menu.badge(760, 230, role, ink) if role else 760
    summary = activity(device) if device and len(row.get("serials") or []) == 1 else ""
    if summary:
        menu.label(247, 235, summary, 17, ink, end - 260, "bold", hostname=True)
    menu.label(36, 265, name, 25, width=570, weight="mono", hostname=True)
    spec = dict(fields.hardware_rows(device or {}))
    if spec:
        caption = " · ".join(str(val) for val in (spec.get("Model"), spec.get("Revision") and
            "rev "+spec["Revision"], spec.get("RAM") and spec["RAM"]+" RAM", spec.get("eMMC") and spec["eMMC"]+" eMMC") if val)
    elif device:
        caption = device.get("detail") if not summary else None
        caption = caption or device.get("mac") or ""
    else:
        station = fields.record(row.get("station")) if row.get("state") != "free" and row.get("link_up") is not False else {}
        caption = " · ".join(text(v) for v in (station.get("address"), station.get("version")) if v) or ("PoE is delivering power without carrier" if
            row.get("link_up") is False and row.get("poe_state") == "delivering" else "")
    menu.label(36, 305, caption, 17, "muted", 706)
    if members:
        action = ("section", "members") if len(members)>1 else ("port_device", identity(members[0]))
        printable = len(members) == 1 and menu.labels.offer(members[0], (555,344,769,391), long=True)
        menu.button((30,344,544 if printable else 769,391),
                    "Choose device" if len(members)>1 else "Device details", action, True)
        menu.targets.append(((18,221,781,341), action))


def device(menu, row):
    menu.title(row.get("hostname") or row.get("name") or identity(row), hostname=True)
    ink, caption = status(row)
    if fields.display_state(row) in STATE:
        menu.badge(659, 77, caption, "muted" if ink == "dim" else ink)
    observation = row.get("state") in ("recognized", "unrecognized", "quiet")
    tabs = ["Overview"]
    if fields.has_run(row):
        tabs.append("Run")
    if not observation or row.get("diagnostics"):
        tabs.append("Diagnostics")
    tab = menu.section if menu.section in tabs else tabs[0]
    printable = menu.labels.offer(row, (432,125,558,169))
    pitch = 138 if printable else 183
    for i, title in enumerate(tabs):
        menu.button((18+i*pitch,125,9+(i+1)*pitch,169), title, ("tab", title), title == tab)
    cause = text(fields.failure_summary(row)).strip()
    if cause:
        lines = wrap(cause, font(16, "bold"), 204)
        menu.label(574, 128 if len(lines) > 1 else 138, lines[0], 16, ink, 204, "bold")
        if len(lines) > 1:
            menu.label(574, 150, " ".join(lines[1:]), 16, ink, 204, "bold", hostname=True)
    else:
        timing, rate = fields.run_summary(row), fields.transfer_rate(row)
        if timing:
            menu.label(574, 128 if rate else 137, timing, 17, ink, 204, "bold")
        if rate:
            menu.label(574, 150 if timing else 137, rate, 17, ink, 204, "bold")
    if tab == "Run":
        facts(menu, fields.run_rows(row), 179, "No run details yet", 6)
    elif tab == "Diagnostics":
        facts(menu, fields.diagnostic_rows(row, time.time()), 179, "No diagnostic report yet", 6)
    elif observation:
        port = menu.observed_port(row)
        pairs = fields.rows(("Port", row.get("port"))) + fields.observed_rows(row, port)
        if row.get("detail") and not any(value == row["detail"] for _, value in pairs):
            pairs += fields.rows(("Observation", row.get("detail")))
        facts(menu, pairs, 179, "No device identity reported", 6)
    else:
        hardware = fields.hardware_rows(row)
        menu.card((18, 181, 380, 400))
        menu.card((393, 181, 781, 400))
        menu.label(35, 195, "Identity", 17, "muted", 325, "bold")
        pairs = fields.rows(("Port", row.get("port")), ("MAC", row.get("mac")), ("Serial", row.get("serial")),
                            ("Cycle", fields.elapsed(row.get("cycle")) or row.get("cycle")))
        for i, (label, value) in enumerate(pairs):
            y = 233+i*39
            menu.label(35,y,label,15,"muted",62)
            menu.label(105,y,value,16,width=259,weight="mono",hostname=True)
        menu.label(409, 195, "Hardware", 17, "muted", 341, "bold")
        for i, (label, value) in enumerate(hardware):
            y = 229+i*28
            ink = fields.emmc_badge(row) if label == "eMMC" else None
            if ink:
                menu.pill(409, y-4, label, ink)
            else:
                menu.label(410,y,label,15,"muted",70)
            menu.label(489,y,value,16,ink or "fg",width=274,weight="bold",hostname=True)
        if not hardware:
            menu.label(410, 239, "No hardware report yet", 17, "muted", 338)
