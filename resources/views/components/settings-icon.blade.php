@props(['name'])
@php
    $path = match ($name) {
        'status' => 'M2 12h5l3-9 4 18 3-9h5',
        'system' => 'M14 4a6 6 0 1 1-1 10l-3 3H7v3H3v-4l7-7a6 6 0 0 1 4-5zM17 8h.1',
        'time' => 'M22 12a10 10 0 1 1-20 0 10 10 0 1 1 20 0M12 6v6l4 2',
        'displays' => 'M4 3h16q2 0 2 2v10q0 2-2 2H4q-2 0-2-2V5q0-2 2-2zM12 17v4m-4 0h8',
        'storage' => 'M2 13l4-9h12l4 9v7H2zM2 13h20M6 16.5h.1m3.9 0h.1',
        'network' => 'M2 8a16 16 0 0 1 20 0M5 12a11 11 0 0 1 14 0M8 16a6 6 0 0 1 8 0M12 20h.1',
        'ethernet' => 'M2 6h8v3a4 4 0 0 1-8 0zM4 3v3m4-3v3M6 13v3a4 4 0 0 0 4 4h1M14 18h8v-3a4 4 0 0 0-8 0zM16 21v-3m4 3v-3M18 11V8a4 4 0 0 0-4-4h-1',
        'switches' => 'M9 2h6v6H9zM2 16h6v6H2zm14 0h6v6h-6zM12 8v4M5 16v-4h14v4',
        'dhcp' => 'M10 6h11M10 12h11M10 18h11M3 6h1m-1 6h1m-1 6h1',
        'provisioning' => 'M12 2l9 5v10l-9 5-9-5V7zM3 7l9 5 9-5M12 12v10',
        'usb-prep' => 'M12 17V2m-3 3 3-3 3 3M12 15l-6-4V8m6 5 6-4V7m-1-2h2v2h-2zM14 19a2 2 0 1 1-4 0 2 2 0 1 1 4 0M7 7a1 1 0 1 1-2 0 1 1 0 1 1 2 0',
        'reprovision' => 'M3 11a9 9 0 0 1 17-3l1 1m0-5v5h-5m5 4a9 9 0 0 1-17 3l-1-1m0 5v-5h5',
        'updates' => 'M12 3v12m-5-5 5 5 5-5M3 15v5h18v-5',
        'backup' => 'M2 3h20v5H2zm2 5v13h16V8m-11 5h6',
        'notifications' => 'M5 10a7 7 0 1 1 14 0v3l2 4H3l2-4zM10 20a2 2 0 0 0 4 0',
        'netbox' => 'M4 6a8 3.5 0 1 1 16 0 8 3.5 0 1 1-16 0M4 6v12a8 3.5 0 0 0 16 0V6M4 12a8 3.5 0 0 0 16 0',
    };
@endphp
<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor"
     stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
    <path d="{{ $path }}"/>
</svg>
