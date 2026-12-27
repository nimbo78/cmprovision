> [English](serial-console.md) · [Русский](ru/serial-console.md)

# Connect to a USB serial console

Start with the [operator guide](operator-guide.md) for access and troubleshooting on the station or the standalone Pi.

Use a local FTDI or PL2303 USB adapter to reach a switch or a board from the web interface or an SSH session on the station. Choose a cable with the voltage levels and pinout required by the target. A Catalyst RJ45 console takes RS-232. A CM4 GPIO UART uses 3.3 V logic. Power off the carrier before changing an OTG jumper.

## Use the browser terminal

On the provisioner, operators with console access can use the terminal in their current web session without entering the web password again. The connected device may still ask for its own login.

If no management address is set, a console manager can select **Set up remote access** and confirm their web password to choose an interface and IPv4 address or **Use web terminal only**. After recent password confirmation these options appear directly in **Console**. Saving an address leaves remote ports stopped until you enable them.

1. Plug the USB adapter into the station. Open **Console** beside **Ports** after the next inventory refresh. A busy adapter stays visible.
2. Choose a cable by USB port, label or last observed hostname. **Connect** listens for one second and opens the keyboard even on a quiet line. Auto starts with the last settings that produced a device prompt for that cable, or 9600 8N1 on first use. If you move the cable to another device, **Re-detect** listens for repeated output. You can also choose a known baud rate and format in **Port details**.
3. Type into the terminal. Only one session can own the port. Disconnect, leave the tab or sign out to release it. If the browser loses contact, automatic sending pauses after two seconds and the station releases the port after twelve. Use HTTPS on the management network when entering device credentials.

### Reset a stalled USB adapter

If a cable floods the terminal with null bytes or the console reports an unread buffer overflow, disconnect the session. A console manager or standalone administrator can select the cable and press **Port details → Reset USB adapter**. On a phone, open **More → Port details**. Wait for the adapter to return, then press **Connect**. The reset leaves switch power and port settings unchanged and sends no keystrokes.

The button is available for single-port FTDI and PL2303 adapters. Close any web, SSH, Raw TCP or local terminal session using that cable first. The station checks the attachment again before resetting it. Multi-interface devices and reverse Telnet lines are excluded. If the fault returns, try another cable.

### Read the device serial number

After you see the authenticated device prompt, open **Port details → Read serial number**. The result appears under **Device serial** and in **Last seen** beside the hostname. Cisco IOS supplies `System serial number` in `show version`. On Huawei YunShan the console reads `Equipment SN(ESN)` with `display device elabel brief`. For identified Huawei VRP devices the button uses `display esn`. You can also enter the full command `display device esn` on Huawei models that support it. The console records a serial only when the response identifies a single number.

On a phone, choose the cable from the USB selector above the terminal. **More → Port details** opens settings for that cable. Close the panel to return to the same session.

The browser retains **Last seen** after **Disconnect**. If you move the serial end to a different device, connect and read the number again. **Stable port** identifies the USB adapter.

### Use a saved switch account on a provisioner

Open **Serial console → Switch accounts** on the station's trusted HTTPS address. Confirm your web password, create the vault with a separate master passphrase of at least 16 characters, and add an account. Set it as the default if several switches share it. A console manager can enter a username for SSH or leave it empty for a password-only USB console.

| Connection | What the operator does | Where to see the result |
|---|---|---|
| USB | Check the far end of the cable. At the login prompt, choose **Use saved account…**, select the account and confirm **Sign in and read inventory**. At a recognized device prompt, use **Read inventory…** above the terminal or under **More** on a phone. | The terminal reports the model, version and serial. The port retains the hostname and serial in **Last seen**. The cable is released without issuing a logout to the switch. |
| Outbound SSH | Choose a registered switch and account under **SSH inventory**. Enter the switch's host key fingerprint after verifying it on the physical console or against a trusted inventory. A username override applies to this switch. | Expand the switch under **SSH inventory** for the last observation and time. The station refreshes successful reads every 30 minutes while unlocked. |

A changed host key puts that switch on hold. Verify the replacement key and save its enrolment again. A rejected or interrupted password handshake pauses automatic SSH use of the shared account. Confirm the username and password, then choose **Resume SSH polling** on that account. An SSH failure leaves the independent SNMP status available.

Unlock the vault once after power-up or after the vault service restarts. On a station without management HTTPS, an administrator with SSH access can run `sudo cmprovision-device-vault unlock` and enter the master passphrase at the hidden prompt. The CLI also supports `initialize`, `status` and `lock`. To manage accounts in a browser, configure a trusted HTTPS endpoint for the station. A browser confirmation lasts 15 minutes. Reopen the terminal after confirming.

The full station backup includes the encrypted vault. After restoring, unlock it and review each SSH enrolment before polling resumes. Keep the master passphrase separately. Losing it requires recreating the accounts. Encryption protects a powered-off station subject to the strength of the passphrase. A person controlling the running, unlocked station can access credentials in use. For inventory, use a read-only switch account wherever available.

The browser encrypts each master passphrase or switch password for the vault before submitting the form over HTTPS. PHP and nginx receive a single-use encrypted envelope. The vault and USB broker protect their process memory on stations with disk-backed swap.

### Wake a quiet device

For a dedicated console cable, enable **Port details → Send Enter on connect**, save, then press **Connect**. The station sends one carriage return after a quiet second or a recognized Cisco or Huawei login invitation. Other input, including a visible question, is shown in the terminal. If the device stays silent, the keyboard is ready. A silent console may already contain an unfinished command that Enter would submit.

The setting starts off. A cable with a unique USB serial number keeps its setting when reconnected. For cables without a serial number, or with a serial number the station has seen on two adapters at once, enable it again after reconnecting the adapter or restarting the console service. After restoring the database on a fresh station, enable it there as well. **Identify**, **Re-detect**, and automatic USB adapter discovery are passive. Choosing **Read inventory** sends read-only commands to the connected device.

### Send a configuration

At a device prompt, choose **Send file…** above the terminal or paste multiple lines into it. Review the UTF-8 text and original line numbers. The limit is 1 MiB per file and 8 KiB per command. The session sends one command at a time and checks its echo before sending Enter.

| Mode | During transfer |
| --- | --- |
| **Automatic** (default) | Press **Start sending** once for the whole file. The station answers Yes, accepts displayed filenames and Cisco `[confirm]`, and advances paged output. Progress shows the source line and how many replies it sent. |
| **Step** | Send each subsequent command explicitly. Use this for an unfamiliar device transcript. |
| **Smart** | Advance after an expected prompt. A CLI error stops on its source line for correction. At a confirmation or filename prompt, the operator chooses the response. |

Cisco IOS, Huawei S5731 (VRP), S5735-S-V2 and S5735I-S8U4XN-V2 (YunShan OS) have console profiles. On Huawei, run **Read version** (`display version`) at the authenticated prompt before using Automatic or Smart. Supply CLI commands with explicit view changes. For example, a Huawei file can end with `return` and `save`; Automatic handles the save and overwrite questions. A repeated question, missing value, login prompt or rejected command pauses the transfer at that line. After a disconnect, check the last confirmed file line on the device before resuming. Terminal output and uploaded configurations live only in the current session.

### Long output on a serial line

On a Catalyst 2960-CX running IOS 15.2(7)E14, `show terminal` reports the current screen length. From the same EXEC prompt, `terminal length 0` lets `show version` finish without a `--More--` pause. Restore the value you read before disconnecting. On the lab switch it was 24, so the restore command was `terminal length 24`. Closing a browser tab can leave the physical console logged in. [Cisco IOS terminal length](https://www.cisco.com/c/en/us/td/docs/ios/fundamentals/command/reference/cf_book/cf_s5.html)

Huawei documents `screen-length 0 temporary` for continuous output in user view and `mmi-mode enable` for machine-to-machine operation. Automatic answers prompts from the selected file transfer and works with the device's normal console settings. [Huawei S5700 Command Reference, sections 2.5.17 and 2.5.20](https://www.scribd.com/document/960183015/01-02-Basic-Configurations-Commands)

### Grant access

The first web administrator receives the console permission. An upgrade uses the recorded first administrator, or the only existing account if there is one. To grant or revoke access for another operator, run the following on the station with their account email.

```sh
cd /var/lib/cmprovision
sudo -u www-data php artisan auth:serial-console engineer@example.com --grant
sudo -u www-data php artisan auth:serial-console engineer@example.com --revoke
```

Running the command with the email alone shows the current permission. The terminal assets are bundled locally with the station package. [xterm.js](https://xtermjs.org/)

## Cisco reverse Telnet

On a 2911 or 1721 with a suitable async or AUX port, use `show line` to identify the **absolute TTY number**. Configure the serial speed and format on IOS. Use a dedicated line with reverse Telnet enabled and the EXEC shell disabled. Allow connections only from the station on an isolated management network. The Cisco leg carries plaintext, including anything typed in the terminal.

A system administrator registers one line per file. For example, line 33 uses TCP port 2033 (2000 plus 33). Replace the documentation address and number. Run as root on the station or standalone console host.

```sh
install -d -m 0700 /etc/cmprovision/console-lines
umask 077
printf '%s\n' '{"address":"192.0.2.9","line":33}' > /etc/cmprovision/console-lines/rack-a.json
systemctl enable --now cmprovision-reverse-telnet@rack-a.socket
```

In **Console**, choose **rack-a** and connect. The station opens an outgoing connection for the session. No additional public port is required. Automatic serial detection and saved password entry are disabled on these lines. Disconnect before editing the file. To withdraw the line, run `systemctl disable --now cmprovision-reverse-telnet@rack-a.socket`.

## Select the physical port

```sh
cmprovision-console list
```

Copy a complete `by-id/…` or `by-path/…` identifier from the output. The list shows the USB interface and the kernel driver. Use the physical path for adapters with duplicate or missing serial numbers. Run the list again if you move the adapter to another USB socket. On multiport adapters, select the interface and port attached to the intended target.

## Connect from a PC over TCP

Open **Console → Remote access** or **Settings → Access & console → Remote console access**. Under **Console ports**, choose **Add port** and select a USB cable. On first setup, enter the management address and allowed clients. Choose **SSH** and set a password, add Ed25519 public keys, or configure both. Once saved, the port row includes the connection command and a **Copy** button. Use **Edit** on that row to change one port. **Edit network** groups the management address, allowed clients and controls for starting or stopping all listeners.

**Allowed client IPv4 addresses** applies to all SSH and Raw TCP console ports. Enter up to 32 entries separated by
commas or new lines. You can mix a single IP (`192.0.2.10`), a network prefix (`192.0.2.0/24`) and an inclusive
range (`198.51.100.40-198.51.100.49`). Use the network address for a prefix. The listener excludes its own address.
On a provisioning station, the provisioning and Rescue AP subnets are always excluded, even when the AP is off.
For example, `192.168.0.0/16` allows management clients on both sides of the default Rescue AP subnet
(`192.168.240.0/24`). Clients inside that subnet cannot connect.

**Before a manual downgrade** to provisioner 2.30.21 or earlier, or standalone console 2.30.22 or earlier, open
**Remote access → Edit network**. Replace each prefix or range with the individual IPv4 addresses of the PCs
that still need access, save, and connect from an allowed PC. These older packages require individual addresses
to start any SSH or Raw TCP console port.

Set **Idle timeout (min)** separately for each port. In either SSH or Raw TCP, the station closes the session and
releases the cable after that many minutes without console traffic. Cable configurations without an explicit timeout
use 30 minutes.

Connect with your SSH client, for example `ssh -p 17701 console@192.0.2.20`. The station shows the host-key fingerprint
in the form. Compare it before accepting a new host key. After authentication, the session goes straight to the
assigned serial cable. The connected device can still ask for its own login.

The station's web administrator can manage remote access. To grant this capability to another web account, run
`auth:serial-console <email> --grant --manage` as the application user on the station. For existing Raw TCP clients, select **Raw TCP**.

### Configure Raw TCP from the station shell

An administrator can map each cable to a distinct TCP port. Use a trusted management network. The connections carry raw serial bytes without encryption and are restricted to the configured client IPv4 addresses.

1. Run `cmprovision-console list` and copy the identifier of each cable.
2. Create `/etc/default/cmprovision-serial-tcp.json` with `sudoedit`. Replace the example addresses, interface and adapter IDs. Use the station's management interface and an IPv4 address assigned to it. The file must belong to root and be writable only by root.

   ```json
   {
     "interface": "wlan1",
     "address": "192.0.2.20",
     "clients": ["192.0.2.10"],
     "ports": [
       {"port": 7701, "adapter": "by-id/usb-switch-a-if00-port0", "baud": 9600, "frame": "8n1"},
       {"port": 7702, "adapter": "by-path/pci-usb-switch-b-port0", "baud": 115200, "frame": "8n1", "idle_timeout_minutes": 10}
     ]
   }
   ```

3. Run `sudo cmprovision-console-tcp --check`, then `sudo systemctl enable --now cmprovision-serial-tcp.service`.
4. In PuTTY choose **Raw** and enter the station address and TCP port. With Ncat, run `ncat -C 192.0.2.20 7701`.

Each cable accepts one operator at a time across TCP, the web terminal and the CLI. A connection closes if the PC is outside the allowlist or the cable is occupied, absent or reserved. After a USB unplug, reconnect the cable and open a new TCP connection. A client that closes its input can still read the console response for up to 30 seconds. The service uses the configured speed and framing for that cable.

Restart the service after editing the configuration. Inspect connection events with `journalctl -u cmprovision-serial-tcp.service`. To turn it off and close the network ports, run `sudo systemctl disable --now cmprovision-serial-tcp.service`.

## Install the standalone console on Raspberry Pi OS

`cmprovision-console` runs on Raspberry Pi OS Lite Trixie with an `arm64` userspace. Verify the release with the trusted cmprovision publisher public key before installing it. Run the following in the directory containing the downloaded files and replace `X.Y.Z` with the release version.

```sh
minisign -V -p publisher.pub -m SHA256SUMS
sha256sum -c SHA256SUMS
sudo apt --no-remove install ./cmprovision-console_X.Y.Z_arm64.deb
sudo cmprovision-console-admin bootstrap
```

The command prints a 15-minute setup code and the HTTPS certificate fingerprint. With the Pi's normal SSH service already running, open a local tunnel from your PC.

```sh
ssh -L 18443:127.0.0.1:8443 user@pi
```

Open [the local console](https://localhost:18443/console), check the certificate fingerprint and use the code to create the first administrator. From the Pi's local shell, you can instead add `--interface eth0 --address <IPv4>` to the bootstrap command to enable setup over HTTPS on that address for 15 minutes. On the console page, select the management address. Use **Remote access** to publish the HTTPS panel or to configure separate SSH and Raw TCP ports.

Use `sudo cmprovision-console-admin user <name> --role operator` to create an operator. Use `--role admin` to reset a web administrator's password locally. The commands prompt for the password in the terminal.

## Move between devices in one SSH session

Run this from your operator account (usually in the `dialout` group). Use the USB identifier from `list`.

```sh
cmprovision-console connect --port 'by-id/usb-EXAMPLE-if00-port0'
```

By default, `connect` uses `sudo` to check five baud rates with **8N1, 8N2, 7E1, 8E1, 7O1 and 8O1**, then opens `picocom` as your user. One Auto scan takes up to 40 seconds. It skips formats rejected by the driver and discards samples with reported parity or framing errors. If several formats receive recognizable text twice at the same speed, it lists them and uses the first in the order above. For example, `Readable on RX: 8N1, 8N2. Using 8N1.` describes what the adapter could read. Both settings can read the same bytes, especially with gaps between characters. Use an explicit frame when the peer requires particular transmit settings. [Linux terminal modes](https://man7.org/linux/man-pages/man3/termios.3.html)

Move the target end of the cable to the next device. Readable output keeps the session open. Sustained garbled output triggers a fresh check of speed and framing and reopens the terminal in the same window. A pause leaves the existing connection alone. This mode is for text consoles.

Press **Ctrl+]** to request a fresh check in the connected session. During the check the wrapper waits for recognizable output. A silent device can stay at this step until it prints again. **Ctrl+C** cancels the check. In the connected terminal, **Ctrl+A**, then **Ctrl+X** exits. If you unplug the USB adapter itself, run `list` and select it again.

## Listen for the speed

Replace the example identifier with one from your station. Detection needs administrator privileges to verify terminal ownership.

```sh
sudo cmprovision-console detect --port 'by-id/usb-EXAMPLE-if00-port0' --profile cisco --target switch01
```

For a single scan, `detect --profile auto` also checks framing. Plain `detect` retains its 8N1 default. The existing `cisco` preset selects 8N2. Cisco documents the Catalyst 2960-CX factory console as 9600 8N1. You can also specify a frame directly, such as `7e1`. A fixed-profile scan takes up to 12 seconds and checks for recognizable output in two independent windows. [Cisco installation guide](https://www.cisco.com/c/en/us/td/docs/switches/lan/catalyst2960cx_3650cx/hardware/installation/guide/b_2960cx-3560cx_hig.pdf)

FTDI supports 7 or 8 data bits. The detector reads back the speed, frame and flow control applied by the driver. Each receive window for a fixed profile lasts up to 1.5 seconds. [Linux FTDI driver](https://github.com/torvalds/linux/blob/master/drivers/usb/serial/ftdi_sio.c)

| Result | What to do |
|---|---|
| `detected` | Two separate windows confirmed one speed. Open the printed `picocom` command from your own account. |
| `silent` | The detector read no bytes during its sampling windows. A short burst can fall in the interval discarded after a speed change. If the speed is known, open a manual session. |
| `inconclusive` | Noise, a single burst or multiple possible speeds prevented confirmation. Wait for repeated output or choose the speed manually. |
| `busy` | Another reader, service or terminal lock owns the line. Finish the existing session before retrying. |
| `unavailable` | Check the adapter, permissions and the current identifier. The message gives the reason when available. |

The optional `--target` label records the last confirmed speed and time for that piece of equipment, USB connection and profile. Use a different label when moving the target end of the cable. A saved speed is tried first and must be confirmed again. The station discards the console text it receives.

On Huawei S5731 (VRP) and S5735-S-V2 (YunShan OS), Auto can use a user-view prompt such as `<rack-east-01>`, a distinctive interface-view prompt, or an OS banner. Both platforms share the same prompt conventions. Use `display version` to read the model and software. With `detect --profile huawei`, the detector scans the supported speeds using 8N1. If the line is silent and has no saved speed, the suggested manual command uses the Huawei default of 9600 baud. [Huawei console settings](https://info.support.huawei.com/network/ptmngsys/Web/tsrev_ce/en/content/ce/19_edesk_dc_console_login_failure/edesk_dc_console_login_failure_edesk002.html)

## Open a manual session

Use an account with access to the adapter, usually through the `dialout` group. For a Catalyst with a known speed of 9600 baud, the printed command looks like this.

```sh
picocom --baud 9600 --databits 8 --parity n --stopbits 2 --flow n /dev/serial/by-id/usb-EXAMPLE-if00-port0
```

Press **Ctrl+A**, then **Ctrl+X** to leave picocom. The station image includes picocom. On a package-only station, install the Debian `picocom` package if the command is missing. [Picocom manual](https://manpages.debian.org/trixie/picocom/picocom.1.en.html)

Detection opens the selected device for reading. Opening or closing a full serial cable can change DTR/RTS, and the Linux terminal can echo incoming bytes before raw mode takes effect. If the target must receive zero electrical input, use a correctly levelled receive-only connection with only the station RX and common ground connected. For a console on a remote terminal server, configure the speed on its physical serial line. [Linux terminal modes](https://man7.org/linux/man-pages/man3/termios.3.html)
