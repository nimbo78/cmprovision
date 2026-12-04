"""Network policy shared by console listeners and the settings controller."""
from dataclasses import dataclass
from ipaddress import IPv4Address, IPv4Network
import re


IFNAME = re.compile(r"[a-zA-Z0-9][a-zA-Z0-9_.-]{0,14}")
STAND_AND_RESCUE = (IPv4Network("172.20.0.0/16"), IPv4Network("192.168.240.0/24"))
NON_UNICAST = tuple(IPv4Network(prefix) for prefix in (
    "0.0.0.0/32", "127.0.0.0/8", "169.254.0.0/16", "224.0.0.0/4", "240.0.0.0/4",
))


class BindingUnavailable(ValueError):
    """The saved binding can be retried after a network change."""


@dataclass(frozen=True)
class ClientRange:
    first: IPv4Address
    last: IPv4Address

    @classmethod
    def parse(cls, rule):
        if not isinstance(rule, str):
            raise ValueError("Use an IPv4 address, CIDR prefix or first-last range.")
        if "-" in rule:
            start, end = rule.split("-", 1)
            first, last = IPv4Address(start.strip()), IPv4Address(end.strip())
            if first > last:
                raise ValueError("The first IPv4 address in a range must not exceed the last.")
            return cls(first, last)
        if "/" in rule:
            if not re.fullmatch(r"[0-9]|[12][0-9]|3[0-2]", rule.partition("/")[2]):
                raise ValueError("Use an IPv4 CIDR prefix length from 0 to 32.")
            network = IPv4Network(rule, strict=True)
            return cls(network.network_address, network.broadcast_address)
        address = IPv4Address(rule)
        return cls(address, address)

    def overlaps(self, network):
        return self.first <= network.broadcast_address and network.network_address <= self.last

    def within(self, network):
        return self.first in network and self.last in network


def unicast(value, blocked=()):
    if not isinstance(value, str):
        raise ValueError("Use explicit IPv4 addresses.")
    address = IPv4Address(value)
    if any(address in network for network in (*NON_UNICAST, *blocked)):
        raise ValueError("Use a permitted unicast management address.")
    return str(address)


def pair(interface, address, blocked=()):
    if not isinstance(interface, str) or not IFNAME.fullmatch(interface) or interface == "lo":
        raise ValueError("Choose a management interface.")
    return {"interface": interface, "address": unicast(address, blocked)}


def check_station(interface, addresses, clients, stand, rescue):
    if interface == stand:
        raise BindingUnavailable("The provisioning interface cannot host TCP consoles.")
    if rescue.get("active") and rescue.get("device") == interface:
        raise BindingUnavailable("The rescue access point interface cannot host TCP consoles.")
    rescue_net = IPv4Network(f"{rescue['address']}/24", strict=False) if rescue.get("address") else None
    blocked = (*STAND_AND_RESCUE, rescue_net) if rescue_net else STAND_AND_RESCUE
    if any(address in network for address in addresses for network in blocked):
        raise BindingUnavailable("The interface also carries a provisioning or rescue network.")
    if rescue_net and clients and all(client.within(rescue_net) for client in clients):
        raise BindingUnavailable(f"All configured clients are in the protected rescue network {rescue_net}.")
    return rescue_net
