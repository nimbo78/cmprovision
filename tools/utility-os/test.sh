#!/bin/sh
# Check the built utility OS (2.7.0, docs/utility-os.md), after tools/utility-os/build.sh with the same UOS_WORK:
#   kernel    every option the OS needs is built in (=y); modules stay on (no =m of the defconfig built in)
#   contents  every command of utility-os/required-commands.txt and pinctrl, no kernel module, no network login service
#   qemu      qemu-system-aarch64 -M virt boots the same kernel8.img and scriptexecute.img; the init gets its script from
#             smoke/server.py after a 502, and the script sends back the start parameters, the versions of the tools and
#             their messages (smoke/verify.py writes tests/fixtures/utility-os/messages.txt)
#   size      kernel8.img + scriptexecute.img at most 32 MiB
#   manifest  scriptexecute64/MANIFEST lists exactly its files
# One ok/FAIL line per check; exit 0 only when all pass.
set -u
REPO=$(cd "$(dirname "$0")/../.." && pwd)
. "$REPO/utility-os/versions.env"
WORK=${UOS_WORK:-$HOME/uos-work}
OUT=$WORK/output
TFTP=$REPO/scriptexecute64
FAILS=0
ok() { echo "ok   $*"; }
fail() { echo "FAIL $*"; FAILS=$((FAILS + 1)); }

# --- kernel
REQUIRED="CONFIG_MODULES CONFIG_SPI_BCM2835 CONFIG_SPI_SPIDEV CONFIG_RASPBERRYPI_GPIOMEM CONFIG_BCM_VCIO CONFIG_BCM2835_MBOX
CONFIG_RASPBERRYPI_FIRMWARE CONFIG_LEDS_GPIO CONFIG_LEDS_TRIGGER_TIMER CONFIG_LEDS_TRIGGER_HEARTBEAT CONFIG_LEDS_TRIGGER_DEFAULT_ON
CONFIG_GPIO_RASPBERRYPI_EXP CONFIG_MMC CONFIG_MMC_BLOCK CONFIG_MMC_SDHCI CONFIG_MMC_SDHCI_PLTFM CONFIG_MMC_SDHCI_IPROC
CONFIG_MMC_BCM2835 CONFIG_EXT4_FS CONFIG_VFAT_FS CONFIG_NLS_CODEPAGE_437 CONFIG_BCMGENET CONFIG_BROADCOM_PHY CONFIG_PACKET
CONFIG_UNIX CONFIG_INET CONFIG_FB CONFIG_FB_BCM2708 CONFIG_FRAMEBUFFER_CONSOLE CONFIG_VT CONFIG_VT_CONSOLE CONFIG_USB
CONFIG_USB_DWC2 CONFIG_USB_XHCI_HCD CONFIG_USB_XHCI_PCI CONFIG_PCIE_BRCMSTB CONFIG_USB_HID CONFIG_HID_GENERIC CONFIG_DEVTMPFS
CONFIG_BLK_DEV_INITRD CONFIG_RD_XZ CONFIG_COMPAT CONFIG_DEBUG_FS CONFIG_BCM2835_WDT CONFIG_BCM2711_THERMAL CONFIG_VIRTIO_MMIO
CONFIG_USB_GADGET CONFIG_CONFIGFS_FS CONFIG_USB_LIBCOMPOSITE CONFIG_USB_CONFIGFS CONFIG_USB_CONFIGFS_ACM CONFIG_USB_F_ACM CONFIG_USB_U_SERIAL
CONFIG_USB_CONFIGFS_ECM CONFIG_USB_F_ECM CONFIG_USB_U_ETHER
CONFIG_MFD_RP1 CONFIG_MACB CONFIG_MMC_SDHCI_BRCMSTB
CONFIG_VIRTIO_NET CONFIG_ARM_PSCI_FW CONFIG_SERIAL_AMBA_PL011 CONFIG_SERIAL_AMBA_PL011_CONSOLE"
CONFIG=$OUT/build/linux-custom/.config
if [ -f "$CONFIG" ]; then
    missing=
    for opt in $REQUIRED; do
        grep -qx "$opt=y" "$CONFIG" || missing="$missing $opt"
    done
    if [ -z "$missing" ]; then ok "kernel: every option the OS needs is built in"; else fail "kernel: not built in:$missing"; fi
    if grep -qx 'CONFIG_LOCALVERSION="-cmprovision"' "$CONFIG"; then ok "kernel: LOCALVERSION -cmprovision"; else fail "kernel: LOCALVERSION"; fi
    if grep -qx 'CONFIG_IPV6=m' "$CONFIG"; then ok "kernel: the defconfig's modules stay modules"; else fail "kernel: CONFIG_IPV6 is no longer =m"; fi
else
    fail "kernel: no $CONFIG (run build.sh first)"
fi

# --- contents
TARGET=$OUT/target
set -f
missing=
required=$(grep -v '^#' "$REPO/utility-os/required-commands.txt")
[ -n "$required" ] || fail "contents: required command inventory is missing or empty"
for cmd in $required pinctrl; do
    found=
    for d in bin sbin usr/bin usr/sbin; do
        if [ -e "$TARGET/$d/$cmd" ] || [ -L "$TARGET/$d/$cmd" ]; then found=1; fi
    done
    [ -n "$found" ] || missing="$missing $cmd"
done
set +f
if [ -z "$missing" ]; then ok "contents: required provisioning commands"; else fail "contents: missing:$missing"; fi
if [ -d "$TARGET/lib/modules" ]; then fail "contents: kernel modules in the image"; else ok "contents: no kernel modules"; fi
SCRIPTS=$(ls "$TARGET/etc/init.d" | tr '\n' ' ')
case " $SCRIPTS " in
    *telnet*|*ssh*|*dropbear*|*httpd*|*ftpd*|*inetd*|*crond*) fail "contents: unexpected network or scheduler service: $SCRIPTS" ;;
    *" S99scriptexec "*) ok "contents: init scripts $SCRIPTS" ;;
    *) fail "contents: no S99scriptexec among $SCRIPTS" ;;
esac
if grep -qx 'CONFIG_TELNETD=y' "$OUT"/build/busybox-*/.config; then fail "contents: BusyBox has telnetd"; else ok "contents: no telnetd"; fi

# Verify shipped initramfs bytes as well as the staging tree: a stale image must not pass.
for file in usr/lib/cmprovision/module-diagnostics.sh usr/sbin/cmprovision-diagnostics-agent usr/sbin/cmprovision-compare-storage etc/init.d/S98diagnostics etc/init.d/S99scriptexec usr/bin/cmprovision-request etc/cmprovision-transport-version etc/cmprovision-diagnostics-version; do
    case "$file" in
        usr/lib/*) source=$REPO/resources/shell/module-diagnostics.sh ;;
        *) source=$REPO/utility-os/board/cmprovision/rootfs-overlay/$file ;;
    esac
    extracted=$(mktemp)
    if xz -dc "$TFTP/scriptexecute.img" | cpio --quiet -i --to-stdout "./$file" "$file" > "$extracted" 2>/dev/null \
        && cmp -s "$source" "$extracted"; then
        ok "initramfs: shipped $file matches its source"
    else
        fail "initramfs: shipped $file is missing or stale"
    fi
    rm -f "$extracted"
done
if [ -x "$TARGET/etc/init.d/S98diagnostics" ] && [ -x "$TARGET/usr/sbin/cmprovision-diagnostics-agent" ] &&
   [ -x "$TARGET/usr/sbin/cmprovision-sensor-check" ] && [ -x "$TARGET/usr/sbin/cmprovision-compare-storage" ]; then
    ok "USB diagnostics: init and agent are executable"
else
    fail "USB diagnostics: init or agent is not executable"
fi

# lldpd names the module to its switch: the daemon, its client and the script that gives it the name
if [ -x "$TARGET/usr/sbin/lldpd" ] && [ -x "$TARGET/usr/sbin/lldpcli" ] && [ -x "$TARGET/etc/init.d/S61lldpname" ] \
    && [ -x "$TARGET/etc/init.d/S60lldpd" ] && grep -q 'LLDPD_ARGS="-I eth0"' "$TARGET/etc/default/lldpd"; then
    ok "lldp: lldpd, lldpcli, S60lldpd and S61lldpname are there"
else
    fail "lldp: lldpd, lldpcli, S60lldpd, S61lldpname or /etc/default/lldpd is missing"
fi

# --- size
size=$(( $(wc -c < "$TFTP/kernel8.img") + $(wc -c < "$TFTP/scriptexecute.img") ))
mib=$(( (size + 1048575) / 1048576 ))
before=$(git -C "$REPO" show HEAD:scriptexecute64/MANIFEST 2>/dev/null | awk '$0 ~ /^file=/ && ($3 == "kernel8.img" || $3 == "scriptexecute.img") { s += $2 } END { if (s) printf "%d", (s + 1048575) / 1048576 }')
if [ "$size" -le 33554432 ]; then ok "size: kernel8.img + scriptexecute.img = $mib MiB${before:+ (committed: $before MiB)}"; else fail "size: $mib MiB, over 32 MiB"; fi

# --- manifest
for dtb in bcm2712-rpi-cm5-cm4io.dtb bcm2712-rpi-cm5-cm5io.dtb; do
    if [ -s "$TFTP/$dtb" ] && cmp -s "$TFTP/$dtb" "$OUT/images/$dtb"; then
        ok "CM5: network boot includes the built $dtb"
    else
        fail "CM5: network boot is missing $dtb or has a stale copy"
    fi
done
listed=$(sed -n 's/^file=\([0-9a-f]*\) \([0-9]*\) \(.*\)$/\3 \1 \2/p' "$TFTP/MANIFEST")
present=$(cd "$TFTP" && find . -type f ! -name MANIFEST | sed 's#^\./##' | LC_ALL=C sort | while IFS= read -r f; do
    printf '%s %s %s\n' "$f" "$(sha256sum "$f" | cut -d' ' -f1)" "$(wc -c < "$f" | tr -d ' ')"; done)
if [ "$listed" = "$present" ]; then ok "manifest: lists exactly the files"; else fail "manifest: differs from the files"; fi

# --- USB uses the same OS without changing its network boot files.
if PATH="$OUT/host/bin:$OUT/host/sbin:$PATH" python3 "$REPO/tools/utility-os/usb_image.py" --check "$TFTP"; then
    ok "USB: 64-bit ramdisk matches its kernel, initramfs and boot configuration"
else
    fail "USB: 64-bit ramdisk differs from the utility OS"
fi

if ! python3 -m unittest discover -s "$REPO/tests/transport" -v; then
    fail "enrolled transport: standalone client checks"
fi

# --- qemu
SMOKE=$WORK/smoke
rm -rf "$SMOKE" && mkdir -p "$SMOKE"
python3 "$REPO/tools/utility-os/smoke/server.py" "$SMOKE" "$REPO/tools/utility-os/smoke/check.sh" "$REPO/public/tools/ledpattern" \
    > "$SMOKE/server.log" 2>&1 &
SERVER=$!
for i in $(seq 50); do
    [ -s "$SMOKE/port" ] && break
    kill -0 "$SERVER" 2>/dev/null || break
    sleep 0.2
done
PORT=$(cat "$SMOKE/port" 2>/dev/null)
case "$PORT" in
    ''|*[!0-9]*)
        fail "qemu: smoke server did not start, see $SMOKE/server.log"
        kill "$SERVER" 2>/dev/null
        exit 1
        ;;
esac
APPEND="console=ttyAMA0 $(sed "s#http://172.20.0.1/#http://10.0.2.2:$PORT/#" "$TFTP/cmdline.txt")"
timeout 900 qemu-system-aarch64 -M virt -cpu cortex-a72 -smp 2 -m 1024 -nographic -no-reboot \
    -kernel "$TFTP/kernel8.img" -initrd "$TFTP/scriptexecute.img" -append "$APPEND" \
    -netdev user,id=n0 -device virtio-net-device,netdev=n0 > "$WORK/qemu.log" 2>&1
rc=$?
kill "$SERVER" 2>/dev/null
if [ "$rc" = 0 ]; then ok "qemu: the module powered off by itself"; else fail "qemu: exit $rc (124: no power-off in 15 minutes), see $WORK/qemu.log"; fi
mkdir -p "$REPO/tests/fixtures/utility-os"
python3 "$REPO/tools/utility-os/smoke/verify.py" "$SMOKE" "$UOS_VERSION" "$REPO/tests/fixtures/utility-os/messages.txt" "$UOS_LINUX_VERSION"
v=$?
[ "$v" = 0 ] || FAILS=$((FAILS + 1))

if python3 "$REPO/tools/utility-os/smoke/pinned.py" "$TFTP" "$WORK"; then
    ok "qemu: enrolled S99 accepted the pinned station and rejected a different key before sending a report"
else
    fail "qemu: enrolled transport, see $WORK/qemu-pinned.log"
fi

if [ "$FAILS" = 0 ]; then echo "test.sh: all checks passed"; exit 0; fi
echo "test.sh: $FAILS check(s) failed"
exit 1
