> **Language / Язык:** [English](provisioner-network.md) | [Русский](ru/provisioner-network.md)

# Provisioner Networking

## HTTPS for station management

On a fresh station, open the exact address shown on HDMI or FPMS, usually **https://station-name.local:8443/setup**. A key and certificate are generated on the individual station. Before entering the setup code or a password, compare the browser’s certificate SHA-256 fingerprint with the output of `sudo cmprovision-https verify` on the local console or through previously trusted SSH. For a managed fleet, enroll the public certificate in the client trust store or install a certificate from a trusted issuer. The local name also works on Rescue Wi-Fi with mDNS. If the client lacks mDNS, map that name to the current station address on the client. The private key remains on its station.

By default, any client that can reach this HTTPS address can open the web UI, including clients on the provisioning LAN (`172.20.0.0/16`) or a routed VPN. Creating the first administrator requires the setup code. After setup, users sign in with their web accounts.

A plain HTTP bookmark for a top-level page such as `/dashboard`, `/ports` or `/settings` redirects to the same page at the configured HTTPS address. Use HTTPS directly for links with parameters. Requests containing credentials or cookies, downloads of private data and API calls are never upgraded by forwarding their contents.

Port 80 serves the module callbacks and downloads on the stand, including image ranges. Management requires HTTPS. Configure clients with the final HTTPS URL before sending cookies, credentials or API tokens. If an earlier integration used HTTP, rotate the credentials it sent. Upgrading preserves existing trusted listeners and their client restrictions. A port conflict or customized site may require an explicit choice on the local console.

Run `cmprovision-https` as root over SSH. Use a PEM full chain with the server certificate first and an unencrypted PEM key. The certificate must cover the DNS name in `--name`. Point that name at the management address in `--listen`.

```sh
sudo cmprovision-https install --listen 192.0.2.10 --name provisioner.example.com \
  --fullchain /root/fullchain.pem --key /root/privkey.pem
```

Replace the example address and DNS name with the station's own. This command serves the web UI on port 443 to any client that can reach the management address, including a phone connected over a routed VPN. Users still sign in. Use `--port` to select another port.

Run the same command with the new files to renew the certificate. The command keeps the previous listener if validation or reload fails. The installed key is readable only by root. Use `sudo cmprovision-https disable` to remove this managed listener.

For an existing HTTPS site, register its origin with `sudo cmprovision-https external --origin https://provisioner.example.com`. This suppresses the built-in listener. The external site must terminate TLS itself and pass nginx’s actual TLS state to the application over FastCGI, or use authenticated HTTPS to the station. With a separate terminator use an isolated FastCGI backend, and set its server-side `HTTPS` parameter only for TLS requests. Preserve the actual client address and keep the module routes on their direct stand listener. Install any internal issuer in the station’s trust store for the updater’s certificate check. An administrator can restore access after disabling HTTPS or finding port 8443 occupied by installing an explicit certificate on an available port.

On an existing nginx HTTPS host you manage separately, add `include /usr/share/cmprovision/nginx/update-maintenance*.conf;` inside its cmprovision `server` block. Check `nginx -t` with that instance's configuration and reload the instance.

The external proxy must let the station reach `GET /login` and pass the `X-Cmprovision-Probe` request header and `X-Cmprovision-Proof` response header. The check validates the certificate, the login and a fresh value issued on this station. A failed switch restores the previous management address and listener.

After the HTTPS upgrade, sign in again on each browser. The migration retires earlier sessions and remember-me cookies. Existing integration tokens continue to work over HTTPS. Revoke and replace any token known to have been exposed.

### Moving the legacy management site between Wi-Fi networks

New images already use a hostname for HTTPS. If a separate `cmprovision-management-https.service` is bound to an old IP, a change of network can leave port 443 closed while port 80 still redirects to the previous address. First make sure the current URL passes `sudo cmprovision-https verify`. Only use the optional [NetworkManager hook](../tools/roaming-https.py) on this separate service with a self-signed server certificate and the original local key. Run these commands from the source checkout.

```sh
sudo install -m 0600 /etc/cmprovision-management-tls/server.crt /etc/cmprovision-management-tls/roaming.crt
sudo install -m 0700 tools/roaming-https.py /etc/NetworkManager/dispatcher.d/no-wait.d/95-cmprovision-roaming-https
sudo ln -s no-wait.d/95-cmprovision-roaming-https /etc/NetworkManager/dispatcher.d/95-cmprovision-roaming-https
```

The hook follows the preferred IPv4 Wi-Fi route on private, shared and lab networks. It preserves the client rules and verifies the local login before changing the advertised address. A move to an IP outside the saved certificate requires trusting a new server fingerprint. Confirm it over trusted SSH or locally. Moving back restores the saved certificate. Disable the hook by removing its dispatcher symlink before changing the TLS setup or installing a CA-issued certificate.

### Optional client restrictions

Upgrades preserve the existing nginx rules. Earlier images may have a `deny 172.20.0.0/16;` rule in the management server in `/etc/nginx/sites-enabled/cmprovision-https.conf`. To allow the provisioning LAN on those stations, remove that rule and run `sudo nginx -t && sudo systemctl reload nginx`. To block just the provisioning LAN on a fresh station, add the same rule and reload.

For a site created with `cmprovision-https install`, add one `--allow` per permitted client or network. For example, `--allow 192.0.2.0/24 --allow 198.51.100.8/32` allows a management LAN and one VPN client. Use the client addresses the station actually sees. Pass the complete list again when installing a renewed certificate.

For the separate `cmprovision-management-https.service`, edit `/etc/nginx/cmprovision-management-tls.conf` over SSH. Put these rules inside the management HTTPS `server` block and substitute your own networks.

```nginx
allow 192.0.2.0/24;
allow 198.51.100.8/32;
deny all;
```

nginx uses the first matching rule. To reopen the management site to routed clients, remove the client allowlist and its final `deny all;` from this block. Test and reload the configuration for that instance.

```sh
sudo nginx -t -c /etc/nginx/cmprovision-management-tls.conf &&
  sudo systemctl reload cmprovision-management-https.service
```

An `access forbidden by rule` entry in this service's journal means nginx rejected the client before sign-in. The **Allowed client IPv4 addresses** setting under **Remote console access** controls connections to the USB serial console.

For optional engineer access during management Wi-Fi outages, see [Rescue Wi-Fi access](rescue-wifi.md): a separate protected AP with routed access to attached sensors and VLANs.

Reference guide detailing the provisioner network architecture for three milestones:
2.5.1 (`/scriptexecute` restricted strictly to the stand network), 2.5.2 (onboard Wi-Fi as a cold
spare), and 2.5.3 (Wi-Fi management via web UI).
Recorded from live production node `wlanpi-da2` on October 15, 2026 (`nmcli`, `ip`, `iw`).

## Stand and Host Architecture

<a href="diagrams/stand-architecture.html" title="Open interactive Archify diagram"><img src="diagrams/stand-architecture.png" width="100%" alt="cmprovision Stand Context and Host Services Architecture"></a>

*Subsystems, daemons, and network isolation between management Wi-Fi and stand Ethernet. [Open standalone interactive diagram](diagrams/stand-architecture.html) with pan, zoom, dark/light theme switching, and subsystem inspection.*

## Target OS Network Differences

The `cmprovision4` package targets two different Linux distributions with distinct network setups:

- **Raspberry Pi OS Trixie** (Debian 13) — the user's primary provisioner (`wlanpi-da2`).
  NetworkManager manages **all** devices, including Wi-Fi interfaces. Onboard Wi-Fi is
  enabled. This is the primary target for Wi-Fi features (2.5.2 and 2.5.3).
- **WLAN Pi OS** — Wi-Fi diagnostic appliance. NetworkManager does **not** manage Wi-Fi
  (adapters are controlled by internal WLAN Pi OS utilities), and onboard CM4 Wi-Fi is
  disabled in `config.txt` (`dtoverlay=disable-wifi`). On this distribution, Wi-Fi management
  features (2.5.2 and 2.5.3) are unavailable — cmprovision detects this dynamically and
  hides unsupported controls.

Identification is performed based on active NM device management rather than OS name strings,
since both systems may share hostnames like `wlanpi-*`.

## Production Node `wlanpi-da2` (Raspberry Pi OS Trixie)

- Debian 13 trixie, kernel `6.18.50+rpt-rpi-v8`, NetworkManager 1.52.1.
- `/etc/NetworkManager/NetworkManager.conf`: `plugins=ifupdown,keyfile`, with `[ifupdown]` set
  to `managed=false`. This instructs NM not to manage interfaces in `/etc/network/interfaces` —
  it does not affect Wi-Fi. Profiles reside in keyfiles (`/etc/NetworkManager/system-connections/`);
  no `conf.d/` rule directory is present.

### Interfaces and Profiles

| Device | Hardware (Driver) | NM Profile | Type | autoconnect-priority | route-metric |
|---|---|---|---|---|---|
| `eth0` | bcmgenet | `cmprovision` | ethernet | — | — (`never-default=yes`) |
| `wlan0` | onboard, brcmfmac (phy0) | `uplink-onboard` | wifi WPA-PSK | 10 | 600 |
| `wlan1` | MT7922, mt7921e (phy1) | `uplink-m2` | wifi WPA-PSK | 20 | 100 |

- **Flashing Stand Network — `eth0`**, profile `cmprovision`: `ipv4.method=manual`,
  address `172.20.0.1/16`, `ipv4.never-default=yes`. The stand network never advertises
  a default route — all outbound internet access traverses Wi-Fi. This matches
  `NetworkStatus::SERVER_ADDRESS` and `etc/dnsmasq.conf`.
- **Stand DHCP Pool — Starts at `172.20.0.11`** (2.22.2): the first 10 addresses are reserved
  for static assignments: `.1` is the primary provisioner, `.2` is the secondary station on the
  same stand (wlanpi-d62, deployed alongside da2 with local DHCP and TFTP disabled). The package
  `postinst` automatically adjusts the default pool in `etc/dnsmasq.conf`, leaving custom ranges
  untouched. Static lease suggestions in Settings also start from `.11`.
- **Dual Wi-Fi Adapters**, both configured for autoconnect. Each profile is bound to its card's
  MAC address (`802-11-wireless.mac-address`), ensuring adapter priority is independent of
  kernel interface renaming (`wlan0`/`wlan1`).
- **Wi-Fi Credentials** are secured by NetworkManager; `nmcli` hides them unless run with `-s`.
  Passwords and MAC addresses are omitted from documentation and committed code.

### Active Behavior and the Need for a Cold Spare

Both wireless cards connect to the same Wi-Fi network simultaneously. Default route table:

```
default via … dev wlan1 … metric 100   (MT7922 — primary uplink)
default via … dev wlan0 … metric 600   (onboard — backup by metric)
```

Although the onboard radio has a higher metric ("worse" route), it remains connected: NetworkManager
activates every autoconnect profile on matching hardware independently. Autoconnect priority does not
prevent the secondary card from establishing a concurrent link. The cold spare feature (milestone B, 2.5.2)
resolves this.

## Implementation Architecture

- **A, 2.5.1 — `/scriptexecute` Restricted to Stand Network.** The corporate LAN accesses the
  provisioner over Wi-Fi (external subnet), while flashing modules connect via `eth0` on
  `172.20.0.0/16`. Incoming request IP cleanly differentiates stand traffic from management clients;
  `never-default` on `eth0` controls routing outbound packets, not ingress filtering. IPv6 link-local
  addresses cannot distinguish stand traffic, as they exist on `wlan0`/`wlan1` as well.
- **B, 2.5.2 — Onboard Wi-Fi as Cold Spare.** NM connection priority alone cannot unbind idle
  interfaces. A root helper `uplink-spare` (triggered by NM dispatcher events and a 5-minute timer)
  disables the onboard Wi-Fi interface as long as the primary default route has stayed up for 60 seconds.
  If the primary uplink drops for 30 seconds, it brings `wlan0` back online. The onboard radio is an `sdio`
  device; connection profiles remain unmodified. It can be disabled via `SPARE=no` in
  `/etc/default/cmprovision-uplink`.
- **C, 2.5.3 — Wi-Fi Management via Web Interface.** Settings → Wi-Fi networks: networks are stored
  as single keyfile profiles without MAC binding (`multi-connect=multiple`), capable of activation on
  either adapter. Route metrics are enforced by hardware class (packaged in `conf.d`: onboard `brcmfmac`
  receives 600, PCIe/USB Wi-Fi receives 100), while network priority is dictated by `autoconnect-priority`.
  Modifications are executed by the `wifi-networks` root helper via restricted sudo commands, reading
  payloads from stdin and never echoing credentials to the browser. "Check now" tests networks on the
  idle onboard radio while maintaining the active link. The legacy pair `uplink-m2`/`uplink-onboard`
  is seamlessly migrated to a unified profile on first save without downtime. Unavailable on WLAN Pi OS.
