"""Bounded read-only CLI inventory shared by an approved UART and SSH."""
import re
import time

from serial_transfer import (HUAWEI_DEVICE_ESN, HUAWEI_ELABEL, HUAWEI_ESN, MORE,
                             VERSION_QUERIES, parse_prompt, screen_lines, serial_number, version_label)


def user_prompt(line):
    p = parse_prompt(line)
    return p if p and p.view in ("user", ">", "#") else None


def complete_inventory(result):
    return all(result.get(field) for field in ("hostname", "model", "version", "device_serial"))


class InventoryRead:
    def __init__(self, prompt, family=None):
        self.prompt = prompt
        self.family = family or prompt.family
        self.command = VERSION_QUERIES[self.family]
        self.remaining = [HUAWEI_DEVICE_ESN, HUAWEI_ELABEL, HUAWEI_ESN] if self.family == "huawei" else []
        self.result = {"hostname": prompt.host, "platform": None, "model": None, "version": None, "device_serial": None}
        self.rx = bytearray()
        self.pages = 0
        self.deadline = time.monotonic() + 40

    def send(self):
        return (self.command + "\r").encode("ascii")

    def feed(self, data):
        self.rx.extend(data)
        if time.monotonic() > self.deadline or len(self.rx) > 65536:
            raise ValueError("Inventory reply exceeded its limit.")
        lines = screen_lines(bytes(self.rx))
        tail = lines[-1].strip(" ")
        if re.fullmatch(MORE[self.family], tail, re.I):
            self.pages += 1
            if self.pages > 24:
                raise ValueError("Inventory pager limit reached.")
            self.rx.extend(b"\n")
            return b" "
        if tail != (f"<{self.prompt.host}>" if self.prompt.family == "huawei" else self.prompt.host + self.prompt.view):
            return b""
        output = "\n".join(lines[:-1])
        if self.command == VERSION_QUERIES[self.family]:
            platform = version_label(output, self.family)
            if not platform:
                raise ValueError("Unrecognized switch version response.")
            self.result["platform"] = platform
            if self.family == "huawei":
                model, release = platform.split(" · ", 1)
                self.result.update(model=model, version=release)
            else:
                version = re.search(r"^Cisco IOS[^\n]*?\bVersion\s+([A-Za-z0-9.()_-]{1,60})", output, re.I | re.M)
                model = re.search(r"^\s*Model number\s*:\s*([A-Z0-9-]+)\s*$", output, re.I | re.M)
                if not model:
                    model = re.search(r"^cisco\s+([A-Z0-9-]+)\s+\(", output, re.I | re.M)
                self.result.update(version=version[1] if version else None, model=model[1] if model else None)
        number = serial_number(self.command, output)
        if number:
            self.result["device_serial"] = number
        if self.remaining and not number:
            self.command = self.remaining.pop(0)
            self.rx.clear()
            return self.send()
        self.command = None
        self.rx.clear()
        return b""
