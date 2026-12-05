<svg aria-hidden="true" focusable="false" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
    @switch($name)
        @case('lock')
            <rect x="4" y="10" width="16" height="12" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/>
            @break
        @case('add')
            <path d="M12 5v14M5 12h14"/>
            @break
        @case('edit')
            <path d="m15 5 4 4M3 21l4-1L21 6a2.8 2.8 0 0 0-4-4L3 16z"/>
            @break
        @case('info')
            <circle cx="12" cy="12" r="9"/><path d="M12 11v5m0-9h.01"/>
            @break
    @endswitch
</svg>
