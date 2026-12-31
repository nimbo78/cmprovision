@if (array_key_exists('reserve', $hw))
    @php
        $status = \App\Support\EmmcHealth::status($hw);
        $chip = match ($status) {
            'fail' => 'cmp-chip-fail',
            'critical' => 'cmp-chip-critical',
            'warning' => 'cmp-chip-stale',
            'pass' => 'cmp-chip-ok',
            default => 'cmp-chip-idle',
        };
    @endphp
    <span class="inline-flex shrink-0 items-center align-middle font-sans py-[3px]" x-data="{ open: false }" x-id="['emmc-tip']"
          @pointerenter="if ($event.pointerType === 'mouse') open = true"
          @pointerleave="if ($event.pointerType === 'mouse') open = false"
          @keydown.escape.window="open = false" @click.outside="open = false">
        <button type="button" class="cmp-chip {{ $chip }} relative px-1.5 text-[11px] leading-[18px] before:absolute before:inset-x-0 before:-inset-y-[3px] cursor-help focus-visible:ring-2 focus-visible:ring-accent"
                x-ref="badge" :aria-describedby="$id('emmc-tip')" :aria-expanded="open"
                @focus="if ($el.matches(':focus-visible')) open = true" @blur="open = false"
                @click="open = $event.pointerType === 'touch' ? !open : true">eMMC</button>
        <span role="tooltip" :id="$id('emmc-tip')" x-cloak x-show="open" x-anchor.fixed.top="open && $refs.badge"
              class="cmp-pop right-auto max-w-[calc(100vw-1rem)] whitespace-normal text-left text-xs font-normal text-fg">
            <span class="flex flex-wrap items-center gap-2">
                <strong class="text-sm">{{ !empty($hw['wear_saved']) ? 'Last eMMC life used' : 'eMMC life used' }} {{ $hw['wear'] ?? 'unknown' }}</strong>
                <x-diagnostic-badge :status="$status" />
            </span>
            <span @class(['block', 'font-bold text-neg' => $hw['reserve'] === 'Urgent', 'font-bold text-warn' => $hw['reserve'] === 'Warning'])>Spare blocks · {{ $hw['reserve'] ?? 'Unknown' }}</span>
            <span class="block">{{ $hw['emmc_chip'] ?? 'NAND' }} · {{ $hw['flash'] ?? 'Type unknown' }}</span>
            <span class="block mt-2 text-fg-muted">Estimated wear · Warning from 50%, Critical from 70%, Fail from 80%. Low spare blocks can raise the alert level.</span>
        </span>
    </span>
@endif
