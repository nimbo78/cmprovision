> **Language / Язык:** [English](upgrading.md) | [Русский](ru/upgrading.md)

# Upgrade and restore

[Back to the README](../README.md) · [Operating the provisioner](operations.md)

## Install over the existing package

Stable releases include both Debian packages, the experimental station image and checksums.
They are published automatically after successful main checks and the complete build/audit chain;
development versions remain unpublished. See [release automation](../image/README.md#automatic-complete-releases).
Publication does not install the update on a running station or replace hardware acceptance.

Once the updater package is installed, [Settings → Updates](updates.md) can download and install
signed stable releases on an idle station, with a required recovery snapshot and automatic rollback.
Application and Utility OS updates are independent. The manual package workflow below also remains available.

Version 2.6.4 adds Identify after the first-boot OS check, until the module's next reboot. It needs no database migration. Already provisioned sensors keep their existing first-boot script: upgrading the server alone does not add polling to them. Provision them again with the updated server to get the new behaviour. See [first-boot OS check](operations.md#first-boot-os-check).

The 2.6.3 migration adds a per-run destination-disk snapshot. Resume marks from older versions have no such snapshot and are cleared once during the upgrade: an interrupted old run writes from the beginning at its next start. New runs keep their normal split-image resume behavior. The re-provision project option starts disabled. Upgrading from 2.6.3 development builds that already applied this migration does not clear the marks again.

> [!IMPORTANT]
> Never run `apt remove` before upgrading: package removal deletes the database and storage.

```sh
sudo apt install ./cmprovision4_*_all.deb
```

Reload browser tabs that were open during the upgrade.

## Backups and rollback

Every upgrade automatically takes a snapshot under `/var/backups/cmprovision/<timestamp>-<old-version>/` before it unpacks anything, including the old package (since 2.17.0 also from 2.5 and later; before that only from older versions). It needs free space of twice what the application holds (without the uploaded images). From a version older than 2.5 (1.x or 2.0–2.4), if all three snapshot attempts fail, the upgrade stops and leaves the old version installed: try again with no modules on the stand. From 2.5 on a snapshot that cannot be made (a server in use, a full disk) is told in the output and the upgrade goes on; take one yourself with `cmprovision-backup` when you want a way back. The newest completed snapshot stays; older completed copies are removed after the upgrade.

To restore that version and its data:

```sh
sudo cmprovision-restore "/var/backups/cmprovision/<snapshot>"
```

To take a snapshot at any other time, for example before a change of a setting, install `dpkg-repack` so the backup includes the installed package:

```sh
sudo apt install dpkg-repack
sudo cmprovision-backup
```

Replace `<snapshot>` with the actual snapshot directory. By default, backups omit uploaded images and packages. Use `sudo cmprovision-backup --with-uploads` to include them.

Only **one completed snapshot per destination** is retained, including a destination supplied explicitly. The previous copy remains until the new snapshot completes. Legacy `--keep N`, `--keep all` and `CMPROVISION_BACKUP_KEEP` arguments are accepted but cannot raise this limit. `sudo cmprovision-backup --prune` applies the limit without making a snapshot. Cleanup recognizes completed `<date>-<time>-<version>` directories with a regular database copy; unfinished snapshots, links and unrelated files are preserved.

Snapshot creation and pruning are serialized per destination. An active `cmprovision-restore` protects its source through package installation and data restoration; this can temporarily retain an extra copy until restoration finishes.

### A copy to keep away from this server

The snapshots stay on the server they were made on, so they do not help when its card or disk is lost. **Settings → Backups & transfer → Download backup** (since 2.20.0) gives one file to keep somewhere else; the web password is asked again before it. It holds the database, the settings, the firmware store, the SSH key of Re-provision, `.env` and the DHCP config. The images and the packages of the OS check are not in it (they are gigabytes), nor is the system config (the nginx site, php.ini, the network).

The password screen and preparation page both offer **Back to Backup**. Preparation starts automatically and shows a waiting indicator. **Download started** means the file was handed to your browser; use its downloads list for transfer progress and completion. The file is downloaded directly, without buffering the archive in page memory.

The file holds the application key and every password the server keeps (switches, printers, chat bots, sensor accounts), so it is as sensitive as the server itself: keep it where you keep passwords, and do not send it by chat or e-mail. Each download is written to the Laravel log (who, the size).

To put it back on a server where `cmprovision4` is installed (a new one, or this one after a reinstall):

```sh
tar xf cmprovision-backup-<host>-<date>-<version>.tar
sudo cmprovision-restore --data-only <date>-<version>
```

The file is a tar of one folder, named like the snapshots above, with `database.sqlite` and `app.tar.gz` in it, and `--data-only` is what takes it. It puts back the data, runs the migrations of the installed version and restarts the services. Upload the images again, or restore them from a `cmprovision-backup --with-uploads` made on the server.

Without the old package in the snapshot, `cmprovision-restore` refuses to restore it over a different installed version. The helpers are installed with the package; their source is [`tools/backup.sh`](../tools/backup.sh) and [`tools/restore.sh`](../tools/restore.sh).

If you deliberately accept upgrading without an automatic rollback snapshot, the escape hatch is:

```sh
sudo CMPROVISION_NO_SNAPSHOT=1 apt install ./cmprovision4_*_all.deb
```

## PHP security updates

CVE-2026-109618 and CVE-2026-109619 affect PHP itself. Use the fixed patch release
for each supported branch:

| Branch | Minimum version |
| --- | --- |
| PHP 8.3 | 8.3.36 |
| PHP 8.4 | 8.4.27 |
| PHP 8.5 | 8.5.12 |

See the [PHP security announcement](https://www.php.net/archive/2026.php) and
the advisories for [CVE-2026-109618](https://github.com/php/php-src/security/advisories/GHSA-w8hw-w9fx-j79w)
and [CVE-2026-109619](https://github.com/php/php-src/security/advisories/GHSA-6wmf-4rv5-p3rp).
The package requires fixed versions of the real CLI and FPM packages; the generic
`php-cli` and `php-fpm` metapackage versions cannot enforce these patch levels.
Install or upgrade with `apt`, which resolves these dependencies, after refreshing
the package index. Both CLI and FPM must be patched.

On Debian 13 / Raspberry Pi OS Trixie, update PHP 8.4 with no provisioning in progress:

```sh
sudo apt update
sudo apt install --only-upgrade php8.4-cli php8.4-fpm
sudo systemctl restart php8.4-fpm cmprovision-queue cmprovision-queue-images
php -v
php-fpm8.4 -v
```

APT also upgrades the installed extensions tied to the PHP common package.
Restarting the queue workers replaces their long-running PHP processes.
Check **Settings → Services & logs** and reload the interface afterwards.

Composer accepts the fixed branches. Its `config.platform.php` value of `8.3.36`
is a dependency-resolution target. A pre-install check validates the actual CLI
before Composer installs dependencies. You can also run the check separately:

```sh
composer check-platform-reqs --lock --no-dev
```

This checks CLI; confirm FPM's version separately. Rebuild existing Docker bench
images to pick up the update. The image build checks the installed PHP against
the lock file. Upload Progress and the image-upload size limits remain unchanged;
disabling Upload Progress is not required once these fixes are installed.

## PHP and queue workers

From 2.5, the web interface has its own PHP-FPM pool, intended for batches of 40–48 modules starting together. The pool is configured in `/etc/php/<version>/fpm/pool.d/cmprovision.conf` and uses `/run/php/cmprovision-fpm.sock`.

After a system upgrade installs a new PHP version, recreate the pool for it:

```sh
sudo dpkg-reconfigure cmprovision4
```

Two workers run alongside the web interface:

| Service | Work |
| --- | --- |
| `cmprovision-queue` | Switch-port lookup and notifications |
| `cmprovision-queue-images` | Image checksums and image processing; also port lookup when the first worker is busy |

**Settings → Services & logs** shows both workers and their logs. A module receives its script immediately; its switch and port appear a few seconds later. Notifications are grouped into one message per channel every 10 seconds.

SQLite uses WAL mode. Run manual `artisan` and `sqlite3` commands as `www-data`, for example:

```sh
sudo -u www-data /var/lib/cmprovision/artisan about
```

## Switch settings from 2.3 and 2.4

Version 2.4 moves switches into their own list, using the 2.3 switch settings as the first entry. The 2.3 settings remain available for rollback.

- Restoring a 2.3 snapshot restores its database. The next upgrade recreates the switch list from those settings.
- Installing the 2.3 package over 2.4 without restoring a snapshot leaves the 2.4 switch list in place.

Check **Settings → Switches** after either path.

## Other installation changes

The package's post-installation step adjusts existing servers:

- nginx gets `send_timeout 6h` for image downloads.
- PHP's `upload_tmp_dir` moves to disk next to the images.
- `.env` uses `APP_ENV=production` and `APP_DEBUG=false`.
- Firmware channels move from `stable` / `beta` to `default` / `latest`. Previously downloaded firmware remains available to projects using it.

## Network roles in backups

The encrypted **Full station backup** workflow has a separate [creation and restoration guide](backups.md). Its default migration mode preserves the destination's network, SSH access and stand role; the older snapshot commands below keep their existing semantics.

Full snapshots from 2.24.0 save DHCP/TFTP and USB service masks and boot links with the network
configuration. Full restore replaces the current role with those saved links. Older snapshots
without this metadata keep the current boot-service role. `--data-only` also keeps the current
system role. Confirm or recover any pending network change before backup or restore.
