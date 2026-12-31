> **Language / Язык:** [English](module-diagnostics.md) | [Русский](ru/module-diagnostics.md)

# Module diagnostics

cmprovision collects a read-only snapshot from the target's temporary utility OS at
startup, after a failure, and at completion when the target stays in that OS.
Open **CMs → the module's MAC address → Module diagnostics** for a summary of storage, power
and temperature, memory, Ethernet, and boot/system information. Expand **Device
facts and kernel output** for evidence. **Download report** saves a text copy;
failure findings from registered modules are also retained in module History and the dashboard log.

## What is collected

| Area | Readings and interpretation |
| --- | --- |
| Storage | Configured block device, MMC controller and bus, CID, card firmware, eMMC lifetime/pre-EOL estimates, read-only state and relevant I/O errors. |
| Power and temperature | Firmware undervoltage, frequency-capping, throttling and soft-temperature-limit flags, distinguishing current conditions from events since boot. A named CPU/SoC thermal sensor and its lowest passive/hot/critical trip point, when exposed by the kernel. |
| Memory | Total and available RAM from `/proc/meminfo`; a warning below 5% available and evidence of kernel out-of-memory events. This describes resource pressure, not RAM-chip health. |
| Ethernet | `eth0` presence, carrier, operational state, speed, duplex, cumulative error/drop counters, IPv4 addresses/routes and relevant kernel messages. Half duplex, missing carrier/interface and transmit timeouts have suggested checks. |
| Boot and system | Kernel, architecture, model, utility OS version, uptime, device-tree boot mode and running bootloader Git version. EEPROM dates come from the existing EEPROM report, separately from the running bootloader, which may have been supplied over USB. |

A 100 Mbps link or a non-zero cumulative Ethernet counter does not by itself
produce a fault diagnosis. Compare counters over time and inspect switch settings
before blaming a cable. Missing or unsupported readings say **not reported**;
no recognized warning is not a pass for an unmeasured component.

The snapshot does not format, reset, repair or write target storage, change network
settings, run a RAM test, or stress the CPU/network. It reads selected sysfs/procfs
values, firmware flags and kernel messages. The firmware query and upload are
bounded; a failed diagnostic upload does not stop provisioning.

## Module identity

The module card in the web UI and the device details on HDMI and FPMS (Classic and
New) share six fields: **Model**, **PCB revision**, **RAM**, **eMMC**, **Built-in
Wi-Fi** and **Inferred SKU**. FPMS details scroll with the joystick; status and
failure advice remain ahead of the hardware facts. USB-only observations expose
the same summary in their diagnostic details and local-display cards.

The first five lines on FPMS identify the module. Scroll down for wear, spare-block
warnings and flash type when available.

```text
CM4 rev 1.1
~CM4104032
RAM: 4 GB
eMMC: 32 GB
Wi-Fi: yes
```

`~` means the SKU is inferred. The display keeps `Lite`, `missing` (fitted but
not detected) and `unknown` distinct; `yes`/`no` describes fitted Wi-Fi hardware,
not the current connection. RAM uses the catalogue-style GB label on this small
display; the web details retain GiB.

CM4 identity uses the revision code and extended device-tree attributes, rather
than guessing from the presence of a Linux Wi-Fi interface or a storage device.
**Not fitted (Lite)** differs from **Fitted; not detected**. The eMMC inventory is
independent of the project's write target, so an SD or NVMe target is not treated
as the module's eMMC. Unsupported or missing evidence displays **Unknown**.

For standard CM4 configurations, complete compatible evidence produces an
explicitly **inferred** catalogue number, for example `CM4104032`: built-in
wireless, 4 GiB RAM and nominal 32 GB eMMC. This is not a factory-label read or
proof of authenticity. Reduced-capacity modes such as pSLC can make the original
storage variant ambiguous. No SKU is inferred if required evidence is missing,
contradictory or the observed capacity does not match a standard size.

Older records retain their known model and RAM. New attributes arrive after the
module fetches an updated provisioning script and sends its diagnostic snapshot;
upgrading the server does not retroactively identify disconnected modules.
USB discovery before an Ethernet script runs requires a Utility OS build that
includes the updated collector.

The decoding follows the [official revision-code and OTP reference](https://www.raspberrypi.com/documentation/computers/raspberry-pi.html)
and the [CM4 catalogue](https://pip-assets.raspberrypi.com/categories/634-raspberry-pi-compute-module-4/documents/RP-008168-DS/cm4-datasheet).

## eMMC wear and write speed

Hover over **eMMC**, focus it with Tab or tap it to see the estimated wear, spare
block status and flash type. Press Escape or tap outside to close the details.

On HDMI, look for the **eMMC** badge in the device table. On HyperPixel, check
**Overview** or **Devices**. On a 1.44-inch Waveshare, open **Devices** and press
the joystick to open a card, then scroll to **Life used**. The badge is separate
from the provisioning phase. Older reports without health data have no badge.

**eMMC life used** estimates write endurance consumed. The badge and USB Diag
use the lower bound of the reported range. These are screening thresholds.

| Life used | Badge | USB Diag storage check |
|---|---|---|
| 0–10% through 40–50% | Green | No wear alert |
| 50–60% or 60–70% | Yellow | Warning |
| 70–80% | Orange | Critical |
| 80–90% or higher | Red | Fail |
| Unknown | Grey | No wear assessment |

If the spare block status is Warning or Urgent, the badge uses the more severe
of the two indicators. Check any I/O errors separately even if the badge is green.
The higher valid EXT_CSD A/B
[range](https://www.congatec.com/fileadmin/user_upload/Documents/Application_Notes/AN50_eMMC_Lifetime.pdf#page=12)
wins. For example, `0x05` means 40–50%, `0x0b` means over 100% and `0x00`
means unknown. If the device disappears during a write,
**Last eMMC life used** identifies a reading from the same boot, module and target.

The inventory marks NAND technology as inferred (`~` on local displays). The
32 GB Samsung match uses the manufacturer, exact capacity and
[BJTD4R part name](https://pure.uva.nl/ws/files/198074767/Thesis.pdf#page=92)
to infer [two-bit MLC](https://static6.arrow.com/aropdfconversion/272f66f710a1481d0103242107f0c0cca8f57bfa/pgurl_klmbg2jetd-b041ia2324.pdf#page=1).
Unmatched parts stay unknown.

**Slow write** appears while progress reports are fresh after at least 60 seconds
of writing below 8 MiB/s on average. A resumed write counts only new bytes.
The warning clears when the rate recovers or writing ends. It never interrupts
flashing. Compare Verify on the same image and check the kernel log before
attributing low throughput to flash wear. If `dd` reports a storage I/O error,
a subsequent `curl 23` can be a consequence of the closed pipe.

## Findings and next checks

| Finding | Meaning and next checks |
| --- | --- |
| MMC storage did not initialize | The relevant MMC host reports `Card stuck being busy!` and the configured block device is missing. Fully power off, check seating and power, and compare with another module or card. |
| Configured storage was not detected | Check the project storage path. A CM4 Lite needs a microSD card; a CM4 with eMMC uses its on-module storage. |
| Storage I/O errors / read-only | Inspect the evidence for the selected device. Check power, write protection, connections and another module/card. |
| eMMC wear warning | The card reports a near-limit lifetime or reserved-block estimate. Retain the report and plan a replacement. |
| Undervoltage | Check the supply, cable and powered hub. These firmware flags do not measure the eMMC supply directly; `0x0` cannot exclude every power problem. |
| Thermal limit / performance limited | Check cooling and power. The sensor threshold comes from this kernel's thermal trip points. Frequency-capping/throttling flags alone do not identify the cause. Historical flags do not mean the condition persists now. |
| Low available RAM / out-of-memory event | Inspect scripts and workload memory use. This does not prove defective RAM. The 5% threshold is an operational warning. |
| Ethernet missing / link down / half duplex / timeout | Check the cable, port, negotiation and expected interface. A missing interface may mean a missing driver in that utility OS. Readings describe collection time; the connection may have recovered before upload. |

An early initialization error does not prove that eMMC has failed. For example,
a suspect CM4 failing on two Mcuzone carriers while another CM4 exposes eMMC on
both localizes the problem much more convincingly than one kernel message.

The firmware flag meanings follow the [Raspberry Pi documentation](https://github.com/raspberrypi/documentation/blob/master/documentation/asciidoc/computers/os/graphics-utilities.adoc#get_throttled).
Boot modes follow the [bootloader documentation](https://www.raspberrypi.com/documentation/computers/raspberry-pi.html#BOOT_ORDER);
thermal readings follow the [Linux thermal sysfs interface](https://cdn.kernel.org/doc/html/latest/driver-api/thermal/sysfs-api.html).

## Collect another snapshot

After a completed or failed run, leave the target powered, running the utility OS,
and connected to the stand Ethernet. **Collect again** asks it for a fresh snapshot
on its next heartbeat. The button is unavailable during provisioning, after it has
booted the installed OS, or when it is no longer reporting. An active Identify
request takes priority; the diagnostic request waits for it to finish.

If no report arrives within 90 seconds, the card says so and allows a retry when
the target is online. Old reports cannot replace the diagnostics of a new run.
A new run clears the previous snapshot; its failure diagnosis remains in History.

## When no report is available

For a new board shown as **Unrecognized / UNR** on Ports, use the
[discovery troubleshooting guide](unrecognized-devices.md) before changing its boot setup.

The target must boot Linux. Ethernet delivery works with either network or
[USB boot](usb-provisioning.md). USB report delivery also requires Utility OS
**2026.10.1** or later and a USB data connection in Device mode. After a station
upgrade, reboot the module into the updated Utility OS to load the new USB agent.
Missing telemetry alone is not evidence of failed hardware.

A target stuck before Linux or USB enumeration cannot send its own report. Inspect
rpiboot/USB events on the provisioner and, where available, HDMI or hardware UART.
The USB receiver's journal describes transport failures; it does not replace a
complete provisioner hardware diagnosis.

The collector is part of the provisioning script served by cmprovision, so an
already running older script needs a new boot to gain new readings. The snapshot
is also left on the target at `/tmp/cmprovision-module-diagnostics.txt` for a
[local-console check](local-console.md). It contains selected device/kernel facts
and the stand IPv4 configuration, not environment variables, project script
output or EEPROM configuration credentials. Review it before sharing publicly.
Reports are bounded to 32 KiB. Available sensors depend on the utility OS and
hardware. The Ethernet collector is server-generated; the USB agent and its drivers are included in utility OS 2026.10.1.

## Separate sensor check (experimental)

**USB diagnostics → Sensor check** shows the result of a dedicated USB boot.
It preserves the module's last provisioning result. A normal USB Prep or USB → ETH
session can write to a board, so never use one to test this profile.

1. Disconnect the modules. Finish any writes and stop USB Prep or USB → ETH.
2. Select **Dashboard → USB prep → USB Diag**. For a before and after comparison,
   select **Compare eMMC and EEPROM with SHA-256**. Select **Start USB Diag**.
3. Wait for **Ready for USB**. With the CM4 powered off, set BOOT and OTG for
   USB device mode. Connect USB through a powered data hub. Ethernet is optional.
   To check negotiation, use a known working cable to a bench port with PoE off.
4. Keep USB connected until **Latest report** appears for this board. Follow
   the link to see the samples and, if requested, both sets of SHA-256 hashes.
5. Disconnect the board, then select **Stop USB Diag**. This restores the
   previous USB boot service. Normal USB boot can start a project automatically.

The optional comparison reads the complete eMMC user area, both hardware boot
partitions and the boot EEPROM twice. It can take tens of minutes. The report
shows a mismatch if any pair differs and an incomplete check for missing
digests. A match covers the bytes read during this boot. It excludes RPMB and
any changes before the first read.

The mode stays selected across station restarts until Stop. It blocks other USB
modes and station updates. No DHCP, TFTP or station role changes are needed.
The launcher verifies the bundled 64-bit Utility OS, its `usb-v1` marker and
the requested probes even if ordinary boots use a managed release. A failed
check leaves USB Diag selected and stops USB boot. Leave boards disconnected
until the issue is resolved. For manual preparation, `--diagnostics-only`
creates a separate boot directory without changing the running service.

The module skips project selection and EEPROM programming. The USB receiver waits
for all probes and the optional second hash pass. Utility OS 2026.12.6 adds the
following checks. Older reports retain their original 8 MiB RAM sample.

| Check | How to read the result |
| --- | --- |
| RAM | Four patterns cover 8–128 MiB of allocated RAM, at most a quarter of available memory. The report shows the allocation. A pass covers only that range. |
| eMMC | Three 64 KiB samples cover the start, middle and end. A separate 64 MiB sequential read uses direct I/O and a monotonic timer. The result is in MiB/s. Unsupported direct I/O or a partial read produces no speed estimate. |
| PCIe | Up to eight endpoints, excluding bridges. The reported link rate and lane count describe negotiation, not measured throughput. An empty slot is allowed. |
| Wi-Fi | SDIO identifiers, recognized PCIe adapters and any Linux wireless PHY are independent observations. A detected chip can lack a driver in Utility OS. No RF scan, authentication or association is performed. |
| Ethernet | The module brings up eth0 without requesting an address. Check carrier, speed, duplex and RX/TX errors. Without a cable, link down is expected. |
| Power | Firmware flags before the checks and at collection distinguish previous undervoltage from new events. They describe the module, not the station or hub. Check the station log separately. |

Unavailable results do not establish that a component works. The report and
diagnostic files stay in RAM on the sensor. Only the station saves a report.

The latest report on Dashboard and the USB diagnostics list show the overall
result. Open a report to see the individual checks and counts. Each check
counts once, even if it raised several warnings. The same results are
available in the text, HTML and JSON downloads. Full audits include the
before and after SHA-256 digests of the user area, boot0, boot1 and EEPROM
when available.

- **Fail** takes priority. It includes a RAM or SHA-256 mismatch, a failed read,
  at least 80% eMMC life used or an urgent spare-block alert. The wear screen
  leaves the provisioning result unchanged. An operator decides whether to mark a fault.
- **Critical** means 70–80% eMMC life used. It takes priority over **Warning**.
- **Warning** means a reading needs attention, such as a past voltage drop
  or an incomplete storage comparison.
- **Not tested** means there was insufficient evidence. An unplugged Ethernet
  cable and an empty PCIe slot are examples. If no check failed or raised a
  warning, these gaps give the report a **Partial** result.
- **Pass** covers the stated test only. Wi-Fi detection confirms that hardware
  was identified. A direct read confirms the transfer completed, regardless of
  the measured rate. **Info** rows are excluded from the result.

## Automatic USB fallback

The policy is **Ethernet first, USB only when the expected Ethernet report cannot
be obtained**. Booting through USB does not itself select USB report delivery.
The operator must provide a USB Device-mode data connection; the fallback does
not move jumpers, change USB routing, restart a target or interrupt a flash.

1. The utility OS starts a dedicated CDC ACM diagnostic agent before waiting for
   `eth0`, carrier or DHCP. It exposes a serial interface named **cmprovision
   diagnostics**, without a shell/login or mass-storage function.
2. A receiver on the provisioner exchanges small identity/status messages. It
   requests the full snapshot only after **90 seconds** without the expected
   Ethernet delivery. Device polling and transfer add a small delay.
3. Before any provisioning script is obtained, USB can collect a discovery
   snapshot with the last recorded network stage. If a script's diagnostic upload
   failed, USB retrieves the original cached snapshot. A timed-out manual network
   request can instead collect a fresh snapshot through USB while still in the
   utility OS.
4. The receiver checks the USB descriptor serial, challenge, boot ID, snapshot ID,
   bounded size and SHA256. The application checks the current run token and
   rechecks delivery before saving. If Ethernet has already delivered that report,
   no USB copy is requested; if it arrives during transfer, the late USB copy is
   ignored. Duplicate events and obsolete run tokens do not replace current data.

### Where to see reports

Open **Diagnostics** in the navigation bar. It lists USB reports and lets you
inspect or download a snapshot. Reports identify their source as **USB** or
**Ethernet**; USB snapshots show their approximate collection time derived from
boot uptime, separately from server receipt time. A module card links to its USB
report, and an unrecognized port links to a recent report with a matching Ethernet
MAC when one is available. These links are observations, not proof that an old
report describes the device currently in that port.

A USB report can arrive **before a module has ever contacted cmprovision over
Ethernet**. It is kept separately by serial and boot/snapshot ID, without creating
a provisioning run or a successful batch result. For a report with a matching
current run token, only the diagnostic snapshot/request fields are updated;
provisioning progress, phase and result are unchanged. Failure findings are also
retained in that module's History. USB report history is bounded to 14 days and
2,000 snapshots; the page lists the latest 50.

### Provisioner service

The package installs **cmprovision-usb-diagnostics**. Settings → Services & logs
shows it and opens its journal. For a command-line check on the provisioner:

```sh
systemctl status cmprovision-usb-diagnostics --no-pager
sudo journalctl -u cmprovision-usb-diagnostics --since '15 minutes ago' --no-pager
```

The receiver runs as `www-data`, with `dialout` membership confined to that service
and device access restricted to CDC ACM. It only opens devices advertising the
dedicated cmprovision product, so an ordinary USB console or Raspberry Pi
mass-storage gadget is ignored. It sends no shell commands, performs no disk
operations, and passes bounded JSON to the application over a local stdin channel.
The normal authenticated web interface provides access to saved reports.

The service orders itself after `modprobe@cdc_acm.service`, so the device group is
available when its access rule is installed, including before the first hotplug.
This follows the [systemd DeviceAllow guidance](https://www.freedesktop.org/software/systemd/man/latest/systemd.resource-control.html#DeviceAllow=).
The transport uses the [Linux USB serial gadget](https://docs.kernel.org/usb/gadget_serial.html).

A service restart or reconnect does not repeat an already saved snapshot. If no
compatible USB device is present, the receiver waits and Ethernet provisioning
continues normally. Both paths use the same read-only collector. The USB agent
belongs to the temporary utility OS and disappears when the installed OS boots.

### Development checks

On Linux with BusyBox, `python3 -m unittest discover -s tests/tools -p test_usb_diagnostics.py -v`
exercises the real shell agent and receiver through a pseudo-terminal, including
failed Ethernet delivery, framing/identity checks and original snapshot retention.
With the application's development dependencies installed, it also runs the local
Artisan ingestion against a separate temporary SQLite database. The PHP
`UsbDiagnosticsTest` covers run ownership, concurrent Ethernet delivery and the web
page. Utility OS checks additionally validate the built kernel/image and boot it in
QEMU; physical USB enumeration still needs a connected CM4 and a stand acceptance check.

## Trust model

The per-run token binds a snapshot to one provisioning run so that a late report cannot overwrite a newer run. It is not a credential: the module sends it as a query parameter, so it can appear in the provisioner's web server log, and the USB agent announces it to the USB host. Any host on the stand network that learns it can replace that run's snapshot, which is the same trust the stand already places in its network (`/scriptexecute` is open to the stand and the server itself only). A device on the provisioner's USB port can likewise create reports under any serial or MAC; they show only as a USB report on the card and port panel and never change the module's provisioning state.
