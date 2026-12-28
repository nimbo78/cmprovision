> **Language / Язык:** [English](usb-prep.md) | [Русский](ru/usb-prep.md)

# Prepare CM4 boards over USB

[Operations](operations.md) · [Full USB provisioning](usb-provisioning.md) · [M4+ hardware](hardware/wlanpi-m4-plus.md)

Both USB modes can also be started and stopped from the [HyperPixel or Waveshare panel](fpms-display.md#usb-modes). The panel uses the active project for USB → ETH.

## Write one project to a batch of CM4s

The **USB → ETH** badge identifies the hybrid workflow. USB starts the board and Ethernet carries the image. The Dashboard shows the badge during review. Once **Accepting USB boards** appears, the badge stays on HDMI and HyperPixel until **Stop**. Small FPMS panels and text HDMI show **USB->ETH**. The **USB Prep** badge on these displays is reserved for the timed bootloader-only mode.

1. On the Dashboard, select **USB prep → Flash active project** to review the active project. Use **Change project** to pick another CM4 eMMC project for this batch. If the stand has no active project, select **Choose project**, then **Review write**.
2. Check the image filename, its uncompressed SHA-256, the EEPROM firmware and its SHA-256. **Start batch and erase eMMC** authorizes the provisioner to erase eMMC and write this project on **each new USB-connected CM4** until you select **Stop**. Boards that boot over Ethernet continue to use the stand's active project.
3. With the first CM4 powered off, set BOOT and OTG for USB device mode. Connect its Ethernet to the stand switch and its USB programming port to the provisioner. Leave the jumpers and both cables in place through **Done**. Connect each subsequent board the same way.
4. The Dashboard lists each board with its Ethernet MAC (or serial if unavailable), hostname when known, and write status. Open its link for the device log. After **Done** or **Failed**, polling and reconnecting the board leave the eMMC untouched. Select **Flash again** once to authorize one more write to that board. With USB and Ethernet connected, Utility OS can pick it up without a reboot.

**Retry requested** means the station is waiting for the board to collect the job. Reconnect a removed board in USB boot mode. If the station shows **Retry blocked**, read the reason in the board's row. The previous write result stays in the device log. If the project or image changed, stop the batch and review the new selection before starting another batch.
5. Select **Stop** when the last board has started writing. This closes the batch immediately. Boards already writing finish verification. If `rpiboot` was already running before the batch, normal USB provisioning may erase a new board or one still booting. Check the active project and USB boot service before connecting another board.

The CM4 loads Utility OS into RAM over USB. It prepares its EEPROM, downloads the image over Ethernet, writes eMMC and verifies the uncompressed SHA-256 by reading the image back. If the project specifies EEPROM firmware, its settings apply. Otherwise the board gets the firmware and settings configured in USB prep. For enrolled boards, use an image-only project with the [enrolled USB profile](enrolled-cm4-boot.md#physically-connected-cm4) to preserve the site key.

If the board is still running a previous Utility OS session when you start a batch, wait for any active write to finish. Disconnect USB and PoE Ethernet from the board for 5 seconds. Leave BOOT and OTG in USB device mode. Reconnect Ethernet, wait for the switch to supply power, then reconnect USB. Disabling a hub port in software can leave USB power on. For **Flash again** in the current batch, keep both cables connected.

`Done` confirms the EEPROM result and the image read-back. USB boots skip the project's first-boot OS check and the scripts and packages attached to it. Power off the finished board, disconnect USB, return BOOT and OTG to their normal positions, then apply power to boot the installed OS according to its EEPROM boot order.

### USB fallback

With matching station and Utility OS builds, a CM4 booted over USB waits 60 seconds for the Ethernet carrier. If the link is still down, the board checks the station over the same USB data cable. **USB → ETH** can now erase eMMC and write the reviewed project even with Ethernet disconnected. **Bootloader only** still prepares only EEPROM. Keep power and USB connected through **Done**. A PoE-powered board still needs power from its Ethernet cable or another suitable supply.

On the module's HDMI output, `waiting for the network link` is normal during that first minute. The station replies to the USB check automatically. No operator confirmation is needed. With automatic USB recovery, a module still missing its USB connection at the first check announces `USB not configured, retrying device detection` and reconnects its own USB interface once. Keep the cable connected and look for `USB fallback active`.

Utility OS 2026.12.4 only retries if USB has not been configured. Version 2026.12.5 also handles a configured USB link that cannot reach the station. With Ethernet still down, three consecutive timeouts and an unresolved station address on USB trigger `USB peer unresolved, retrying device detection`. Both paths share a single retry before requesting a script. Any HTTP response from the station disables the retry. This leaves hub power and other USB devices alone.

The Dashboard shows the physical USB port as soon as the station detects the boot ROM. Once Utility OS connects, a known board also shows its MAC address. The station estimates the first minute from USB detection. **Waiting for USB fallback** means no provisioning request has arrived yet. After two minutes the station flags the delay. **USB transmission stalled** means the station saw transmit errors without progress. Check the data cable and power supply. These observations do not start a write or count as failed boards.

The station's HDMI and front panel show the most urgent pending USB stage in the header. **TX!** indicates a stalled reply. **USB ?** indicates a delayed request. A previous batch's **Done** does not prevent a new batch from starting automatically. For a board already **Done** in this batch, use **Flash again** in its row.

**Awaiting retry** means the previous attempt failed or was blocked. Check the error before choosing **Flash again**. If the board had no detectable storage, follow **Power cycle to retry** after checking the hardware.

If the module stays at the default USB address, the station can request one [USB runtime resume](https://docs.kernel.org/driver-api/usb/power-management.html). With rpiboot active, the station checks the port 25 seconds after BCM2711 detection and again at 90 seconds, after the module has had time to retry. The check applies to the four-port hub directly above the module.

| Hub | Other devices allowed on that hub |
| --- | --- |
| Terminus `1a40:0801` | One idle Bluetooth adapter `0489:e0e2`. USB Diag also permits one idle single-port FTDI `0403:6001`. |
| Genesys Logic `05e3:0610` | One idle single-port FTDI `0403:6001` for both provisioning and USB Diag. Devices on the upstream hub keep their power settings. |

The station reserves the FTDI line using the same lock as Console. If the line is busy, the connected devices change or the module has already appeared, the station skips the retry. It allows up to six seconds for runtime suspend, then restores the original adapter settings. Port power stays on. Inspect `journalctl -b -u 'cmprovision-usb-boot-rescan@*'`. For undervoltage use a [separately powered data hub without upstream back-power](https://www.raspberrypi.com/documentation/computers/raspberry-pi.html#back-powering).

During an ordinary CM4 USB boot, the module's HDMI shows the countdown to the USB check. **Overall progress** uses the same stage weights as the station dashboard. The smaller line shows the current step, its own percentage and the MiB written or read. Blue means writing and teal means verifying. A recovery checkpoint does not reset progress. The large percentage stops at 99% until the script signals success with green `DONE`. With an older station that supplies no plan, **Current step** shows only that step's progress.

**Live log** shows the latest lines from the module's first console beside progress on wide screens (128 columns or more) and below it on smaller screens. It refreshes every second, even while the percentage stays the same. Look for red errors and amber retries. No keyboard is required. The panel omits download URLs and uses only the visible console, so check the station's module details for individual script logs.

With a keyboard, use **Alt+F1** for the original text output, **Alt+F2** for the debug shell and **Alt+F3** for the combined view. Enrolled boot keeps the key fingerprint on the original console. The text console also stays visible if the display is smaller than 72 × 23 characters or the viewer cannot read the console.

The board selects the transfer path once, before requesting a script. A delayed DHCP reply, a broken download or Ethernet coming up during a USB write cannot start a second run. The station checks the selected batch again before authorizing a write. The ordinary image writer and full SHA-256 read-back still apply. The label **USB fallback** records that the link was down at the start. Check the Ethernet port separately before deploying the board.

The [Linux USB gadget](https://docs.kernel.org/usb/gadget-testing.html) provides a CDC ECM network interface alongside the read-only diagnostics channel. Each cable has its own network namespace, with no default route or web administration. The station serves the module protocol and files for that attempt. Trust only physically controlled cables and boards. Enrolled boot keeps its pinned HTTPS connection over Ethernet. Earlier utility images, including 2026.12.2, keep waiting for Ethernet.

If the board stays at **waiting for the network link**, check both installed versions, the USB data cable, BOOT and OTG. On the station, inspect `journalctl -b -u 'cmprovision-usb-link@*'`. A missing ECM interface leaves Ethernet available. Reconnect a board only after confirming the intended mode and project.

### Recover after unplugging a board during a write

If a board loses power during **USB → ETH**, the station may still show **Writing**. After a minute without write or verification progress, the row shows **No report**. During scripts the threshold is ten minutes. A slow or disconnected network can also cause this warning.

If the board has already been removed, keep the same batch open. Leave BOOT and OTG in USB device mode and reconnect Ethernet and USB as before. No button is needed.

- The station marks the attempt **Interrupted** when progress and USB reports have stopped, the USB device has disappeared, and a recent switch snapshot confirms the original port has neither link nor PoE. USB fallback needs only the USB evidence. If the switch cannot confirm removal, the row can stay at **No report** until the board returns.
- A new boot of the same board, observed directly over USB, can start one new attempt after the silence threshold. A board that returns sooner waits for that threshold. The station checks the serial, MAC, eMMC identity, transfer path and approved project, then verifies the written image. Restoring Ethernet in the same boot does not authorize another write.
- If USB diagnostics are unavailable, confirm that the write has stopped and check the MAC address. Select **Mark interrupted**, then **Flash again** in the same batch. The first action rejects late reports and does not cut power. After **Done** or a reported **Failed**, a retry still requires **Flash again**.
- **Stop** ends automatic retries. Close any remaining silent write under **Previous USB → ETH batch** after confirming it stopped. Check the mode before reconnecting power. **Bootloader only** updates EEPROM. A **new batch** writes its selected image to eMMC.

## Prepare the bootloader only

Use **Bootloader only** to enable network boot and move the board to the PoE switch later.

| During USB prep | Afterwards, on the stand |
| --- | --- |
| EEPROM is updated; the OS on eMMC stays in place | The active project can overwrite target storage |
| Wait for **ready** | Wait for the normal provisioning result |

> [!IMPORTANT]
> In bootloader-only mode the OS stays on eMMC. The preparation script can arrive over Ethernet or USB fallback.

<a href="diagrams/usb-prep-flow.png"><img src="diagrams/usb-prep-flow.png" width="100%" alt="Prepare EEPROM with USB and Ethernet, disconnect all power and release boot controls, then provision over Ethernet with PoE"></a>

*Select the image to enlarge it. For interactive exploration, download [the standalone HTML](diagrams/usb-prep-flow.html) and open it in your browser. Screenshots below use demo data.*

## Before connecting a board

- [ ] The provisioner works and remains a **USB Host**.
- [ ] The intended project is ready for the later network run.
- [ ] You have a short **data-capable** USB cable and a powered hub with enough capacity for the target.
- [ ] Both units have Ethernet to the isolated stand switch.
- [ ] Target **PoE is disabled** for this USB-powered setup; Ethernet data remains enabled.

## 1. Turn on USB prep

On **Dashboard**, find **USB prep** and select **Bootloader only**. Below 1440 px, the tile has its own row.

<a href="assets/guides/usb-prep-start.png"><img src="assets/guides/usb-prep-start.png" width="500" alt="USB prep tile with numbered callouts for Bootloader only and Bootloader settings"></a>

**1 — Bootloader only** starts preparation. **2 — Bootloader settings** opens the firmware and EEPROM configuration under **Settings → Provisioning → USB Prep**.

The card shows **Bootloader only**, the remaining minutes and **Connect a board over USB**. If the button is disabled, read the reason and add or select EEPROM firmware first.

USB Prep starts a stopped USB boot service for the duration of the mode. **Stop** or an expired timer stops a service that USB Prep started. A service that was already running keeps running. Enable a masked USB boot service in the primary station role before you start USB Prep.

## 2. Connect and prepare the target

> [!WARNING]
> Disconnect **all target power** before changing BOOT or OTG. PoE restart cannot power off a USB-powered target. Leave the provisioner's boot controls unchanged.

1. With the target unpowered, select **USB Device** routing and assert **BOOT / nRPIBOOT**.
2. Connect provisioner USB-A → powered hub → target programming connector.
3. Keep target Ethernet connected to the switch, with target PoE off. Connecting the USB data cable powers and boots the target.
4. Wait for **ready**. Both LEDs fading in turn also indicate readiness.

| Purple Mcuzone `CM4_WiFi7 Rev1.0` / M4+ | Preparation | Later normal boot |
| --- | --- | --- |
| **BOOT** jumper | Fitted | Removed |
| **OTG** jumper | Fitted: Device | Removed: Host |
| Programming cable | HDMI-side **USB-C power and Program** | Disconnected |

For the green carrier or another revision, use the [board-specific table](hardware/wlanpi-m4-plus.md#boot-and-usb-role-controls). AUX USB-C is not the programming connector.

<a href="assets/guides/usb-prep-ready.png"><img src="assets/guides/usb-prep-ready.png" width="500" alt="Actual USB prep tile showing ready, the demo board MAC and the instruction to unplug USB and power"></a>

**Expected:** **ready** and the target MAC. Earlier boards are counted as **+N more**. No OS image, OS check or label is produced at this stage.

## 3. Move it to the PoE stand

1. Unplug USB and disconnect every remaining target power source.
2. Release BOOT and restore USB Host routing.
3. Check the active project, remove the USB connection and enable target PoE.
4. Follow the network run on **Dashboard**, **CMs** or **Ports**. Select **Stop** after preparing the last board.

**Expected:** the board boots from the network and starts the active project's run. The normal run replaces its USB-prep-only status.

## If ready never appears

| What you see | Next check |
| --- | --- |
| **Bootloader only** disabled | Check **Firmware** and **Bootloader settings** for the reported problem |
| **Connect a board over USB** persists | BOOT, Device routing, programming connector, data cable and power |
| USB files transfer, but no board appears | Target Ethernet, DHCP and connectivity to the provisioner |
| **failed** | Open the MAC link and inspect its log before retrying |
| **no report** | Check power and both cables; this is not ready |
| Installed OS boots after preparation | Check saved EEPROM boot order and network availability |

For the continuous USB-server log, run on the provisioner:

```sh
sudo journalctl -u cmprovision-rpiboot -f
```

<details>
<summary>Boot order, timeout and batch behaviour</summary>

Default preparation uses `BOOT_ORDER=0xf12`: network first, then eMMC. It uses its own selected firmware/settings, independently of the active project's EEPROM configuration.

A later project with an EEPROM update can restore its own order, for example `0xf21` with eMMC first. A project without one leaves the preparation order in place. Without an answering network DHCP server, that board can wait up to 45 seconds before booting eMMC.

Bootloader-only preparation switches off after **one hour without a board**. Each arriving board extends the timer. Network-booted boards continue normal provisioning while it is on. Boards prepared only for network boot are excluded from the normal batch and notification channels.

</details>

For a complete image write from the USB-booted utility OS, use [Full USB provisioning](usb-provisioning.md). For a target screen and keyboard, use [Local console / tty2](local-console.md).
