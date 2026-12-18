@php($compact = $sw['part']['panel']['compact'] ?? false)
<div @class(['ports-panel-area', 'ports-rack' => $compact]) @style(['--tile: 46px' => $compact])
     x-data="portsBanks" x-bind:data-per="per" x-on:ports-recenter.window="center()">
@if ($compact)
    <div class="ports-bank-picker" x-cloak x-show="per < 4" role="group" aria-label="Port ranges on {{ $sw['name'] }}">
        @foreach ($sw['part']['blocks'] as $i => $block)
            @if ($i < 4)
                @php($numbers = array_column($block['tiles'], 'panel_number'))
                <button type="button" x-show="per === 1 || {{ $i }} % 2 === 0" x-on:click="page = {{ $i }}"
                        x-bind:aria-pressed="page === {{ $i }}">{{ min($numbers) }}–<span x-text="per === 2 ? {{ max($numbers) + count($numbers) }} : {{ max($numbers) }}">{{ max($numbers) }}</span></button>
            @elseif ($i === 4)
                @php($extra = $sw['part']['blocks'][5]['label'] ?? null)
                <button type="button" x-show="per === 1" x-on:click="page = 4" x-bind:aria-pressed="page === 4">SFP+{{ $extra === 'STACK' ? ' / STACK' : ($extra === 'MGMT' ? ' / M' : '') }}</button>
            @endif
        @endforeach
    </div>
@endif
<div class="ports-panel-scroll" tabindex="0" role="region" aria-label="{{ $sw['name'] }} front panel">
    @php($landscape = ($sw['part']['panel']['layout'] ?? null) === 'industrial-columns')
    <div @class(['ports-panel', 'ports-panel-landscape' => $landscape])>
        @foreach ($landscape ? array_reverse($sw['part']['blocks']) : $sw['part']['blocks'] as $i => $block)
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
                 @if ($compact) data-bank="{{ min($i, 4) }}" x-show="visible({{ min($i, 4) }})" @endif
                 style="grid-template-columns: repeat({{ $block['rows'] === 1 ? count($block['tiles']) : (int) ceil(count($block['tiles']) / 2) }}, var(--tile))">
                <span class="ports-bank-label">{{ $block['label'] }}@if ($compact && !$block['uplinks']) {{ min(array_column($block['tiles'], 'panel_number')) }}–{{ max(array_column($block['tiles'], 'panel_number')) }}@endif</span>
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
