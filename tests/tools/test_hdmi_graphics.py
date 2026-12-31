"""Exercise the HDMI artwork with real Pillow fonts, pixels and wallboard helpers."""
import importlib.util
from itertools import combinations
from pathlib import Path
import re
import sys
import unittest
from unittest.mock import patch

from PIL import Image, ImageFont

TOOLS = Path(__file__).resolve().parents[2] / "tools"
sys.path.insert(0, str(TOOLS))
spec = importlib.util.spec_from_file_location("wallboard", TOOLS / "hdmi-wallboard.py")
board = importlib.util.module_from_spec(spec)
spec.loader.exec_module(board)


def port(n, state="free", serials=(), **extra):
    return dict(name="Gi0/%d" % n, number=n, state=state, serials=list(serials), **extra)


def bank(label, rows, ports):
    return dict(label=label, rows=rows, ports=ports)


def switch(name, *blocks, online=True):
    return dict(name=name, model="WS-C2960CX-8PC-L", answering=online, blocks=list(blocks))


def catalyst(count, suffix="P-4X", name="rack"):
    # WallboardSnapshot keeps the panel_number from each verified SwitchFrontPanel bank.
    blocks = []
    for start in range(1, count+1, 12):
        ports = [dict(number=n, name=f"Gi2/0/{n}", endpoint=f"node-{n}", state="free",
                      link_up=True, speed=1000, poe_state="delivering", watts=3.1) for n in range(start, start+12)]
        blocks.append(bank("RJ45", 2, ports))
    fiber = "SFP+" if "4X" in suffix else "SFP"
    prefix = "Te" if fiber == "SFP+" else "Gi"
    blocks.append(bank(fiber, 1, [dict(number=n, name=f"{prefix}2/1/{n}", endpoint=f"fiber-{n}",
                                       state="uplink", link_up=n == 1, speed=10000 if n == 1 else None)
                                  for n in range(1, 5)]))
    return dict(name=name, model=f"C9200L-{count}{suffix}", serial=f"SN-{count}", verified_layout=True,
                answering=True, blocks=blocks)


def huawei_rack(vrp=False, management=None):
    sw = catalyst(48)
    sw.update(model="S5731-S48P4X" if vrp else "S5735-S48P4XE-V2", name="lab-rack",
              power_inputs={"PWR1": "On", "PWR2": "No input"}, facts={"CPU": "23%", "RAM": "41%"})
    for block in sw["blocks"]:
        block["rows"] = 2
        copper = block["label"] == "RJ45"
        prefix = ("GigabitEthernet0" if copper else "XGigabitEthernet0") if vrp else ("GE1" if copper else "10GE1")
        for port in block["ports"]:
            port["name"] = f'{prefix}/0/{port["number"]}'
        if vrp:
            ports = block["ports"]
            ports[::2], ports[1::2] = ports[1::2], ports[::2]
    if management is None:
        management = vrp
    if management:
        name = "MEth0/0/1" if vrp else "MEth0/0/0"
        sw["blocks"].append(bank("MGMT", 1, [dict(number="M", name=name, endpoint="admin", state="free")]))
    if not vrp:
        sw["power_inputs"]["PWR3"] = "On"
    return sw


def industrial():
    copper = [dict(number=n, name=f'GE1/0/{n}', panel_y=y, endpoint=f'copper-{n}', state='free')
              for n, y in enumerate((0, 2, 4, 6, 9, 11, 13, 15), 1)]
    cages = [dict(number=n, name=f'10GE1/0/{n}', panel_y=y, panel_x=12+11*(n-1), endpoint=f'fiber-{n}', state='free')
             for n, y in enumerate((4, 8, 12, 15), 1)]
    copper[0].update(link_up=True, speed=1000, poe_state='delivering', watts=5.5)
    cages[0].update(link_up=True, speed=10000, watts=9.7)
    return dict(name='DIN', model='S5735I-S8U4XN-V2', serial='DIN-TEST', verified_layout=True,
                layout='industrial-columns', answering=True, blocks=[bank('RJ45', 8, copper), bank('SFP+', 4, cages)])


def example():
    a = switch("assembly-east", bank("RJ45", 2, [port(1), port(2)]))
    b = switch("assembly-west", bank("RJ45", 2, [port(1, "module", ["s1"]), port(2, "recognized"),
                                                port(3, "uplink", server=True), port(4, "uplink", station={"name":"peer"})]),
               bank("SFP", 1, [port(11), port(12)]))
    writer = dict(name="wlanpi-fd3", hostname="wlanpi-fd3", mac="de:ad:be:ef:00:01", serial="s1",
                  port="assembly-west Gi0/1", phase="write", state="run", percent=63,
                  eta=60, speed=25*1048576, cycle=236, detail="Writing image to eMMC",
                  hardware={"model": "Compute Module 4", "revision": "1.1", "sku":"CM4104032 (inferred)"},
                  steps=["preinstall", "write"], diagnostics=None)
    sensor = dict(name="marked-sensor", mac="de:ad:be:ef:00:02", port="assembly-west Gi0/2", state="recognized",
                  detail="Flashed by wlanpi-da2 / boot 1 of 20",
                  flashed_by=dict(station="wlanpi-da2", boot=1, boots=20))
    return dict(host="wlanpi-d62", clock="2026-11-20 15:00:00 MSK", generated_at=100, project="Line A",
                counts=dict(done=0, running=1, failed=0, stale=0), modules=[writer], recognized=[sensor],
                switches=[a, b, switch("assembly-spare", online=False)], unknown=[],
                station=dict(uplink=dict(state="wifi", device="wlan1", ssid="Lab 78", signal=-51, address="10.2.3.4"),
                             links=[dict(name="eth0", kind="ethernet", role="stand", up=True, speed=1000, address="172.20.0.2")]))


class GraphicsTest(unittest.TestCase):
    def setUp(self):
        self.assertIsNotNone(importlib.util.find_spec("hdmi_graphics"), "The Pillow wallboard renderer is missing")
        import hdmi_graphics
        self.graphics = hdmi_graphics

    def draw(self, data=None, size=(1600, 900), now=102, **options):
        # Record the final text and coordinates after clipping. Both cached masks
        # and native text still paint the actual image checked by the pixel tests.
        items = []
        original = self.graphics.Painter.paint_label
        def record(painter, xy, value, *args, **kwargs):
            items.append((value, xy))
            return original(painter, xy, value, *args, **kwargs)
        with patch.object(self.graphics.Painter, "paint_label", record):
            frame = self.graphics.render_frame(board, example() if data is None else data, size, now=now, **options)
        self.assertIsInstance(frame, Image.Image)
        self.assertEqual((frame.mode, frame.size), ("RGB", size))
        return frame, items

    def test_industrial_map_separates_identity_versions_load_and_power_lamps(self):
        sw = industrial()
        sw.update(host="192.0.2.1", mac="00:11:22:33:44:55", poll="ok",
                  facts={"Software": "V600R025", "Patch": "SPH180", "CPU": "2%", "RAM": "44%",
                         "Temp": "48 °C", "PoE": "6 / 320 W", "PWR1": "No input", "PWR2": "On"})
        data = dict(example(), switches=[sw])
        frame, items = self.draw(data, view="map")
        labels = dict(items)
        version = "Software V600R025 · Patch SPH180"
        load = "CPU 2% · RAM 44% · Temp 48 °C · PoE 6 / 320 W"
        self.assertLess(labels["DIN"][1], labels["Mgmt 192.0.2.1"][1])
        self.assertLess(labels["MAC 00:11:22:33:44:55"][1], labels[version][1])
        self.assertLess(labels[version][1], labels[load][1])
        # Legacy facts and the new structured supply field both drive the same lamps.
        sw["power_inputs"] = {"PWR1": "On", "PWR2": "No input"}
        swapped, _ = self.draw(data, view="map")
        for label in ("PWR1", "PWR2"):
            x, y = labels[label]
            self.assertNotEqual(frame.getpixel((x-12, y)), swapped.getpixel((x-12, y)))
        self.assertFalse(any("No input" in word for word in labels))

    def test_stand_displays_switch_roster_current_owner_port_and_offline_status(self):
        _, items = self.draw(view="desk")
        labels = "\n".join(text for text, _ in items)
        for value in ("assembly-east", "assembly-west", "assembly-spare", "Offline", "Device card",
                      "assembly-west Gi0/1", "Gi0/1", "63%", "25.0 MiB/s", "ETA 1:00", "Lab 78", "172.20.0.2",
                      "This station", "Other station"):
            self.assertIn(value, labels)
        self.assertGreaterEqual(labels.count("assembly-west"), 3)  # roster, current front panel and card

    def test_failure_cause_replaces_the_generic_stage_on_every_slide(self):
        data = example()
        row = data["modules"][0]
        row.update(state="fail", phase="failed", cause="EEPROM: no SPI chip", percent=None,
                   detail="Error during preinstall. Return code 1.", advice="Check the carrier board.")
        for view in ("desk", "map", "flow", "engineer"):
            with self.subTest(view=view):
                _, items = self.draw(data, view=view)
                labels = "\n".join(label for label, _ in items)
                self.assertIn(row["cause"], labels)
                self.assertNotIn("Error during preinstall", labels)
        row.update(cause="eMMC I/O error", detail="Error during dd. Return code 1.")
        self.assertEqual(self.graphics.result(board, row), row["cause"])
        del row["cause"]
        self.assertEqual(self.graphics.result(board, row), row["detail"])

    def test_usb_prep_badge_expires_without_a_new_snapshot(self):
        data = dict(example(), usb_prep_until=110)
        for view in ("desk", "map", "flow", "engineer", "tour"):
            with self.subTest(view=view):
                _, active = self.draw(data, view=view, now=109)
                _, expired = self.draw(data, view=view, now=110)
                self.assertIn("USB Prep", [label for label, _ in active])
                self.assertNotIn("USB Prep", [label for label, _ in expired])

    def test_usb_project_batch_badge_has_no_idle_deadline(self):
        data = dict(example(), usb_prep_until=0, usb_prep_batch_active=True)
        for view in ("desk", "map", "flow", "engineer", "tour"):
            _, active = self.draw(data, view=view, now=10000)
            labels = [label for label, _ in active]
            self.assertIn("USB → ETH", labels)
            self.assertNotIn("USB Prep", labels)
        data["usb_prep_batch_active"] = False
        _, stopped = self.draw(data, view="desk", now=10000)
        self.assertNotIn("USB → ETH", [label for label, _ in stopped])
        self.assertNotIn("USB Prep", [label for label, _ in stopped])

    def test_usb_pending_is_visible_before_the_first_run_and_prioritizes_stalls(self):
        from display_details import usb_prep_label

        data = dict(example(), usb_prep_batch_active=True, usb_pending=[dict(stage='boot')])
        self.assertEqual('USB boot', usb_prep_label(data, compact=True))
        data['usb_pending'].append(dict(stage='stalled', mac='02:00:00:00:12:34'))
        self.assertEqual('USB TX!', usb_prep_label(data, compact=True))
        self.assertEqual('USB → ETH · TX!', usb_prep_label(data))
        _, items = self.draw(data, view="desk", size=(1920, 1080))
        self.assertIn('USB → ETH · TX stalled · 12:34', [label for label, _ in items])
        for stage in ['starting', 'utility', 'fallback', 'timeout', 'diagnosing']:
            data['usb_pending'] = [dict(stage=stage)]
            self.assertLessEqual(len(usb_prep_label(data, compact=True)), 8)
            self.assertNotEqual(usb_prep_label(data), 'USB → ETH')
        data.update(usb_prep_batch_active=False, usb_prep_until=50)
        self.assertEqual('', usb_prep_label(data, 51))

    def test_waiting_cable_replaces_the_empty_stand_without_making_a_module(self):
        data = dict(generated_at=100, usb_prep_batch_active=True, modules=[], switches=[], counts={},
                    usb_pending=[dict(stage='stalled', port='1-2.3', mac='02:00:00:00:00:01')])
        for view in ('desk', 'engineer', 'flow'):
            with self.subTest(view=view):
                _, items = self.draw(data, view=view)
                labels = [label for label, _ in items]
                self.assertIn('USB transmission stalled', labels)
                self.assertIn('USB 1-2.3 · 02:00:00:00:00:01', labels)
                self.assertNotIn('No devices currently on the stand.', labels)
        self.assertEqual([], data['modules'])
        self.assertEqual({}, data['counts'])

    def test_map_only_uses_the_full_width_and_keeps_port_labels_without_a_device_card(self):
        _, items = self.draw(view="tour", tick=2, show_device_card=False)
        labels = [label for label, _ in items]
        self.assertIn("Devices on the stand", labels)
        self.assertTrue(any(label.endswith("Gi0/1") for label in labels))
        self.assertIn("wlanpi-fd3", labels)
        self.assertNotIn("Device card", labels)
        self.assertFalse(any("Card 1 /" in label for label in labels))

        _, items = self.draw(view="empty", show_device_card=False)
        labels = [label for label, _ in items]
        self.assertIn("Waiting for a connected module", labels)
        self.assertNotIn("Device diagnostics", labels)
        self.assertNotIn("Device card", labels)

    def test_huawei_rack_retains_the_paired_sfp_cages_and_all_management_and_power_indicators(self):
        self.assertFalse(self.graphics.supports_full_map(huawei_rack(False, True)))
        for vrp, management in ((True, True), (True, False), (False, False)):
            sw = huawei_rack(vrp, management)
            self.assertTrue(self.graphics.supports_full_map(sw))
            for block in (sw["blocks"][0], sw["blocks"][4]):
                ports = block["ports"]
                with patch.dict(block, ports=[ports[1], ports[0], *ports[2:]]):
                    self.assertFalse(self.graphics.supports_full_map(sw))
            with patch.dict(sw, model=sw["model"]+"-UNKNOWN"):
                self.assertFalse(self.graphics.supports_full_map(sw))
            for size in ((1280, 720), (1920, 1080), (2560, 1080)):
                frame, items = self.draw({"switches": [sw, catalyst(24), switch("spare", online=False),
                                                      switch("spare-b", online=False)]}, size, view="map")
                xy = dict(items)
                self.assertEqual([label.split()[-1] for label, _ in items if label.startswith("RJ45 ")],
                                 ["1–12", "13–24", "25–36", "37–48"])
                for n in range(1, 49):
                    self.assertIn(f"node-{n}", xy)
                self.assertEqual(xy["fiber-1"][0], xy["fiber-2"][0])
                for odd, even in (("node-1", "node-2"), ("node-47", "node-48"), ("fiber-1", "fiber-2")):
                    top, bottom = (even, odd) if vrp else (odd, even)
                    self.assertEqual(xy[top][0], xy[bottom][0])
                    self.assertLess(xy[top][1], xy[bottom][1])
                self.assertEqual(xy["fiber-1"][1], xy["fiber-3"][1])
                self.assertGreater(xy["fiber-1"][0], xy["node-24"][0])
                self.assertEqual("admin" in xy, management)
                self.assertEqual("MGMT" in xy, management)
                self.assertEqual("PWR3" in xy, not vrp)
                self.assertIn("PWR2", xy)
                self.assertIn("SFP+", xy)
                self.assertTrue(all(0 <= x < frame.width and 0 <= y < frame.height for _, (x, y) in items))
            if management:
                with patch.dict(sw["blocks"][5]["ports"][0], name="MEth0/0/0" if vrp else "MEth0/0/1"):
                    self.assertFalse(self.graphics.supports_full_map(sw))
            sw["blocks"][4]["rows"] = 1
            self.assertFalse(self.graphics.supports_full_map(sw))
            sw["blocks"][4]["rows"] = 2
            sw["blocks"][4]["ports"].pop()
            self.assertFalse(self.graphics.supports_full_map(sw))

    def test_s5735_stack_cages_are_a_separate_paired_column_on_both_maps(self):
        switch = huawei_rack()
        stack = bank("STACK", 2, [dict(number=n, name=f"10GE1/0/{n}", state="free", endpoint=f"stack-{n}",
                                     info={"connector": "SFP+"}) for n in (5, 6)])
        switch["blocks"].append(stack)
        self.assertTrue(self.graphics.supports_full_map(switch))
        for size in ((1280, 720), (1920, 1080), (2560, 1080)):
            for view in ("map", "desk"):
                with patch.object(self.graphics, "port_tile", wraps=self.graphics.port_tile) as tile:
                    frame, items = self.draw({"switches": [switch]}, size, view=view, switch_offset=-1)
                xy = dict(items)
                self.assertIn("STACK", xy)
                self.assertNotIn("MGMT", xy)
                self.assertGreater(xy["stack-5"][0], xy["fiber-3"][0])
                self.assertEqual(xy["stack-5"][0], xy["stack-6"][0])
                self.assertEqual(xy["stack-5"][1], xy["fiber-3"][1])
                self.assertEqual(xy["stack-6"][1], xy["fiber-4"][1])
                calls = [c for c in tile.call_args_list if c.args[5] == "STACK"]
                self.assertEqual([c.args[4]["number"] for c in calls], [5, 6])
                self.assertTrue(all(not c.kwargs["show_poe"] for c in calls))
                self.assertTrue(all(0 <= x < frame.width and 0 <= y < frame.height for _, (x, y) in items))
        for change in (dict(rows=1), dict(ports=stack["ports"][1:]), dict(ports=stack["ports"][::-1]),
                       dict(label="MGMT")):
            with patch.dict(stack, **change):
                self.assertFalse(self.graphics.supports_full_map(switch))
        with patch.dict(stack["ports"][0], name="Stack-Port1/1"):
            self.assertFalse(self.graphics.supports_full_map(switch))

    def test_huawei_desk_does_not_show_power_on_fiber_or_management_ports(self):
        for vrp in (True, False):
            with patch.object(self.graphics, "port_tile", wraps=self.graphics.port_tile) as tile:
                self.draw({"switches": [huawei_rack(vrp)]}, view="desk", switch_offset=-1)
            power = {call.args[5]: call.kwargs.get("show_poe", True) for call in tile.call_args_list}
            self.assertTrue(power["RJ45"])
            self.assertFalse(power["SFP+"])
            if vrp:
                self.assertFalse(power["MGMT"])
            else:
                self.assertNotIn("MGMT", power)

    def test_verified_catalyst_chassis_displays_every_socket_in_physical_order(self):
        for count, suffix, size, palette in ((24, "P-4X", (1600, 900), "warm"), (48, "T-4G-E", (1600, 670), "warm-light"),
                                            (24, "T-4G-A", (1280, 720), "neutral-light"), (48, "P-4X", (1920, 1080), "neutral")):
            with self.subTest(count=count, suffix=suffix, size=size, palette=palette):
                sw = catalyst(count, suffix)
                # Keep an independent second observation on a fiber socket too.
                sw["blocks"][-1]["ports"][1].update(poe_state="fault")
                frame, items = self.draw({"switches": [sw]}, size, view="map", palette=palette)
                xy = dict(items)
                self.assertTrue(any("Full switch map" in word for word, _ in items))
                self.assertIn("S/N SN-"+str(count), xy)
                self.assertIn("SFP+ uplinks" if "4X" in suffix else "SFP uplinks", xy)
                for n in range(1, count+1):
                    self.assertIn(f"node-{n}", xy)
                self.assertEqual(xy["node-1"][0], xy["node-2"][0])
                self.assertLess(xy["node-1"][1], xy["node-2"][1])
                self.assertEqual(xy["node-1"][1], xy["node-13"][1])
                self.assertLess(xy["node-11"][0], xy["node-13"][0])
                if count == 48:
                    self.assertGreater(xy["node-25"][1], xy["node-24"][1])
                    self.assertEqual(xy["node-1"][0], xy["node-25"][0])
                for n in range(1, 5):
                    self.assertGreater(xy[f"fiber-{n}"][1], xy[f"node-{count}"][1])
                self.assertIn("10G", xy)
                self.assertIn("Fault", xy)
                self.assertIn("3.1 W", xy)
                self.assertTrue(all(0 <= x < frame.width and 0 <= y < frame.height for _, (x,y) in items))
                self.assertEqual("Devices on the stand" in xy, count == 24)

    def test_explicit_map_visits_distinct_switches_and_uses_the_actual_selected_socket(self):
        first, last = catalyst(24, name="east"), catalyst(48, name="west")
        last["blocks"][2]["ports"][4].update(serials=["s1"], state="module", endpoint="writer")
        data = example()
        data.update(switches=[first, switch("spare", online=False), last], recognized=[])
        data["modules"][0].update(name="writer", port="old label")
        for offset in (0, 1, 2, 3, -1):
            wanted = "No selected card on this switch" if offset % 2 else "Gi2/0/29"
            with self.subTest(offset=offset):
                _, items = self.draw(data, view="map", switch_offset=offset)
                labels = [word for word, _ in items]
                self.assertTrue(any(wanted in word for word in labels))
                self.assertIn("Offline", labels)
                self.assertTrue(any("Full switch map" in word for word in labels))
                self.assertEqual("Devices on the stand" in labels, bool(offset % 2))

    def test_short_automatic_slides_reveal_the_end_of_a_64_character_port_name(self):
        east, west = catalyst(48, name="east"), catalyst(48, name="west")
        name = "cm-" + "a" * 57 + "-b29"
        east["blocks"][0]["ports"][0]["endpoint"] = name
        data = example()
        data.update(switches=[east, west], modules=[], recognized=[], unknown=[])
        motion = self.graphics.Marquee()

        def draw(tick, at, offset=0):
            self.graphics.render_frame(board, data, (1600, 900), view="map", tick=tick, switch_offset=offset,
                                       now=100, motion=motion, monotonic=at)
            return next((lane for key, lane in motion.lanes.items() if name in key), None)

        lane = draw(0, 0)
        distance = lane.mask.width - lane.background.width
        end = 1.5 + distance / lane.speed + .25
        self.assertGreater(end, 10)
        visit = 0
        while (visit + 1) * 5 < end:
            self.assertIsNone(draw(2 * visit + 1, 10 * visit + 5))
            visit += 1
            lane = draw(2 * visit, 10 * visit)
            self.assertGreater(lane.offset, 0, "Repeated slides must continue past the prefix")
        motion.advance(10 * visit + end - 5 * visit)
        self.assertEqual(lane.offset, distance)
        self.assertEqual(draw(2 * visit, 10 * visit + 5, offset=2).offset, 0)

    def test_auto_uses_current_switch_and_keeps_failure_diagnostics_and_saved_data(self):
        data = example()
        sw = catalyst(48)
        sw.update(answering=False, serial=None)
        sw["blocks"][0]["ports"][0].update(serials=["s1"], state="module")
        data["switches"] = [sw, switch("small", bank("Copper", 2, [port(1)]))]
        for offset in (0, 1):
            _, items = self.draw(data, view="auto", switch_offset=offset)
            labels = [word for word, _ in items]
            self.assertTrue(any("Stand console" in word for word in labels))
            self.assertIn("Offline", labels)
            self.assertIn(sw["model"], labels)
            self.assertNotIn("fiber-1", labels)
        self.assertEqual(self.graphics.tour_stops(data["switches"], (1600,900)), 1)
        for state in ("fail", "stale"):
            data["modules"][0]["state"] = state
            _, items = self.draw(data, view="auto")
            self.assertIn("Device diagnostics", [word for word, _ in items])
        _, items = self.draw(data, view="desk")
        self.assertIn("Device card", dict(items))

    def test_a_partial_or_unverified_chassis_falls_back_without_claiming_a_full_map(self):
        for problem in ("unverified", "model", "short", "extra", "missing fiber", "duplicate", "reordered", "wrong media",
                        "null bank", "null socket", "no switches"):
            with self.subTest(problem=problem):
                sw = catalyst(24)
                groups = sw["blocks"]
                if problem == "unverified":
                    sw.pop("verified_layout")
                elif problem == "model":
                    sw["model"] = "Unknown"
                elif problem == "short":
                    groups[0]["ports"].pop()
                elif problem == "extra":
                    groups.append(bank("Other", 1, [port(33)]))
                elif problem == "missing fiber":
                    groups.pop()
                elif problem == "duplicate":
                    groups[0]["ports"][1]["name"] = groups[0]["ports"][0]["name"]
                elif problem == "reordered":
                    groups[0]["ports"].reverse()
                elif problem == "wrong media":
                    groups[-1]["label"] = "SFP"
                elif problem == "null bank":
                    groups[0] = None
                elif problem == "null socket":
                    groups[0]["ports"][0] = None
                _, items = self.draw({"switches": [] if problem == "no switches" else [sw]}, view="map")
                self.assertIn("Device card", dict(items))
                self.assertTrue(any("Full map unavailable" in word for word, _ in items))

    def industrial_art(self, switches, size, view):
        # Use the same pixel coordinates for the rounded tile and its final, clipped glyphs.
        boxes, words = [], []
        rect = self.graphics.Painter.rect
        paint = self.graphics.Painter.paint_label
        def record_rect(p, x, y, w, h, *args, **kwargs):
            boxes.append((p.px(x), p.px(y), p.px(x+w), p.px(y+h)))
            return rect(p, x, y, w, h, *args, **kwargs)
        def record_label(p, xy, value, px, weight, ink, anchor):
            left, top, right, bottom = self.graphics.face(px, weight).getbbox(value, anchor=anchor)
            x, y = xy
            words.append((value, (x+left, y+top, x+right, y+bottom)))
            return paint(p, xy, value, px, weight, ink, anchor)
        with patch.object(self.graphics.Painter, 'rect', record_rect), patch.object(self.graphics.Painter, 'paint_label', record_label):
            self.graphics.render_frame(board, {'switches': switches}, size, view=view, now=102)
        sockets = {}
        for word, (left, top, right, bottom) in words:
            if re.fullmatch(r'(?:10)?GE[1-8]', word):
                surrounding = [box for box in boxes if box[0] <= left and box[1] <= top and box[2] >= right and box[3] >= bottom]
                sockets[word] = min(surrounding, key=lambda box: (box[2]-box[0])*(box[3]-box[1]))
        return sockets, words

    def test_industrial_sockets_follow_the_sideways_faceplate_in_every_graphical_view(self):
        sw = industrial()
        for size in ((1280, 720), (1600, 900)):
            for view in ('desk', 'auto', 'map'):
                with self.subTest(size=size, view=view):
                    sockets, words = self.industrial_art([sw], size, view)
                    copper = [sockets[f'GE{n}'] for n in range(1, 9)]
                    fiber = [sockets[f'10GE{n}'] for n in range(1, 5)]
                    for row in (copper, fiber):
                        self.assertEqual(len({(top, bottom) for _, top, _, bottom in row}), 1)
                        self.assertTrue(all(a[2] < b[0] for a, b in zip(row, row[1:])))
                    self.assertLess(fiber[0][3], copper[0][1])
                    first = (copper[0][0]+copper[0][2])/2
                    pitch = ((copper[-1][0]+copper[-1][2])/2-first)/15
                    for box, offset in zip(copper+fiber, (0, 2, 4, 6, 9, 11, 13, 15, 4, 23/3, 34/3, 15)):
                        left, top, right, bottom = box
                        self.assertAlmostEqual((left+right)/2, first+offset*pitch, delta=1)
                        self.assertGreater(right-left, bottom-top)
                        self.assertLessEqual(right-left, 2.3*(bottom-top))
                        self.assertTrue(0 <= left < right < size[0] and 0 <= top < bottom < size[1])
                    for first_port in (fiber[0], copper[0]):
                        side = {word for word, (l,t,r,b) in words
                                if r < first_port[0] and first_port[1] <= t < b <= first_port[3]}
                        self.assertTrue(side.isdisjoint({'SFP+', '10G', 'RJ45', '1G · PoE'}))
                    self.assertIn(sw['model'], dict(words))
                    self.assertIn('5.5 W', dict(words))
                    self.assertNotIn('9.7 W', dict(words))

        # The publisher owns the coordinates, including an offset different from the factory profile.
        sw['blocks'][1]['ports'][0]['panel_x'] = 6
        sockets, _ = self.industrial_art([sw], (1600, 900), 'desk')
        self.assertEqual(sockets['10GE1'][::2], sockets['GE2'][::2])

    def test_connector_glyph_stays_with_its_socket_regardless_of_link(self):
        sw = industrial()
        with patch.object(self.graphics.Painter, 'symbol', autospec=True) as draw:
            sockets, _ = self.industrial_art([sw], (1536, 900), 'desk')
        for number, (left, top, right, bottom) in sockets.items():
            symbols = [symbol for (_, symbol, x, y, *_), _kwargs in draw.call_args_list
                       if left < x < right and top < y < bottom]
            self.assertIn('sfp+' if number.startswith('10GE') else 'rj', symbols, number)
        icons = [self.graphics.icon(name, 14) for name in ('rj', 'sfp', 'sfp+')]
        self.assertTrue(all(icon.getbbox() for icon in icons))
        self.assertEqual(len({icon.tobytes() for icon in icons}), 3)

    def test_display_port_numbers_keep_the_printed_cisco_slot_and_the_huawei_bank(self):
        label = self.graphics.details.faceplate_port_label
        self.assertEqual(label({"name": "Gi0/11", "number": 1}, "WS-C2960CX-8PC-L"), "1")
        self.assertEqual(label({"name": "10ge1/0/4"}, "S5735I-S8U4XN-V2"), "10GE4")
        self.assertEqual(label({"name": "ether-uplink"}, "unknown"), "ether-uplink")

    def test_short_industrial_panel_keeps_the_endpoint_link_and_power_inside_each_socket(self):
        sw = industrial()
        copper, fiber = [block['ports'] for block in sw['blocks']]
        copper[0].update(speed=100, watts=24.9)
        copper[1].update(state='module', link_up=True, speed=1000, poe_state='disabled')
        copper[-1].update(link_up=False, watts=52.7, state='uplink', server=True)
        fiber[0]['state'] = 'uplink'
        switches = [sw, catalyst(24), switch('offline-a', online=False), switch('offline-b', online=False)]
        for size in ((1280, 720), (1600, 900), (1280, 800)):
            for view in ('desk', 'map'):
                with self.subTest(size=size, view=view):
                    sockets, words = self.industrial_art(switches, size, view)
                    self.assertEqual([word for word, _ in words].count('Offline'), 2)
                    for number, readings in (('GE1', ('copper-1', '100M', '24.9 W')),
                                             ('GE2', ('copper-2', '1G', 'Off')),
                                             ('GE8', ('copper-8', 'Down', '52.7 W')),
                                             ('10GE1', ('fiber-1', '10G'))):
                        self.assertIn(number, sockets)
                        left, top, right, bottom = sockets[number]
                        inside = {word: box for word, box in words
                                  if left < box[0] <= box[2] < right and top < box[1] <= box[3] < bottom}
                        if number == '10GE1':
                            self.assertIn('Uplink', inside)
                        if number == 'GE2':
                            self.assertIn('Module', inside)
                        for a, b in combinations(inside.values(), 2):
                            self.assertTrue(a[2] <= b[0] or b[2] <= a[0] or a[3] <= b[1] or b[3] <= a[1], number)
                        bottom_line = inside[number][3]
                        for reading in readings:
                            self.assertIn(reading, inside, number)
                            self.assertLess(bottom_line, inside[reading][1], number)
                            bottom_line = inside[reading][3]

    def test_tty_shows_the_industrial_switch_on_its_side_at_the_physical_half_pitches(self):
        data = dict(generated_at=100, switches=[industrial()], modules=[])
        text = board.frame(data, 160, 40, now=102, view='desk').plain()
        lines = text.splitlines()
        copper_y = next(row for row, line in enumerate(lines) if re.search(r'\bGE1\b', line))
        fiber_y = next(row for row, line in enumerate(lines) if re.search(r'\b10GE1\b', line))
        self.assertLess(fiber_y, copper_y)
        copper = list(re.finditer(r'\bGE[1-8]\b', lines[copper_y]))
        fiber = list(re.finditer(r'\b10GE[1-4]\b', lines[fiber_y]))
        self.assertEqual([m.group() for m in copper], [f'GE{n}' for n in range(1, 9)])
        self.assertEqual([m.group() for m in fiber], [f'10GE{n}' for n in range(1, 5)])
        def center(match):
            return (match.start() + match.end()) / 2

        left = center(copper[0])
        half_pitch = (center(copper[-1]) - left) / 15
        for match, offset in zip(copper + fiber, (0, 2, 4, 6, 9, 11, 13, 15, 4, 23/3, 34/3, 15)):
            self.assertAlmostEqual(center(match), left + offset * half_pitch, delta=1)
        for value in ('S/N DIN-TEST', 'SFP+', 'RJ45', 'fiber-4', 'copper-8', 'PoE'):
            self.assertIn(value, text)
        self.assertRegex(lines[fiber_y + 2], r'\b10G\b')
        self.assertRegex(lines[copper_y + 2], r'\b1G\b')
        self.assertIn('5.5 W', lines[copper_y + 3])
        self.assertNotIn('9.7 W', text)
        # A landscape panel and the neighbouring device card still fit on a 128-column console.
        narrower = board.frame(data, 128, 38, now=102, view='desk').plain()
        for label in ('GE8', '10GE4', 'DEVICE CARD'):
            self.assertIn(label, narrower)
        self.assertNotIn('PORT PAGE', narrower)

    def test_short_tty_pages_the_industrial_panel_horizontally_with_offline_switches(self):
        din = industrial()
        din['blocks'][0]['ports'][7].update(link_up=False, watts=52.7)
        west = switch('west', bank('RJ45', 1, [port(1, endpoint='west-peer')]))
        spare = switch('spare', bank('RJ45', 1, [port(1, endpoint='stale-peer')]), online=False)
        data = dict(generated_at=100, switches=[din, west, spare, switch('offline-b', online=False)],
                    modules=[example()['modules'][0]])
        for cols in (60, 100):
            for offset, expected_ge, expected_optics in ((0, (1, 2, 3, 4), (1,)), (2, (5, 6, 7, 8), (2, 3, 4))):
                with self.subTest(cols=cols, offset=offset):
                    screens = [board.frame(data, cols, 24, now=102, view='map', switch_offset=offset, step=step).plain()
                               for step in range(20)]
                    lines = screens[0].splitlines()
                    fiber_y = next(row for row, line in enumerate(lines) if re.search(r'\b10GE[1-4]\b', line))
                    copper_y = next(row for row, line in enumerate(lines) if re.search(r'\bGE[1-8]\b', line))
                    self.assertLess(fiber_y, copper_y)
                    self.assertEqual(re.findall(r'\bGE([1-8])\b', lines[copper_y]), list(map(str, expected_ge)))
                    self.assertEqual(re.findall(r'\b10GE([1-4])\b', lines[fiber_y]), list(map(str, expected_optics)))
                    for label in ('OFFLINE / spare', 'OFFLINE / offline-b', 'S/N DIN-TEST', 'Next: west', '[ ] switches',
                                  f'PORT PAGE {offset // 2 + 1}/2'):
                        self.assertIn(label, screens[0])
                    self.assertNotIn('stale-peer', screens[0])
                    if cols == 100:
                        card_x = next(line.index('DEVICE CARD') for line in lines if 'DEVICE CARD' in line)
                        self.assertIn('wlanpi-fd3', '\n'.join(line[card_x-1:] for line in lines))
                    for value in (('copper-1', 'fiber-1', '5.5 W', '10G') if offset == 0 else
                                  ('copper-8', 'fiber-4', 'Down', '52.7 W')):
                        self.assertTrue(any(re.search(r'\b' + re.escape(value) + r'\b', screen) for screen in screens), value)
                    self.assertFalse(any('9.7 W' in screen for screen in screens))
        self.assertIn('west-peer', board.frame(data, 60, 24, now=102, view='desk', switch_offset=1).plain())
        data['switches'] = [din]
        previous = board.frame(data, 60, 24, now=102, view='desk', switch_offset=-1).plain()
        self.assertIn('PORT PAGE 2/2', previous)
        self.assertIn('[ ] port pages', previous)

    def test_offline_switch_does_not_offer_a_second_page_or_repeat_its_outage(self):
        spare = switch('unplugged', bank('RJ45', 1, [port(1, endpoint='old-port')]), online=False)
        live = switch('stand', bank('RJ45', 1, [port(1, endpoint='live-port')]))
        data = dict(generated_at=100, switches=[spare, live], modules=[])
        for view in ('desk', 'map', 'auto'):
            for tick, offset in ((0, 0), (1, 1), (2, -1)):
                labels = [s for s,_ in self.draw(data, view=view, tick=tick, switch_offset=offset)[1]]
                self.assertIn('live-port', labels)
                self.assertNotIn('old-port', labels)
                self.assertEqual([s for s in labels if 'offline' in s.lower()], ['Offline'])
                self.assertNotIn('[ ]', labels)
                self.assertFalse(any('Switch 2 / 2' in s for s in labels))
        spare['answering'] = True
        for tick, endpoint in ((0, 'old-port'), (1, 'live-port')):
            labels = dict(self.draw(data, view='map', tick=tick)[1])
            self.assertIn(endpoint, labels)
            self.assertIn('[ ]', labels)
            self.assertNotIn('Offline', labels)

    def test_offline_switch_with_cached_ports_only_shows_one_identifying_row(self):
        sw = catalyst(24)
        sw.update(answering=False, name='disconnected', serial='DIN-OFFLINE')
        data = dict(generated_at=100, switches=[sw], modules=[])
        _, painted = self.draw(data,view='map')
        labels = dict(painted)
        self.assertIn('Offline',labels)
        self.assertIn(sw['model'], labels)
        self.assertIn('S/N DIN-OFFLINE', labels)
        self.assertNotIn('fiber-1',labels)
        text = board.frame(data,160,40,now=102,view='desk').plain()
        row = next(line for line in text.splitlines() if 'disconnected' in line)
        self.assertIn(sw['model'],row)
        self.assertIn('DIN-OFFLINE',row)
        self.assertNotIn('fiber-1',text)
        sw['answering'] = True
        self.assertIn('fiber-1',dict(self.draw(data,view='map')[1]))

    def test_usb_module_card_and_progress_survive_an_outage_of_all_switches(self):
        data = example()
        data.update(switches=[switch("disconnected", online=False)], recognized=[])
        data["modules"][0].update(port="USB / port unknown")
        for view in ("desk", "auto", "map"):
            with self.subTest(view=view):
                _, items = self.draw(data, view=view)
                labels = dict(items)
                for label in ("Offline", "Device card", "Devices on the stand", "63%", "wlanpi-fd3"):
                    self.assertIn(label, labels)
                self.assertNotIn("Switch ports", labels)
                self.assertLess(labels["Devices on the stand"][0], labels["Device card"][0])

    def test_emmc_wear_and_slow_write_reach_graphic_and_text_cards(self):
        data = example()
        row = data["modules"][0]
        row.update(slow_write=True, speed=3*1048576)
        row["hardware"].update(emmc="32 GB (detected)", wear="80-90%", flash="MLC (inferred)", wear_level="critical")
        for size in ((1280, 720), (1920, 1080)):
            _, items = self.draw(data, size=size, view="engineer")
            self.assertIn("Slow write", dict(items))
            self.assertTrue(any("life used 80-90%" in text for text, _ in items))
        self.assertEqual("warn", self.graphics.tone(row))
        self.assertIn("SLOW WRITE", board.frame(data, 160, 40, view="engineer", now=102).plain())
        self.assertIn("life used 80-90%", " ".join(board.hardware_lines(row)))
        row["hardware"].update(wear="70-80%", wear_level="high")
        self.assertIn("eMMC Critical", " ".join(board.hardware_lines(row)))
        row["hardware"]["reserve"] = "Urgent"
        self.assertNotIn("eMMC Critical", " ".join(board.hardware_lines(row)))

    def test_emmc_badge_uses_the_worse_reading_and_does_not_replace_the_phase(self):
        data = example()
        row = data["modules"][0]
        row.update(slow_write=True, speed=3*1048576)
        seen = []
        original = self.graphics.Painter.chip

        def capture(painter, x, y, value, tone="muted", *args, **kwargs):
            if value == "eMMC":
                seen.append(tone)
            return original(painter, x, y, value, tone, *args, **kwargs)

        with patch.object(self.graphics.Painter, "chip", capture):
            for level, reserve, expected in [(None, None, None), ("normal", None, "good"),
                                             ("unknown", None, "muted"), ("warning", None, "warn"),
                                             ("high", "Warning", "local"), ("critical", None, "bad"),
                                             ("high", "Urgent", "bad"), ("normal", "Urgent", "bad")]:
                row["hardware"].update(wear_level=level, reserve=reserve)
                for view in ("desk", "engineer"):
                    seen.clear()
                    _, items = self.draw(data, size=(1280,720), view=view, palette="neutral")
                    self.assertIn("Slow write", dict(items))
                    self.assertEqual(set(seen), {expected} if expected else set())

    def test_text_engineer_card_does_not_show_stale_port_readings(self):
        data = example()
        observed = dict(name="neighbor", state="quiet", port="sw Gi0/1", port_id="s:p1", detail="Link only")
        cached_port = port(1, port_id="s:p1", speed=1000, link_up=True, poe_state="delivering", watts=6.5)
        sw = switch("sw", bank("RJ45", 1, [cached_port]))
        data.update(switches=[sw], modules=[], recognized=[], unknown=[observed])
        self.assertIn("6.5 W", board.frame(data, 160, 40, view="engineer", now=102).plain())
        sw["answering"] = False
        self.assertNotIn("6.5 W", board.frame(data, 160, 40, view="engineer", now=102).plain())

    def test_port_rate_shares_the_link_row_and_keeps_its_unit(self):
        data = example()
        writer = data["modules"][0]
        writer.update(speed=25.5*1048576)
        verifier = dict(writer, serial="s2", phase="verify", speed=94.3*1048576, name="second")
        slow = dict(writer, serial="s3", speed=4.2*1048576, name="third")
        data["modules"].extend([verifier, slow])
        rack = huawei_rack()
        rack["blocks"].append(bank("STACK", 2, [dict(number=n, name=f"10GE1/0/{n}") for n in (5, 6)]))
        for sw, view in [(industrial(), "desk"), (catalyst(24), "map"), (rack, "map")]:
            data["switches"] = [sw]
            ports = sw["blocks"][0]["ports"]
            for port, module, watts in zip(ports, data["modules"], [4.1, 4.2, 4.3]):
                port.update(state="module", serials=[module["serial"]], link_up=True,
                            speed=100 if module is slow else 1000, watts=watts)
                module["port"] = sw["name"] + " " + port["name"]
            for size in [(1280, 720), (1920, 1080), (3840, 2160)]:
                with self.subTest(model=sw["model"], size=size, view=view):
                    _, items = self.draw(data, size=size, view=view)
                    labels = dict(items)
                    self.assertIn("M = MiB/s", labels)
                    for rate, watts, link in (("25.5M", "4.1 W", "1G"), ("94.3M", "4.2 W", "1G"),
                                              ("4.2M", "4.3 W", "100M")):
                        rx, ry = labels[rate]
                        px, py = labels[watts]
                        self.assertIn((link, (px, ry)), items)
                        self.assertGreater(rx, px)
                        self.assertLess(ry, py)

    def test_fiber_only_transfer_also_shows_the_rate_key(self):
        for sw in (huawei_rack(), catalyst(48)):
            port = sw["blocks"][4]["ports"][0]
            port.update(state="module", serials=["s1"], link_up=True, speed=1000)
            _, items = self.draw(dict(example(), switches=[sw]), view="map")
            self.assertIn("25.0M", dict(items))
            self.assertIn("M = MiB/s", dict(items))

    def test_port_rate_requires_one_active_module_on_a_live_link(self):
        data = example()
        target = data["switches"][1]["blocks"][0]["ports"][0]
        module = data["modules"][0]
        for changes, device in [(dict(link_up=False), {}), (dict(link_up=None), {}),
                                (dict(serials=["s1", "absent"]), {}), ({}, dict(state="stale")),
                                ({}, dict(phase="firstboot")), ({}, dict(speed=None))]:
            target.update(dict(serials=["s1"], link_up=True, speed=1000) | changes)
            data["modules"] = [dict(module, **device)]
            _, items = self.draw(data, view="desk")
            self.assertNotIn("25.0M", dict(items))
            self.assertNotIn("M = MiB/s", dict(items))

    def test_text_port_rates_leave_link_and_poe_readings_intact(self):
        data = example()
        for sw in (industrial(), data["switches"][1]):
            data["switches"] = [sw]
            sw["blocks"][0]["ports"][0].update(state="module", serials=["s1"], link_up=True, speed=1000, watts=4.2)
            text = board.frame(data, 160, 40, now=102, view="desk").plain()
            for word in ("25.0M", "1G", "4.2 W"):
                self.assertIn(word, text)

    def test_front_panel_shows_each_endpoint_with_independent_link_and_poe_rows(self):
        ports = [
            port(21, "module", ["s1"], endpoint="writer", link_up=False, speed=1000, poe_state="delivering", watts=6.5),
            port(22, endpoint="AP +2", link_up=True, speed=1000, poe_state="disabled", watts=0),
            port(23, endpoint="bridge", link_up=True, poe_state="delivering"),
            port(24, endpoint=None, link_up=None, watts=0),
            port(25, endpoint="relay", link_up=False, poe_state="fault"),
            port(26, endpoint="tester", link_up=False, poe_state="test"),
            port(27, endpoint=None, link_up=False, poe_state="searching"),
            port(28, endpoint=None, link_up=True),
        ]
        data = example()
        data["switches"] = [switch("bench", bank("Copper", 2, ports))]
        for size in ((1920, 1080), (3440, 1440)):
            with self.subTest(size=size):
                frame, items = self.draw(data, size, view="desk")
                positions = dict(items)
                dx = positions["23"][0] - positions["21"][0]
                dy = positions["22"][1] - positions["21"][1]
                for n, endpoint, link, poe in ((21, "writer", "Down", "6.5 W"), (22, "AP +2", "1G", "Off"),
                                                (23, "bridge", "Up", "On"), (24, "—", "?", "?"),
                                                (25, "relay", "Down", "Fault"), (26, "tester", "Down", "Test"),
                                                (27, "—", "Down", "Idle"), (28, "No ID", "Up", "?")):
                    x, y = positions[str(n)]
                    labels = [(word, xy) for word, xy in items if x <= xy[0] < x+dx-3 and y < xy[1] < y+dy-3]
                    self.assertEqual([word for word, _ in labels], [endpoint, link, poe], f"port {n}")
                    (_, ey), (lx, ly), (px, py) = [xy for _, xy in labels]
                    self.assertTrue(y < ey < ly < py)
                    self.assertEqual(lx, px)
                    if n == 22:
                        # A link glyph is painted to the left of the speed. Its pixels
                        # stay within this socket even when adjacent sockets disagree.
                        patch = frame.crop((x, ly-10, lx-2, ly+10))
                        self.assertIn((138, 212, 173), set(patch.getdata()))
                    if n == 21:
                        patch = frame.crop((x, py-10, px-2, py+10))
                        self.assertIn((235, 191, 114), set(patch.getdata()))
                for legend in ("Ethernet link", "PoE", "? No reading", "— No device seen"):
                    self.assertIn(legend, positions)

    def test_older_snapshots_match_devices_to_their_own_physical_ports(self):
        data = example()
        data["modules"][0].update(name="writer", hostname="writer")
        data["host"] = "local-box"
        data["recognized"][0].update(name="verified", port="assembly-west Gi0/32")
        data["unknown"] = [dict(name="camera", port="assembly-west Gi0/33", state="unrecognized"),
                           dict(name="wrong-box", port="Gi0/38", state="unrecognized")]
        data["switches"][1]["blocks"] = [bank("Copper", 2, [
            port(31, "module", ["s1"]), port(32, "recognized"), port(33, "unrecognized"), port(34, "uplink", server=True),
            port(35, "uplink", station={"host": "peer-box"}), port(36, "free"),
            port(37, "unrecognized", endpoint=None), port(38, "unrecognized"),
        ])]
        data["unknown"].append(dict(name="obsolete", port="assembly-west Gi0/37", state="unrecognized"))
        _, items = self.draw(data, view="desk")
        positions = dict(items)
        dy = positions["32"][1] - positions["31"][1]
        for n, name in ((31, "writer"), (32, "verified"), (33, "camera"), (34, "local-box"),
                        (35, "peer-box"), (36, "—"), (37, "No ID"), (38, "No ID")):
            x, y = positions[str(n)]
            self.assertIn(name, [word for word, (px, py) in items if px == x and y < py < y+dy])

        # Identical hostnames and interface names on two switches make even a
        # fully qualified legacy observation ambiguous. Neither tile claims it.
        data["switches"][0] = switch("assembly-west", bank("Copper", 1, [port(33, "unrecognized")]))
        _, items = self.draw(data, view="desk")
        x, y = dict(items)["33"]
        self.assertNotIn("camera", [word for word, (px, py) in items if px == x and y < py < y+dy])

    def test_switch_serials_identify_the_online_panel_and_the_offline_rows(self):
        data = example()
        data["switches"][0].update(name="assembly", serial="EAST0042")
        data["switches"][1].update(name="assembly", serial="WEST0088", answering=False)
        _, items = self.draw(data, view="desk")
        captions = [word for word, _ in items]
        self.assertEqual(captions.count("S/N EAST0042"), 1)
        self.assertEqual(captions.count("S/N WEST0088"), 1)
        self.assertIn("S/N unavailable", captions)
        self.assertEqual(captions.count("Offline"), 2)
        positions = dict(items)
        self.assertLess(positions["S/N WEST0088"][1], positions["S/N unavailable"][1])
        self.assertLess(positions["S/N unavailable"][1], positions["S/N EAST0042"][1])

    def test_long_endpoint_keeps_its_additional_device_count_inside_the_tile(self):
        data = example()
        ports = [port(i, endpoint=("west-assembly-cell-" * 5 + " +12") if i == 41 else None) for i in range(41, 57)]
        data["switches"] = [switch("assembly", bank("Copper", 2, ports))]
        first, items = self.draw(data, now=0, view="desk")
        moving, _ = self.draw(data, now=4, view="desk")
        positions = dict(items)
        x, y = positions["41"]
        other_x = positions["43"][0]
        other_y = positions["42"][1]
        tail = [(word, xy) for word, xy in items if x <= xy[0] < other_x and y < xy[1] < other_y]
        self.assertTrue(any(word == "+12" for word, _ in tail))
        count_x, count_y = positions["+12"]
        badge = (count_x-20, count_y-7, count_x+1, count_y+7)
        name = (x, count_y-7, count_x-24, count_y+7)
        self.assertTrue(first.crop(name).tobytes() != moving.crop(name).tobytes())
        self.assertEqual(first.crop(badge).tobytes(), moving.crop(badge).tobytes())

    def test_overflowing_hostname_moves_by_pixels_and_keeps_the_other_device_badge_fixed(self):
        def tile(at):
            p = self.graphics.Painter((1600, 900), "warm", at)
            self.graphics.endpoint_label(p, 20, 30, "wlanpi-warehouse-rack12-sensor-a17 +3", 106, "fg")
            return p.image.crop((20, 16, 126, 44))

        a, b = tile(3.00), tile(3.08)
        self.assertTrue(a.tobytes() != b.tobytes())
        self.assertEqual(a.crop((88,0,106,28)).tobytes(), b.crop((88,0,106,28)).tobytes())
        self.assertTrue(any(a.crop((8+dx,0,75+dx,28)).tobytes() == b.crop((8,0,75,28)).tobytes()
                            for dx in (1,2,3)), "The same glyphs should advance by pixels within their lane")

    def test_dense_bank_keeps_measured_watts_and_unknown_identity_readable(self):
        ports = [port(i, link_up=True, speed=1000, poe_state="delivering", watts=23.7) for i in range(21, 41)]
        ports[0]["endpoint"] = "west-repair-station"
        data = {"switches": [switch("assembly", bank("Copper", 2, ports))]}
        first, items = self.draw(data, now=0, view="desk")
        moving, _ = self.draw(data, now=3, view="desk")
        labels = [word for word, _ in items]
        self.assertEqual(labels.count("23.7 W"), 20)
        self.assertEqual(labels.count("No ID"), 19)
        x, y = dict(items)["21"]
        lower = dict(items)["22"][1]
        name_row = (x, y+9, dict(items)["23"][0]-12, lower-10)
        self.assertTrue(first.crop(name_row).tobytes() != moving.crop(name_row).tobytes())

    def test_station_hostnames_fit_an_eight_column_faceplate_without_scrolling(self):
        ports = [port(i) for i in range(21, 37)]
        ports[0].update(endpoint="lab-station-1")
        ports[1].update(endpoint="lab-station-2")
        data = {"switches": [switch("assembly", bank("Copper", 2, ports))]}
        _, items = self.draw(data, size=(1920, 1080), view="desk")
        self.assertIn("lab-station-1", dict(items))
        self.assertIn("lab-station-2", dict(items))

    def test_bank_pages_follow_serial_even_if_other_switch_uses_same_interface(self):
        data = example()
        cards = data["modules"] + data["recognized"]
        cards[0] = dict(cards[0], port="Gi0/1")  # older short label
        overview = self.graphics.PortMap(data["switches"], cards, columns=2)
        self.assertEqual(overview.owner(cards[0]), (1, "Gi0/1"))
        self.assertEqual(overview.owner(cards[1]), (1, "Gi0/2"))  # marked sensors have no serial
        self.assertEqual(overview.page(cards[0], 2, 0, 0), 1)
        self.assertEqual(overview.page(cards[0], 2, 0, 1), 2)  # next bank of the same switch
        self.assertEqual(overview.page(cards[0], 2, 0, -1), 0)
        self.assertEqual([overview.page(cards[0], 2, tick, 0) for tick in range(2, 5)], [0, 1, 2])
        self.assertNotIn(2, [index for index, groups in overview.pages])
        self.assertIsNone(overview.owner({"port": "Gi0/1"}))

    def test_large_physical_banks_keep_every_column_in_wire_order(self):
        ports = [port(i) for i in range(1, 49)]
        uplinks = [port(i) for i in range(49, 53)]
        plan = self.graphics.PortMap([switch("c9200", bank("RJ45", 2, ports), bank("SFP+", 1, uplinks))], [], columns=5)
        numbers = [p["number"] for _, groups in plan.pages for group in groups for p in group["ports"]]
        self.assertEqual(numbers, list(range(1, 53)))
        for _, groups in plan.pages:
            for group in groups:
                if group["label"] == "RJ45":
                    self.assertEqual(group["rows"], 2)
                    self.assertEqual(group["ports"][0]["number"] % 2, 1)
        self.assertEqual({plan.page(None, 0, t, 0) for t in range(len(plan.pages))}, set(range(len(plan.pages))))

    def test_lower_uplinks_and_odd_even_rows_have_physical_positions(self):
        data = example()
        data["switches"] = [switch("rack", bank("PANEL", 2, [port(n) for n in (11, 12, 13, 14)]),
                                  bank("SFP", 1, [port(81), port(82)]))]
        _, items = self.draw(data, view="desk")
        xy = dict(items)
        self.assertEqual(xy["11"][0], xy["12"][0])
        self.assertEqual(xy["11"][1], xy["13"][1])
        self.assertEqual(xy["12"][1], xy["81"][1])
        self.assertLess(xy["11"][0], xy["13"][0])
        self.assertLess(xy["13"][0], xy["81"][0])

    def test_auto_diagnostics_show_saved_evidence_and_action(self):
        data = example()
        m = data["modules"][0]
        m.update(phase="failed", state="fail", percent=None, detail="Writing stopped",
                 diagnostics=dict(source="USB", received_at=70, title="Write I/O error", facts=dict(temperature_mc=48100, throttled="0x0"),
                                  issues=[{"evidence":"mmcblk0 reported an I/O error", "advice":"Inspect storage"}]))
        _, items = self.draw(data)
        labels = "\n".join(text for text, _ in items)
        for word in ("Device diagnostics", "Hardware", "Write I/O error", "Saved snapshot", "USB", "32s ago",
                     "48.1", "0x0", "Reported steps", "mmcblk0 reported an I/O error", "Inspect storage", "Failed"):
            self.assertIn(word, labels)
        m.update(state="stale", phase="write")
        labels = "\n".join(text for text, _ in self.draw(data)[1])
        self.assertIn("No report", labels)

    def test_done_reports_result_instead_of_waiting_and_keeps_diagnostic_advice(self):
        data = example()
        m = data["modules"][0]

        def labels():
            return " ".join(text for text, _ in self.draw(data, view="engineer")[1])

        m.update(phase="firstboot", steps=["write", "verify", "firstboot"])
        self.assertIn("Wait for the configured checks", labels())
        m.update(phase="done", state="ok", percent=100, os_state="running", detail=None)
        done = labels()
        self.assertNotIn("Wait for", done)
        self.assertIn("RESULT", done)
        self.assertIn("The OS reported a successful first boot.", done)
        m.update(os_state=None, steps=["write", "verify"])
        self.assertIn("Provisioning complete.", labels())
        self.assertNotIn("successful first boot", labels())
        m.update(diagnostics={"issues": [{"advice": "Check the power supply."}]})
        self.assertIn("Check the power supply.", labels())

    def test_verifying_is_teal_on_tiles_and_cards_and_does_not_hide_warnings(self):
        data = example()
        m = data["modules"][0]
        port = data["switches"][1]["blocks"][0]["ports"][0]
        for phase, key in [("write", "run"), ("verify", "verify")]:
            m.update(phase=phase)
            self.assertEqual(self.graphics.tone(m), key)
            self.assertEqual(board.port_mark(port, [m])[1], key)
            for palette in ("warm", "warm-light", "neutral", "neutral-light"):
                frame, _ = self.draw(data, palette=palette, view="desk")
                colors = self.graphics.LIGHT if palette.endswith("-light") else self.graphics.DARK
                self.assertIn(self.graphics.ImageColor.getrgb(colors[self.graphics.TINT[key]]), set(frame.getdata()))
        m.update(state="stale")
        self.assertEqual(self.graphics.tone(m), "warn")
        m.update(state="fail")
        self.assertEqual(self.graphics.tone(m), "bad")

    def test_running_diagnostics_separate_the_ink_of_the_phase_progress_and_serial(self):
        original = self.graphics.Painter.paint_label

        for size in ((1024, 576), (1280, 720), (1600, 900), (1920, 1080)):
            for phase, caption in (("write", "Writing"), ("verify", "Verifying")):
                with self.subTest(size=size, phase=phase):
                    data = example()
                    data["modules"][0].update(phase=phase, serial="10000000demo")
                    ink = {}

                    def capture(painter, xy, value, px, weight, color, anchor):
                        _, top, _, bottom = self.graphics.face(px, weight).getbbox(value, anchor=anchor)
                        ink[value] = (xy[1] + top, xy[1] + bottom)
                        return original(painter, xy, value, px, weight, color, anchor)

                    with patch.object(self.graphics.Painter, "paint_label", capture):
                        self.draw(data, size=size, view="engineer", palette="warm-light")

                    title = ink[caption]
                    progress = next(ink[line] for line in ink if line.startswith("63% ·"))
                    serial = next(ink[line] for line in ink if "S/N 10000000demo" in line)
                    self.assertGreaterEqual(progress[0] - title[1], 3)
                    self.assertGreaterEqual(serial[0] - progress[1], 3)

    def test_diagnostics_use_real_device_icons_and_show_station_brand_on_demand(self):
        data = example()
        data["modules"] = []
        data["recognized"] = []
        ports = data["switches"][1]["blocks"][0]["ports"]
        ports[2].update(port_id="local", endpoint=data["host"])
        ports[3].update(port_id="peer", endpoint="wlanpi-peer")
        data["unknown"] = [dict(state="unrecognized", name="Network device", port="assembly-west Gi0/5")]

        with patch.object(self.graphics.Painter, "symbol", autospec=True,
                          side_effect=self.graphics.Painter.symbol) as symbols:
            self.draw(data, view="engineer")
        self.assertTrue(any(args[1] == "rj" and args[3] > 290 and self.graphics.icon(args[1], 23).getbbox()
                            for args, _ in symbols.call_args_list))

        for index, peer in ((1, False), (2, True)):
            with self.subTest(peer=peer):
                captions = [label for label, _ in self.draw(data, view="engineer", selected=index)[1]]
                self.assertNotIn("Other station" if peer else "This station", captions)
                with patch.object(self.graphics.Painter, "mark", autospec=True,
                                  side_effect=self.graphics.Painter.mark) as marks:
                    _, items = self.draw(data, view="engineer", selected=index, paused=True)
                self.assertIn("Other station" if peer else "This station", [label for label, _ in items])
                self.assertTrue(any(args[2] > 260 and kwargs.get("peer") is peer
                                    for args, kwargs in marks.call_args_list))

    def test_flow_follows_selected_card_and_makes_room_for_six_on_ultrawide(self):
        data = example()
        m = data["modules"][0]
        data["modules"] = [dict(m, name="Device-%d" % n, serial=str(n)) for n in range(7)]
        data["recognized"] = []
        for size, count, selected, visible in [((1600, 900), 4, 0, range(4)), ((1600, 670), 6, 0, range(6)),
                                              ((1600, 670), 1, 6, [6])]:
            _, items = self.draw(data, size, view="flow", selected=selected)
            self.assertEqual([label for label, _ in items if label.startswith("Device-")],
                             ["Device-%d" % n for n in visible])

    def test_freshness_dot_matches_the_footer_without_a_header_caption(self):
        for at, generated, tone, has_warning in [(110, 100, "good", False), (112, 100, "bad", True),
                                                (112, None, "bad", True)]:
            with (self.subTest(generated=generated, at=at),
                  patch.object(self.graphics.Painter, "rect", autospec=True,
                               side_effect=self.graphics.Painter.rect) as rect):
                _, items = self.draw(dict(example(), generated_at=generated), now=at)
                labels = [label for label, _ in items]
                self.assertFalse(any(label.startswith(("Updated ", "Awaiting snapshot")) for label in labels))
                self.assertEqual(has_warning, any(label.startswith("Data stale") for label in labels))
                dots = [args[5] for args, kwargs in rect.call_args_list
                        if len(args) > 5 and args[2] < 60 and args[3] <= 10 and args[4] <= 10
                        and kwargs.get("radius") == 4]
                self.assertEqual([tone], dots)

    def test_palette_auto_missing_snapshot_and_footer_on_smaller_screen(self):
        for style, want in (("warm", "#161412"), ("neutral", "#121214"), ("warm-light", "#f8f5f0"), ("neutral-light", "#f5f5f7")):
            data = {"hdmi_auto_mode": True, "display_auto_mode": "light" if "light" in style else "dark"}
            frame, items = self.draw(data, (1024, 576), palette=style.split("-")[0])
            self.assertEqual(frame.getpixel((1, 120)), tuple(bytes.fromhex(want[1:])))
            labels = "\n".join(label for label, _ in items)
            self.assertIn("Data stale", labels)
            self.assertIn("No managed switch", labels)
            self.assertIn("Alt+F8", labels)
            self.assertTrue(all(0 <= y < 576 for _, (_, y) in items))

    def test_unrecognized_has_a_count_and_its_own_card_without_a_run(self):
        data = example()
        data.update(modules=[], recognized=[], counts={}, switches=[switch("rack", bank("RJ45", 2, [
            port(1, "unrecognized"), port(2, "quiet")]))],
            unknown=[dict(state="quiet", name="quiet port", port="rack Gi0/2"),
                     dict(state="unrecognized", name="test-ap", port="rack Gi0/1", mac="02:00:00:00:00:42")])
        for view in ("desk", "map", "flow", "engineer"):
            with self.subTest(view=view):
                _, items = self.draw(data, view=view, selected=1 if view == "engineer" else 0,
                                     show_device_card=view != "map")
                labels = [word for word, _ in items]
                self.assertIn("UNR", [word for word, (_, y) in items if y < 160])
                self.assertIn("Unrecognized", labels)
                self.assertIn("test-ap", labels)
                self.assertFalse(any("Cycle " in word or "Waiting for" in word for word in labels))
                if view == "map":
                    self.assertEqual(labels.count("Unrecognized"), 1)
                    self.assertIn("1 device · 1 link only", labels)
                    self.assertTrue(any("1 unrecognized · 1 link only" in line for line in labels))
                if view == "flow":
                    self.assertNotIn("quiet port", labels)
        data["unknown"].pop()
        _, items = self.draw(data, view="flow")
        self.assertNotIn("UNR", [word for word, _ in items])

    def test_unrecognized_quiet_and_verified_sensor_remain_distinct(self):
        data = example()
        data["modules"] = []
        data["unknown"] = [dict(state=s, name=s + " host", port="assembly-west Gi0/5", detail="LLDP data") for s in ("unrecognized", "quiet")]
        _, items = self.draw(data, view="desk")
        labels = "\n".join(label for label, _ in items)
        for word in ("Our sensor", "Unrecognized", "Link only", "LLDP data", "wlanpi-da2", "boot 1 of 20"):
            self.assertIn(word, labels)

    def test_shared_long_switch_name_keeps_switch_number_and_interface_together_on_the_card(self):
        data = example()
        prefix = "north-industrial-assembly-"*6
        data["switches"][0]["name"] = prefix+"east"
        data["switches"][1]["name"] = prefix+"west"
        data["modules"][0]["port"] = prefix+"west Gi0/1"
        for view in ("desk", "flow", "engineer"):
            with self.subTest(view=view):
                _, items = self.draw(data, size=(1280, 720), view=view)
                self.assertTrue(any("#2 · Gi0/1" in label for label, _ in items),
                                "The interface and its unique switch number must stay visible while the long name scrolls")

    def test_card_views_name_an_offline_switch_without_a_saved_panel(self):
        for view in ("flow", "engineer"):
            _, items = self.draw(view=view)
            self.assertIn("assembly-spare offline", dict(items))

    def test_partial_module_and_unnamed_switch_do_not_stop_rendering(self):
        data = {"modules":[{"serial":"s1"}], "switches":[switch(None, bank("Copper", 2, [port(1, "module", ["s1"])]))]}
        _, items = self.draw(data)
        self.assertIn("Device card", [text for text, _ in items])

    def test_route_displays_verbatim_ssid_and_distinguishes_signal_and_address(self):
        data = example()
        data["station"]["uplink"]["ssid"] = "Assembly / Floor 2"
        _, items = self.draw(data)
        labels = [text for text, _ in items]
        self.assertIn('Wi-Fi "Assembly / Floor 2"', labels)
        self.assertIn("-51 dBm", labels)
        self.assertIn("10.2.3.4", labels)

    def test_protected_first_admin_card_only_displays_setup_fields(self):
        frame, items = self.draw(setup={"code": "ABCD2345EFGH6723", "host": "192.0.2.5", "url": "http://192.0.2.5/setup"})
        labels = "\n".join(label for label, _ in items)
        for word in ("http://192.0.2.5/setup", "ABCD", "2345", "EFGH", "6723", "Set up this station"):
            self.assertIn(word, labels)
        for secret in ("assembly-west", "wlanpi-fd3", "Lab 78", "Line A"):
            self.assertNotIn(secret, labels)

    def test_rescue_uses_integer_black_white_modules_with_unbroken_quiet_zone(self):
        matrix = [[False] * 29 for _ in range(29)]
        for y in range(4, 25):
            for x in range(4, 25):
                matrix[y][x] = (x + y) % 2 == 0
        frame, items = self.draw(size=(1280,720), access=dict(matrix=matrix, ssid="Field rescue", password="ALongExamplePass"), remaining=37)
        labels = "\n".join(label for label, _ in items)
        for word in ("Field rescue", "ALongExamplePass", "37", "Scan"):
            self.assertIn(word, labels)
        self.assertNotIn("wlanpi-fd3", labels)
        # Find the pure black QR ink (the dark theme otherwise uses tinted colors).
        mask = frame.convert("L").point(lambda value: 255 if value == 0 else 0)
        x, y, right, bottom = mask.getbbox()
        step = (right-x)//21
        self.assertGreaterEqual(step, 5)
        self.assertEqual((right-x, bottom-y), (step*21, step*21))
        for row in range(29):
            for col in range(29):
                region = frame.crop((x+(col-4)*step, y+(row-4)*step, x+(col-3)*step, y+(row-3)*step))
                channel = 0 if matrix[row][col] else 255
                self.assertEqual(region.getextrema(), ((channel, channel),)*3)

    def test_second_ordinary_frame_reuses_glyph_shapes_and_text_measurements(self):
        draw = self.graphics.render_frame
        data, size = example(), (1600,900)
        first = draw(board,data,size,now=99)
        calls = []
        original_mask = ImageFont.FreeTypeFont.getmask2
        original_width = ImageFont.FreeTypeFont.getlength
        def mask(font, value, *args, **kwargs):
            calls.append("mask")
            return original_mask(font,value,*args,**kwargs)
        def width(font, value, *args, **kwargs):
            calls.append("width")
            return original_width(font,value,*args,**kwargs)
        with patch.object(ImageFont.FreeTypeFont,"getmask2",mask), patch.object(ImageFont.FreeTypeFont,"getlength",width):
            second = draw(board,data,size,now=99)
        self.assertEqual(first.tobytes(),second.tobytes())
        self.assertEqual(calls.count("mask"),0,"An unchanged label must not rasterize its font again")
        self.assertEqual(calls.count("width"),0,"An unchanged column must not measure its text again")

    def test_protected_text_is_rasterized_and_measured_afresh_on_each_reveal(self):
        matrix = [[False]*29 for _ in range(29)]
        cases = [
            (dict(access={"ssid":"Rescue private", "password":"a-password-12345", "matrix":matrix}, remaining=30),
             {"Rescue private","a-password-12345"}, {"Rescue private"}),
            (dict(setup={"url":"http://setup.local/setup","code":"ABCD2345EFGH6723"}),
             {"ABCD","2345","EFGH","6723"}, {"http://setup.local/setup"}),
        ]
        for options, secrets, measured in cases:
            with self.subTest(fields=secrets):
                draw = self.graphics.render_frame
                draw(board,{},(1600,900),now=100,**options)
                masks, lengths = set(), set()
                original_mask = ImageFont.FreeTypeFont.getmask2
                original_width = ImageFont.FreeTypeFont.getlength
                def mask(font, value, *args, **kwargs):
                    masks.add(value)
                    return original_mask(font,value,*args,**kwargs)
                def width(font, value, *args, **kwargs):
                    lengths.add(value)
                    return original_width(font,value,*args,**kwargs)
                with patch.object(ImageFont.FreeTypeFont,"getmask2",mask), patch.object(ImageFont.FreeTypeFont,"getlength",width):
                    draw(board,{},(1600,900),now=100,**options)
                self.assertTrue(secrets <= masks)
                self.assertTrue(measured <= lengths)

    def test_completed_cycle_caption_does_not_repeat_the_systemd_state_as_run_status(self):
        data = example()
        data["modules"][0].update(phase="done", state="ok", os_state="running", percent=None)
        _, items = self.draw(data,view="flow")
        labels = [text for text,_ in items]
        self.assertIn("Done",labels)
        self.assertIn("Cycle time",labels)
        self.assertNotIn("Cycle time · running",labels)

    def test_idle_cold_spare_shows_standby_instead_of_missing_measurements(self):
        data = example()
        data["station"]["standby_wifi"] = "wlan0"
        data["station"]["links"].append(dict(name="wlan0", kind="wifi", role="other", up=True))
        _, items = self.draw(data)
        labels = [text for text, _ in items]
        for text in ("BACKUP", "wlan0", "Standby", "-51 dBm"):
            self.assertEqual(labels.count(text), 1)
        for text in ("signal ?", "no IP"):
            self.assertNotIn(text, labels)

    def test_only_measured_management_wifi_uses_signal_quality_colors(self):
        data = example()
        data["station"]["links"].append(dict(name="wlan0",kind="wifi",role="other",up=True,ssid="Standby"))
        for dbm, expected in ((-67,"#8ad4ad"), (-68,"#ebbf72"), (-75,"#ebbf72"), (-76,"#faa69a"), (None,"#b6a99b")):
            with self.subTest(dbm=dbm):
                data["station"]["uplink"]["signal"] = dbm
                image, items = self.draw(data)
                samples = [(xy, text) for text,xy in items if text == "signal ?" or text.endswith(" dBm")]
                self.assertEqual(len(samples),2)
                for ((x,y), _), ink in zip(samples,(expected,"#b6a99b")):
                    swatch = image.crop((x,y-11,x+52,y+10))
                    self.assertIn(tuple(bytes.fromhex(ink[1:])),set(swatch.getdata()))
        data["station"]["links"][-1]["signal"] = -60
        image, items = self.draw(data)
        x,y = dict(items)["-60 dBm"]
        self.assertIn((182,169,155),set(image.crop((x,y-11,x+52,y+10)).getdata()))


if __name__ == "__main__":
    unittest.main()
