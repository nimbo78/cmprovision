#!/bin/sh
# Prepare the pinned FPMS sources and the hostname renderer shared with HDMI.
set -eu
DEST=${1:?new source directory required}
PATCH_DIR=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
BASE=8beeba40a0f9d4f8045ac556a5b0780a1ce9028e
[ ! -e "$DEST" ] || { echo "Source directory already exists: $DEST" >&2; exit 1; }
git init -q "$DEST"
# a flaky link resets the connection now and then: tried again, the pinned commit is checked below
n=0
until git -C "$DEST" fetch --quiet --depth=1 https://github.com/WLAN-Pi/wlanpi-fpms.git "$BASE"; do
    n=$((n + 1))
    [ "$n" -lt 5 ] || { echo "Could not fetch upstream FPMS $BASE" >&2; exit 1; }
    sleep 5
done
git -C "$DEST" checkout --quiet --detach "$BASE"
test "$(git -C "$DEST" rev-parse HEAD)" = "$BASE"
git -C "$DEST" apply --check "$PATCH_DIR/portable-cmprovision.patch"
git -C "$DEST" apply "$PATCH_DIR/portable-cmprovision.patch"
install -m 644 "$PATCH_DIR/../../tools/display_marquee.py" "$DEST/fpms/integrations/display_marquee.py"
install -m 644 "$PATCH_DIR/../../tools/display_management.py" "$DEST/fpms/integrations/display_management.py"
install -m 644 "$PATCH_DIR/../../tools/display_st7735_id.py" "$DEST/fpms/integrations/display_st7735_id.py"
install -m 644 "$PATCH_DIR/../../tools/display_spi_probe.py" "$DEST/fpms/modules/screen/st7735_probe.py"
install -m 644 -t "$DEST/fpms/integrations" "$PATCH_DIR/../../tools/display_details.py" "$PATCH_DIR/cmprovision_touch_details.py"
install -m 644 -t "$DEST/fpms/integrations" "$PATCH_DIR/cmprovision_touch_labels.py"
printf '%s\n' "$BASE" > "$DEST/.cmprovision-upstream"
