{{ '#!/bin/sh' }}
@if (!empty($usbBatchId))
# cmprovision-usb-batch {{ $usbBatchId }}
# cmprovision-usb-attempt {{ $cm->serial }} {{ $usbBatchAttempt }}
@else
{{ $server === \App\Support\ModuleTransport::ENROLLED ? '# cmprovision-transport spki-v1' : '' }}
@endif
@if (($project->device ?? null) === 'cm5')
# cmprovision-target cm5-network-emmc-v1
@endif
@php($endpoint = \App\Support\ModuleTransport::endpoint($server))
@php($requestCommand = \App\Support\ModuleTransport::command($endpoint))
set -o pipefail

@if (!empty($usbBatchId))
# The legacy USB init invokes sh even when its initial curl transfer ends early.
if [ "$(tail -n 1 "$0")" != '# cmprovision-usb-batch-end {{ $usbBatchId }}' ]; then
    echo 'Incomplete USB batch script.'
    exit 1
fi
# A repeated download cannot start this attempt twice in the same boot.
mkdir /run/cmprovision-usb-project-{{ $usbBatchAttempt }} || exit 1
@endif
export SERIAL="{{ $cm->serial }}"
export REPORT_TOKEN={!! escapeshellarg($cm->report_token ?? '') !!}
@if ($server === \App\Support\ModuleTransport::ENROLLED)
IFS= read -r origin < "$CMP_TRANSPORT_PROFILE" || exit 1
export SERVER=${origin#https://}
@else
export SERVER="{{ $server }}"
@endif
export STORAGE="{{ $storage }}"
export PART1="{{ $part1 }}"
export PART2="{{ $part2 }}"

@include('scriptexecute.diagnostics', ['serial' => $cm->serial])
cmp_diag_report startup

# Deliver a report (log, EEPROM version, completion) to the provisioning server, retrying for up to
# 10 minutes: the server or the network may be unavailable for a moment, and a lost report leaves
# the operator with a silent module.
report() {
    report_output=/dev/null
@if (!empty($usbBatchId))
    if [ "$1" = --save-reply ]; then report_output=$2; shift 2; fi
@endif
    for attempt in $(seq 1 60); do
        status=$({{ $requestCommand }} --fail --silent --show-error -g --connect-timeout 10 --max-time 120 --retry 2 --retry-connrefused \
            --header "X-Cmprovision-Run: $REPORT_TOKEN" --output "$report_output" --write-out '%{http_code}' "$@")
        rc=$?
@if (!empty($usbBatchId))
        # Starting a write requires the server's exact HTTP 200 acknowledgement.
        if [ "$rc" -eq 0 ]; then
            [ "$status" = 200 ]
            return
        fi
@else
        [ "$rc" -eq 0 ] && return 0
@endif
        # A rejected/stale run will never become current by retrying. 408/429 remain transient.
        case "$status" in 408|429) ;; 4??) return 1 ;; esac
        echo "Report to server failed (attempt $attempt of 60), retrying in 10 seconds"
        sleep 10
    done
    return 1
}

@if (!empty($usbBatchId))
usb_batch_fail() {
    echo "$2" >/tmp/usb-batch-failure.log
    report -F 'log=@/tmp/usb-batch-failure.log' "{{ $endpoint }}?serial={{ $cm->serial }}&retcode=1&phase=$1"
    finish fail
}
usb_batch_confirm_step() {
    report -F "log=@$2" "{{ $endpoint }}?serial={{ $cm->serial }}&retcode=0&phase=$1" ||
        usb_batch_fail "$1" "The station did not acknowledge the $1 log."
}
@endif
# Live status for the web interface: the phase (and script) the module is in and, while the image is
# written or verified, how many sectors went to or came from the storage device. Best effort: short
# timeouts and no retries, so a slow or missing answer never holds up provisioning.
STORAGE_STAT=/sys/block/$(basename $STORAGE)/stat
progress_mark() {
    # A durable checkpoint has no sector sample. Still report it to the station,
    # but leave the last measured position on the module's screen.
    if [ -n "$3" ] || [ -z "$4" ]; then
        screen_progress "$1" "${3:-0}" {{ (int) ($cm->progress_total ?? 0) }}
    fi
    {{ $requestCommand }} --silent --output /dev/null --connect-timeout 2 --max-time 4 -G "{{ $endpoint }}" \
        --header "X-Cmprovision-Run: $REPORT_TOKEN" \
        --data-urlencode "serial={{ $cm->serial }}" --data-urlencode "progress=$1" \
        --data-urlencode "detail=$2" --data-urlencode "sectors=$3" --data-urlencode "durable_mb=$4" || true
}
# progress_start <phase> <field of $STORAGE_STAT: 7 = sectors written, 3 = sectors read> [<detail> [<sectors before>]]:
# a write that goes on after a restart keeps its step (detail) and counts on from where it was; the marks also carry how
# far the write is durable (write_pieces in scriptexecute/write.blade.php)
progress_start() {
    progress_mark "$1" "$3" "$4"
    [ -r "$STORAGE_STAT" ] || return 0
    PROGRESS_BASE=$(awk -v f="$2" '{print $f}' "$STORAGE_STAT")
    ( while sleep 5; do
          progress_mark "$1" "$3" "$(( ${4:-0} + $(awk -v f="$2" '{print $f}' "$STORAGE_STAT") - PROGRESS_BASE ))" \
              "$(cat "${WORK:-/tmp}/durable" 2>/dev/null)"
      done ) &
    PROGRESS_PID=$!
}
# progress_note <bytes> <of bytes> <curl exit code>: the download broke and goes on from that byte (a line in the log)
progress_note() {
    {{ $requestCommand }} --silent --output /dev/null --connect-timeout 2 --max-time 4 -G "{{ $endpoint }}" \
        --header "X-Cmprovision-Run: $REPORT_TOKEN" \
        --data-urlencode "serial={{ $cm->serial }}" --data-urlencode "progress=write" \
        --data-urlencode "resumed=$1" --data-urlencode "of=$2" --data-urlencode "curl=$3" || true
}
progress_stop() {
    if [ -n "$PROGRESS_PID" ]; then kill "$PROGRESS_PID" 2>/dev/null; PROGRESS_PID=""; fi
}

@if (!empty($usbBatchId))
@include('scriptexecute.usb-batch-wait', ['usbBatchInclude' => true, 'serial' => $cm->serial])
@endif
@if (!empty($cm->progress_plan))
# The same frozen weights as the dashboard, separate from the four-field
# screen state so that older Utility OS builds keep their original protocol.
if [ "${CMP_HDMI:-0}" = 1 ]; then
    printf '%s\n' '{{ implode(' ', array_map(fn ($stage) => (int) ($cm->progress_plan[$stage] ?? 0), ['preinstall', 'write', 'verify', 'postinstall', 'firstboot'])) }}' 2>/dev/null > /run/cmprovision-screen-plan || :
fi
@endif
@include('scriptexecute.leds', ['serial' => $cm->serial])
@if (!empty($usbBatchId))
# Project scripts, including background jobs, inherit the lock until they finish.
exec 8>> "$USB_BATCH_LOCK" || exit 1
flock -x 8 || finish fail
@endif
led_init

@if (($project->device ?? null) === 'cm5')
# Reject a wrong carrier, Lite module or SD card locally before running any project script.
LOCAL_BOOT_MODE=$(od -An -tu1 -j3 -N1 /proc/device-tree/chosen/bootloader/boot-mode 2>/dev/null | tr -d ' \n')
if [ "$LOCAL_BOOT_MODE" != 2 ] || ! tr -d '\000' </proc/device-tree/model | grep -Eq '^Raspberry Pi Compute Module 5( Rev [0-9.]+)?$' \
    || [ "$(tr -d '\000' </proc/device-tree/serial-number)" != "$SERIAL" ] \
    || [ "$(cat /sys/class/block/mmcblk0/device/type)" != MMC ] \
    || [ "$(cat /sys/class/block/mmcblk0/device/cid)" != {!! escapeshellarg(strtolower($cm->cid)) !!} ]; then
    echo 'CM5 network boot and eMMC identity could not be confirmed.' >/tmp/storage-preflight.log
    report -F 'log=@/tmp/storage-preflight.log' "{{ $endpoint }}?serial={{ $cm->serial }}&retcode=1&phase=storage"
    finish fail
fi
@endif

@if (!empty($usbProject))
# USB Prep project: check the physical module and distinguish eMMC from a CM4 Lite microSD.
@if (!empty($usbBatchId))
LOCAL_BOOT_MODE=$(od -An -tu1 -j3 -N1 /proc/device-tree/chosen/bootloader/boot-mode 2>/dev/null | tr -d ' \n')
[ "$LOCAL_BOOT_MODE" = 3 ] || usb_batch_fail storage 'This CM4 did not boot in USB device mode.'
@endif
LOCAL_SERIAL=$(sed -n 's/^Serial[[:space:]]*: *//p' /proc/cpuinfo | head -n 1)
[ -n "$LOCAL_SERIAL" ] || LOCAL_SERIAL=$(tr -d '\000' </proc/device-tree/serial-number)
if ! tr -d '\000' </proc/device-tree/model | grep -q 'Compute Module 4' || [ "$(cat /sys/class/block/mmcblk0/device/type)" != MMC ] \
    || [ "$LOCAL_SERIAL" != "$SERIAL" ] || [ "$(cat /sys/class/block/mmcblk0/device/cid)" != {!! escapeshellarg(strtolower($cm->cid)) !!} ]; then
    echo 'The physical CM4 serial or eMMC does not match this USB project.' >/tmp/storage-preflight.log
    report -F 'log=@/tmp/storage-preflight.log' "{{ $endpoint }}?serial={{ $cm->serial }}&retcode=1&phase=storage"
    finish fail
fi
IFS= read -r USB_PROJECT_BOOT < /proc/sys/kernel/random/boot_id || finish fail
@if (!empty($usbBatchId))
USB_BEGIN_REPLY=/run/cmprovision-usb-project-{{ $usbBatchAttempt }}/begin
if ! report --save-reply "$USB_BEGIN_REPLY" "{{ $endpoint }}?serial={{ $cm->serial }}&usb_project_begin=1&boot_id=$USB_PROJECT_BOOT" ||
   ! printf 'USB-BEGIN %s %s\n' '{{ $usbBatchAttempt }}' "$USB_PROJECT_BOOT" | cmp -s - "$USB_BEGIN_REPLY"; then
    usb_batch_fail preinstall 'The station did not authorize this USB write attempt and boot.'
fi
led_restore_spi || usb_batch_fail preinstall 'Could not return the EEPROM SPI bus to flashrom.'
# These logs and the durable-write mark belong to the previous attempt when repeating in place.
rm -f /tmp/pre.log /tmp/post.log /tmp/pieeprom.bin /tmp/durable
@else
mkdir /run/cmprovision-usb-project || exit 1
report "{{ $endpoint }}?serial={{ $cm->serial }}&usb_project_begin=1&boot_id=$USB_PROJECT_BOOT" || finish fail
@endif
@endif

# Make sure we have random entropy
echo "{{Str::random(64)}}" >/dev/urandom

@foreach ( $preinstall_scripts as $script )
# Writing script '{{$script->name}}' to /tmp/pre-{{$script->id}}.sh
cat >/tmp/pre-{{$script->id}}.sh << "CMPROVISIONINGEOF"
{!! $script->script !!}
CMPROVISIONINGEOF
@endforeach
@foreach ( $postinstall_scripts as $script )
# Writing script '{{$script->name}}' to /tmp/post-{{$script->id}}.sh
cat >/tmp/post-{{$script->id}}.sh << "CMPROVISIONINGEOF"
{!! $script->script !!}
CMPROVISIONINGEOF
@endforeach
@if ($os_check)
# The OS check (Check the OS after the first boot): its service, what it runs, and the step that puts them into the
# written system, last of the post-install steps
mkdir -p /tmp/oscheck/scripts
cat >/tmp/oscheck/run << "CMPROVISIONINGEOF"
{!! $firstboot_run !!}
CMPROVISIONINGEOF
cat >/tmp/oscheck/cmprovision-firstboot.service << "CMPROVISIONINGEOF"
[Unit]
Description=cmprovision: check this system on its first boot and report to the provisioning server
Wants=network-online.target
After=network-online.target

[Service]
Type=simple
ExecStart=/bin/sh /usr/local/lib/cmprovision-firstboot/run

[Install]
WantedBy=multi-user.target
CMPROVISIONINGEOF
@foreach ($firstboot_scripts as $script)
cat >/tmp/oscheck/scripts/{{ $script->id }}.sh << "CMPROVISIONINGEOF"
{!! $script->script !!}
CMPROVISIONINGEOF
@endforeach
cat >/tmp/oscheck-install.sh << "CMPROVISIONINGEOF"
{!! $oscheck_install !!}
CMPROVISIONINGEOF
@endif

@if (!$resumed)
# The bootloader as it is before provisioning: the EEPROM flash, if the project has one, is the first
# pre-install script. Booted by rpiboot (boot mode 3) the module runs the bootloader sent over USB, so
# the version comes from the flash chip itself, without the settings.
echo Querying and registering EEPROM version
@if ($bootmode == 3)
flashrom -p "linux_spi:dev=/dev/spidev0.0,spispeed=16000" -r "/tmp/pieeprom.bin" || true
strings /tmp/pieeprom.bin |grep VERSION: >/tmp/eeprom_version
strings /tmp/pieeprom.bin |grep BUILD_TIMESTAMP= >>/tmp/eeprom_version
: >/tmp/eeprom_config
@else
vcgencmd bootloader_version >/tmp/eeprom_version || true
vcgencmd bootloader_config >/tmp/eeprom_config || true
@endif
report -F 'eeprom_version=@/tmp/eeprom_version' -F 'eeprom_config=@/tmp/eeprom_config' "{{ $endpoint }}?serial={{ $cm->serial }}"
@else
# The run goes on after a restart (2.6.1): the run that flashed the bootloader reported it "before"
@endif

@if ( count($preinstall_scripts) )
echo "Running pre-install scripts"
@foreach ( $preinstall_scripts as $script )
progress_mark preinstall {!! escapeshellarg($script->name) !!}
echo "===" >> /tmp/pre.log
echo "Running pre-installation script '{{ $script->name }}'" >> /tmp/pre.log
echo "===" >> /tmp/pre.log
sh -v /tmp/pre-{{$script->id}}.sh >>/tmp/pre.log 2>&1{!! $script->bg ? ' &' : '' !!}
RETCODE=$?
if [ $RETCODE -ne 0 ]; then
    echo "Pre-installation script failed."
    report -F 'log=@/tmp/pre.log' "{{ $endpoint }}?serial={{ $cm->serial }}&retcode=$RETCODE&phase=preinstall"
    finish fail
fi
@endforeach
@if (!empty($usbBatchId))
usb_batch_confirm_step preinstall /tmp/pre.log
@else
report -F 'log=@/tmp/pre.log' "{{ $endpoint }}?serial={{ $cm->serial }}&retcode=0&phase=preinstall"
@endif
@endif

# flashrom is done with the SPI bus (the EEPROM flash is a pre-install script): ACT can show progress
led_take_act
led_mode progress

@if ($image_url)
@include('scriptexecute.write')
# A missing device must not turn into a regular file under /dev through dd's of= argument.
if [ ! -b "$STORAGE" ]; then
    echo "Configured storage device $STORAGE is not present" > /tmp/storage-preflight.log
    report -F 'log=@/tmp/storage-preflight.log' "{{ $endpoint }}?serial={{ $cm->serial }}&retcode=1&phase=storage"
    finish fail
fi
write_image
RETCODE=$?
if [ $RETCODE -eq 0 ]; then
    echo Original image written successfully
else
    echo Writing image failed.
    # The partition table goes last, so a failed write leaves none: on the next power cycle the module returns to network
    # boot (provisioning). Cleared again in case the write failed after it.
    dd if=/dev/zero of=$STORAGE bs=1M count=1 conv=fsync,notrunc 2>/dev/null || true
    report -F 'log=@/tmp/dd.log' "{{ $endpoint }}?serial={{ $cm->serial }}&retcode=$RETCODE&phase=dd"
    finish fail
fi

partprobe $STORAGE
sleep 0.1
@endif

@if ( count($postinstall_scripts) || $os_check )
echo "Running post-install scripts"
@foreach ( $postinstall_scripts as $script )
@if ($script->progress == 'verify')
progress_start verify 3
@else
progress_mark postinstall {!! escapeshellarg($script->name) !!}
@endif
echo "===" >> /tmp/post.log
echo "Running post-installation script '{{ $script->name }}'" >> /tmp/post.log
echo "===" >> /tmp/post.log
sh -v /tmp/post-{{$script->id}}.sh >>/tmp/post.log 2>&1{!! $script->bg ? ' &' : '' !!}
RETCODE=$?
@if ($script->progress == 'verify')
progress_stop
@endif
if [ $RETCODE -ne 0 ]; then
    echo "Postinstallation script failed."
    report -F 'log=@/tmp/post.log' "{{ $endpoint }}?serial={{ $cm->serial }}&retcode=$RETCODE&phase=postinstall"
    finish fail
fi
@endforeach
@if ($os_check)
progress_mark postinstall 'Installing the OS check'
echo "===" >> /tmp/post.log
echo "Running post-installation script 'Installing the OS check'" >> /tmp/post.log
echo "===" >> /tmp/post.log
sh -v /tmp/oscheck-install.sh >>/tmp/post.log 2>&1
RETCODE=$?
if [ $RETCODE -ne 0 ]; then
    echo "Installing the OS check failed."
    report -F 'log=@/tmp/post.log' "{{ $endpoint }}?serial={{ $cm->serial }}&retcode=$RETCODE&phase=postinstall"
    finish fail
fi
@endif
@if (!empty($usbBatchId))
usb_batch_confirm_step postinstall /tmp/post.log
@else
report -F 'log=@/tmp/post.log' "{{ $endpoint }}?serial={{ $cm->serial }}&retcode=0&phase=postinstall"
@endif
@endif

TEMP=`vcgencmd measure_temp`
@if (!empty($usbProject))
report "{{ $endpoint }}?serial={{ $cm->serial }}&alldone=1&temp=${TEMP:5}&verify=1&boot_id=$USB_PROJECT_BOOT" || finish fail
@else
report "{{ $endpoint }}?serial={{ $cm->serial }}&alldone=1&temp=${TEMP:5}&verify={{ $project->verify }}"
@endif

@if ($os_check)
echo ""
echo "====="
echo "Image written: rebooting into the new system to check it"
screen_progress reboot
sync
reboot -f
# still here a minute later: show it
sleep 60
finish fail
@else
echo ""
echo "====="
echo "Provisioning completed successfully!"

sleep 0.1
@empty($usbBatchId)
if [ -f /sys/kernel/config/usb_gadget/g1/UDC ]; then
    echo "" > /sys/kernel/config/usb_gadget/g1/UDC
fi
@endempty

finish done
@endif
@if (!empty($usbBatchId))
# cmprovision-usb-batch-end {{ $usbBatchId }}
@endif
