> **Language / Язык:** [English](operations.md) | [Русский](ru/operations.md)

# Operating the provisioner

[Back to the README](../README.md) · [Upgrade and restore](upgrading.md) · [LED signals](leds.md) · [USB provisioning](usb-provisioning.md) · [Local console](local-console.md) · [Storage and device reports](station-operations.md)

Detailed behaviour of the project options and stand controls. Start with the [installation guide](../README.md#quick-start) if this is a new server.

For a CM4 that cannot enter normal network boot, use [USB provisioning](usb-provisioning.md).
For direct diagnosis on a target's screen and keyboard, use its [tty2 console](local-console.md).
With a USB serial cable connected to the station, you can inspect a switch or board from SSH. [USB serial console](serial-console.md)
The [WLAN Pi M4+ guide](hardware/wlanpi-m4-plus.md) covers both units' connectors and USB roles.

- [Provisioning workflow](#provisioning-workflow)
- [The order of the lists](#the-order-of-the-lists)
- [A module that takes longer than the rest](#a-module-that-takes-longer-than-the-rest)
- [Production statistics](#production-statistics)
- [Export for NetBox](#export-for-netbox)
- [NetBox API sync](#netbox-api-sync)
- [How a module is named](#how-a-module-is-named)
- [The Settings page](#the-settings-page)
- [First-boot OS check](#first-boot-os-check)
- [Images from the internet](#images-from-the-internet)
- [Image download and write recovery](#image-download-and-write-recovery)
- [Re-provision an installed sensor](#re-provision-an-installed-sensor)
- [Prepare a CM4 for network boot (USB prep)](usb-prep.md)
- [Set up a new provisioner from a project](station-project-setup.md)
- [Set the installed OS's SSH login and sudo policy](image-access.md)
- [Move selected configuration between stations](configuration-transfer.md)
- [Guided project, label and script creation](creation-wizards.md)
- [Built-in Wi-Fi as a cold spare](#built-in-wi-fi-as-a-cold-spare)
- [Wi-Fi networks](#wi-fi-networks)
- [Additional tagged VLANs](#additional-tagged-vlans)
- [Switches and PoE restart](#switches-and-poe-restart)
- [Network access](#network-access)

## Provisioning workflow

<a href="diagrams/provisioning-flow.html" title="Open interactive Archify diagram"><img src="diagrams/provisioning-flow.png" width="100%" alt="End-to-End CM4 Provisioning Workflow diagram"></a>

*End-to-end batch lifecycle from power-on and PXE boot to eMMC flashing, verification, and integrations. [Open standalone interactive diagram](diagrams/provisioning-flow.html) with pan, zoom, dark/light theme switching, and step animation.*

### Reports belong to one run

New provisioning scripts, USB prep and the installed first-boot check send a run identifier with their reports. Starting again or resuming a write replaces that identifier: delayed reports from the previous executor cannot change progress, overwrite logs or finish the current run. A rejected report receives HTTP 409; temporary server errors receive HTTP 503 and are retried. Repeated completion reports do not print another label or send another completion notification.

Scripts already running when the server is upgraded can finish using the old protocol. This compatibility ends when that module next starts or resumes. The stand-only network restriction still applies; the identifier prevents stale reports and does not authenticate the hardware.

### Progress and time to Done

The dashboard, HDMI, FPMS and HyperPixel show progress for the whole run. The clock starts when the station issues the
provisioning script. Re-provision can spend additional time waiting for network boot before that. The estimate includes
only the scheduled stages, including verification and the first OS report when enabled. USB boot skips the OS check.

Hover over the percentage or ETA, focus it with the keyboard or tap it to see each stage. A check mark shows elapsed
time. The highlighted row shows the current step, its own byte percentage during writing or verification, and its
estimated time left. The other estimates cover the upcoming stages. The batch estimate follows the slowest reporting module.

The station uses the previous successful run of the same module, project, storage target and image when available,
with defaults for missing stages. Stage weights stay fixed while live transfer speeds update the ETA. An overdue OS
report leaves the run at 99% without a countdown. Only Done reaches 100%.

## The order of the lists

The table of the **Dashboard** and the list on the **CMs** page put what runs now first, then the modules by the date and time they
were flashed, the latest on top (a module that failed stands at the time it failed; the day and month are written for what was not
today). A click on the header of a column sorts by it: the first click goes from A to Z, or from the latest and the highest for a time
or a progress; the second turns it round; the third gives the order by time back. Rows with nothing in the column (a module that has no
board yet, no host name) are always last, and rows that tie keep the order by time. The column is in the address
(`/dashboard?sort=time&dir=asc`, `/cms?sort=hostname`), so it stays through a reload and a link carries it; the CSV export of CMs
follows the order on the screen.

The same click sorts the lists of **Images** (file name, size of the file), **Projects** (name, image), **Scripts** (name, type,
priority as a number), **Labels** (name, type, printer host) and **USB diagnostics** (MAC, serial, time received, context: of the
latest 50 reports; the report that opens by itself stays the latest). Without a click each list is in the order it always was, by name,
and the USB reports newest first.

## A module that takes longer than the rest

A batch of modules on the same project and the same image takes about the same time per module. A module that is far past that has
usually something wrong with it: a slow card, a bad cable, a download that crawls. The Dashboard says so before it fails.

The **typical time** is the median of the runs of the batch that finished (a board that only had its bootloader set over USB is not
a run). Until three have finished there is nothing to compare with and nothing is flagged. A module that is still running and still
reporting is flagged **Slow +m:ss** (how long it is past the typical time) once it has been going on for longer than one and a half
times the typical time **and** for more than two minutes past it: a batch of a minute per module does not flag a module for half a
minute more, and one of a quarter of an hour not for a minute. The flag is worked out afresh each time the page updates: it goes when the module finishes, or when more modules have finished and the typical time has grown. The batch tile counts them
(`2 slower than the rest`); the **Slow** chip says in its tooltip how long the finished ones took. A module that stopped reporting has
its own flag (**No report**) and is not counted here, and a slow module is not a failure: the top bar and the tab do not change colour
for it. The HDMI display adds `/ SLOW +3:20` to the result of the module and draws its row in the warning colour.

The median is robust against the one run that took an hour; it is also taken from the modules that finished first, which are the
faster ones, so a module that is only a little slower than the first few can be flagged in the first minutes of a batch and then
catches up. That is what the two-minute margin and the factor are for; a flag that goes away by itself is not a fault.

## Production statistics

Open **CMs → Production** or **Production statistics** in the Dashboard batch summary.
Choose a project and a date range. Both dates are inclusive, by start time in the station's
time zone. The default covers today and the previous six days.

Each new provisioning start counts once, including a refusal recorded on the module.
Resuming a partial write keeps the original attempt. USB Diag and bootloader-only
checks do not count. Sensors are distinct module serials. Repeats are starts beyond the
first for that sensor in the selection. A sensor used in two projects counts once overall
and once in each project. Average time to Done includes the OS check when enabled.

The report separates unfinished and interrupted attempts from failures. After testing a
failed sensor, select **Confirm hardware fault** on its row under **Hardware review**.
The attempt moves from Failed to Hardware faults. **Clear hardware fault** reverses
the decision. Neither action runs a project or changes the module's provisioning result.
A resumed write reopens that attempt and clears the previous classification.

Upgrading imports only the latest retained result for each module with a known start.
Earlier retries cannot be recovered. The local history retains the module serial, reported
MAC, project, time, outcome and short cause independently of the current module list.
An active confirmation stores the operator's account ID and its timestamp.

## Export for NetBox

The provisioned modules can go into NetBox as devices. **CMs → Export for NetBox** gives CSV files for NetBox's bulk import (Devices →
Import); they hold the modules of the list on the screen (the project and the search you chose, in the order of the list) that **finished**:
a module that is running, failed, or that only had its bootloader set over USB is left out. Import in this order:

1. **Devices**: `name, role, manufacturer, device_type, status, site, serial, comments`. The name is the host name of the module's system when
   it is a plain name (letters, digits, `.`, `_`, `-`) that no other module in the file has; otherwise `cm-` and the MAC address without the
   colons. The `serial` field uses the Ethernet MAC in lowercase without separators. For example, `06:1b:3c:74:9f:2a` becomes
   `061b3c749f2a`. Preserve leading zeros when importing. The comments identify the project and provisioning time (UTC).
2. **Interfaces**: `device, name, type`: one `eth0` of type `1000base-t` for each device.
3. **MAC addresses** (NetBox 4.2 and newer): `mac_address, device, interface, is_primary`: the MAC of the module's Ethernet port, made the
   primary address of the interface. Before NetBox 4.2 the interface has a `mac_address` column instead; the setting below puts the MAC
   there and the third file goes.

The site, role, manufacturer, device type and the rest are set once in **Settings → NetBox** (the defaults are `Default`,
`Sensor`, `Raspberry Pi`, `Compute Module 4`, status `active`, interface `eth0`, `1000base-t`). They have to exist in NetBox before the import:
it refuses a device whose site, role or type it does not know. Generating CSV files is local and works without API access.

## NetBox API sync

Before enabling writes, check older devices imported with a board serial. Reconcile those records with the compact Ethernet MAC to avoid creating duplicates. For a hostname shared by finished modules on this station, a new record uses `cm-<compact MAC>` and an existing record keeps its name.

Sync is off by default. Each station needs its own HTTPS connection to NetBox, including internal DNS, a trusted TLS certificate and a VPN if required. The browser's network access does not carry over to the station.

1. In **Settings → NetBox**, save the domain and the exact names of the site, role, manufacturer and device model for new devices. In **Sync after Done**, choose a target status for each participating project. Keep the others **Off**. The CSV status and label QR option are independent.
2. Give the service account [permission](https://netboxlabs.com/docs/netbox/administration/permissions/) to view all sensors that could match, plus the referenced sites, roles, manufacturers and device types. A hidden device looks like a missing device. Start with a read-only [API token](https://netboxlabs.com/docs/netbox/models/users/token/).
3. In the station's protected `/var/lib/cmprovision/.env`, set `NETBOX_SYNC_MODE=preview`, `NETBOX_API_HOST=inventory.example.org` and `NETBOX_API_TOKEN` to the token alone. Replace the example host with the exact saved domain, in lowercase without scheme, path or port. The worker refuses a mismatch and never follows redirects. Keep the token out of Git and protect station backups.
4. After changing the environment, run the following from the station when idle. Substitute the Ethernet MAC of one **Done** module in the selected project. The preview command only reads, even with live sync enabled.

   ```sh
   cd /var/lib/cmprovision
   sudo -u www-data php artisan config:clear
   sudo -u www-data php artisan queue:restart
   sudo -u www-data php artisan netbox:preview 061b3c749f2a
   ```

5. Review the proposed operation. To allow writes, grant device add and change permissions limited to the intended sensors, use a write-enabled token, set `NETBOX_SYNC_MODE=write` and repeat step 4. Deletion rights are unnecessary. Set `NETBOX_SYNC_MODE=off` to disable the integration.

Only new completed projects trigger the worker. Bootloader-only USB Prep, failed runs and missing MACs do not qualify. The worker searches [NetBox devices](https://netboxlabs.com/docs/netbox/integrations/rest-api/) by the 12 lowercase digits of the Ethernet MAC in `serial`. A confirmed empty list allows creation. One exact match allows a partial update of the project status and the host name from a successful OS check. A missing host name preserves an existing name and gives a new device the name `cm-<serial>`. The worker leaves interfaces, tags, comments, locations and other existing fields alone. Duplicate matches or incomplete responses stop the operation.

Check the module log for **NetBox**. A sync failure leaves the flash result at **Done**. Transient lookup errors retry after 1, 5, 30 and 120 minutes. If a write is unconfirmed, check the device with the preview command before taking further action. A new run or a changed rule invalidates the pending operation. Avoid simultaneous CSV import and API creation for the same serial.

## How a module is named

A module is known by its **MAC address** (the one of its Ethernet port, which belongs to the module and stays with it on
any carrier board) and, once the system written to it has started, by its **host name**. Every page, the HDMI display
and the messages to chats show the host name when there is one and the MAC address when there is not; the MAC is shown
beside the host name. The **serial number** of the board is the small print: the Serial column of the CMs list, a row on
the module card, `S/N` on the HDMI device card, `serial` in the JSON of a webhook. The label placeholders `$mac`,
`$serial` and `$hostname` all stay. Use `$netbox_serial` for the printed inventory number and QR payload. It matches the
`serial` field in the NetBox devices CSV. Existing label templates keep the hardware serial in `$serial`.

The MAC address is also what a module is **kept under**: it is unique in the table of modules, the address of the module
card is `/cms/<MAC>` (`/cms/e4:5f:01:62:9f:d3`; the older `/cms/<serial>` links still open the same card), and the log
lines of a module and the PoE outage of its port name its MAC. A board that shows up with a new MAC (another network
adapter) but a serial the server knows keeps its row and its log, and a line in the log says so; a module that never
told its MAC gets a locally administered one (`02:…`) made of its serial. The serial is still what the module sends in
its requests after the first, so nothing on the module side or in the utility OS changes.

<a id="sensor-labels-on-the-b21s"></a>
## Sensor labels

Open **Labels → Layouts**. Choose **Case**, **Box** or **Fault** to preview B1 with sample data, even when printing is off. Changing the preview or selecting a saved connection does not send anything. **Save printer** activates the selected printer and stock for all B1 projects on the station.

| Printer | Connection | Media and connection check |
|---|---|---|
| NIIMBOT B21S | USB or Bluetooth LE | 40 × 20 mm die-cut roll with gaps, 203 dpi. Checks model and firmware. Close the phone app. Bluetooth needs BlueZ and the optional Debian package `python3-bleak`. |
| Brother PT-P700 | USB | Switch off Editor Lite before connecting. The check verifies the model and cassette width. |
| Brother PT-E550W | USB | The check identifies the USB device. Check the cassette width manually. |
| Brother PT-E550W | Wi-Fi | **Detect tape** reads the width from the printer’s HTTP status page. **Check connection** also tests TCP 9100. RAW printing is unencrypted. The station can observe print activity even when the printer sends no acknowledgement. |

1. Connect one USB printer of the selected model with a data cable. Replug it after installing the USB rules. For Brother, choose **18 mm** or **24 mm** to match the laminated TZe cassette. The 40 mm cut length includes the end margins. At 180 dpi the usable height is 112 dots on 18 mm and 128 dots on 24 mm. The preview includes the blank edges. The printer may advance extra tape at the start of a job.
2. For wireless printing, choose the connection on the station that will print.
   - **B21S over Bluetooth LE**. Turn on the station radio and the printer, then close the NIIMBOT app on your phone. Click **Find B21S** and select a result or enter its Bluetooth address. The station scans for five seconds, so place the printer near the station. Discovery uses the advertised name. Check the actual model before sending labels.
   - **PT-E550W over Wi-Fi**. On the printer, open [Menu → WLAN → Network Setting → Infrastructure Mode → Setup Wizard](https://download.brother.com/welcome/docp100010/pte550w_eng_net_01.pdf#page=21) and join your trusted network. Reserve the printer's private IPv4 address in DHCP. Enter that address in Labels and choose the cassette width. The station does not need your Wi-Fi password.

   For Wi-Fi, **Detect tape** updates the preview and draft width only. The station reads the public status page at `/general/status.html` on port 80. It sends no credentials and follows no redirects. A reported mismatch, empty cassette or unsupported width stops the job before transmission. If the status page is unavailable, the saved width applies. Verify it manually in that case and for PT-E550W over USB.

   Select **Save printer**, then **Check connection**. This check uses no tape. Review the result in **Print jobs**. Use **Print test case label** to verify the cut and QR on real tape.
3. In **Labels → Projects**, choose **Manual only**, **Case** or **Case + box** and click **Save rule** on the project row. Automatic B1 printing runs once after **Done**, including the OS check if enabled, case first. EEPROM preparation alone never triggers it. A linked FTP or command template takes precedence. Saving a replacement unlinks the old rule and keeps its template under **Older integrations**. To reassign it, edit the project in the main Projects section.
4. For a reprint, click the printer icon in **CMs**, **Dashboard** or the selected port's details in **Ports**. Check the preview and print just the case or just the box. **Failed** offers a fault label only, with an icon, a short diagnosis and a code when available. It never prints automatically. Unknown failures refer to the module log.

Case and box labels use the hostname reported by the sensor. When USB boot skips the OS check and the recorded image is a standard `wlanpi-os` image, the label can show the expected default before first boot. For example, an Ethernet MAC ending in `9f:2a` gives `wlanpi-f2a`. A custom image or script can set a different name. The estimate stays off the inventory record. Other missing names fall back to **WLAN Pi**.

The four large characters help match a pair. Always use the entire 12-character lowercase Ethernet MAC in the QR and printed line to identify the sensor. The box adds known model, memory and storage information. The QR contains no command output or credentials.

### Team tag

In **Labels → Layouts**, enter a **Team tag** such as `lab-sensors`. Use up to 16 Latin letters, digits, dots, hyphens or underscores, starting with a letter or digit. Check the sample and click **Save layout**. Clear the field and save again to remove the tag.

The tag prints below the QR on every B1 case, box and fault label on this station, including automatic jobs and touch panel prints. It leaves the serial and QR content unchanged. Changing the tag invalidates previous previews and skips jobs still queued for the old layout.

### Print several labels together

Select up to six modules using the checkboxes in **CMs**. Each selection adds a case label for **Done** or a fault label for **Failed**. To select a box instead, open that module's preview and choose **Box → Update in batch**. Each module has one place in the batch. You can also use **Start batch** in **Labels → Layouts** and **Add to batch** from any module preview.

The selection belongs to your account on this station. Changing filters or pages preserves it. Check the list, including any modules outside the current filter. **×** removes a label. **Discard batch** clears the list without printing. **Finish batch** queues the labels in selection order and exits batch mode. Automatic project rules keep working independently.

On Brother tape printers, **Economy mode** uses one multi-page job. The initial lead strip is shared, the printer cuts between labels and feeds out the last one. On B21S each label has its own job. Changing a module, printer, tape width, team tag or QR setting can invalidate a batch. Review the selection before retrying. In **Labels → Print jobs**, an observed length for a batch is the total across all its labels. Check the physical output before reprinting any missing label.

### Optional NetBox links in QR codes

The default QR contains the Ethernet MAC in lowercase without separators. This is also the serial in the device CSV. To open a filtered device list when scanning the label, save the NetBox domain in **Settings → NetBox**. Use a DNS name up to 63 characters, such as `netbox.example.org`. The form also accepts a root HTTPS URL. Paths, ports and credentials are excluded.

In **Labels → Layouts**, check **Link QR codes to NetBox**, review the sample and click **Save layout**. All B1 case, box and fault labels on this station now encode a link like `https://netbox.example.org/dcim/devices/?serial=061b3c749f2a`. The printed serial remains readable. The station makes no request to NetBox. The scanning device needs network access and its own NetBox login.

Uncheck the option and save to restore the plain MAC. Changing or clearing the domain turns links off until you opt in again. Jobs queued for a different QR destination are skipped.

### Printer profiles and history

**Saved printers** stores connection and stock on this station. Select a saved entry and save to switch. Choose **Off** and confirm to pause B1 printing without losing rules. Forget inactive entries with the trash icon.

**Print jobs** shows checks and print results separately from provisioning. Select a MAC to review the matching run in CMs before reprinting. On a PT-E550W, look for one of these results.

- **Printer acknowledged** means the station received a completion message for each label.
- **Print cycle observed** means the same printer went from ready to printing and back to ready, and its total print length increased. The station reads the counter at `/general/information.html` and shows the change in centimetres. Other clients share the counter. Check both labels if you printed a pair.
- **Sent over Wi-Fi** means the station sent the data but could not verify a print cycle. Check the tape before retrying. The station never resends an unconfirmed job automatically.

The station skips jobs older than 15 minutes and jobs whose run, printer, address or tape changed. It uses the database queue and the `cmprovision-queue-images` worker.

## The Settings page

Choose a section in the sidebar. On a phone, use the list next to **Settings**. Each section has its own address, such as `/settings?tab=switches`, and loads only its own controls.

| Group | Sections |
| --- | --- |
| **Station** | Services & logs, Access & console, [Time & NTP](system-time.md), Displays, Storage & power |
| **Network** | Wi-Fi, Ethernet & VLANs, Switches, DHCP reservations |
| **Provisioning** | [Utility OS](utility-os.md), USB Prep, Re-provision |
| **Maintenance** | [Updates](updates.md), [Backups & transfer](backups.md) |
| **Integrations** | Notifications, NetBox |

**Services & logs** shows the last successful Utility OS check while the file list, expected checksums and file metadata match. After a change or cache reset, the station verifies the files in the background. You can already use the controls and open a log during verification.

In **Settings → Services & logs**, select the document icon for the live journal. The triangle starts a service and the square stops it. Hover over a button for the action and service name. These controls cover DHCP/TFTP, USB boot, the USB diagnostics receiver, both queues and the Wi-Fi spare timer. Confirm your web password when prompted. The web service is read-only. Actions leave the station role and systemd startup policy intact. A reboot or a role change can start a stopped service again.

- The station checks each action again when you submit it. Wait for maintenance and active writes to finish. A busy worker must drain its queue first.
- Stop USB Prep before stopping its boot services. For a disabled boot server, review the primary role and USB boot setting in **Settings → Ethernet & VLANs**.
- Before starting either boot service, the station rechecks the files of the selected Utility OS. For DHCP/TFTP, the TFTP root must also point to `etc/boot`. If a check fails, review the selection and configuration before retrying.
- While a Re-provision request is waiting for network boot, DHCP/TFTP must stay running. The station checks this even if you opened Settings before the disk reset.
- Stopping the Wi-Fi spare timer pauses only the five-minute checks. NetworkManager events and previously scheduled retries still trigger checks. Rescue Wi-Fi runs on a separate timer.

Bookmarks with fragments such as `#wifi`, `#reprovision-key`, `#utility-os` and `#hdmi-display` still open the matching section.

## Restart and shut down the provisioner

Open **Settings → Storage & power → Station power**. Check the station name, select **Restart station** or
**Shut down station**, confirm your account password when asked, then confirm the action.
This controls the provisioner itself, including its web interface and boot services.

If any module has an unfinished provisioning run, a separate **Interrupt provisioning?** warning
appears. Confirm again to proceed, or cancel. Image and EEPROM writes can fail and require recovery.
Silent unfinished runs also count; the server checks live state again at confirmation. A newly started
run causes an updated warning. Once scheduled, new provisioning starts are refused.

The normal system shutdown starts about five seconds after final confirmation; it cannot be cancelled
from this screen. The browser waits for a changed boot identity before calling a restart complete.
An HTTP error, a timeout or a closed connection does not prove that shutdown has finished.
After shutdown, allow the system to finish stopping before cycling **PoE or external power** to start it again.

On **FPMS Lite**, press **KEY3** for the same controls in either layout and any colour mode.
Use up/down and the joystick centre to select; **KEY1** confirms and **KEY2** cancels or goes back.
Active provisioning requires another KEY1 confirmation. The centre never executes a power action.
Confirmations expire after two minutes. This menu requires the updated `cmprovision4` and `fpms-lite`
packages; the retained full WLAN Pi OS adapter and read-only previews have no power controls.

## First-boot OS check

A project with **Check the OS after the first boot** does not stop when the image is written. The module reboots into its new system right on the stand, where a one-shot service checks it:

1. After the post-install scripts the utility OS mounts the written root partition (the image's second partition, ext4) and adds the service `cmprovision-firstboot`, with the project's first-boot scripts and packages.
1. The module reboots. Its bootloader must try eMMC before the network (`BOOT_ORDER`, e.g. `0xf21`); otherwise the module comes back to network boot and the run fails with "the new system did not start".
1. The new system gets its address from the stand's DHCP and waits for its boot to finish (at most 5 minutes). Then it installs the project's packages with one `apt-get` and runs the first-boot scripts, 2 minutes each; a non-zero exit fails the check.
1. It reports its host name, the systemd state and the failed units. The service removes its unit, enablement link, scripts and packages; its log stays in `/var/log/cmprovision-firstboot.log`, readable by root alone: it keeps the text of the first-boot scripts.
1. Only now is the run done. The label can print `$hostname` (label moment "After the OS check"), and the notifications go out. Without a report in 15 minutes the run fails.
1. The module keeps running and shows the result on its LEDs: ACT and PWR fade in and out together when the check passed, the error pattern when it failed. From 2.6.4, it also asks the server about **Identify** every 5 seconds. Identify uses the existing 30-second fast pattern; **Stop**, expiry or a failed request restores the check's result. While blinking, it polls every 2 seconds.

Identify after the OS check lasts **until the next reboot**. Only the LED helper is retained in a private temporary directory under `/run`; no permanent service or SSH access is added, and packages/scripts cannot run again on reboot. The module card and dashboard offer Identify only while heartbeats are recent (within 2 minutes). Older first-boot scripts do not poll: upgrading the server alone cannot add this to an already running system; provision it again with the updated server.

- **First-boot scripts** are a script type of their own (Scripts → first boot): they run as root in the new system, with `$SERVER` set.
- **Packages** (Scripts → Packages) are `.deb` files uploaded to the server. The stand has no internet, so apt downloads nothing: whatever a package depends on must be in the image or be uploaded too, and a missing dependency fails the check. Recommended packages are not installed. The list shows each package's architecture: it must be the image's (`arm64` for a 64-bit image, `armhf` for a 32-bit one) or `all`.
- Anyone who reaches the provisioner's web server can download the files under `/uploads`, the images included: keep secrets out of packages.
- The new system needs systemd and curl. A module booted over USB (rpiboot) is not checked: a reboot would bring it back to USB boot.

## Re-provision an installed sensor

Use **Ports → device → Re-provision…**, **CMs → module → Re-provision…**, or the **Re-provision…** action on CMs to enter an IPv4 address. The same wizard handles a local module, **OURS** from another station and an unrecognized compatible board. Ownership and the previous provisioner are informational; neither must be present or online.

If this board belongs to an open USB Prep batch, finish the other boards and select **Stop** on the Dashboard before re-provisioning over Ethernet. **Done** alone keeps the board in the batch. The station checks this again before erasing the boot sector. For another USB write in the same batch, use **Flash again**.

Only **CM4 / Raspberry Pi 4**, a whole eMMC/SD disk, **MBR** and an **ext4 root on partition 2** are supported. SSH and privileged access are required. CM3, CM5, Pi 5, GPT, encrypted roots and USB/NVMe roots are refused. A module already in the utility OS normally needs a PoE restart instead.

```mermaid
flowchart LR
    A[Ports / module / IPv4] --> B[Check access]
    B --> C[Inspect hardware and disk]
    C --> D[Review current project]
    D --> E[Confirm erase and reboot]
    E --> F[Network boot and real new run]
```

1. On the **current primary** station, select the active project and image. A secondary offers **Open current primary**, using the primary web address explicitly saved under **Settings → Ethernet & VLANs**. The destination asks for its normal login and repeats every check; no credentials or checked-operation tickets are transferred. This is the server serving the next boot, independent of where the board was flashed before. Roles, boot services and the global project are never changed automatically.
2. Choose **Check access**. The resolver accepts a unique current DHCP lease, or verifies a manually entered address against a fresh matching neighbor on the current stand interface. An LLDP address is only a hint. Local stations, reserved infrastructure, switches, uplinks and ambiguous shared ports are excluded. Rendering the page never tries sensor passwords.
3. Access tries the restricted provisioner key, enabled saved accounts from **Settings → Provisioning → Re-provision (sensor accounts)**, then a manual sensor login/password. A first-time board does not need our agent installed: an authorized account runs a read-only inspector. An expired password can be changed explicitly before continuing. Check/Back/Cancel never erase the disk or register a module.
4. Review the actual model, serial, Ethernet MAC, root disk, capacity, CID, network-boot readiness and the **next project/image**. For a first-time board, the wizard says **Identity read from device**. Previously registered boards must still match their recorded serial and disk. A serial already associated with another MAC blocks the operation.
   If **Network boot could not be confirmed** appears, the safest option is to cancel and prepare the board first. Erasing the first MiB prevents the installed OS from starting. Re-provision leaves the EEPROM unchanged. To proceed anyway, tick the recovery checkbox only if you can physically recover this board. Consent applies to this check only and expires with it. A new check clears the checkbox.
5. Choose **Wipe and re-provision** and confirm. The server rechecks identity, address/interface, service role and project before sending one erase command. The agent erases exactly the **first MiB** and requests reboot; this is not a full secure erase. A new local module/history row appears only after the utility OS actually starts a run.
6. Wait for network boot and follow the normal dashboard. If SSH disconnects without acknowledgement, the outcome is **unknown** and the command is never retried automatically. Wait for boot, or check access afresh after at least 30 seconds if the installed system is still running.

| Check result | Next step |
| --- | --- |
| Ready | Review the current disk and project, then confirm explicitly. |
| Account required | Enter an authorized sensor account with sudo access. |
| Network boot could not be confirmed | The dialog shows the reported `BOOT_ORDER` or explains that it could not be read. If a CM4 fails to return after reboot, use [USB Prep](usb-prep.md). An already registered module with a matching disk and unreadable boot order retains its previous warning-only path. |
| Unsupported, protected or busy | Resolve the reported cause. A cmprovision station uses the separate [station reimage procedure](station-project-setup.md), including its backup and restore steps. |

The check lasts **two minutes** and belongs to the operator's session; an expired confirmation offers **Check access again**. Passwords remain transient and encrypted in the server cache and are cleared on cancellation/dispatch. The operation pins the SSH host key. A fresh connection relies on the isolated stand and its IP/MAC evidence, rather than cryptographic authentication of a previously unknown board.

A reset intent lasts **30 minutes**. If its project changes or the intent expires before the module returns, provisioning waits. Review the new project, use **Confirm current project for next boot** in the wizard/card, then restart the module if it is waiting in the utility OS.

To enable key access for future runs, turn on **Re-provision from the web UI** in the project editor. After verification and post-install scripts, the provisioner adds its public key and a restricted agent to the written root. It cannot provide an ordinary shell or forwarding, does not change the image's SSH login policy and defaults to off. Agent installation failures are nonfatal and appear as **agent skipped**. Existing registered v1 agents keep their serial/CID/size-bound flow; a first-time v1 response needs the extended account-based inspection.

**Settings → Provisioning → Re-provision (provisioner key)** shows the public key. Its private part stays in `storage/app/ssh/id_ed25519`; backups and `restore --data-only` preserve it. Protect these backups as server credentials.

### Saved sensor accounts

**Settings → Provisioning → Re-provision (sensor accounts)** lets you add, edit, enable, disable, delete and reorder sensor logins. The initial list enables `wlanpi / wlanpi` for [WLAN Pi](https://userguide.wlanpi.com/wlan-pi-os/faq/default-password). The `pi / raspberry` profile starts disabled for legacy Raspberry Pi OS images; [current images require a user configured at installation](https://www.raspberrypi.com/news/raspberry-pi-bullseye-update-april-2022/).

Changes require your web account password. Saved passwords are encrypted with the provisioner's APP_KEY; they never return to the browser. An empty password when editing keeps the stored one. Backups preserve the list together with its matching APP_KEY. Changing one sensor's expired password does not replace a shared saved password.

Keep up to 10 profiles, with at most 3 enabled for automatic checks. Enabled profiles run in order, identical credentials are tried once, and the first usable login with a matching device and sudo access wins. Automatic attempts run only on the first **Check access** of an operation, at most once per minute per module; manual entry remains available during that interval. A changed SSH host key, network failure or mismatched hardware stops the sequence. Finding a password does not erase anything: the normal identity review and separate wipe confirmation still apply.

### The provisioner's mark over LLDP

**Development preview (2.23.0).** A device flashed elsewhere is an unknown device to a provisioner that did not flash
it: each provisioner knows only the modules in its own database. With the mark, the device tells the switch for its first
boots which provisioner flashed it, and any provisioner with the same mark key checks that on the **Ports** page.

1. Make a mark key on one provisioner and give it to the others that should recognise each other's devices (as the web
   user; the key is kept encrypted with the APP_KEY and goes into backups with it):

   ```sh
   sudo -u www-data php /var/lib/cmprovision/artisan sensor:mark-key --generate
   ssh first 'sudo -u www-data php /var/lib/cmprovision/artisan sensor:mark-key --show' \
     | ssh second 'sudo -u www-data php /var/lib/cmprovision/artisan sensor:mark-key --from=-'
   ```

   `sensor:mark-key` alone prints the key's fingerprint: equal fingerprints, equal keys.
2. In the project editor turn on **Re-provision from the web UI** and set **Mark the device over LLDP for the first boots**
   (up to 100; 0, no mark).
3. The agent's installer adds the service `cmprovision-mark` to the written system. On every boot up to the last it gives
   `lldpd` the port description `cmprovision mark <provisioner> <boot>/<boots> <code>`: the code is an HMAC of the text with
   the device's own key, so it changes on every boot. The boot after the last removes the mark, the device's key and the
   service, and restarts `lldpd` without it. The system needs `lldpd` (WLAN Pi OS has it) and `openssl`.
4. On **Ports**, a device with a verified mark and a single matching MAC on its port is **OURS / Our sensor**. Its
   details say *Flashed by cmprovision on <provisioner>* and show the boot. It is not added to this station's modules or
   counted as a completed local run. An unchecked or mismatched mark stays unrecognized; a shared port is not labelled
   as one sensor, even if one of its neighbours carries a verified mark.

If another station reflashes a sensor that this station provisioned earlier, **Ports** shows **OURS** and
names the station in the verified mark. The earlier run stays in **CMs**. A running local job, a sensor
still polling this station, or a just-finished local job keeps its local card while LLDP refreshes.

On a Cisco IOS switch serving several provisioning VLANs, LLDP may show the sensor while its port's
MAC list is empty. In **Settings → Switches**, choose **Cisco IOS: BRIDGE-MIB per VLAN**
for the MAC table and ensure the SNMP account can read the sensor's VLAN.

The device's key is an HMAC of its MAC with the mark key: the device holds only its own key, never the mark key, and a
mark copied to another device does not match. The device asks the server for its key while the agent is installed (the
post-install scripts run under `sh -v`, which copies their lines into the log), so the key appears in no log. A mark is
text from the cable like any other neighbour's text: a provisioner without the key shows it unchecked.

## Images from the internet

Open **Images → Add from the internet** to have the provisioner fetch an image directly.

- **GitHub release.** Type `owner/name` (for example `WLAN-Pi/pi-gen`); the releases and their images are listed, pre-releases on request. The repositories you used stay in a list of their own.
- **Raspberry Pi OS.** The images of the official Raspberry Pi list (64 and 32 bit, Lite and Full, legacy).
- **[S3 catalog](image-catalog.md).** Appears when the station has a reader profile. Pick a signed version and click **Download**. Once verified, assign it manually in **Projects**.
- **Any link.** An https address of a `.gz`, `.xz`, `.bz2` or `.zip` file, and optionally its checksum (64 hex digits, or the address of a `.sha256` / `SHA256SUMS` file).

How the fetch goes:

- The image appears in the list with a progress bar, the speed and the time left. A broken connection is tried again after 5, 15, 30, 60 and then every 120 seconds, and the fetch goes on from the byte it has, also after a restart or a kill of the queue worker; the row says why it waits. (A server that cannot resume a download can only deliver a file within one slice of about a minute; the window warns about it, and a longer fetch from such a server fails with that reason.) Twelve failures in a row (about a quarter of an hour without the connection), or twelve slices of about a minute without a byte, fail the image; it says why, and **Retry** goes on from what is on the disk. **Delete** cancels a fetch and removes what it left.
- The fetch runs in slices of about a minute on the queue of the image checksums, so the checksums and pieces copies of other images are not held up by a download that lasts for hours.
- The image cannot be chosen in a project, and a module does not write it, until it is fetched **and checked**. Uploaded images are ready as soon as they are stored, as before.
- What is checked: the downloaded file against the checksum the source published (the GitHub digest, a `.sha256` file next to the file, the checksum list of the release, or the checksum you gave), and for Raspberry Pi OS also the unpacked image against the checksum of the list. A file that is not the published one, or that does not unpack, is deleted and the image says so; Retry then fetches it again. An image without any published checksum is taken only when you tick **Add without a checksum**; the page then says "no published checksum".
- A `.zip` is repacked into an `.img.gz` on the server (a module can only stream gz, xz and bz2): the image is read from the archive straight into gzip, so no unpacked copy lies on the disk; the archive is deleted when the new file is whole and checked. The archive must hold exactly one `.img` file. On a CM4 this takes minutes for a 6 GB image; the Images page shows the share done.
- Web links must point to public HTTPS addresses. The station checks every redirect. The S3 catalog can use a private HTTPS endpoint set by the system administrator and refuses all redirects.
- GitHub allows 60 requests an hour without a token: the lists are kept for five minutes, and when the limit is reached the window says when to come back.
- Fetching needs a 64-bit PHP; on a 32-bit system the function is off.

The disk of the provisioner is small (29 GB on the stand's M4+), and the Images page shows what is free. Before a fetch starts the server checks that the file fits with 2 GiB to spare, counting what the other fetches still have to write, a `.zip` with room for its repacked file; if it does not, the message says what is missing. **Delete unused images** removes the images that no project takes (and no module is writing), their pieces copies and the leftovers of failed fetches, after a confirmation that names the number and the size.

## Image download and write recovery

A broken connection no longer fails the write. The module downloads, decompresses and writes the image in one stream; when the connection breaks (a switch hiccup, an nginx restart, a re-plugged cable), curl starts again from the byte it got to while the decompressor and `dd` keep running. Server errors (5xx) and lost connections are retried every 5 seconds; after 10 minutes without a byte the write fails, and an answer like 404 (the image was deleted) fails it at once.

The writer clears the partition table (the first MiB of the image) and restores it last. After a power cut during writing, `BOOT_ORDER=0xf21` lets the CM4 try eMMC first, then return to the provisioner over Ethernet. This requires a finite `SD_BOOT_MAX_RETRIES` (the default is `0`). With infinite retries (`-1`) or an eMMC-only boot order, the CM4 can need USB Prep even when the provisioner has saved its progress.

A project with **Split the image into 512 MB pieces** goes further: a module restarted during the write, or after a failed write, continues from its last verified piece and downloads only the rest.

- The server keeps a gzip copy of the image in pieces next to the original, made in the background after the project is saved (about 5 minutes for a 6 GB image on a CM4); the Images page shows its state. Until it is ready the project writes the original, and a restart starts over.
- A piece counts once the module has written it with `fsync` and the decompressor has checked its checksum; the run goes on from the first piece that does not count. Turn on **Verify that image was written correctly** too: it checks the whole image, including the part written before the restart.
- The module card shows where the next start continues; **Start over** makes it write from the beginning instead.
- A module whose storage was written in between (flashed elsewhere, another SD card) does not continue onto it: the image is written from the beginning, at the latest on the next start.
- For an `.xz` or `.bz2` image the copy is gzip, so the download grows.

## Built-in Wi-Fi as a cold spare

A provisioner with a better Wi-Fi card (an M.2 card, a USB adapter) keeps its built-in Wi-Fi off the network: while another device carries the default route, the built-in Wi-Fi stays disconnected. When there has been no other default route for 30 seconds (the card was removed, its driver failed, it cannot connect), the built-in Wi-Fi connects on its own, and once the card has carried the default route again for a minute, it leaves. Only the device is disconnected, never a NetworkManager profile: after a reboot both radios connect, and the built-in Wi-Fi leaves a minute later.

- The provisioner's address changes with the radio that carries the traffic; `<hostname>.local` (avahi) follows it.
- Every switch goes to the journal: `journalctl -t cmprovision-uplink`, or Settings → Services & logs → Wi-Fi failover.
- `SPARE=no` in `/etc/default/cmprovision-uplink` keeps the built-in Wi-Fi connected all the time.
- It works where NetworkManager runs the Wi-Fi (Raspberry Pi OS); on WLAN Pi OS, where it does not, nothing changes.

## Wi-Fi networks

Settings → Wi-Fi lists the networks the provisioner connects to, the preferred first, and the Wi-Fi profiles it leaves to other tools (greyed). Each network is one NetworkManager profile that serves both radios: the card carries the traffic, the built-in Wi-Fi stands by as the cold spare.

- **Add network** takes the SSID, security mode and hidden network flag. **Find networks** lists nearby networks. Confirm changes with your web account password.
- WPA2-Personal, WPA2/WPA3 mixed and WPA3-Personal use a network password. **OWE** uses Enhanced Open without a password. It requires protected management frames and will not join an ordinary open network.
- **EAP-TLS** requires HTTPS. Select the trusted CA, client certificate and matching unencrypted private key as three PEM files, each up to 64 KiB. When editing a profile, leave all three blank to reuse the current files, or replace all three together. The key stays on the station in a root-only directory under `/etc/NetworkManager/certs/cmprovision`. Keep a secure copy for migration.
- Choose **WPA3-Enterprise 192-bit · EAP-TLS** for a network configured for Suite B 192. It requires GCMP-256 and protected management frames. The profile uses the same certificate fields and cannot fall back to ordinary WPA-EAP. The access point, RADIUS deployment, certificates and Wi-Fi adapter must all support this mode.
  The station checks the built-in backup adapter separately. If support is missing or cannot be verified, you can still save the profile for a compatible adapter. **Check now** and **Save and check** are unavailable for this profile. Keep another working backup network until you have tested connectivity.
  - **Identity** is required. The browser suggests the client certificate's UPN, then its alternative email address, then its subject common name. Check the value against your network's EAP identity policy. You can edit it before saving.
  - **RADIUS server name** is required. Enter the exact DNS name supplied by your administrator, choose a name from a saved profile, or use **From certificate…** with a trusted copy of the public RADIUS server certificate (PEM, up to 64 KiB). The browser reads the DNS names in the subject alternative name extension and only falls back to the common name if no DNS names exist. Choose a name if there are several. This file stays in your browser and does not replace the CA. Replacing a certificate preserves manual edits.
  - Test the profile using **Check now** before switching your uplink. The test uses the built-in radio, which may support fewer security modes than the M.2 card.
- The password is stored on the server and never shown again; left empty when editing, it keeps the stored one. A new password of the network in use takes effect at its next connection, so it can be entered before the router changes.
- **Check now** tries a network on the idle built-in Wi-Fi while the card keeps working: connected, wrong password, not found, no address. A network only the card can reach (6 GHz, say) shows as not found and can be saved all the same.
- The order (↑ ↓) decides which network the provisioner joins when it connects; it does not leave a working network for a higher one. The network in use cannot be deleted. **Changes log** shows every change (`journalctl -t cmprovision-wifi`).
- A provisioner set up with Raspberry Pi Imager keeps its Wi-Fi in a netplan profile, shown greyed: add the same network here, check it, then remove the old profile with `sudo nmcli connection delete <name>`.
- It works where NetworkManager runs the Wi-Fi (Raspberry Pi OS); on WLAN Pi OS the section says it is not available.

## Additional tagged VLANs

On a station whose Ethernet is managed by NetworkManager, **Settings → Ethernet & VLANs → Tagged VLANs**
shows the tagged interfaces that currently exist, including interfaces configured outside cmprovision.
The switch port can carry these tagged networks alongside the Ethernet port's existing untagged network.

To add a separate static IPv4 network, choose **Add VLAN**, enter the physical interface (for example
`eth0`), VLAN ID and optionally a station address with its prefix (for example `192.168.50.10/24`), and confirm
your account password. Leave the address empty to create a layer-2 VLAN without IPv4. Configure the same VLAN as tagged on the switch port. The network must not
overlap another connected network or the provisioning subnet `172.20.0.0/16`. A new VLAN has no
default gateway and does not change existing connections or routes. Other subnets need routing
configured separately.

Use **Ethernet and VLAN profiles → Disconnect**, then confirm, before removing a VLAN.
That section also deletes saved inactive profiles after IP settings have been edited. Profiles carrying
the provisioning subnet cannot be deleted there. The older **Managed by cmprovision → Remove** action
only accepts unchanged profiles created by the VLAN form. Both controls wait while another network
change is pending.

### Saved Ethernet and VLAN connections

**New Ethernet profile** creates a disconnected profile bound to a physical interface, without enabling
autoconnect or changing the current connection. Select **Edit** in **Saved connections** to set its IP
settings before connecting. Existing profiles created with the system tools are also listed; an unbound
Ethernet profile needs an interface selection. Wi-Fi has its own settings section.

**Connect** activates a saved profile. **Apply and connect temporarily** applies edited IP settings and
activates it together. Both temporarily replace the current profile on that interface. After confirmation,
the new profile autoconnects and the previous profile's autoconnect is disabled. **Disconnect** similarly
requires timed confirmation and disables autoconnect for the disconnected profile. Cancellation or timeout
restores the previous profiles, autoconnect settings and active connection. An independently activated
third profile pauses recovery so it is not overwritten.

**Delete saved profile** removes an inactive profile and its saved settings; disconnect and confirm first.
Bridge/bond ports, dependent VPN connections and unsupported IP assignment methods stay with the system
network tools. A connection that carries the provisioning network, including a physical parent of a
provisioning VLAN, cannot be disconnected or replaced here.

### Addresses, routes and the provisioning network

Settings → Ethernet & VLANs also lists active Ethernet and VLAN connections. Their IP settings support DHCP or
static addresses, DNS, default gateways, static routes and policy routing for IPv4 and IPv6. A newly
created VLAN can be left without an address and then configured through its network profile.
Unsupported IP assignment methods cannot be edited here.

Each route occupies one line: a destination prefix, an optional gateway and metric, then optional
attributes. Both `203.0.113.0/24 via 192.0.2.1 metric 25` and the saved NetworkManager form
`203.0.113.0/24 192.0.2.1 25` are accepted. Supported attributes are `table`, `mtu`, `src`, `onlink`
and `type` (`unicast`, `blackhole`, `unreachable`, `prohibit`, `throw`). For example:

```text
203.0.113.0/24 via 192.0.2.1 metric 25 table=100 mtu=1400
198.51.100.0/24 type=blackhole table=100
```

**Routing table** selects the profile's default table; `0` uses the system default. For an independent
management uplink, give it a separate table such as `100` and add a rule such as
`priority 100 from 192.0.2.0/24 table 100`. Rules occupy one line each and need distinct numeric priorities
and numeric table IDs. Supported selectors are `from`, `to`, `fwmark` (optionally with `/mask`), `iif`
and `oif`. Lower priorities run first. A rule must select the separate table before its routes can be used.
The system's local table (`255`) is reserved. Routes and rules that divert provisioning traffic through
another interface are rejected and the change is rolled back.

**Ignore automatic routes** keeps DHCP addresses while ignoring DHCP-provided routes. DNS search domains
are also editable; `~corp.example` is a routing-only domain and `~.` selects all DNS names. Routing-only
domains need a system resolver with split-DNS support; adding one does not install or enable that resolver.
Unknown route attributes are reported as an error, rather than silently removed when saving.

Changes to IP settings require the account password and are temporary until confirmed. The server
automatically rolls them back after two minutes if you cannot reconnect and confirm them. Check both
the new address and the route you use for administration before confirming. A restart during a pending
change triggers recovery; if an administrator has modified the same profile independently, automatic
recovery stops rather than overwrite those changes. Check the network recovery service and journal in
that case. Start such changes only when no modules are being provisioned: new provisioning starts are
held while the change is pending.

The provisioning subnet can be moved between active Ethernet and VLAN connections on the same physical
port. Configure the switch first and keep an independent management connection available. The move
preserves the station's existing provisioning address and the original DHCP/TFTP service state, with
the same timed confirmation and rollback. A secondary station using `172.20.0.2/16` must keep its own
DHCP/TFTP service stopped when it shares the stand with a primary station at `172.20.0.1/16`.
If the stand uses a tagged VLAN, the physical parent's independent untagged IP settings remain editable.
**Configure station role** sets up a new stand or changes the role on its current interface:

- **Primary** assigns `172.20.0.1/16`, binds and starts DHCP/TFTP on that interface, and optionally
  enables USB boot. Confirm that the segment is isolated and has no other DHCP server.
- **Secondary** assigns `172.20.0.2/16` and masks this station's DHCP/TFTP and USB boot services.
  Use this role alongside a primary station; it does not provide a second DHCP server.
- **Disabled** removes the stand address and binding and masks both services.

Choose an active Ethernet or VLAN connection. For a new connection, create and connect its profile
first. To change the interface of an existing stand, use the move control before changing its role.
An ARP probe refuses an address already in use on the selected segment; this is an address-conflict
check, not a guarantee that no DHCP server is present. Both station addresses and the `172.20.0.0/16`
provisioning subnet are fixed in this version.

The role change retains explicitly configured management addresses but replaces DHCPv4 with static
configuration on that connection. Its previous DHCP address can disappear immediately. Keep an
independent management path, such as Wi-Fi, to confirm the change. Address, binding and service changes
share the two-minute rollback; confirmation also saves service startup settings for the next boot.
Recovery restores the original masks and startup settings, including a disabled secondary station.

For example, a hybrid switch port can carry the provisioning network untagged in VLAN 1 and a management
network tagged in VLAN 15. Leave the provisioning address on the Ethernet connection and create VLAN 15
on that interface. Configure VLAN 15's address, routes and the switch uplink to match the actual management
network; merely choosing VLAN 15 does not create a DHCP server or make that network reachable. Keep a
working Wi-Fi or other independent management path until the tagged connection has been verified.

## Switches and PoE restart

Use the arrows in switch settings to move a switch one position at a time. The order is saved for the station and applies to **Ports**, HDMI and FPMS. Polling, port lookup, PoE actions and links between switches keep their original bindings.

When moving the station between sites, use **Settings → Switches → Disable** on each switch left behind. The station keeps its address, credentials and port assignments. It stops SNMP polling and scheduled SSH inventory for that entry. **Ports** shows a muted **Disabled** row and excludes the switch from totals, offline warnings and PoE operations. The switch and its ports keep their current power state.

Finish any pending PoE restart or restore power to a port left off before disabling a switch. Use **Enable** to resume polling with a fresh reading. If every switch is disabled, new boards use their jumpers for identification.

Settings → Switches lists the switches of the stand; **Add switch** takes a switch's address and SNMP read access (a community for v2c, a user for v3). With them a module gets its switch and port as its board, `sw01 Gi0/3` (the switch's sysName before the first dot, then the port's description or name), and the Ports page shows each switch's front panel port by port. A port that leads to another switch of the list is a link, never a module's port: it shows that switch's own MAC (its base MAC, the MAC of its VLAN interface, or the MAC of its address in the provisioner's ARP cache). The same switch cannot be added twice under two addresses. Two switches with the same sysName give boards that look the same: Settings and the Ports page warn about it, rename one on the switch.

Verified switch models use the physical positions and printed port numbers of their front panel. On a phone, scroll the panel sideways to keep that order. Other models show **Automatic port order**. Supported panels and manufacturer references: [Switch front panels](switch-front-panels.md).

Write access is optional and configured per switch: a write community for v2c, or a separate user for v3. **Check write access** writes one PoE port's current value back without cycling it. With write access, select a module or booting Pi on **Ports** and choose **Restart PoE** in the port card. On the dashboard and the module card the button is called **Restart**. PoE goes off for five seconds and then back on. Ports leading to another switch or provisioner remain protected, as does a module currently writing its bootloader EEPROM. A port which fails to come back on is listed with **Power on**.

On **Ports**, an explicitly selected port with Ethernet down also offers **Restart PoE** when the switch reports PoE **delivering**. The confirmation names the port and explains that the connected device cannot be identified. No MAC or module record is required; disconnected historical modules are not added to batch restart selection. Merely enabled/searching PoE, a fault or deliberately disabled power does not qualify. Write access, fresh switch state and the last-moment EEPROM check still apply.

On the Huawei S5735I-S8U4XN-V2 the SNMP write user needs read and write access to `HUAWEI-POE-MIB::hwPoePortEnable.<ifIndex>` for each port it controls. Before a restart, the station reads that port again. It proceeds only when the switch reports `enabled(1)`. The power reading in watts is a separate measurement.

A device on a port that announces itself over LLDP or CDP (switches, access points, phones, WLAN Pi OS) is described on the port's details under **Says about itself**, and the line of each switch tells how many neighbors it knows; for a device that says nothing the details name the maker of its MAC address. See [what the device says about itself](unrecognized-devices.md#what-the-device-says-about-itself-lldp-and-cdp).

## Network access

Keep the provisioning subnet isolated on the switch. A dedicated Ethernet port with Wi-Fi for management
is one option; a correctly configured hybrid port can carry an isolated provisioning VLAN alongside tagged
management networks. Do not bridge the provisioning subnet into an ordinary LAN.

The modules' `/scriptexecute` endpoint has no login: it accepts only clients on `172.20.0.0/16` and the server itself. Other networks receive HTTP 403. Keep nginx connected directly to the clients; do not put a reverse proxy in front of this endpoint or configure nginx `set_real_ip_from` / `real_ip_header`, which would make the client address depend on a forwarded header.

Files under `/uploads`, including OS images and packages, can be downloaded by anyone who can reach the provisioner's web server. Keep secrets out of these files and restrict access to the server.

## Unrecognized devices

On Ports, **Unrecognized** / **UNR** means that a MAC has not been matched to a
module. A new module is added automatically when its utility OS requests
the provisioning script; no manual registration is needed. The initial booting
window is 180 seconds for recognized Raspberry Pi MACs with a known link age.
The later unrecognized state does not prove a hardware fault. Follow the
[discovery troubleshooting guide](unrecognized-devices.md) to check the switch,
DHCP, boot-file delivery, HTTP and console evidence on wlanpi-da2.

## Module diagnostics

Open the module card's **Module diagnostics** section for storage, power and temperature, RAM availability, Ethernet and boot information. It shows measurements, kernel evidence and suggested checks, and can collect a fresh snapshot while the target waits in the utility OS. See [Module diagnostics](module-diagnostics.md) for interpretation and limitations.
