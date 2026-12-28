@props(['target', 'enabled' => true])

@if ($enabled)
    {{-- Both labels size the same cell, so a delayed space check cannot move the button. --}}
    <span class="grid text-center">
        <span class="col-start-1 row-start-1" wire:loading.delay.class="invisible" wire:target="{{ $target }}">{{ $slot }}</span>
        <span class="col-start-1 row-start-1 invisible" role="status" wire:loading.delay.class.remove="invisible" wire:target="{{ $target }}">Checking disk space…</span>
    </span>
@else
    {{ $slot }}
@endif
