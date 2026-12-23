"""Schedule one device passport after each map tour and foreground newly failed runs."""
from collections import deque
from display_details import entries, record


def unrecognized(data):
    return [row for row in entries(data.get("unknown")) if row.get("state") == "unrecognized"]


def device_cards(data):
    """A link alone has no device to rotate through. Keep it in the port table and diagnostics."""
    return entries(data.get("modules")) + entries(data.get("recognized")) + unrecognized(data)


def passports(data, *, include_stations=False):
    """Observed endpoints remain separate from run counts and the production queue."""
    cards = entries(data.get("modules")) + entries(data.get("recognized")) + entries(data.get("unknown"))
    stations = []
    occupied = {c.get("port_id") for c in cards if c.get("port_id")}
    for switch in entries(data.get("switches")):
        if switch.get("answering") is False:
            continue
        for block in entries(switch.get("blocks")):
            for port in entries(block.get("ports")):
                key = port.get("port_id")
                if not key or key in occupied or port.get("serials"):
                    continue
                name = port.get("endpoint")
                station_kind = None
                down = port.get("state") == "free" or port.get("link_up") is False
                if down:
                    if port.get("poe_state") != "delivering":
                        continue
                    name = None
                    kind = "PoE without link" if port.get("link_up") is False else "Powered port"
                elif port.get("server") or port.get("station"):
                    if not include_stations:
                        continue
                    local = bool(port.get("server"))
                    station_kind = "local" if local else "peer"
                    kind = "This station" if local else "Other station"
                    name = name or (data.get("host") if local else record(port.get("station")).get("name"))
                elif name:
                    kind = "Network neighbor"
                else:
                    continue
                card = dict(port_id=key, port=f"{switch.get('name', '')} {port.get('name', '')}".strip(),
                            name=name or kind, state="port", phase=kind, detail=kind, registered=False)
                if station_kind:
                    card["station_kind"] = station_kind
                    stations.append(card)
                else:
                    cards.append(card)
    return cards + stations


def identity(card):
    return card.get("serial") or (card.get("port_id") or card.get("port"), card.get("mac") or card.get("name"))


AUTO_SLIDE_TYPES = ("map", "device", "diagnostics")


def auto_slide_types(snapshot):
    values = snapshot.get("hdmi_auto_slide_types")
    return (tuple(kind for kind in AUTO_SLIDE_TYPES if kind in values) if isinstance(values, list) else ()) or AUTO_SLIDE_TYPES


def visible_tour_tick(tick, device_slots, map_slots, cards, stops):
    """Translate the filtered tour into the card/bank positions used by the renderer."""
    if not device_slots and not map_slots:
        return tick
    lap, slot = divmod(tick, device_slots + map_slots)
    phase = slot if slot < device_slots else cards + (slot - device_slots)
    return lap * (cards + stops) + phase


def rotation_seconds(config, snapshot, view, tick, card_count, map_stops):
    if view == "engineer":
        field = "diagnostics_rotation"
    elif view == "map" or (
        view in ("auto", "desk") and (not card_count or tick % (card_count + map_stops) >= card_count)
    ):
        field = "map_rotation"
    else:
        return config["rotation"]

    seconds = record(snapshot.get("hdmi_slide_timings")).get(field)
    return seconds if type(seconds) is int and 5 <= seconds <= 60 else config["rotation"]


class PassportRotation:
    def __init__(self):
        self.failures = set()
        self.pending = deque()
        self.last_tour = 0
        self.previous = None
        self.check_ports = {}
        self.completed = {}

    def observe(self, cards):
        current = {(identity(c), c.get("started_at")) for c in cards if c.get("state") == "fail"}
        self.pending = deque(event for event in self.pending if event in current)
        previous_ports, self.check_ports = self.check_ports, {}
        self.completed.clear()
        for index, card in enumerate(cards):
            event = (identity(card), card.get("started_at"))
            if event in current and event not in self.failures and event not in self.pending:
                self.pending.append(event)
            if not card.get("serial") or not card.get("started_at"):
                continue
            port = previous_ports.get(event)
            if card.get("phase") == "firstboot" and card.get("state") == "run":
                self.check_ports[event] = card.get("port_id") or port
            elif port and not card.get("port_id") and card.get("phase") == "done" and card.get("state") == "ok":
                self.completed[port] = index
        self.failures = current

    def result_index(self, cards, index):
        """Prefer the fresh OS report for one automatic slide, never infer a live link."""
        if index is not None and self.completed:
            card = cards[index]
            if card.get("state") == "port" and card.get("phase") == "PoE without link":
                return self.completed.get(card.get("port_id"), index)
        return index

    def take(self, cards, tick, tour_length, periodic=True, *, continuous=False):
        keys = [identity(card) for card in cards]
        while self.pending:
            key, _ = self.pending.popleft()
            if key in keys:
                return keys.index(key)
        tour_due = tick > 0 and tick % max(1, tour_length) == 0 and tick != self.last_tour
        if not periodic or not keys or not (continuous or tour_due):
            return None
        self.last_tour = tick
        index = (keys.index(self.previous)+1) % len(keys) if self.previous in keys else 0
        self.previous = keys[index]
        return index
