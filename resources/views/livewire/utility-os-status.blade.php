<div class="cmp-card cmp-utility-status" aria-live="polite" @if ($label === null) wire:init="verify" @endif>
    <x-settings-icon name="provisioning" />
    <div class="cmp-row-name">
        <span class="font-medium">Utility OS</span>
        @if ($label !== null && $label !== 'none')
            <span class="block text-xs text-fg-muted mt-0.5">{{ $label }}</span>
        @endif
    </div>
    @if ($label === null)
        <span class="cmp-chip cmp-chip-idle">Checking…</span>
    @elseif ($label === 'none')
        <span class="cmp-chip cmp-chip-fail"><span class="dot"></span>Unavailable</span>
    @else
        <span class="cmp-chip cmp-chip-ok"><span class="dot"></span>Verified</span>
    @endif
    <a href="{{ route('settings', ['tab' => 'provisioning']) }}#utility-os" class="text-sm text-link hover:underline" aria-label="Manage Utility OS">Manage <span aria-hidden="true">›</span></a>
</div>
