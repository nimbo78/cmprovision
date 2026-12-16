#!/bin/sh
# Roll an installation back to a snapshot made by cmprovision-backup:
#   sudo cmprovision-restore /var/backups/cmprovision/<snapshot>      (installed by the package; tools/restore.sh in a checkout)
# Reinstalls the packaged version from the snapshot (if it holds a .deb), then puts back the
# application directory, the database and the system config, and restarts the services.
# A snapshot without a package (taken without dpkg-repack) is refused while another version is
# installed: its files would land on top of that version. --force restores it anyway.
#
# Moving to a new system (another Debian release, PHP version or distribution):
#   sudo cmprovision-restore --data-only <snapshot>
# Keeps the installed package and the system config (nginx site, php.ini, network) and puts back
# only the data: the database, .env (APP_KEY), the firmware store, the uploaded images (when the
# snapshot was made --with-uploads) and the dnsmasq config. Install cmprovision4 first.
set -e
TIME_BACKUP=/usr/lib/cmprovision/time-backup.sh
[ -r "$TIME_BACKUP" ] || TIME_BACKUP=$(dirname "$0")/time-backup.sh
if [ -r "$TIME_BACKUP" ]; then . "$TIME_BACKUP"; fi
DATA_ONLY=0
FORCE=0
STRICT=${CMPROVISION_UPDATE_SNAPSHOT:-0}
while :; do
    case "${1:-}" in
        --data-only) DATA_ONLY=1; shift ;;
        --force) FORCE=1; shift ;;
        *) break ;;
    esac
done
SRC=${1:?usage: restore.sh [--data-only] [--force] <snapshot directory>}
APP=/var/lib/cmprovision
[ "$(id -u)" = 0 ] || { echo "run as root (sudo)" >&2; exit 1; }
# Pin the source inode before checking/reading it. Nested apt hooks may create and
# prune sibling snapshots; they skip this shared lock without holding the parent.
exec 7< "$SRC"
flock -s 7
[ -f "$SRC/app.tar.gz" ] || { echo "$SRC: not a backup directory" >&2; exit 1; }
[ ! -e "$SRC/.incomplete" ] || { echo "$SRC: the backup did not finish; refusing to restore it" >&2; exit 1; }
if [ "$STRICT" = 1 ]; then
    for name in database.sqlite system-config.tar.gz; do
        [ -f "$SRC/$name" ] || { echo "$SRC: required recovery file $name is missing" >&2; exit 1; }
    done
fi

network_guard()
{
    NETWORK_LOCK=/run/cmprovision-network/provisioning.lock
    if [ -x /usr/lib/cmprovision/network-transaction ] || [ -e "$NETWORK_LOCK" ]; then
        [ -f "$NETWORK_LOCK" ] && [ ! -L "$NETWORK_LOCK" ] || { echo "The network guard is unavailable." >&2; exit 1; }
        exec 9< "$NETWORK_LOCK"
        flock -w 10 9 || { echo "The network is changing; try the restore again." >&2; exit 1; }
    fi
    if [ -e /run/cmprovision-network/pending ] || [ -e /var/lib/cmprovision-network/transactions/pending.json ]; then
        echo "Confirm or recover the pending network change before restoring a backup." >&2; exit 1
    fi
}

stop_readers()
{
    if [ "$STRICT" != 1 ]; then systemctl stop nginx 2>/dev/null || true; fi
    systemctl stop 'php*-fpm' cmprovision-queue cmprovision-queue-images cmprovision-dnsmasq cmprovision-rpiboot cmprovision-usb-diagnostics 2>/dev/null || true
    systemctl stop cmprovision-wallboard cmprovision-wallboard-display cmprovision-fpms cmprovision-fpms-data cmprovision-wallboard-data 2>/dev/null || true
    for unit in cmprovision-switch-inventory.timer cmprovision-switch-inventory.service cmprovision-device-vault.socket cmprovision-device-vault.service; do
        if [ -f "/usr/lib/systemd/system/$unit" ]; then systemctl stop "$unit"; fi
    done
}

retire_restored_usb_prep()
{
    # A full restore can put back the single-board prototype and its code before this step.
    # Match the saved digest without sending the live report token through shell arguments.
    runuser -u www-data -- /usr/bin/php -r '
        $db = new PDO("sqlite:".$argv[1], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("BEGIN IMMEDIATE");
        $table = $db->prepare("SELECT 1 FROM sqlite_master WHERE type = ? AND name = ?");
        $table->execute(["table", "settings"]);
        if ($table->fetchColumn()) {
            $read = $db->prepare("SELECT value FROM settings WHERE key = ?");
            $read->execute(["usb_prep_project"]);
            $saved = $read->fetchColumn();
            if ($saved !== false) {
                $grant = json_decode($saved, true);
                if (in_array($grant["state"] ?? null, ["issued", "running"], true)
                    && is_string($grant["serial"] ?? null) && is_string($grant["run"] ?? null)
                    && in_array("report_token", $db->query("PRAGMA table_info(cms)")->fetchAll(PDO::FETCH_COLUMN, 1), true)) {
                    $read = $db->prepare("SELECT report_token, phase, phase_detail FROM cms WHERE serial = ?");
                    $read->execute([$grant["serial"]]);
                    $cm = $read->fetch(PDO::FETCH_ASSOC);
                    if ($cm && is_string($cm["report_token"]) && $cm["report_token"] !== ""
                        && hash_equals($grant["run"], hash("sha256", $cm["report_token"]))) {
                        $active = in_array($cm["phase"], ["preinstall", "write", "verify", "postinstall", "firstboot"], true);
                        $db->prepare("UPDATE cms SET report_token = ?, phase = ?, phase_detail = ? WHERE serial = ?")
                            ->execute([bin2hex(random_bytes(20)), $active ? "failed" : $cm["phase"],
                                $active ? "USB project interrupted by backup restoration." : $cm["phase_detail"], $grant["serial"]]);
                    }
                }
                $db->prepare("DELETE FROM settings WHERE key = ?")->execute(["usb_prep_project"]);
                $db->prepare("UPDATE settings SET value = ? WHERE key = ?")->execute(["0", "usb_prep_until"]);
            }
        }
        $db->exec("COMMIT");
    ' "$APP/database/database.sqlite"
    if runuser -u www-data -- "$APP/artisan" help backups:restore-finalize 2>/dev/null | grep -Fq -- '--usb-prep-only'; then
        runuser -u www-data -- "$APP/artisan" backups:restore-finalize --usb-prep-only >/dev/null
    fi
}

network_guard
# This conffile may own the destination's HTTPS listener, certificates and ACLs.
# Capture the choice before a snapshot package can replace the installed helper.
KEEP_WEB_SITE=0
if [ -f /usr/share/cmprovision/nginx/http-transport.conf ] && { [ -e /etc/nginx/sites-available/cmprovision ] || [ -L /etc/nginx/sites-available/cmprovision ]; }; then
    KEEP_WEB_SITE=1
fi
# the version is the end of the directory name cmprovision-backup gives: <date>-<time>-<version>
SNAPVER=$(basename "$SRC" | sed -n 's/^[0-9]\{8\}-[0-9]\{6\}-//p')
INSTALLED=$(dpkg-query -W -f='${Version}' cmprovision4 2>/dev/null || true)
if [ "$DATA_ONLY" = 0 ] && [ "$FORCE" = 0 ] && [ -n "$SNAPVER" ] && [ "$SNAPVER" != "$INSTALLED" ] \
        && ! ls "$SRC"/cmprovision4_*.deb > /dev/null 2>&1; then
    echo "$SRC holds no package of $SNAPVER, and ${INSTALLED:-no cmprovision4} is installed: its files would land on top of it." >&2
    echo "Install cmprovision4 $SNAPVER first (apt install --allow-downgrades ./cmprovision4_${SNAPVER}_all.deb), then run this again." >&2
    echo "--data-only puts back only the data; --force restores the snapshot anyway." >&2
    exit 1
fi
if [ "$DATA_ONLY" = 1 ] && ! dpkg-query -W -f='${Status}' cmprovision4 2>/dev/null | grep -q "ok installed"; then
    echo "--data-only: install cmprovision4 first" >&2; exit 1
fi

# Every PHP connection opens -wal and -shm by name. One left open across the swap would
# mix the old files into the restored database. During update recovery nginx serves the static page.
if [ -x /usr/sbin/cmprovision-stand-ntp ]; then
    if [ "$DATA_ONLY" = 0 ] && [ -f /etc/chrony/chrony.conf ] && grep -Fxq '# Managed by cmprovision: station time v1.' /etc/chrony/chrony.conf; then
        for time_deb in "$SRC"/cmprovision4_*.deb; do
            [ -f "$time_deb" ] || continue
            dpkg-deb -f "$time_deb" Provides | tr ', ' '\n' | grep -Fxq cmprovision-managed-chrony || {
                echo 'Restore systemd-timesyncd before installing this legacy application.' >&2; exit 1; }
        done
    fi
    /usr/sbin/cmprovision-stand-ntp suspend-locked
fi
# Keep the local activation policy across the package reinstall, including a disabled timer.
# The oneshot is drained but never replayed; its timer handles the next inventory.
SWITCH_ACTIVE=
SWITCH_ABSENT=
for unit in cmprovision-device-vault.socket cmprovision-device-vault.service cmprovision-switch-inventory.timer; do
    if [ ! -f "/usr/lib/systemd/system/$unit" ]; then SWITCH_ABSENT="$SWITCH_ABSENT $unit"
    elif systemctl is-active --quiet "$unit"; then SWITCH_ACTIVE="$SWITCH_ACTIVE $unit"
    fi
done
stop_readers

# A restored empty database must never reopen first registration.
if [ -x /usr/sbin/cmprovision-first-admin ]; then /usr/sbin/cmprovision-first-admin close >/dev/null; fi

if [ "$DATA_ONLY" = 1 ]; then
    echo "restoring the data into $APP"
    # only files: tar creates their directories, and the ownership is set below
    LIST=$(mktemp)
    tar tzf "$SRC/app.tar.gz" \
        | grep -E "^${APP#/}/(\.env|etc/dnsmasq\.conf|storage/app/.+[^/]|public/uploads/.+[^/])$" > "$LIST" || true
    grep -q "/\.env$" "$LIST" || { echo "$SRC/app.tar.gz holds no .env: not a cmprovision snapshot" >&2; rm -f "$LIST"; exit 1; }
    tar xzf "$SRC/app.tar.gz" -C / -T "$LIST"
    echo "  $(wc -l < "$LIST") files"
    rm -f "$LIST"
else
    DEB=$(ls "$SRC"/cmprovision4_*.deb 2>/dev/null | head -1)
    if [ -n "$DEB" ]; then
        # Package prerm performs its own guarded recovery. Do not hold the same flock across apt.
        exec 9<&-
        echo "reinstalling $DEB"
        if [ "$KEEP_WEB_SITE" = 1 ]; then
            apt-get -o Dpkg::Options::=--force-confold install -y --allow-downgrades "$DEB" || dpkg --force-confold -i "$DEB"
        else
            apt-get install -y --allow-downgrades "$DEB" || dpkg -i "$DEB"
        fi
        network_guard
    fi

    # postinst may have started the watchers again. Release their readers before
    # replacing the application and database from the snapshot below.
    stop_readers

    echo "restoring $APP"
    tar xzf "$SRC/app.tar.gz" -C /
fi
if [ -f "$SRC/database.sqlite" ]; then
    # Enrolment approvals belong to the previous switch registry. Keep the encrypted accounts.
    rm -f /var/lib/cmprovision-device-vault/station-binding
    # a journal left from the replaced database would be rolled into the restored one
    rm -f "$APP/database/database.sqlite-journal" "$APP/database/database.sqlite-wal" "$APP/database/database.sqlite-shm"
    install -o www-data -g www-data -m 600 "$SRC/database.sqlite" "$APP/database/database.sqlite"
fi
# Ownership as debian/postinst sets it, before artisan writes as the web user: code root's, the web server writes only to its own places
find "$APP" -xdev \( -path "$APP/storage" -o -path "$APP/bootstrap/cache" -o -path "$APP/public/uploads" \
    -o -path "$APP/etc" -o -path "$APP/.env" -o -path "$APP/database/database.sqlite*" \) -prune \
    -o -user www-data -exec chown -h root:root {} +
# -h: never follow a symlink the web user may have planted in its own places
chown -R -h www-data:www-data "$APP/storage" "$APP/bootstrap/cache" "$APP/public/uploads" "$APP/etc"
chown -h www-data:www-data "$APP/database"
for f in "$APP/.env" "$APP"/database/database.sqlite*; do
    if [ -f "$f" ] && [ ! -L "$f" ]; then chown -h www-data:www-data "$f"; fi
done
# A restored 2.6 package has no boot-link; keep its own TFTP root in that case.
if [ -x /usr/lib/cmprovision/boot-link ]; then
    runuser -u www-data -- /usr/lib/cmprovision/boot-link fix "$APP" || { echo "Could not restore a verified Utility OS" >&2; exit 1; }
fi
# artisan runs as the web user: the database is in WAL, and -wal and -shm files root created would lock it out
if [ "$DATA_ONLY" = 1 ]; then
    # the snapshot may come from an older version
    runuser -u www-data -- "$APP/artisan" migrate --force
else
    # An older/full snapshot without the stand-interface file represents the legacy unbound
    # service. Do not retain a later override after restoring that snapshot.
    STAND_LIST=$(mktemp)
    if tar tzf "$SRC/system-config.tar.gz" > "$STAND_LIST" 2>/dev/null; then
        if ! grep -Fxq 'etc/default/cmprovision-stand-interface' "$STAND_LIST"; then
            rm -f /etc/default/cmprovision-stand-interface
        fi
    elif [ "$STRICT" = 1 ]; then
        rm -f "$STAND_LIST"
        echo "Could not read the required system configuration archive" >&2
        exit 1
    fi
    rm -f "$STAND_LIST"
    if [ -f "$SRC/boot-services.saved" ]; then
        # Clear the later role's links before restoring the snapshot's links (including absent ones).
        rm -f /etc/systemd/system/cmprovision-dnsmasq.service /etc/systemd/system/cmprovision-rpiboot.service \
            /etc/systemd/system/multi-user.target.wants/cmprovision-dnsmasq.service \
            /etc/systemd/system/multi-user.target.wants/cmprovision-rpiboot.service
    fi
    set --
    if [ "$KEEP_WEB_SITE" = 1 ]; then set -- --exclude=etc/nginx/sites-available/cmprovision; fi
    if [ "$STRICT" = 1 ]; then
        tar xzf "$SRC/system-config.tar.gz" "$@" -C /
    else
        tar xzf "$SRC/system-config.tar.gz" "$@" -C / 2>/dev/null || true
    fi
    systemctl daemon-reload
    if command -v cmprovision_time_restore >/dev/null 2>&1; then cmprovision_time_restore "$SRC" "$DATA_ONLY"; fi
fi

# Older snapshots can contain live grants. Invalidate those before restoring any listeners.
if [ -f "$APP/database/database.sqlite" ]; then
    retire_restored_usb_prep
    HAS_SETUP=$(runuser -u www-data -- sqlite3 -readonly "$APP/database/database.sqlite" "SELECT count(*) FROM sqlite_master WHERE type='table' AND name='station_setup_runs'")
    if [ "$HAS_SETUP" = 1 ]; then
        HAS_REQUIRED=$(runuser -u www-data -- sqlite3 -readonly "$APP/database/database.sqlite" "SELECT count(*) FROM pragma_table_info('cms') WHERE name='station_setup_required'")
        STOP_SETUP=
        if [ "$HAS_REQUIRED" = 1 ]; then
            STOP_SETUP="UPDATE cms SET phase='failed', phase_detail='Installed OS access interrupted by backup restoration.' WHERE station_setup_required=1 AND phase IN ('preinstall','write','verify','postinstall','firstboot');"
        fi
        runuser -u www-data -- sqlite3 "$APP/database/database.sqlite" "PRAGMA secure_delete=ON; BEGIN; DELETE FROM station_setup_runs; $STOP_SETUP COMMIT;" >/dev/null
    fi
fi
runuser -u www-data -- "$APP/artisan" config:clear >/dev/null
runuser -u www-data -- "$APP/artisan" view:clear >/dev/null
# a route cache made by hand (artisan optimize) goes too: the routes come from the files just put back
runuser -u www-data -- "$APP/artisan" route:clear >/dev/null
# the cache holds the queue's locks of jobs the restored table no longer has: they would hold new jobs back for minutes
runuser -u www-data -- "$APP/artisan" cache:clear >/dev/null
if [ -f /usr/share/cmprovision/nginx/http-transport.conf ]; then
    /usr/sbin/cmprovision-https stage
fi
systemctl restart 'php*-fpm' cmprovision-dnsmasq cmprovision-queue cmprovision-rpiboot \
    || echo "not every service restarted, see their states:"
if [ "$STRICT" = 1 ]; then
    systemctl reload-or-restart nginx || echo "nginx could not reload, see its state"
else
    systemctl restart nginx || echo "nginx could not restart, see its state"
fi
# 2.5 and later: the image checksum worker (a snapshot's older package has none)
systemctl restart cmprovision-queue-images 2>/dev/null || true
systemctl restart cmprovision-wallboard 2>/dev/null || true
systemctl restart cmprovision-fpms 2>/dev/null || true
systemctl restart cmprovision-usb-diagnostics 2>/dev/null || true
for unit in $SWITCH_ABSENT; do
    if [ -f "/usr/lib/systemd/system/$unit" ]; then
        case "$(systemctl is-enabled "$unit" 2>/dev/null || true)" in
            enabled|enabled-runtime) SWITCH_ACTIVE="$SWITCH_ACTIVE $unit" ;;
        esac
    fi
done
for unit in $SWITCH_ACTIVE; do
    if [ -f "/usr/lib/systemd/system/$unit" ]; then systemctl start "$unit"; fi
done
systemctl is-active nginx cmprovision-dnsmasq cmprovision-queue cmprovision-queue-images cmprovision-rpiboot | tr '\n' ' '; echo
echo "restored from $SRC; installed package: $(dpkg-query -W -f='${Version}' cmprovision4)"
