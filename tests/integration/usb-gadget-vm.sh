#!/bin/bash
# Debian 13 amd64. Pass a trusted, locally downloaded linux-image-*-amd64.deb.
# Only the disposable guest loads modules. No host USB passthrough, LAN or disk.
set -euo pipefail
src=$(cd "$(dirname "$0")/../.." && pwd)
kernel=$(realpath "${1:?pass a Debian amd64 kernel package}")
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
cd "$work"
dpkg-deb -x "$kernel" deb
ln -s usr/lib deb/lib
version=$(basename deb/usr/lib/modules/*)
depmod -b "$work/deb" "$version"
d=$work/rootfs
mkdir -p "$d"/{bin,sbin,usr/bin,usr/sbin,usr/lib/systemd,usr/share/cmprovision/nginx,var/lib/cmprovision/public/tools}
mkdir -p "$d"/{etc/udev/rules.d,etc/nginx,sys,proc,dev,run,tmp,mod,sim/device-tree/chosen/bootloader,sim/sys/kernel/random}
chmod 1777 "$d/tmp"
for bin in /usr/bin/{busybox,curl,python3,udevadm} /usr/sbin/{ip,nginx}; do
    cp -L --parents "$bin" "$d"
    ldd "$bin" | awk '$1 ~ /^\//{print $1} $3 ~ /^\//{print $3}'
done | sort -u > binaries
while read -r lib; do cp -L --parents "$lib" "$d"; done < binaries
ln -s /usr/bin/udevadm "$d/usr/lib/systemd/systemd-udevd"
ln -s /usr/bin/busybox "$d/bin/sh"
cp -r /usr/lib/python3.13 "$d/usr/lib/"
cp /etc/nginx/fastcgi_params "$d/etc/nginx/"
cp "$src/debian/nginx/usb-link.conf" "$d/usr/share/cmprovision/nginx/"
printf 'root:x:0:0:root:/:/bin/sh\nwww-data:x:33:33:Web:/:/bin/sh\n' > "$d/etc/passwd"
printf 'root:x:0:\ndialout:x:20:\nwww-data:x:33:\n' > "$d/etc/group"
for mod in dummy_hcd cdc_ether cdc_acm usb_f_acm usb_f_ecm; do
    modprobe --show-depends -d "$work/deb" -S "$version" "$mod"
done | awk '$1=="insmod" && !seen[$2]++ {print $2}' > modlist
while read -r path; do
    name=$(basename "$path" .xz)
    xz -dc "$path" > "$d/mod/$name"
    echo "/mod/$name" >> "$d/modules"
done < modlist
install -m 644 "$src/debian/cmprovision4.udev" "$d/etc/udev/rules.d/60-cmprovision4.rules"
cp /usr/lib/udev/rules.d/{75-net-description,80-net-setup-link,99-systemd}.rules "$d/etc/udev/rules.d/"
cp "$src/utility-os/board/cmprovision/rootfs-overlay/usr/sbin/cmprovision-diagnostics-agent" "$d/gadget"
cp "$src/resources/shell/module-diagnostics.sh" "$d/diag.sh"
cp "$src/tools/usb-link.py" "$d/usb-link.py"
# Exercise the real nginx static path with a random payload in place of the LED helper.
dd if=/dev/urandom bs=1024 count=1025 of="$d/var/lib/cmprovision/public/tools/ledpattern" status=none
sha256sum "$d/var/lib/cmprovision/public/tools/ledpattern" | cut -d' ' -f1 > "$d/expected"

cat > "$d/init" <<'GUEST'
#!/bin/sh
export PATH=/usr/sbin:/usr/bin:/bin:/sbin LC_ALL=C
/usr/bin/busybox mount -t proc proc /proc
/usr/bin/busybox --install -s /bin
mount -t sysfs sys /sys
mount -t devtmpfs dev /dev
exec >/dev/console 2>&1
trap 'poweroff -f' EXIT
set -ex
while read -r ko; do insmod "$ko"; done < /modules
mount -t configfs configfs /sys/kernel/config
/usr/lib/systemd/systemd-udevd --daemon --resolve-names=early
printf '0000000000000001\0' > /sim/device-tree/serial-number
printf 'Raspberry Pi Compute Module 4 Rev 1.0\0' > /sim/device-tree/model
printf '\000\000\000\003' > /sim/device-tree/chosen/bootloader/boot-mode
cp /proc/sys/kernel/random/boot_id /sim/sys/kernel/random/boot_id
echo readjumper > /sim/cmdline
export CMP_DIAG_PROC=/sim CMP_DIAG_LIB=/diag.sh
sh /gadget &
gadget=$!
for n in $(seq 1 10); do [ -c /dev/ttyACM0 ] && break; sleep 1; done
udevadm settle --timeout=10
test -c /dev/ttyACM0 && test -c /dev/ttyGS0 || exit 1
i=$(cat /sys/class/net/cmpusb*/ifindex)
# udev emits move after the rename. The dependency must survive both events.
udevadm info -q property "/sys/class/net/cmpusb$i" > /tmp/props
grep -Fx "SYSTEMD_WANTS=cmprovision-usb-link@$i.service" /tmp/props
grep -Fx 'NM_UNMANAGED=1' /tmp/props
python3 -I -B /usb-link.py "$i" &
pid=$!
ip link set usb0 up
ip addr replace 169.254.77.2/30 dev usb0
for n in $(seq 1 10); do
    [ ! -e "/sys/class/net/cmpusb$i" ] && [ "$(cat /sys/class/net/usb0/carrier)" = 1 ] && break
    sleep 1
done
test ! -e "/sys/class/net/cmpusb$i"
test "$(cat /sys/class/net/usb0/carrier)" = 1
curl --noproxy '*' --interface usb0 -sfS --retry 3 --retry-connrefused --max-time 25 -o /tmp/download http://169.254.77.1:8080/tools/ledpattern
echo "$(cat /expected)  /tmp/download" | sha256sum -c -
status=$(curl --noproxy '*' --interface usb0 -sS --max-time 5 -o /dev/null -w '%{http_code}' http://169.254.77.1:8080/settings)
test "$status" = 404
kill "$gadget"
echo "" > /sys/kernel/config/usb_gadget/cmprovision/UDC
sleep 3
if kill -0 "$pid" 2>/dev/null; then exit 5; fi
wait "$pid"
set +x
echo USB_GADGET_OK
GUEST
chmod 755 "$d/init"
(cd "$d"; find . -print0 | cpio --owner=0:0 --quiet --null -o -H newc | gzip -1 > ../vm.img)
timeout 90 qemu-system-x86_64 -machine q35,accel=kvm:tcg -cpu max -smp 2 -m 768 \
    -nographic -no-reboot -nodefaults -serial stdio -nic none -kernel "deb/boot/vmlinuz-$version" \
    -initrd vm.img -append "console=ttyS0 quiet rdinit=/init panic=-1" </dev/null | tee vm.log
grep -q '^USB_GADGET_OK' vm.log
