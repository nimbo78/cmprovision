"""Network policy shared by console listeners and the settings controller."""
from ipaddress import IPv4Address, IPv4Network
import re


IFNAME = re.compile(r"[a-zA-Z0-9][a-zA-Z0-9_.-]{0,14}")
STAND_AND_RESCUE = (IPv4Network("172.20.0.0/16"), IPv4Network("192.168.240.0/24"))


class BindingUnavailable(ValueError):
    """The saved binding can be retried after a network change."""


def unicast(value, blocked=()):
    if not isinstance(value, str):
        raise ValueError("Use explicit IPv4 addresses.")
    address = IPv4Address(value)
    if (address.is_unspecified or address.is_loopback or address.is_link_local
            or address.is_multicast or address.is_reserved or any(address in net for net in blocked)):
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
    blocked = STAND_AND_RESCUE
    if rescue.get("address"):
        blocked += (IPv4Network(f"{rescue['address']}/24", strict=False),)
    if any(address in network for address in addresses for network in blocked):
        raise BindingUnavailable("The interface also carries a provisioning or rescue network.")
    if any(IPv4Address(client) in network for client in clients for network in blocked):
        raise BindingUnavailable("The client allowlist overlaps a provisioning or rescue network.")
