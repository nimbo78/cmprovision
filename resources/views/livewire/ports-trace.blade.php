<div class="ports-trace" aria-label="Selected connection" role="group">
    <button class="ports-return" type="button" x-on:click="$dispatch('ports-recenter')">Show both ports</button>
    <div class="ports-endpoints">
        @foreach ($trace as $end)
            <button type="button" wire:click="select('{{ $end['key'] }}')" aria-label="Select {{ $end['label'] }}"
                    aria-pressed="{{ $end['key'] === $selected ? 'true' : 'false' }}">
                {{ \App\Support\PortLinks::tag($end['switch_id']) }}
                <span>{{ $end['name'] }}</span><b>· {{ \App\Support\PortLinks::socket($end) }}</b>
            </button>
            @if ($loop->first) @include('livewire.ports-link-icon') @endif
        @endforeach
        @if ($rate = \App\Support\PortLinks::rate(...$trace))<span>{{ $rate }}</span>@endif
    </div>
    <svg wire:ignore aria-hidden="true" fill="none" stroke-linecap="round">
        <path stroke-width="6"/><path stroke-width="3"/><circle r="4"/><circle r="4"/>
    </svg>
</div>
