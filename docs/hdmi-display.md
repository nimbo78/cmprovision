> **Language / Язык:** [English](hdmi-display.md) | [Русский](ru/hdmi-display.md)

# HDMI stand display

Connect a monitor or TV to the **provisioner** to follow the bench. The native graphical display shows the active
project, switch front panels, modules, write progress and saved diagnostics. It draws directly on the external display
and falls back to the text display on tty8 when graphics are unavailable. Both run offline on a console-only Raspberry Pi OS Lite installation.

When the wallboard is enabled and the rescue Wi-Fi access point starts, HDMI automatically shows its QR code, SSID and password for 60 seconds,
even without FPMS. The timer starts at AP activation and survives dashboard polling and renderer restarts.
The normal view returns when the timer expires. FPMS KEY2 can also dismiss the card.

A new station with a pending first-administrator code shows its setup address and the 16-character code on a connected
display, even with HDMI set to Off. An active rescue Wi-Fi card takes precedence until it closes.
Open the address on the management network and enter the code in the browser.
Creating the account completes this step. [First web administrator](station-setup.md)

This is separate from the target module's [tty2 troubleshooting console](local-console.md).

When [rescue Wi-Fi](rescue-wifi.md) is enabled, the header also shows its countdown or active SSID, gateway and associated-client count. It does not display the AP password.

The connection strip is visible in every normal screen. **UPLINK** identifies the default-route interface: Wi-Fi shows
its SSID, signal in dBm and IPv4 address. Ethernet shows link speed and IPv4 address. **STAND** identifies the flashing
network, **BACKUP** a backup route or the cold spare, and **LINK** other connected interfaces.
When the built-in Wi-Fi is on standby, the strip shows `BACKUP wlan0 / Wi-Fi / Standby` without signal or IP readings.
If it takes over the default route, it moves to **UPLINK**.

```text
UPLINK wlan1 / Wi-Fi "Lab 78" / -53 dBm / 192.0.2.4
STAND eth0 / UP 1 Gb/s / 172.20.0.1 | LINK eth1 / UP 100 Mb/s / 198.51.100.7
```

These are the same secret-free network readings as FPMS, cached for 30 seconds, including when FPMS is disabled.
Missing addresses show `no IP`. The rescue AP has its own status. On the text console, long details scroll in the header
and short consoles use a footer row to preserve device-card height.

## USB-C monitors

Use the same **HDMI display and USB-C video** settings. Auto starts the wallboard when Linux reports a connected HDMI, DisplayPort or USB graphics connector. If several outputs are present at startup, it tries HDMI first. It uses one output at a time. The built-in panel remains independent.

The source, cable and display must support video. The USB-C OTG socket on a standard CM4 carrier provides USB data and power without native DisplayPort Alt Mode. Seeing the monitor’s hub, webcam or Ethernet adapter only confirms USB data. A passive cable cannot add video to that socket.

For a setup without HDMI, use a video source or graphics adapter with a supported Linux driver, an external DRM connector and atomic mode setting. Run `grep -H . /sys/class/drm/card*-*/status` and look for a connected `DP-*` or `USB-*` output. The driver must provide a free primary plane on an unused output or a free overlay plane on an active one. Install the USB graphics driver separately.

## Enable it

1. Connect the monitor to the station’s video output and select the corresponding input. Full HD and
   higher resolutions are supported. Connect a keyboard to the provisioner if local navigation is needed.
2. Open **Settings → Displays → HDMI display and USB-C video** in the web UI.
3. Select **Auto**, choose a screen and colors, and save. The display starts within a few seconds.
4. Use **Alt+F1** for the normal system console and **Alt+F8** to return to the stand display. SSH remains available.

Once you save Auto, the station detects monitors at boot and during use without a keyboard or login. The saved mode survives package updates and reboots.

The default is **Off**. In **Auto**, an external DRM video connector reporting `connected` starts the renderer.
Disconnecting the last external monitor stops it. FPMS can still use the shared data reader.
**On** keeps the renderer running even when cable detection is unreliable. A monitor connected after boot can start
in its preferred video mode while tty8 is active. Display settings take effect while provisioning continues.

A TV in standby, a KVM or an HDMI adapter can keep reporting `connected`. Detection describes the connector, not
whether someone is watching or whether the TV has selected this input. Use Off when this distinction matters.

### Use HDMI with a HyperPixel panel

Connect the monitor to HDMI and the rectangular HyperPixel 4.0 Touch to the GPIO header. Enable **HDMI display and USB-C video** and **FPMS display** under **Settings → Displays**. The touch menu and the HDMI wallboard can show different screens at the same time. You can connect HDMI while using the touch menu. The wallboard uses a separate display pipeline for the monitor. Tests on `station-a` paired the 800 × 480 landscape HyperPixel first with a 3440 × 1440 monitor, then with a 1920 × 1080 TV. [HyperPixel setup](fpms-display.md#hyperpixel-40-touch)

### Choose a GPIO panel before first boot

The ready-to-flash ARM64 release image uses the generic `default` profile. For a custom build with `fpms-lite`, set `CMP_IMAGE_DISPLAY=hyperpixel-4-touch` for the rectangular HyperPixel or `waveshare-144` for the 1.44-inch Waveshare. Either profile configures the GPIO interface and enables FPMS before the first boot. A pending first-administrator code can then appear on the panel. [Station image build options](../image/README.md#build-on-a-disposable-debian-host)

You can also configure an unbooted image that contains `fpms-lite`. On a Linux machine, mount its root partition read/write at `/mnt/cmprovision-image` and its boot partition at `/mnt/cmprovision-image/boot/firmware`. Run the helper from the cmprovision source directory for the image version.

```sh
sudo python3 image/fpms/prepare-display.py /mnt/cmprovision-image hyperpixel-4-touch
```

For the Waveshare use `waveshare-144` as the last argument. Unmount the boot partition and then the root partition before starting the station. Application updates on a running station preserve its current boot display profile. [Image preparation helper](../image/fpms/prepare-display.py)

## Screens and navigation

On the graphical port map, names that fit are stationary. A longer device name scrolls horizontally inside its port, pausing for 1.5 seconds at the beginning and end. If automatic rotation shows another switch, scrolling resumes when the port returns. The port number, Ethernet link, PoE reading and any `+N` device count stay visible throughout.

Choose the view in Settings or press **V** on the station keyboard.

- **Stand console** shows a switch front panel, a selected device and the stand's module list. Each port tile shows the connected device, Ethernet link and PoE readings.
- **Full switch map** shows the physical ports of a supported Catalyst 9200L or Huawei S5735I-S8U4XN-V2 in one frame. Use `[` and `]` to move between online switches.
- **All device cards** shows several modules together. Read host names, physical ports, phases and progress across the batch. Larger batches use additional pages.
- **Large device card and diagnostics** shows the hardware, project and image used for this run, saved diagnostic source and age, evidence and next step. The arrow keys also select verified sensors, discovered neighbors and ports delivering PoE without carrier. The port card beside the smaller maps includes link speed and PoE.
- **Automatic** tours the stand, including each switch map, then shows one device in detail for one rotation interval. The next tour shows a different device. A newly failed run opens its diagnostics immediately during automatic playback. Simultaneous failures are shown in turn. **Space** holds the current screen.

Use **Time per slide** to set separate durations for the switch map, device cards and device diagnostics. Each accepts 5–60 seconds. The default is 12 seconds, and an upgrade carries the previous interval into all three fields. **←** and **→** select a device.
For a failed device, look for the short cause in the table, device card and bottom alert. `EEPROM not detected` refers to bootloader flash. `MMC busy at startup` means the target did not initialize and its controller reported a busy card. `Post-install: HTTP 403` indicates a rejected request after writing. If the station has no diagnosis, the display keeps the available error text.

Use **Show in Auto** to choose which slide types appear. Clear **Device card** and **Device diagnostics** for a map-only cycle. When diagnostics is cleared, new failures still appear in port status and the device list.
**Space** pauses or resumes rotation. A local view choice lasts until the renderer stops. Settings defines the next start.

![HDMI device diagnostics after a verification failure, with the CM4 specifications, project, image and recommended check.](assets/guides/hdmi-device-diagnostics.png)

### Full switch map

In **Settings → Displays → HDMI display and USB-C video**, set **Screen** to **Full switch map**, or press **V** on the station keyboard to cycle to it. The switch list and **S/N** identify the chassis. On the map, `[` and `]` select the previous and next switch. In **Stand console** those keys page through port banks, so you can keep a device card beside the ports.

- **24 copper ports** fit in two banks of twelve. Odd ports sit above even ports, and the device table fits below the four SFP or SFP+ uplinks.
- **48 copper ports** occupy four banks of twelve. Read ports 1–24 across the upper half, then 25–48 across the lower half. The four uplinks have their own row below the copper ports.
- **Huawei S5735I-S8U4XN-V2** shows four 10G SFP+ cages in the upper row and eight 1G RJ45 PoE ports in the lower row. The first cage lines up with GE3 and the last with GE8, as on the web map. Each tile shows its endpoint and link. Copper tiles also show PoE.
  The text dashboard uses the same rows. On a narrow console, use `[` and `]` to see both halves.

![Demonstration Catalyst 9200L showing all 48 copper ports, their devices, Ethernet and PoE, and four SFP+ uplinks on a single HDMI screen.](assets/guides/hdmi-full-switch-48.png)

The Catalyst layouts cover C9200L-24P/24T and C9200L-48P/48T with four fixed uplinks. Both sizes fit on Full HD and ultrawide HDMI. The screenshot uses a synthetic switch snapshot. If the reported ports do not match a supported panel, the display uses the paged stand console. The tty8 text fallback also uses the stand console. [Supported models and physical port order](switch-front-panels.md)

### Finding a port on a multi-switch stand

![Two switch serials distinguish assembly-east and assembly-west. On assembly-west, Gi0/1 has sensor-02 and port 3 draws PoE power with its Ethernet link down.](assets/guides/hdmi-two-switches.png)

Match the chassis label to the **S/N** in the switch list or the open panel's header. `S/N unavailable` means the switch has supplied no serial. If a switch goes offline after a successful reading, its last known serial stays visible alongside its offline status. In the example, both switches have a Gi0/1. The device card identifies `sensor-02` as `#2 · assembly-west Gi0/1`.

The switch list highlights the open panel. Press `[` for the previous page or `]` for the next. A large switch can occupy several pages. The device card keeps its own switch and port visible as you browse. Use the arrow keys to select a device and return the map to its switch. During automatic rotation the map follows the device cards, then visits every switch page, including switches with no responding ports.

### Reading a port tile

Look below the physical port number for the module's host name, the station name or a name reported over LLDP/CDP. A MAC address can identify an unnamed device. When several known modules share a port, the tile names the one whose status it shows. `+N` counts the additional modules. `No ID` means the port shows activity, such as link or supplied power, and the device identity is unknown. A dash marks a port with no detected device.

| Reading | What it tells you |
| --- | --- |
| Ethernet | `1G` and `100M` are negotiated link speeds in Gbit/s and Mbit/s. `Up` means carrier is present and the speed is unknown. `Down` means no carrier. `?` means the switch supplied no reading. |
| PoE | Watts show measured power. `On` means the switch is supplying power and the wattage is unknown. `Idle` means it is waiting for a powered device. `Off` means PoE is disabled. `Fault` and `Test` identify a fault and a test in progress. `?` means no PoE reading. |

A blue `35.6M` beside the Ethernet reading means the module is writing at an average of 35.6 MiB/s. Teal shows verification speed. The green `1G` or `100M` still indicates the Ethernet link speed. The rate appears only for one active module on a live link when the whole value fits. The device card gives the rate with full units.

Read the two rows independently. On assembly-west, `sensor-02` on port 1 has a gigabit link and draws 3.2 W. Port 3 supplies 6.2 W with its link down. Port 4 is empty and shows `Down` and `Idle`.

Verified models use the physical port banks from the Ports page, including the 2960CX's odd/even rows and separate
RJ45/SFP uplinks. Other models use automatic layout. The local provisioner's port carries an orange `cm` mark. A neighbouring station has a grey `cm` mark. `Uplink` identifies a switch uplink and `UNR` an unrecognized device. [Switch front panels](switch-front-panels.md) · [Discovery troubleshooting](unrecognized-devices.md)

### Text console

If HDMI shares its display pipeline with another connector or lacks a suitable free pipeline or plane,
the service uses the tty8 text console. Its panel identifies the current and next switch. The same keys control switch pages, device cards, rotation and views.

The current switch's S/N appears under the panel title when available. Each port shows its number and provisioning status, the attached device, and a line such as `Link Down  PoE 6.2 W`. Older snapshots that predate switch identity and port readings use single-line port tiles.

The console automatically sizes its font from the current visible HDMI resolution. With the bundled Terminus fonts,
1920×1080 uses 14×28-pixel cells, 3440×1440 uses 20×36 cells, and 3840×2160 uses 28×56 cells. This keeps about 38–40 rows
of readable text instead of shrinking the entire interface at high resolution. The watcher adjusts tty8 when the HDMI
mode changes; it does not switch away from a console you selected manually. No provisioning service is restarted.
Older kernels that reject tall fonts fall back to a smaller supported font. Selection is recorded in
`/run/cmprovision-wallboard/layout.json`; Settings also shows the detected resolution.

The layout uses the available width with small margins. Ultrawide screens fit three cards per row; ordinary Full HD
and 4K fit two. A compact switch front panel stays together when it fits beside the device card. The header uses a
small `cm` tile with the name of the stand on the tile's middle row, and a plain-text project name, rather than a large
word drawn from hash characters.

A module is named by its host name, or by its MAC address while it has none, in the table and as the title of the device
card. The card's second line is the MAC address under a host name, or `S/N` and the serial number under a MAC address,
so nothing is shown twice; with a host name the serial number follows on the fourth line.

The table under the front panel has three columns across the whole width: **Port / device**, **Phase** and
**Progress / result**, which says the percent, the speed and the time left of a module that writes (`63% / 25.0 MiB/s / ETA
1:00`, the speed as on the device card; a module that has not reported one yet shows the percent and the time). The first column is as wide as the longest port and device name needs (at most about half the
screen), the result takes the rest. A text that still does not fit is not cut: it rests at its start, runs through its
column one step at a time (about three columns a second), rests at its end and starts over; a `>` at the end of the
column says there is more. The same goes for the device name and port on the device card and for the failure line at
the bottom. The screen is redrawn faster only while something runs; with every text fitting nothing moves.

A sensor whose temporary mark is verified with the shared station key appears as `OURS` on the port and `OUR SENSOR` in the table and rotating cards. The card identifies the station and the current marked boot. These sensors have their own `OURS` count; `LOCAL` and `DONE` still count this station's runs only.

The amber **UNR** counter shows unrecognized devices. When device slides are enabled, each gets an **Unrecognized** card. Map and diagnostics views also identify them. A link without traffic appears as **Link only** and has no device slide. Neither affects provisioning totals.

After the modules the table lists what a switch shows on a port where there is a device that is not a module and is not booting,
so the table tells what was plugged in: the phase says `UNR` (an unrecognized device) or `LNK` (a link up with nothing sent from
it), the name is what the device calls itself over LLDP or CDP with its system, address and abilities in the result column, and for
a device that says nothing it is the maker of its MAC address (the Raspberry Pi blocks are built in, the `ieee-data` package adds
the others) with the MAC itself. Texts that come from a device are cleaned before they reach the screen. The `flow` cards and the
`engineer` view say the speed of a write as the table does: `63% / 25.0 MiB/s / ETA 1:00`. A module that runs well past what the
finished ones of its batch took (2.19.0, [how it is decided](operations.md#a-module-that-takes-longer-than-the-rest)) gets
`/ SLOW +3:20` after its time left, and its row is drawn in the warning colour.

### Colors

HDMI has independent **Style** (Warm or Neutral) and **Color mode** (Dark, Light or Auto) settings, matching the web UI.
The graphical views use orange accents in Warm and indigo in Neutral. The text console reads the web UI's
`resources/css/app.css` tokens for the page, text, muted text, accent and status colors.
Warm dark uses the web's `#ff8a3d` orange; neutral dark uses `#818cf8` indigo. Alpha text colors are composited over the
page background. On the Linux console, the eight palette entries are redefined to these RGB values without changing
other virtual terminals; stopping the display resets tty8's palette. A terminal without programmable colors falls back
to basic ANSI colors. Auto follows the same sunrise/sunset calculation as the web using the station time zone; without coordinates or during
polar day/night it falls back to Dark. HDMI settings are shared; browser appearance is selected independently per browser.
Existing configurations retain their previous style and mode.
The earlier Phosphor/Monochrome choices migrate to Warm dark/Neutral dark when read, preserving Auto and other settings.

## What the numbers mean

ON STAND counts modules currently found on the switch map. Finished records from disconnected devices do not inflate
the count. Without a configured managed switch, recent module polls and active recent runs are shown with an unknown
port. A new USB-only board can appear as **Unregistered module**, separate from provisioning success/failure totals.

Progress, rate and ETA use the same calculations as the web UI. Silent modules are marked **NO REPORT**. Diagnostic
temperature, power and other facts are **saved snapshots**: their source and age are always shown. They are not live
hardware sensors. If application data stops updating for more than ten seconds, **DATA STALE** replaces the normal
footer. An offline switch appears as one row with its name, model and last known serial. The automatic tour and the bracket keys visit only responding switches. Its map returns on the next successful poll.

No image files, project scripts, account passwords, SNMP credentials or run tokens are sent to the terminal. The local
screen is intended for a trusted support area: it shows device names, MAC addresses, serial numbers, project names and failure hints.

## Services and troubleshooting

Three units work together. `cmprovision-wallboard` is a small root watcher of connector state and the fixed settings
file; it starts and stops `cmprovision-wallboard-display`, and only it does (the display and the data units are not
enabled at boot). The renderer runs as the dedicated `cmprovision-wallboard` system user. It displays on tty8,
using a free DRM/KMS overlay on an already active HDMI output. For a connected monitor with no video mode,
it tests the monitor's preferred mode on an unused controller and primary plane, then enables it with the first frame. Provisioning data comes from
`cmprovision-wallboard-data`, which runs `wallboard:snapshot --watch --output=/run/cmprovision-wallboard-data/snapshot.json`
as the web user. The setup and rescue Wi-Fi cards use separate local files.

The data unit updates the file every two seconds and shares the web UI's SNMP cache: it takes a stored switch snapshot
up to 15 seconds old and polls a switch itself only when that has run out, so with a monitor attached each switch is asked
about every 15 seconds at most. No monitor in Auto means no HDMI renderer; the shared data unit also stops if FPMS is not using it. The
watcher itself remains to detect the next connection.

The watcher counts a connector change only after two equal readings in a row, so a TV in standby or a loose cable does
not start and stop the display. A new connection (or boot) takes the console for tty8; a restart after a crash or a
package upgrade does not, and a display unit that keeps failing is retried every ten seconds three times, then once a
minute.

Settings are stored in `/etc/default/cmprovision-wallboard.json` and included in a normal provisioner backup.
Switching to another virtual console releases the wallboard's graphics resources. On stopping, the previous console is restored if tty8
is still active. The text fallback uses Terminus when available.

The station image includes the `python3-kms++` bindings with or without FPMS. The application package depends on
`python3-pil` and `libdrm2` and recommends `python3-kms++`. A Debian installation without those optional bindings
uses the text console. To check which display packages are installed, run `dpkg-query -W python3-pil libdrm2 python3-kms++`.

```sh
systemctl status cmprovision-wallboard cmprovision-wallboard-display cmprovision-wallboard-data
journalctl -u cmprovision-wallboard -u cmprovision-wallboard-display -u cmprovision-wallboard-data -n 50 --no-pager
grep -H . /sys/class/drm/card*-*/status
cat /sys/class/tty/tty0/active
sudo -u www-data /var/lib/cmprovision/artisan wallboard:snapshot
```

If the screen is blank, check the TV input, the video connector status and the saved mode. Press **Alt+F8** to select
the wallboard again. If you see the text console, check the graphics packages and the display service journal.
Look for `HDMI graphical display active` or `HDMI text fallback`.
If the TV reports no signal, compare the connector's `status` and `enabled` files in `/sys/class/drm/`. A `connected` but `disabled` output has detected the cable and still needs a video mode. The web UI has the full diagnostic reports and recovery actions.

The display unit is deliberately not enabled/started directly at boot: only the watcher starts it. When removing or
downgrading the package, all three units stop; restore stops the data unit before replacing the SQLite database. No reboot is
required for enabling, changing or disabling the display.

Implementation references: [systemd terminal service settings](https://www.freedesktop.org/software/systemd/man/latest/systemd.exec.html),
[Python curses](https://docs.python.org/3/library/curses.html), [Linux DRM interface](https://docs.kernel.org/gpu/drm-uapi.html).
Palette programming: [Linux console controls](https://man7.org/linux/man-pages/man4/console_codes.4.html).
Font scaling: [setfont](https://kbd-project.org/manpages/man8/setfont.8.html),
[framebuffer geometry](https://docs.kernel.org/fb/api.html).
