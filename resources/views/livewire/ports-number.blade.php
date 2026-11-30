<span class="ports-num">
    @if (in_array($t['connector'], ['RJ45', 'SFP', 'SFP+'], true))
        <svg data-connector="{{ $t['connector'] }}" viewBox="0 0 24 24" fill="none" stroke="currentColor"
             stroke-width="2" stroke-linejoin="round" aria-hidden="true" focusable="false">
            @if ($t['connector'] === 'RJ45')
                <path d="M3 4h18v11h-5v5H8v-5H3z M7 5v4m3-4v4m3-4v4m3-4v4"/>
            @else
                <path d="M2 5h20v12H2z M6 20h12"/>
                <path d="{{ $t['connector'] === 'SFP+' ? 'M8 11h8m-4-4v8' : 'M6 12h12' }}"/>
            @endif
        </svg>
    @endif
    {{ $t['panel_number'] ?? $t['number'] }}
</span>
