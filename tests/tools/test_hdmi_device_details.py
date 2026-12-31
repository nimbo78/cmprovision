"""Public port and device card contracts shared with the touch panel."""
import sys
import unittest
from pathlib import Path
sys.path.insert(0, str(Path(__file__).resolve().parents[2] / 'tools'))

import display_details as details
from hdmi_rotation import PassportRotation, auto_slide_types, passports, rotation_seconds, visible_tour_tick


class CardDetailsTest(unittest.TestCase):
    def test_touch_card_keeps_wear_in_the_capacity_row_and_marks_a_previous_reading(self):
        hw = dict(emmc="32 GB (detected)", wear="40-50%", flash="MLC (inferred)")
        device = dict(hardware=hw, phase="write", slow_write=True)
        self.assertEqual("32 GB / life used 40-50% / ~MLC", dict(details.hardware_rows(device))["eMMC"])
        self.assertEqual("Slow write", dict(details.run_rows(device))["Phase"])
        hw.update(wear_saved=True, reserve="Urgent", emmc="Fitted; not detected")
        self.assertIn("last life used 40-50%", details.emmc_label(hw))
        self.assertIn("reserve urgent", details.emmc_label(hw))
        self.assertEqual("Not fitted (Lite)", details.emmc_label({"emmc":"Not fitted (Lite)"}))

    def test_life_colours_and_reserve_warnings(self):
        for level, ink in (("normal", "good"), ("warning", "warn"), ("high", "accent"), ("critical", "bad"), ("unknown", "muted")):
            self.assertEqual(ink, details.emmc_ink({"wear_level":level}))
        self.assertEqual("accent", details.emmc_ink({"wear_level":"high", "reserve":"Warning", "wear_warning":True}))
        self.assertEqual("bad", details.emmc_ink({"wear_level":"high", "reserve":"Urgent"}))
        self.assertEqual("bad", details.emmc_ink({"wear_level":"normal", "reserve":"Urgent"}))
        self.assertEqual("bad", details.emmc_ink({"wear_level":"critical", "reserve":"Warning"}))
        self.assertEqual("fg", details.emmc_ink({"emmc":"Not fitted (Lite)"}))

    def test_auto_skips_disabled_tour_slots_and_can_rotate_just_diagnostics(self):
        self.assertEqual(("map",), auto_slide_types({"hdmi_auto_slide_types": ["invalid", "map"]}))
        self.assertEqual(("map", "device", "diagnostics"), auto_slide_types({}))
        self.assertEqual([0, 1, 5, 6], [visible_tour_tick(t, 2, 0, 2, 3) for t in range(4)])
        self.assertEqual([2, 3, 4, 7], [visible_tour_tick(t, 0, 3, 2, 3) for t in range(4)])
        cards = [{"serial": "A"}, {"serial": "B"}]
        diagnostics = PassportRotation()
        self.assertEqual(0, diagnostics.take(cards, 0, 0, continuous=True))
        self.assertEqual(1, diagnostics.take(cards, 0, 0, continuous=True))

    def test_rotation_values_apply_to_fixed_views_and_fall_back_to_legacy_interval(self):
        config = {"rotation": 7}
        snapshot = {"hdmi_slide_timings": {"map_rotation": 40, "diagnostics_rotation": 25}}
        self.assertEqual(40, rotation_seconds(config, snapshot, "map", 0, 3, 4))
        self.assertEqual(7, rotation_seconds(config, snapshot, "flow", 5, 3, 4))
        self.assertEqual(25, rotation_seconds(config, snapshot, "engineer", 0, 3, 4))
        self.assertEqual(40, rotation_seconds(config, snapshot, "desk", 3, 3, 4))
        self.assertEqual(7, rotation_seconds(config, {}, "map", 0, 0, 0))
        snapshot["hdmi_slide_timings"]["map_rotation"] = True
        self.assertEqual(7, rotation_seconds(config, snapshot, "map", 0, 0, 0))

    def test_hardware_and_run_are_reported_not_assumed(self):
        sensor = dict(name="node", image="sensor.img", project="Factory", phase="write",
                      speed=2621440, eta=65, os_state="pending", hardware={"sku": "CM4104032 (inferred)"})
        self.assertIn(("SKU", "CM4104032 (inferred)"), details.hardware_rows(sensor))
        self.assertIn(("Image", "sensor.img"), details.run_rows(sensor))
        self.assertIn(("Rate", "2.5 MiB/s"), details.run_rows(sensor))
        self.assertIn(("ETA", "1:05"), details.run_rows(sensor))
        self.assertNotIn("ETA", dict(details.run_rows(dict(sensor, state="fail"))))
        self.assertFalse(details.has_run({"registered": False, "phase": "unregistered"}))
        self.assertFalse(details.has_run({"state":"recognized", "phase":"done"}))

    def test_transfer_rate_only_uses_measured_bytes_during_a_live_transfer(self):
        for phase in ("write", "verify"):
            row = dict(state="run", phase=phase, speed=2621440)
            self.assertEqual(details.transfer_rate(row), "2.5 MiB/s")
            for speed in (0, -1, True, None, "1000", 10 ** 400, float("inf"), float("nan")):
                self.assertEqual(details.transfer_rate(dict(row, speed=speed)), "")
            for state in ("stale", "fail", "ok"):
                self.assertEqual(details.transfer_rate(dict(row, state=state)), "")
        self.assertEqual(details.transfer_rate(dict(row, phase="firstboot")), "")
        self.assertEqual(details.transfer_rate(dict(speed=1000)), "")

    def test_compact_rate_uses_the_module_and_requires_an_unambiguous_port(self):
        port = dict(port_id="first", link_up=True, speed=100, serials=["s1"])
        row = dict(port_id="first", serial="s1", state="run", phase="write")
        for speed, caption in [(1, "<0.1M"), (2621440, "2.5M"), (117.4*1048576, "117M")]:
            self.assertEqual(details.transfer_rate(dict(row, speed=speed), port=port), caption)
        for changes in (dict(port_id="other"), dict(serial="other"), dict(state="ok"), dict(speed=0)):
            device = dict(row, speed=2621440) | changes
            self.assertEqual(details.transfer_rate(device, port=port), "")

    def test_diagnostics_include_when_and_how_and_the_next_action(self):
        sensor = {"diagnostics":{"source":"USB", "received_at":100, "issues":[
            {"title":"Storage missing", "advice":"Reseat the module"}]}}
        rows = details.diagnostic_rows(sensor, 165)
        self.assertIn(("Report", "USB · 1:05 ago"), rows)
        self.assertIn(("Next step", "Reseat the module"), rows)

    def test_physical_info_and_observations_leave_unreported_fields_empty(self):
        port = {"info":{"poe_class":0,"macs":["02:00:00:00:00:01"], "mac_count":3, "neighbors":[
            {"protocol":"lldp","name":"ap-lobby","address":"192.0.2.2","port":"eth0"}]}}
        self.assertIn(("PoE class", "0"), details.physical_rows(port, {"serial":"SW-A"}))
        self.assertIn(("Remote port", "eth0"), details.neighbor_rows(port))
        self.assertNotIn("RAM", dict(details.neighbor_rows(port)))
        self.assertNotIn("PoE class", dict(details.physical_rows({}, {})))

    def test_device_only_shows_the_matching_neighbors_management_address(self):
        port = {"info":{"neighbors":[{"name":"radio", "mac":"aa", "address":"192.0.2.1"},
                                     {"name":"radio", "port_mac":"bb", "address":"192.0.2.2"}]}}
        self.assertIn(("Management IP","192.0.2.1"), details.neighbor_rows(port))
        self.assertEqual("192.0.2.2", dict(details.observed_rows({"name":"radio", "mac":"bb"}, port))["Management IP"])
        self.assertNotIn("Management IP", dict(details.observed_rows({"name":"radio"}, port)))

    def test_rotation_visits_profiles_in_turn_and_interrupts_once_per_new_failure(self):
        cards = [dict(serial='A', state='ok'), dict(serial='B', state='run')]
        slides = PassportRotation()
        slides.observe(cards)
        self.assertIsNone(slides.take(cards, 0, 4))
        self.assertIsNone(slides.take(cards, 3, 4))
        self.assertEqual(0, slides.take(cards, 4, 4))
        self.assertIsNone(slides.take(cards, 4, 4))
        self.assertEqual(1, slides.take(cards, 8, 4))
        cards[1]['state'] = 'fail'
        slides.observe(cards)
        self.assertEqual(1, slides.take(cards, 8, 4))
        slides.observe(cards)
        self.assertIsNone(slides.take(cards, 8, 4))
        cards[1]['state'] = 'run'
        slides.observe(cards)
        cards[1]['state'] = 'fail'
        slides.observe(cards)
        self.assertEqual(0, slides.take(list(reversed(cards)), 9, 4))

    def test_auto_shows_completed_check_before_the_same_ports_temporary_link_loss(self):
        rotation = PassportRotation()
        board = dict(serial="test-board", started_at=100, state="run", phase="firstboot", port_id="p1")
        power = dict(state="port", port_id="p1", name="PoE without link", phase="PoE without link")
        rotation.observe([board])
        del board["port_id"]
        rotation.observe([board, power])
        self.assertEqual(1, rotation.result_index([board, power], 1))
        board.update(state="ok", phase="done")
        cards = [board, power, dict(power, port_id="p2")]
        rotation.observe(cards)
        self.assertEqual(0, rotation.result_index(cards, 1))
        self.assertEqual(2, rotation.result_index(cards, 2))
        self.assertEqual(1, rotation.result_index([board, dict(power, phase="Network neighbor")], 1))
        self.assertIsNone(rotation.result_index(cards, None))
        # A persistent power-only port is still available on the next poll.
        rotation.observe(cards)
        self.assertEqual(1, rotation.result_index(cards, 1))

    def test_auto_does_not_transfer_a_port_between_runs_or_displace_a_failure(self):
        rotation = PassportRotation()
        board = dict(serial="test-board", started_at=100, state="run", phase="firstboot", port_id="p1")
        rotation.observe([board])
        cards = [dict(board, started_at=101, state="ok", phase="done", port_id=None),
                 dict(state="port", port_id="p1", phase="PoE without link"),
                 dict(state="fail", serial="failed")]
        rotation.observe(cards)
        self.assertEqual(1, rotation.result_index(cards, 1))
        self.assertEqual(2, rotation.result_index(cards, rotation.take(cards, 0, 3)))

    def test_only_ports_with_evidence_get_an_extra_profile_and_runs_stay_separate(self):
        ports = [dict(name="Gi0/1", port_id="p1", serials=["A"]),
                 dict(name="Gi0/2", port_id="p2", poe_state="delivering", link_up=False, server=True, endpoint="old"),
                 dict(name="Gi0/3", port_id="p3", poe_state="searching", state="free", station={"name":"old"})]
        data = {"modules":[dict(serial="A")], "switches":[dict(name="sw",blocks=[dict(ports=ports)])]}
        selected = passports(data)
        self.assertEqual(2, len(selected))
        self.assertEqual("PoE without link", selected[1]["name"])
        self.assertFalse(details.has_run(selected[1]))
        self.assertEqual([{"serial":"A"}], data["modules"])

    def test_connected_stations_are_not_device_slides(self):
        ports = [dict(name="Gi0/1", port_id="p1", link_up=True, server=True, endpoint="local"),
                 dict(name="Gi0/2", port_id="p2", link_up=True, station={"name": "peer"}, endpoint="peer"),
                 dict(name="Gi0/3", port_id="p3", link_up=True, endpoint="access-point")]
        data = {"switches": [dict(name="sw", blocks=[dict(ports=ports)])]}
        self.assertEqual(["access-point"], [card["name"] for card in passports(data)])

    def test_simultaneous_failures_queue_once_and_a_disconnected_one_is_dropped(self):
        slides = PassportRotation()
        cards = [dict(serial=s, state="fail") for s in ("A","B","C")]
        slides.observe(cards)
        self.assertEqual(0, slides.take(cards, 0, 4))
        cards.pop(1)
        slides.observe(cards)
        self.assertEqual(1, slides.take(cards, 0, 4))
        self.assertIsNone(slides.take(cards, 0, 4))

    def test_lost_switch_drops_power_only_profiles_but_keeps_reporting_modules(self):
        sensor = dict(serial="USB-sensor", state="run")
        port = dict(name="Gi0/2", port_id="sw:2", poe_state="delivering", link_up=False)
        sw = dict(name="spare", answering=False, blocks=[dict(ports=[port])])
        data = dict(modules=[sensor], switches=[sw])
        self.assertEqual([sensor], passports(data))
        sw["answering"] = True
        self.assertEqual(["USB-sensor", None], [card.get("serial") for card in passports(data)])
        self.assertEqual("PoE without link", passports(data)[1]["name"])
