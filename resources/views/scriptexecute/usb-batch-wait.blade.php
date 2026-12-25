@empty($usbBatchInclude)
{{ '#!/bin/sh' }}
# cmprovision-usb-batch {{ $usbBatchId }}
@include('scriptexecute.diagnostics', ['storage' => $storage ?? '/dev/mmcblk0'])
@include('scriptexecute.leds')
@endempty
USB_BATCH_URL={!! escapeshellarg($usbBatchPollUrl) !!}
@if (!empty($usbBatchRunning))
USB_BATCH_URL="$USB_BATCH_URL&usb_boot_id=$DIAG_BOOT_ID"
@endif
USB_BATCH_LOCK=/run/cmprovision-usb-project-jobs
usb_batch_script_ready() {
    [ "$(head -n 1 "$1")" = '#!/bin/sh' ] &&
        [ "$(sed -n '2p' "$1")" = '# cmprovision-usb-batch {{ $usbBatchId }}' ] &&
        [ "$(tail -n 1 "$1")" = '# cmprovision-usb-batch-end {{ $usbBatchId }}' ] || return 1
    next_attempt=$(sed -n '3s/^# cmprovision-usb-attempt {{ $serial }} //p' "$1")
    case "$next_attempt" in *[!0-9a-f]*) return 1 ;; esac
    [ "${#next_attempt}" -eq 64 ] && [ "$next_attempt" != '{{ $usbBatchAttempt ?? '' }}' ] &&
        [ ! -e "/run/cmprovision-usb-project-$next_attempt" ] && sh -n "$1"
}
usb_batch_poll() {
    [ -n "$USB_BATCH_URL" ] || return 0
    if [ -e "$USB_BATCH_LOCK" ] && ! (exec 8< "$USB_BATCH_LOCK" && flock -xn 8); then return 0; fi
    next_script=$(mktemp "$LED_TMP/cmprovision-usb-batch.XXXXXX") || return 0
    status=$(curl --silent --show-error -g --connect-timeout 3 --max-time 30 \
        --output "$next_script" --write-out '%{http_code}' "$USB_BATCH_URL")
    received=$?
    if [ "$status" = 410 ]; then
        USB_BATCH_URL=
    elif [ "$received" -eq 0 ] && [ "$status" = 200 ] && usb_batch_script_ready "$next_script"; then
        # Keep stdin for project scripts. The new shell reads the checked file after its private name is removed.
        exec 3< "$next_script"
        rm -f "$next_script"
        led_mode progress
        exec sh /proc/self/fd/3
    fi
    rm -f "$next_script"
}
@empty($usbBatchInclude)
led_init
finish {{ !empty($usbBatchRunning) ? 'progress' : (!empty($usbBatchFailed) ? 'fail' : 'done') }}
@endempty
