@if (array_key_exists('reserve', $hw))
    @php
        // One badge covers two independent estimates. A low wear reading must not hide a depleted reserve.
        $wear = $hw['wear_level'] ?? 'unknown';
        $chip = match (true) {
            $wear === 'critical' || $hw['reserve'] === 'Urgent' => 'cmp-chip-fail',
            $wear === 'warning' || $hw['reserve'] === 'Warning' => 'cmp-chip-stale',
            $wear === 'normal' => 'cmp-chip-ok',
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
            <strong class="block text-sm">{{ !empty($hw['wear_saved']) ? 'Last eMMC life used' : 'eMMC life used' }} {{ $hw['wear'] ?? 'unknown' }}</strong>
            <span @class(['block', 'font-bold text-neg' => $hw['reserve'] === 'Urgent', 'font-bold text-warn' => $hw['reserve'] === 'Warning'])>Spare blocks · {{ $hw['reserve'] ?? 'Unknown' }}</span>
            <span class="block">{{ $hw['emmc_chip'] ?? 'NAND' }} · {{ $hw['flash'] ?? 'Type unknown' }}</span>
            <span class="block mt-2 text-fg-muted">Estimated wear. Yellow from 80%, red from 90%. Low spare blocks can also trigger an alert.</span>
        </span>
    </span>
@endif
