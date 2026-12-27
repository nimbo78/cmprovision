#!/bin/sh
set -eu

root=$1
profile=$2
case "$profile" in station|standalone) ;; *) exit 2 ;; esac

runtime="$root/usr/lib/cmprovision/serial-web"
install -d "$runtime" "$root/usr/sbin"
install -D -m 755 tools/serial-console.py "$root/usr/bin/cmprovision-console"
install -m 644 -t "$runtime" tools/serial_web_broker.py tools/serial_transfer.py tools/serial_ssh.py tools/serial_binding.py
install -m 644 -t "$runtime" tools/reverse_telnet.py
install -m 644 -t "$runtime" tools/serial_usb_reset.py
install -D -m 644 -t "$root/lib/systemd/system" debian/cmprovision-serial-reset.socket debian/cmprovision-serial-reset@.service
install -D -m 644 -t "$root/lib/systemd/system" debian/cmprovision-reverse-telnet@.socket debian/cmprovision-reverse-telnet@.service
install -m 644 -t "$runtime" tools/serial_saved_login.py tools/switch_inventory_reader.py tools/vault_socket.py tools/vault_memory.py
if [ "$profile" = station ]; then
    install -m 644 -t "$runtime" tools/device_vault.py tools/device_inventory.py tools/device_vault_envelope.py
    install -m 755 -t "$runtime" tools/device_vault_service.py
    ln -s /usr/lib/cmprovision/serial-web/device_vault_service.py "$root/usr/sbin/cmprovision-device-vault"
fi
install -m 755 -t "$runtime" tools/serial_tcp.py tools/serial_tcp_control.py
ln -s /usr/bin/cmprovision-console "$runtime/serial-console.py"
ln -s /usr/lib/cmprovision/serial-web/serial_tcp.py "$root/usr/sbin/cmprovision-console-tcp"
printf '%s\n' "$profile" > "$runtime/profile"
chmod 0644 "$runtime/profile"
