@props(['icon', 'label', 'title' => null])
@php
    $path = match ($icon) {
        'edit' => 'M15 5l4 4M3 21l5-1L21 7a2.83 2.83 0 0 0-4-4L4 16z',
        'copy' => 'M8 8h12v13H8zM16 5V3H4v13h1',
        'delete' => 'M3 6h18M9 6V3h6v3M5 6l1 14a1 1 0 0 0 1 1h10a1 1 0 0 0 1-1L19 6M10 10v7m4-7v7',
        'up' => 'M12 20V4m-7 7 7-7 7 7',
        'down' => 'M12 4v16m-7-7 7 7 7-7',
        'start' => 'M7 5v14l12-7z',
        'stop' => 'M7 6h10q1 0 1 1v10q0 1-1 1H7q-1 0-1-1V7q0-1 1-1z',
        'log' => 'M5 3h14v18H5zM9 8h6m-6 4h6m-6 4h4',
    };
@endphp
<button type="button" aria-label="{{ $label }}" title="{{ $title ?? $label }}"
        {{ $attributes->class(['cmp-btn cmp-row-action', 'cmp-start' => $icon === 'start', 'cmp-stop' => $icon === 'stop',
                                 $icon === 'delete' ? 'cmp-btn-danger' : 'cmp-btn-secondary']) }}>
    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.9"
         stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <path d="{{ $path }}" @if (in_array($icon, ['start', 'stop'], true)) fill="currentColor" @endif/>
    </svg>
</button>
