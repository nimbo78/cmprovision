<div class="ports-panel-area" x-data="{ overflow: false, measure() { this.overflow = this.$refs.panel.scrollWidth > this.$refs.panel.clientWidth } }"
     x-init="$nextTick(() => measure())" x-on:resize.window.debounce.100ms="measure()">
<div class="ports-panel-scroll" x-ref="panel" tabindex="0" role="region" aria-label="{{ $sw['name'] }} front panel">
    @php($landscape = ($sw['part']['panel']['layout'] ?? null) === 'industrial-columns')
    <div @class(['ports-panel', 'ports-panel-landscape' => $landscape])>
        @foreach ($landscape ? array_reverse($sw['part']['blocks']) : $sw['part']['blocks'] as $block)
            @if ($landscape)
            {{-- Turn the front counterclockwise: its right bank moves to the top and its physical Y positions run left to right. --}}
            @php($rate = $block['uplinks'] ? '10G' : '1G')
            <div class="ports-media-sockets" role="group" aria-label="{{ $rate }} {{ $block['label'] }}">
                @foreach ($block['tiles'] as $t)
                    <div class="ports-media-port" style="grid-column: {{ $t['panel_x'] + 1 }} / span 6">
                        @include('livewire.ports-number', ['t' => $t])
                        @include('livewire.ports-tile', ['t' => $t])
                    </div>
                @endforeach
            </div>
            @else
            <div class="ports-bank {{ $block['rows'] === 1 ? 'one-row' : '' }} {{ $block['uplinks'] ? 'uplinks' : '' }}"
                 style="grid-template-columns: repeat({{ $block['rows'] === 1 ? count($block['tiles']) : (int) ceil(count($block['tiles']) / 2) }}, var(--tile))">
                <span class="ports-bank-label">{{ $block['label'] }}</span>
                @if ($block['rows'] === 1)
                    @foreach ($block['tiles'] as $t)
                        @include('livewire.ports-number', ['t' => $t])
                        @include('livewire.ports-tile', ['t' => $t])
                        <span aria-hidden="true"></span>
                    @endforeach
                @else
                    @foreach (array_chunk($block['tiles'], 2) as $pair)
                        @include('livewire.ports-number', ['t' => $pair[0]])
                        @include('livewire.ports-tile', ['t' => $pair[0]])
                        @include('livewire.ports-tile', ['t' => $pair[1]])
                        @include('livewire.ports-number', ['t' => $pair[1]])
                    @endforeach
                @endif
            </div>
            @endif
        @endforeach
    </div>
</div>
<p class="ports-panel-hint" x-show="overflow" x-cloak>Scroll sideways to see all ports.</p>
</div>
