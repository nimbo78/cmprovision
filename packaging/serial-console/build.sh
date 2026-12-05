#!/bin/sh
set -eu

version=$1
destination=$2
dpkg --validate-version "$version"
case "$version" in
    *[!0-9A-Za-z.+~-]*|.*|'' ) exit 2 ;;
esac
mkdir -p "$destination"
root=$(mktemp -d)
trap 'rm -rf -- "$root"' EXIT

sh tools/install-serial-runtime.sh "$root" standalone
package=packaging/serial-console
app="$root/usr/lib/cmprovision-console"
units="$root/lib/systemd/system"
install -d "$root/DEBIAN" "$units" "$app/web/templates" "$app/web/assets"
install -m 0644 "$package/debian/control" "$root/DEBIAN/control"
printf 'Version: %s\n' "$version" >> "$root/DEBIAN/control"
install -m 0755 -t "$root/DEBIAN" "$package/debian/postinst" "$package/debian/prerm" "$package/debian/postrm"
install -m 0644 -t "$units" "$package"/systemd/*
install -m 0644 -t "$units" debian/cmprovision-serial-web.service debian/cmprovision-serial-tcp.service
sed 's/^SocketGroup=www-data$/SocketGroup=cmconsole-web/' debian/cmprovision-serial-web.socket > "$units/cmprovision-serial-web.socket"
install -m 0644 -t "$app/web" "$package"/web/*.py
install -m 0644 -t "$app/web/templates" "$package"/web/templates/*.html
install -m 0644 resources/views/partials/serial-terminal.blade.php "$app/web/templates/terminal.html"
install -m 0644 "$package/admin.py" "$app/admin.py"
install -D -m 0644 public/js/serial-console.js "$app/web/assets/js/serial-console.js"
install -D -m 0644 public/js/serial-remote.js "$app/web/assets/js/serial-remote.js"
install -D -m 0644 public/js/appearance.js "$app/web/assets/js/appearance.js"
install -D -m 0644 public/css/app.css "$app/web/assets/css/app.css"
install -D -m 0644 public/css/serial-console.css "$app/web/assets/css/serial-console.css"
install -D -m 0644 "$package/web/standalone.css" "$app/web/assets/css/standalone.css"
install -m 0644 public/favicon.svg "$app/web/assets/favicon.svg"
install -d "$app/web/assets/fonts"
install -m 0644 -t "$app/web/assets/fonts" public/fonts/*
install -d "$app/web/assets/vendor/xterm"
install -m 0644 -t "$app/web/assets/vendor/xterm" public/vendor/xterm/*
install -D -m 0755 "$package/admin-wrapper.sh" "$root/usr/sbin/cmprovision-console-admin"

dpkg-deb --root-owner-group -Zxz --build "$root" "$destination/cmprovision-console_${version}_arm64.deb"
