# Station backups

[Русский](ru/backups.md) · [Data-only backups and upgrades](upgrading.md) · [Selective transfer](configuration-transfer.md)

Open **Settings → Backups & transfer** to create an encrypted station copy, configure remote storage and enable a schedule. Full restoration is an administrator command over SSH.

A destination with management HTTPS keeps its existing `/etc/nginx/sites-available/cmprovision` during full and classic snapshot restores. Its TLS listeners and access rules belong to that station. The web restore group still covers the saved PHP configuration.

> [!IMPORTANT]
> Keep the archive master password separately. It is never included in the copy. Changing it affects future archives; older files still need their original password.

```mermaid
flowchart LR
    A[Manual request or schedule] --> B{Stand idle?}
    B -->|Busy| C[Wait and coalesce requests]
    C --> B
    B -->|Idle| D[Freeze changes and capture consistent data]
    D -->|Browser| E[Encrypt and verify local file]
    D -->|SFTP / FTP / FTPS| F[Stream encrypted archive]
    F --> G[Read back, verify and publish]
    E --> H[Restore original service role]
    G --> H
    D -->|S3| I[Save encrypted archive locally]
    I --> J[Restore original service role]
    J --> K[Upload or resume]
    K --> L[Read back, verify and publish]
```

## Choose the copy you need

| Workflow | Contents | How to restore |
|---|---|---|
| **Selective import / export** | Selected projects, scripts, labels and supported setting groups | Review and import in the web interface |
| **Download backup** | Existing data-only archive, without provisioning images | `cmprovision-restore --data-only` |
| **Full station backup** | Application data, secrets and the supported OS configuration below | `cmprovision-full-restore` over SSH |
| Automatic upgrade snapshot | Local recovery material for a package update | Existing updater recovery or `cmprovision-restore` |

The existing data-only and selective actions remain available in this same card.

Updater recovery points have a separate [seven-day retention policy](updates.md#apply): the previous point is retired before the next application snapshot's free-space check. The full-backup replacement rules below still verify a new copy before retiring its predecessor.

## What a full copy saves

| Always included | Optional / excluded |
|---|---|
| Consistent SQLite snapshot, application key, projects, scripts, labels, saved credentials and firmware store | Provisioning images: **Include images** |
| NetworkManager profiles, Wi-Fi secrets, supported certificate files, VLAN settings | Sensor OS-check packages: **Include sensor packages** |
| Local interactive administrators, password hashes, authorized SSH keys, SSH host keys/configuration and sudo configuration | Running jobs, browser sessions, caches, temporary uploads and active confirmation tickets are cleared |
| Host name/locale, time zone/NTP, cmprovision nginx/PHP configuration, stand role, HDMI/FPMS preferences | Backup master password, machine ID, old backup archives and updater recovery collections are excluded |
| Installed cmprovision/fpms-lite packages and the complete active Utility OS; remote backup profiles with schedules disabled | The underlying Debian installation, unrelated OS packages and arbitrary files outside the fixed policy are outside this format |

The supported baseline is Debian/Raspberry Pi OS **Trixie** with cmprovision installed. Wi-Fi certificates/keys referenced by profiles must be under `/etc/NetworkManager/certs/`. Custom SSH key or authorization sources outside the supported inventory prevent a successful full copy; resolve the reported configuration first. Standard Trixie locale/time-zone aliases are handled explicitly.

## Create or schedule a copy

1. Confirm your **account password** when requested. This authorizes the operation.
2. Open **Master password**, enter an archive password of at least 12 characters twice and save it.
3. Choose **Download in this browser**, or **Add destination** and save a remote profile.
4. For SFTP, read the server fingerprints, compare them with the server administrator's trusted value and explicitly accept a key. Choose **Test** to verify write/read/delete access.
5. Choose optional images/packages and select **Create encrypted backup**. You can leave the page and reconnect. Use **Cancel job** to request cancellation of an unfinished backup.
6. Use **Schedule** to opt in to daily/weekly copies. The default is off; the suggested time is **03:00 in the station time zone**. Choose one remote destination. Retention is fixed at **one verified copy per destination**, including profiles saved with a larger limit.

Busy stations wait for active/reserved work to finish. Missed schedule slots coalesce into one request. Repeated autumn hours run once; a missing spring time runs at the first valid minute. Changing the station time zone establishes a fresh schedule boundary.

A copy deferred for several days covers schedule slots up to its actual snapshot time. Selecting images/packages requires every usable database reference, including completed split copies, to exist with matching checksums/sizes. Missing selected payloads fail creation or restore inspection; pending/failed image downloads are excluded from usable references. SQLite reference inspection runs as www-data, supports databases up to **512 MiB** and **4,000 payload references**, and requires temporary space for another database copy.

Percentages appear only for measured byte counts. Preparation and streaming remote upload with unknown total size show an activity state. Verification completes before a copy is advertised as usable. Only the latest verified browser copy remains available, for up to **one hour**; its predecessor's link expires after replacement. Failed or canceled creation preserves the previous usable copy. The last **50 job summaries** remain without retaining their archives.

![Full station backup in Settings](images/full-station-backup.png)

*Demonstration data; remote credentials are never displayed.*

## Remote storage

| Type | Required configuration |
|---|---|
| SFTP | Host, port, login, password or PEM private key, pinned server public key |
| FTPS | Explicit TLS (default) or implicit TLS, login/password; optional custom CA |
| Plain FTP | Explicit acknowledgement that transport credentials are exposed on the network |
| S3 / S3-compatible | Bucket, region, access/secret keys, optional session token and HTTPS endpoint/custom CA |

Blank credential fields preserve the saved value. **Clear saved value** explicitly removes one. Never put credentials in a URL. S3 uses a configured profile without ambient instance credentials.

SFTP, FTP and FTPS stream the archive during capture and require a new backup after an interrupted stream.

### S3 and Garage

The **Test** button writes, reads and deletes a small probe. A full backup also exercises multipart upload and read-back.

- **Amazon S3.** Grant `s3:ListBucket` on the bucket. For objects under the backup prefix, grant `s3:GetObject`, `s3:PutObject`, `s3:DeleteObject`, `s3:ListMultipartUploadParts` and `s3:AbortMultipartUpload`. Bucket listing permission lets the station distinguish a missing archive or marker (HTTP 404) from denied access (HTTP 403). [S3 API permissions](https://docs.aws.amazon.com/AmazonS3/latest/userguide/using-with-s3-policy-actions.html) · [Missing objects in S3](https://docs.aws.amazon.com/AmazonS3/latest/API/API_HeadObject.html)
- **Garage.** Grant the station's API key read and write access to the backup bucket. [Garage bucket access](https://garagehq.deuxfleurs.fr/documentation/quick-start/#allow-a-key-to-access-a-bucket)

Allow space on the station's `/var/lib/cmprovision-backups` filesystem for the selected data, temporary capture files and a **256 MiB free-space reserve**. The station writes the encrypted archive to a private local file and authenticates its contents against the captured manifest before accepting its size and SHA-256. It restores the original services before contacting the destination, so provisioning can run throughout the transfer and read-back.

A pending backup created by an earlier test build also needs its local encrypted archive for authentication. If that file is missing or damaged, create a fresh backup. The station keeps previous remote copies until a new backup passes verification.

After a temporary connection failure, the backup timer retries the same job. The delay starts at one minute and doubles up to 15 minutes. The station keeps the archive across outages and worker restarts, checks which parts the destination has accepted and sends the missing parts. If capture stopped before the archive was complete, the job reports a permanent failure, or an older release already marked it **Failed**, fix the reported cause and create a new backup.

If you cancel while the destination is unreachable and the station knows it has yet to send the completion marker, it frees the local archive and accepts new backup jobs. After its next successful backup to that same destination, it cleans up the canceled upload's parts or its completed, unpublished object. If the marker may already have reached S3, including when an older job lacks that detail, the job keeps its archive and waits for connectivity. Once publication may have begun, the station verifies the remote archive and finishes publishing its marker, even if a cancellation arrives. Provisioning stays available during this wait.

### Verified copies and cleanup

Each station writes into its own UUID namespace. After reading back the encrypted archive, matching its size and SHA-256, and publishing its completion marker, the station keeps **one verified copy per station and destination**. It retires older copies using its local ownership records for that destination. Restoring on the same station keeps those records. Migration starts a new station identity with an empty remote ownership ledger.

A cleanup warning leaves the new backup usable. Inspect `journalctl -u cmprovision-backup-<job-id> -u cmprovision-backup-recovery.service` for the failed retention step. The next successful backup retries cleanup of recorded copies.

Publishing that verified completion marker finishes the remote copy: cancellation arriving afterward does not undo it. If station service cleanup is interrupted, recovery finishes retention without uploading the archive again.

S3 bucket versioning may retain old object versions. A lifecycle rule on the dedicated backup prefix can expire abandoned multipart uploads, including sessions the station can no longer identify.

An object can lack an ownership record after an interrupted publication or an in-place restore with an older release. For manual cleanup, first read back the newest archive and verify its SHA-256. For each older candidate, match its name, station ID, byte size and SHA-256 in `.complete.json` against the successful job on the station and verify the object's bytes. Remove only the confirmed older archive and its marker. Leave objects with incomplete evidence in place.

## Preview restoration

A full archive created by cmprovision 2.30.22 records whether the switch credential vault was present.
Use **cmprovision4 2.30.22 or later** to preview or restore that archive, including a pre-restore
`before.cmpbackup`. This requirement also applies when the vault was never set up. When recovering onto a
fresh station, install the matching station image or update the restore tool as part of the cmprovision4 package first.

Install a compatible Trixie station first. Copy the `.cmpbackup` file onto protected storage with enough room for authentication, staging and a fresh recovery copy. The process preserves at least **256 MiB** free; required package capture also checks space before repacking. Repacking uses one compression thread. The archive limit is 1 TiB; configuration metadata is limited to 16 MiB per file and 64 MiB in total. Payload staging reads the archive once.

```sh
sudo cmprovision-full-restore /srv/restore/station.cmpbackup
```

Enter the archive master password at the terminal. A protected inherited descriptor is also supported with `--password-fd`; passwords are never command-line arguments. Inspection authenticates the complete encrypted stream and checks every allowed path, file size and hash before destination writes.

The preview lists changed groups, preserved groups, selected accounts, software installation and excluded payloads, without secret values. It prints the source station/version and encrypted archive SHA256. Review that identity before applying.

## Apply a migration

When restoring the same station after reimaging, select `--mode same-station --groups network` to restore its NetworkManager profiles. For a managed VLAN such as VLAN 15 on `eth0`, the named parent must exist. Preview accepts the saved VLAN profile before its virtual interface exists. On apply, NetworkManager loads the profile and can bring up the VLAN according to its autoconnect setting.

The default **migrate** mode preserves destination networking, SSH host keys/configuration, host identity, emergency administrator and stand role. It restores application data and the selected supported groups.

```sh
sudo cmprovision-full-restore /srv/restore/station.cmpbackup \
  --mode migrate --apply --yes
```

To restore selected account credentials and explicitly map a source network interface:

For a Wi-Fi profile bound only by MAC, use the source permanent MAC as the mapping key, for example `--map-interface 02:00:00:00:00:01=wlan0`. Map both rescue AP/client radios when replacing hardware: the AP profile and private controller configuration are rewritten consistently. Omit network restoration to preserve destination networking, including its rescue credentials.

```sh
sudo cmprovision-full-restore /srv/restore/station.cmpbackup \
  --mode migrate --groups time,display,web,network \
  --map-interface eth0=eth0 --account operator --emergency-user rescue
# Review the preview, then repeat the same options with --apply --yes.
```

Mappings use destination interface MAC addresses. Name/UID/GID conflicts or missing supplementary groups stop the operation. The selected emergency administrator is preserved. Existing OS service accounts remain. Password hashes are passed to fixed account tools on stdin, and SSH/sudo configuration is checked before use. Open a new SSH session and verify access before closing your existing one.

Available OS groups are `network`, `ssh`, `host`, `time`, `display`, `web`, `role`, `publisher`, `sudo`. Defaults are `time,display,web`. `sudo` configuration is restored only in `--mode same-station`; migration can put selected accounts in existing destination groups. Selecting `role` explicitly restores source service masks, so check the switch/network design first. A fresh migration keeps d62-style masked DHCP/USB services masked by default.

Restored schedules are disabled and the master password must be set again. Migration generates a new backup UUID. Excluding images/packages deactivates the active project; select and validate a usable project before provisioning. Destination Linux networking and SSH are preserved by default, while coherent application data includes the source `.env` and dnsmasq configuration. Review custom stand subnets and application URLs before enabling provisioning.

## Trust archived software

Matching already-installed station packages and a valid installed Utility OS can be reused. Installing archived software verifies its signed publisher manifest and hashes against the **destination's existing trusted publisher key**.

Package reuse also requires a successful `dpkg` check. The installer customizes two configuration files, `/etc/nginx/sites-available/cmprovision` and `/var/lib/cmprovision/etc/dnsmasq.conf`. Their contents can differ from the package defaults if both files remain regular, readable files. A missing file or any other reported change prevents reuse. At backup time, only a verified original release package can be recorded as signed.

Emergency recovery reinstalls archived packages even when their versions match. Captured bundled Utility OS trees replace their slot exactly. Explicitly trusted unsigned managed trees use the same exact replacement in bundled-modern.

Repacked packages and unsigned Utility OS trees are marked **local-snapshot**. To execute them, the administrator must review the preview/archive fingerprint and explicitly add `--allow-snapshot-software`. An encrypted archive password alone does not establish publisher provenance. An explicitly trusted unsigned managed Utility OS tree is restored into the editable bundled-modern slot; it is never given a forged signed managed-release identity.

Read-only preview can list software requiring this permission without granting it. Applying that plan still requires the explicit flag.

## Interrupted restoration

Before destination changes, the command creates and verifies:

```text
/var/backups/cmprovision-full-restore/<operation-id>/before.cmpbackup
```

It uses the password supplied for the restoration. **One verified pre-restore recovery copy** is retained separately from ordinary backups and excluded from later full archives. Older recorded copies are removed after successful restoration and health checks, or during idle cleanup. An active or interrupted restoration protects its recovery material until resolved; manually stored or unrecognized files are preserved.

Runtime service masks and a retained systemd boot guard prevent DHCP/TFTP/USB restarts during restore, including after a reboot or interrupted package configuration. The guard is released only after application/Utility OS health checks. Old job staging remains eligible for expiry after migration; the encrypted pre-restore recovery archive is retained separately. Administrator restores cannot be canceled from the browser.

If restoration fails after changes start, provisioning stays stopped and the maintenance marker remains. Use SSH/local console:

```sh
sudo cmprovision-full-restore --recover
# Review the recorded recovery copy and supply any needed account/interface choices.
sudo cmprovision-full-restore --recover --apply --yes --allow-snapshot-software
```

Only the station-recorded recovery path is accepted in this mode. SSH/account recovery choices still need operator review. Do not delete pending markers to reopen a partly restored stand. If no pre-restore copy was committed, the operation stopped before destination data changes; inspect the recorded service state over SSH before releasing maintenance.

If **backup creation** leaves the station in maintenance, run `sudo python3 -I /usr/lib/cmprovision/station-backups.py --recover` and inspect `journalctl -u 'cmprovision-backup-*'`. Recovery restores the recorded services. An S3 job with a complete local archive can then continue from its saved progress. Package removal refuses an active full-backup gate and retains protected backup state and recovery files.

## Validation level

The loopback FTPS fixture uses TLS 1.2 because of [pyftpdlib's TLS 1.3 truncation issue](https://github.com/giampaolo/pyftpdlib/issues/602). Production TLS negotiation and certificate verification remain unchanged; real FTPS-server acceptance is separate.

The S3 worker tests interrupt a simulated transfer, restart the worker and check the archive bytes, recovered services and previous verified copy. An opt-in HTTPS test stops a process after Moto accepts the first part, then checks that its replacement sends only the missing part and verifies the remote archive. On a physical station, the backup worker was forcibly stopped while sending a full backup with images and packages. Its replacement uploaded only the parts Garage had yet to accept. An independent download matched the original SHA-256, and rotation left one archive and its completion marker.

The automated checks cover the archive policy, authentication/tampering, multi-gigabyte streaming, scheduling/DST, admission/recovery, web authentication and real loopback SFTP/FTP/FTPS/HTTPS-S3 endpoints. Moto also exercises a small unversioned PUT and versioned multipart through rclone. External AWS and MinIO require separate acceptance. A disposable Debian station exercises actual account tools, SSH validation, NetworkManager reload, SQLite as www-data, archived package downgrade/installation, same-version repair and interrupted CLI recovery. An injected configuration failure and simulated loss of runtime state verify that enabled boot services remain blocked until authenticated recovery restores their original role. Use a designated expendable station for physical restore tests.
