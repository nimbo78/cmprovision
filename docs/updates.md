# Station updates

Use **Settings → Updates** to check and install stable component releases. This requires the packaged installation on Debian 13 / Raspberry Pi OS Trixie and a working systemd manager.

| Component | What changes | What stays separate |
| --- | --- | --- |
| Application | `cmprovision4`; matching `fpms-lite` only when already installed | The host OS and selected managed Utility OS |
| Utility OS | Temporary Ethernet/USB boot files for subsequently connected boards | Application version and installed sensor OS |

```mermaid
flowchart LR
  Check[Check signed releases] --> Download[Download and verify]
  Download --> Review[Review package plan]
  Review --> Idle{Station idle?}
  Idle -- No --> Wait[Finish unfinished work first]
  Idle -- Yes --> Space{Enough recovery space?}
  Space -- No --> Online[Show shortfall and keep station online]
  Space -- Yes --> Snapshot[Pause and save recovery snapshot]
  Snapshot --> Apply[Install and check health]
  Apply -- Healthy --> Ready[Resume previous services]
  Apply -- Failed --> Rollback[Restore immediate snapshot]
  Rollback -- Failed --> SSH[Maintenance stays on: SSH / local console]
```

## Check and download

1. Open **Settings → Updates** and select **Check for updates**. Opening the page alone does not contact GitHub.
2. Select **Application** or **Utility OS** in the component list. Read its available version, expandable **What’s new** notes and compatibility result. Old unsigned releases, drafts, prereleases and pull requests are not installation candidates.
3. Select **Download and verify**. Download progress shows received bytes. Verification, package configuration and health checks show their current stage without a fabricated percentage.

The two **Check daily** switches are independent and initially off. They check for new releases about once a day. They do not authorize installation.

### Automatic installation

Open **Settings → Updates → Automatic installation**, enable installation, select **Application**, **Utility OS** or both, and choose the days and hours. Save the schedule and confirm your password. This is off by default. The station stores the schedule locally with the time zone shown when saving. Save it again after changing that zone. A window can cross midnight and belongs to the day it starts. Allow at least 30 minutes.

Every three minutes the timer can start one step. The station checks for the latest signed stable release, downloads it, verifies it and installs it. Application runs first and includes FPMS Lite if already installed. Utility OS follows with a fresh check. No version selection or daily check is required. An incompatible or failed check skips that component for this window. A rollback switches automatic installation off. Review the history before enabling it again.

Active boards, USB prep, running jobs and backups delay the next step. A missed window does not trigger a late installation. Work already in maintenance finishes normally. Expect a brief service interruption. The usual disk space, signature and recovery rules apply. Selective configuration transfer can move daily check preferences. It excludes the installation schedule, publisher keys, operation state and recovery snapshots.

The journal shows the selected component’s next action, current operation and recent history. An operation on the other component remains visible with **View operation**; switching the view never starts an update. Recent events come from the station’s existing history, with up to ten operations. Times use the station’s configured timezone. Release notes, operation logs and recovery tools are collapsed until needed.

## Apply

During installation and rollback the station may stop PHP while nginx stays available. If you open or reload Updates during maintenance, the waiting page checks again every eight seconds. Leave the tab open to return to Updates, or sign in again if the session has expired.

After a successful installation, the journal removes the installed release from the list of offers. The page also refreshes if the installed version reaches the browser after the operation result. If a later check cannot reach the publisher, the last verified release and its check time remain visible alongside the error.

1. Finish all active or unfinished provisioning, OS checks and reserved image jobs. A silent board is still unfinished work. There is no force-install option.
2. Select **Review and apply**, check the prepared version and package changes, then select **Confirm apply**. An active web session is enough to install a verified cmprovision or Utility OS update. Rollback and switching to the bundled Utility OS still require recent password confirmation. **Back** leaves the confirmation without installing. If station components or dependencies changed after preparation, use **Download and verify again** to refresh the prepared files and package plan before retrying.
   For an application update or rollback, the confirmation shows how much space each filesystem needs, how much is free, and how much an eligible older snapshot could release. If a filesystem is short, free the indicated amount on that filesystem and select **Recheck space**. Opening the confirmation keeps the current snapshot in place.
3. Keep station power connected. The worker continues independently of the browser, PHP-FPM and queue workers. A lost connection shows **Reconnecting**; do not submit another installation.
   The last confirmed target and phase remain visible during reconnection. Snapshot preparation, installation and health checks show named stages and elapsed operation time. Expected maintenance responses are handled within the update status area. When the station returns, the operation result and installed version refresh automatically.
   When upgrading from 2.27.0, refresh the page once after completion to load this browser fix; do not apply again.
4. After a successful health check, the station restores its prior service states. Previously masked DHCP/TFTP or USB boot services remain masked.

Checks and downloads can run during provisioning. Critical installation pauses new board starts, conflicting configuration changes and queue processing. The application update requires a consistent snapshot and reinstallable previous packages; insufficient free space or missing recovery material prevents installation. Additional Debian dependency changes are pinned to the reviewed plan and installed from the prepared cache. This is an application recovery mechanism, not a full host-OS downgrade.

The updater keeps **one recovery point per component** for up to seven days from each successful operation. If the scheduler installs cmprovision and then Utility OS in one window, both points remain available. Switching Utility OS replaces only its own point. Status and diagnostic changes do not extend either deadline. Older entries use their recorded completion or update time. The idle updater cleans up locally on status requests and during hourly housekeeping, even when both publisher checks are disabled.

Application snapshots include uploaded images. Downloads preserve a 64 MiB reserve. After confirmation the updater estimates space for the snapshot, temporary database and package files, and the journal. If retiring the old application point would still leave too little space, it keeps both points. Otherwise it retires only the old application point and rechecks free space before taking the new snapshot. The retired point is lost even if the new snapshot fails. A manual application rollback protects its selected snapshot and needs room for a separate safety copy.

Before changing packages, the updater verifies the new snapshot and flushes its files, restore helper and directories to disk. A write error at this stage stops the installation and lets the station resume its previous services.

### Storage and rollback space

Open **Settings → Storage & power → Storage**. The image library separates originals, resume pieces and incomplete downloads. **Review cleanup** lists unused images and shows the original ID beside each extra copy. Only extra copies are selected by default. Review the size, choose the files and confirm **Delete selected**. The station rechecks project references, active work and the reviewed files. Removing a local entry leaves the remote catalog intact.

Starting with the updater in 2.31.8, a local application recovery point can share compressed images on the same filesystem through hard links. The updater records SHA-256 digests and checks them before rollback. Shared files count once. To retire an unused shared image, delete its entry individually in **Images**. Its bytes stay available for offline recovery until the last link expires. Ineligible files and files on other filesystems are copied into the archive. The first upgrade from an older version uses that version’s snapshot rules.

Storage and Updates use the same calculation for the next application snapshot. Each filesystem has its own peak requirement, free space, potential release from the previous application point and shortfall. Paths on one filesystem share a row. Space on the main volume cannot cover a shortfall on a separate `/tmp`. **Refresh** repeats the measurement. The updater checks actual free space again after retiring the old point. Restoring a legacy snapshot requires room for a self-contained safety copy, so the rollback estimate can be higher.

Stop USB Prep or USB → ETH before installing or rolling back the application. An expired point becomes unavailable immediately. The station waits for the USB batch to close before unlinking shared images so that the approved project stays valid.

A disk fault or an in-place change can damage both links. Keep a separate full backup with images for disaster recovery. Full backups with images and manual `--with-uploads` archives include their own image data.

## Utility OS and recovery

Downloaded Utility OS releases live outside application package directories in `/var/lib/cmprovision-utility-os/releases`. Preparation validates the complete inventory, checksums and required Ethernet/USB files. Checking or downloading never changes the boot selection. Applying changes the boot link as the web user; a package upgrade preserves a valid managed selection. From 2.31.0 a retired 32-bit selection maps to the verified 64-bit bundle, including when restoring an older backup. Select **Use bundled Utility OS** to switch back from a managed release.

Open **Recovery and other versions → Recovery history** and choose **Review rollback** on the desired component. Utility OS rollback switches the boot environment for subsequent board starts. A cmprovision rollback restores packages, data and the Utility OS selection from the application snapshot. Later changes to application data are lost. Rollback turns off automatic installation.

A point for the bundled Utility OS requires the recorded version in the installed application package. If the bundle has changed, rollback stops before pausing services and keeps both points. Use a package containing the required version or choose another verified Utility OS explicitly. Downgrading to cmprovision 2.31.4 brings back a single shared point. Its next status check or cleanup can remove the Utility OS point.

If installation or its health checks fail, the updater restores the immediate snapshot automatically. Interrupted critical operations are recovered without repeating installation; boot recovery recreates the maintenance gate. If recovery fails, the page reports **recovery-required** and the gate stays closed. Use SSH/local console, inspect `journalctl -u 'cmprovision-update-*'` and `/var/lib/cmprovision-updates/private`, and resolve the recorded operation before reopening the stand. Do not delete pending files to bypass recovery.

The protocol-1 boot dispatcher is retained at `/var/lib/cmprovision-updates/recover.py`, outside files replaced by dpkg. It verifies and launches the previous operation's saved Python runner, so a partly replaced updater or trust configuration does not prevent its own recovery.

## Failure diagnostics

For operations started with 2.30.6 or later, systemd checks the saved update state before starting DHCP/TFTP or USB boot, including at power-on. An interrupted operation keeps both services closed until recovery commits a result. The primary station can then resume its previous services. A secondary station keeps its saved masks. If the journal is unreadable, check the station over SSH or the local console before returning it to service.

Expand **Operation details and diagnostics** in Settings → Updates to see the failed phase, exception type and operation reference. **Download diagnostics** asks for your account password again and exports a bounded JSON report. Keep the reference with the report when requesting help. It distinguishes the original failure from any failure during automatic recovery, and records code locations and constrained HTTP status/OS error numbers. Passwords, response bodies, private command output and unexpected exception messages are excluded.

Reports are retained privately on the station for the latest 20 diagnostic operations, with pending/recovery-required records protected from cleanup. For an unavailable web interface, use the reference over SSH: `sudo journalctl -u 'cmprovision-update-*' --no-pager`. A missing report does not mean an installation succeeded: use the recorded operation outcome and maintenance state. Do not remove pending markers to bypass recovery.

Interrupted read-only HTTP transfers have at most three attempts. A payload retry starts with a fresh partial file; certificate, signature, checksum and size failures remain rejections. Installations are never repeated by this retry policy.

## Publisher and release administration

`/etc/cmprovision-updates/publisher.json` and `publisher.pub` are root-owned trust configuration. The browser cannot change the repository, key or download URLs. Metadata uses a detached minisign signature and binds the exact stable tag, source commit, compatibility, filenames, sizes and SHA-256 digests. HTTPS and checksums complement signature verification.

Stable application publication requires `CMPROVISION_UPDATE_SIGNING_KEY` in GitHub Actions and the matching versioned public key. Artifact-only and draft-only builds remain available without the production signing key. Independent Utility OS publication builds and tests the pinned source, includes its complete matching legal-info archive and never replaces published version assets. Bump `UOS_VERSION` before publishing different boot files under a new version.

Keep the signing key outside the repository, with a protected recovery copy. Stations need only its public part. Revocation/rotation requires an administrator to deploy a new trusted public key; the browser cannot authorize its own new trust root.
