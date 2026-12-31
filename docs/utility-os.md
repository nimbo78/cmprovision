> **Language / Язык:** [English](utility-os.md) | [Русский](ru/utility-os.md)

# Utility OS

From 2.31.0 the station serves a 64-bit Utility OS over both Ethernet (TFTP) and USB (`rpiboot`). This temporary OS runs in RAM. The project still chooses the image written to eMMC independently.

The package includes `scriptexecute64/`, built from `utility-os/` with Buildroot. The same link, `/var/lib/cmprovision/etc/boot`, selects the network files and the USB ramdisk in `usb/`. See **Settings → Provisioning → Utility OS** for the selected version. To change it on an idle station, use **Settings → Updates → Utility OS**.

[USB Diag](module-diagnostics.md) in cmprovision 2.31.12 builds a temporary boot profile from the bundled Utility OS 2026.12.6. It runs the CM4 checks in RAM, measures eMMC read speed and reports PCIe, Wi-Fi, Ethernet and power observations. The optional full audit compares eMMC and EEPROM digests. The normal boot selection stays in place.

For ordinary [USB fallback](usb-prep.md#usb-fallback), check the selected version in Settings. From 2026.12.5 a CM4 can reconnect its own USB interface once if the station remains unreachable after USB configuration. This requires a new boot of the module.

Settings reuses the last SHA-256 verification while the file list, expected checksums and file metadata match. If only the bytes change, the page may still show **Verified**. Activating a version or starting DHCP/TFTP or USB boot through the web interface always checks the contents again.

Installation and restore run `tools/boot-link` as `www-data`. A valid managed release stays selected on upgrade. An old 32-bit selection, a missing link or a damaged managed release triggers verification of the bundled 64-bit version. The link changes only after successful verification. If the bundle also fails verification, repair the package before booting boards.

On an idle station with no web access, select the verified bundle with

    cd /var/lib/cmprovision
    sudo -u www-data php artisan updates:utility --activate=bundled-modern

The USB directory includes `bootfiles.bin` from usbboot. Starting with usbboot 20261002, `rpiboot` does not embed `bootcode4.bin` internally; since September 28, 2026, usbboot encapsulates it inside `bootfiles.bin` (`2711/bootcode4.bin` alongside required helpers). When `rpiboot` locates `bootfiles.bin` inside its `-d` directory, it extracts the second-stage bootloader directly from it and serves remaining files from the directory.

For USB boot, `usb/config.txt` sets `boot_ramdisk=1`. The FAT32 ramdisk `boot.img` contains the network tree's kernel, initramfs, device trees and overlays. Starting with 2026.12.3, the CM4 USB copy of `config.txt` sets `dtoverlay=dwc2,dr_mode=peripheral` so the module can expose a USB network interface. Ethernet boot keeps the original overlay. The [USB Prep guide](usb-prep.md) explains the 60-second timeout and which mode can erase eMMC.

The [CM4 ramdisk method](https://github.com/raspberrypi/usbboot#booting-linux) avoids a stall after streaming individual boot files. `tools/utility-os/usb_image.py` builds the image without root privileges or loop mounts. Its `--check` option compares the contents against the source tree with the USB configuration applied. `MANIFEST` covers both boot paths.

The `MANIFEST` in each directory defines the OS release (version, kernel, architecture, build timestamp) and enumerates file SHA-256 checksums. Settings displays these details, and automated test suites verify them against disk contents. Any directory with missing files, altered sizes, or checksum mismatches is excluded from the boot switcher.

## Usage Workflows

The temporary micro-OS boots via network or USB, and its local console provides direct troubleshooting access on the target module:

- [USB Provisioning for CM4](usb-provisioning.md): Project preparation, wiring, flashing with verification, eMMC boot restoration, and OS check constraints.
- [Local Console tty2](local-console.md): Target monitor and keyboard access, login credentials, and diagnostic commands without SSH network dependencies.
- [WLAN Pi M4+](hardware/wlanpi-m4-plus.md): Provisioner and target on matching hardware, Mcuzone carrier revisions, BOOT/OTG toggles, and power delivery.

## Experimental CM5 network boot with eMMC

Select the bundled Utility OS or a compatible managed release with a BCM2712 kernel and both CM5IO and CM4IO device trees. An upgrade keeps a valid managed release selected. Use a module already configured for Ethernet boot, select a CM5 project with a compatible OS image and enable SHA-256 verification. The only supported target is onboard eMMC at `/dev/mmcblk0`. The module rejects scripts from older stations without explicit CM5 authorization.

USB boot, EEPROM updates, CM5 Lite and erasing a sensor via Re-provision are unsupported for this project. Verify network boot, writing, full read-back and cold boot on a test board before operational use.

## Architecture

- `utility-os/` — BR2_EXTERNAL tree `CMPROVISION`: `configs/cmprovision_defconfig`, `board/cmprovision/` (kernel and BusyBox config fragments, init `S99scriptexec`, `post-build.sh`, `post-image.sh`, `config.txt` and `cmdline.txt` templates), `package/` (firmware bootloaders, `raspberrypi/utils`, `bootfiles.bin`), `required-commands.txt`.
- `utility-os/versions.env` — Single source of truth for component versions and SHA-256 hashes.
- XZ images are decompressed with `xz-utils`: it emits explicit format error messages where BusyBox xz can fail silently. BusyBox includes awk mathematical extensions, and util-linux provides `ipcmk` to retain legacy utility compatibility.
- lldpd (since 2026.10.2): Target module advertises its identity to managed switches over LLDP. Buildroot `S60lldpd` launches the daemon on `eth0` (`/etc/default/lldpd`, `-I eth0`), `S61lldpname` assigns hostname `cm-<eth0 MAC without colons>` and system description `cmprovision utility OS <version> (Linux <kernel> <arch>)`, setting `lldp status tx-only`: the OS strictly transmits and ignores neighbor frames. Only the core LLDP protocol is built (CDP, FDP, EDP, SONMP, LLDP-MED, DOT1, DOT3, and custom TLVs are disabled). Script execution runs in the background; failures preserve fallback hostnames without blocking boot. The Ports web view identifies this OS on switch ports (`StandMap::utilityOs()`): a module booted into the utility OS but waiting for script execution is clearly marked as "Stand utility OS running, script not requested" rather than an unknown device. Automated tests: `UtilityOsLldpTest`; QEMU smoke test: `lldp` stage in `tools/utility-os/smoke/check.sh`.
- Flashrom patch in `patches/flashrom/`: returns the message `identical` when EEPROM flashing is skipped. The provisioning script uses this to distinguish matching EEPROM images from performed writes. Both scenarios are validated in QEMU using real flashrom against a file-backed emulated SPI chip (`dummy`), requiring no host hardware access.
- Scripts: `tools/utility-os/build.sh` (build), `test.sh` (automated validation), `update.sh` (version bump), `manifest.sh` (manifest generation).
- GitHub Actions CI: `.github/workflows/utility-os.yml` runs identical builds and tests.

Pull requests rebuild the OS when they change its sources, shipped network/USB boot files,
diagnostic collector or USB protocol tests/fixtures, build or artifact validation helpers, or that workflow.
HDMI/FPMS source and tests run in `.github/workflows/fpms.yml` without rebuilding the kernel;
image-access tests retain their separate workflow. A PR touching both displays and OS inputs
runs both sets of checks. PR and manual builds also test the artifact handoff on a second read-only runner.

The init system maintains backward compatibility with legacy formats, appending `uos=<version>` to start parameters. The server identifies targets by serial number, so parameter syntax is strictly preserved (`UtilityOsInitTest`).

## Building

Host requirement: Debian or Ubuntu x86_64 (WSL test stand or `ubuntu-24.04` runner). Builds run under a non-root user account, outside of OneDrive, and never on the provisioner. Required dependencies: `build-essential bc cpio rsync unzip file wget git python3 perl patch xz-utils bzip2`; for verification: `qemu-system-arm`.

    UOS_WORK=$HOME/uos-work UOS_CACHE=$HOME/uos-cache sh tools/utility-os/build.sh

The script verifies host dependencies, downloads the Buildroot release from `versions.env` with SHA-256 verification, and compiles the system. The built OS tree is placed in `scriptexecute64/`, with full source packages and licenses exported to `$UOS_WORK/output/legal-info`. Initial compilation takes approximately one hour; subsequent runs leverage download caches and ccache in `$UOS_CACHE`.
When build inputs change, the working output directory is rebuilt from scratch: otherwise `linux-custom` can retain stale kernel sources, and rootfs may retain obsolete binaries or disabled components. Cache tracking monitors the entire `utility-os/` tree (package recipes, patches, config fragments, rootfs overlays) and build, hashing, manifest, and licensing scripts; generated `__pycache__` artifacts are excluded. Download and compiler caches are preserved across clean builds, keeping unchanged runs fast and incremental.

## Automated Verification

    sh tools/utility-os/test.sh

- Kernel: required configuration options are compiled in;
- Composition: all utilities listed in `required-commands.txt` are present, loadable kernel modules are absent, network login services are removed;
- QEMU (`qemu-system-aarch64 -M virt`) boots the exact `kernel8.img` and `scriptexecute.img`, init queries a mock server following an initial 502 response, returning startup parameters, utility versions, and CLI messages;
- Size constraints and `MANIFEST` validation;
- The USB ramdisk contains the selected kernel, initramfs and expected USB-specific configuration.

CLI messages are recorded in `tests/fixtures/utility-os/messages.txt`. PHPUnit (`UtilityOsMessagesTest`) validates them against regex patterns used by the server to explain failures. Pi-specific hardware features (LEDs, SPI/flashrom, `vcgencmd`, hardware jumpers, eMMC) are validated on real hardware.

## Version Updates

    sh tools/utility-os/update.sh --check     # 0: up to date, 10: updates available, 1: query failed
    sh tools/utility-os/update.sh             # updates versions.env and displays diff

Component update policy: Buildroot tracks the active LTS branch, kernel follows the latest `stable_*` tag, firmware uses the latest release, `raspberrypi/utils` tracks latest commit, and usbboot tracks the latest tag. Migration to subsequent Buildroot LTS releases is performed manually. Under [Buildroot LTS policy](https://buildroot.org/lts.html), starting in 2025 LTS releases occur in February of odd years (2025.02, 2027.02). The February 2026 release is not an LTS release.
Checksums are strictly enforced: downloads with mismatched SHA-256 abort the build immediately. Partial downloads leave pinned versions unchanged.

Once a month CI checks the pinned versions. When a component changes, Buildroot compiles and QEMU tests the OS on a runner with read-only repository access. A separate job can then open a PR against `main` with the version changes and boot files. Review the diff and the build log linked from the PR, then check the candidate on the bench.

On a fork, enable Actions and allow it to create pull requests in **Settings → Actions → General**. Approve the PR checks if GitHub requests approval. If GitHub pauses the schedule after 60 days of inactivity, select **Enable workflow**. [GitHub token permissions](https://docs.github.com/en/actions/concepts/security/github_token)

## Releasing a New OS Version

1. Run `update.sh` (or merge CI PR), `build.sh`, and `test.sh`.
2. Commit `utility-os/versions.env`, `scriptexecute64/`, and `tests/fixtures/utility-os/messages.txt`; run full PHPUnit test suite.
3. Package `.deb`, deploy to provisioner, test on hardware via the UI switch: flashing with verification, EEPROM, LEDs, OS check, PoE restart resumption, and boot timings.
4. On `main`, the independent Utility OS release workflow publishes `utility-os-<version>` with the signed update manifest, boot files and matching `legal-info` sources. Each release starts with an empty build cache so its compiler inputs come from the pinned sources. Allow time for a cold build. Only the release job receives the signing key. It uses a fresh runner and the expected version from the triggering commit. An already published version is skipped.

If publication stops between uploads, select **Re-run failed jobs** in the original Actions run while the prepared artifacts are retained. The publisher verifies completed files and adds missing ones. If an interrupted upload leaves an empty or mismatched asset in the draft, publication stops for operator review.

## Source Code and Licensing

The utility OS packages GPL-licensed software (Linux kernel, BusyBox, etc.). Complete source code and license texts are generated via `make legal-info` (`$UOS_WORK/output/legal-info`). Archives are published with each GitHub Release `utility-os-<version>` and preserved in CI artifacts.
Releases:
- [Sources and licenses for 2026.10.2](https://github.com/nimbo78/cmprovision/releases/tag/utility-os-2026.10.2)
- [Sources and licenses for 2026.10.1](https://github.com/nimbo78/cmprovision/releases/tag/utility-os-2026.10.1)
- [Archive for 2026.10](https://github.com/nimbo78/cmprovision/releases/tag/utility-os-2026.10)

The `build.sh` script enriches standard licensing output with `tools/utility-os/legal_info.py`: bundling the upstream Buildroot archive, repository recipes, and matching Bootlin SDK source archives, patches, and licenses. Components are resolved against `summary.csv` inside the verified SDK, and their checksums are verified against the SDK's Buildroot commit. The builder writes `source-complete.json`, required by CI to archive sources. Checksums for individual kernel and Raspberry Pi utils licenses are validated against previously pinned source archives, ensuring updated GPL texts are verified without weakening source integrity checks.

## Troubleshooting

- If the module fails to boot, inspect tty1 and the station logs. Select the verified bundle on the idle station and power-cycle the module.
- Settings warns dnsmasq is not following symlink: verify `etc/dnsmasq.conf` contains `tftp-root=/var/lib/cmprovision/etc/boot`, then run `systemctl restart cmprovision-dnsmasq`.
- USB booting does not start: verify `bootfiles.bin` is present in the `etc/boot/usb/`. Without it, `rpiboot` aborts with "Failed to open second stage bootloader" (systemd restarts it automatically).
- Build fails on checksum mismatch: verify download connection and upstream release. Altered files on existing tags require manual investigation; `update.sh` recalculates hashes when bumping versions, never to mask modified upstream artifacts.
- QEMU test fails before script execution: inspect module console output in `$UOS_WORK/qemu.log` and mock server capture in `$UOS_WORK/smoke/`.

## USB Diagnostics (2026.10.1)

The OS launches a background CDC ACM diagnostic agent before waiting for eth0/DHCP. Ethernet is the primary reporting link; if no report is received within 90 seconds, a USB-connected provisioner can capture a hardware diagnostic snapshot via `cmprovision-usb-diagnostics`. The snapshot tool shares logic with server scripts; the agent exposes neither a login shell nor a block storage device. Newly detected board snapshots are isolated from future flashing runs. For full details, see [Module Diagnostics](module-diagnostics.md#automatic-usb-fallback).

To limit parallel build jobs: `UOS_JOBS=4 sh tools/utility-os/build.sh`.

## Enrolled CM4 transport

A trusted boot image can bind the utility OS to one provisioning station. The trusted kernel command line supplies one value each for `cmprovision.transport=spki-v1`, `cmprovision.origin=https://<host>[:port]` and `cmprovision.spki=sha256//<base64 digest>`. The digest covers the leaf certificate's DER SubjectPublicKeyInfo. Supply the origin without a trailing slash. The utility OS checks the complete profile before its first request and stops if any field or the station key is invalid. The same profile protects the downloaded script, images (including Range requests), the run reports and the installed first-boot service.

After a trusted USB or network boot, the module downloads the project image over Ethernet. USB Prep and projects that flash a generic EEPROM image stop before writing the module. A public EEPROM update can remove the station boot key. Select a project without an EEPROM update for this mode, and review EEPROM updates in the target OS and operator-authored scripts. [Raspberry Pi HTTP boot and the customer public key](https://www.raspberrypi.com/documentation/computers/raspberry-pi.html#http-boot)

The enrolled client checks the public key in the TLS handshake before sending HTTP data. It does not depend on a working clock or public CA roots. Its trust starts with the boot image and its command line. Cold boot over ordinary TFTP alone provides no authenticated copy of either. Follow the [enrolled CM4 boot guide](enrolled-cm4-boot.md) to prepare and verify the boot artifact and station endpoint. [curl public-key pinning](https://curl.se/docs/manpage.html#--pinnedpubkey)
