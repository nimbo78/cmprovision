<a href="{{ route('cm', $cm->mac) }}" class="cmp-btn cmp-btn-small">Module card</a>
@include('livewire.partials.sensor-label-action', ['module' => $cm])
@if ($cm->canIdentify())
    @if ($cm->isIdentifying())
        <button type="button" wire:click="stopIdentify({{ $cm->id }})" class="cmp-btn cmp-btn-secondary cmp-btn-small">Stop</button>
    @else
        <button type="button" wire:click="identify({{ $cm->id }})" class="cmp-btn cmp-btn-secondary cmp-btn-small">Identify</button>
    @endif
@endif
