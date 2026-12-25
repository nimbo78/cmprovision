<x-dialog-modal wire:model="showLabels" maxWidth="md">
    <x-slot name="title">Print label</x-slot>
    <x-slot name="content">
        @if ($printTarget)
            <div class="flex flex-wrap items-center gap-2">
                <span class="font-mono text-fg">{{ $printTarget['mac'] }}</span>
                <span>{{ $printTarget['printer'] }}</span>
            </div>
            @if (count($artwork) > 1)
                <div class="flex gap-2 mt-4">
                    @foreach (array_keys($artwork) as $kind)
                        <button type="button" wire:click="$set('labelKind', '{{ $kind }}')" aria-pressed="{{ $labelKind === $kind ? 'true' : 'false' }}"
                                @class(['cmp-btn', 'cmp-btn-secondary' => $labelKind !== $kind])>{{ \App\Services\SensorLabelPrinter::NAMES[$kind] }}</button>
                    @endforeach
                </div>
            @endif
            @if (isset($artwork[$labelKind]))
                <div class="mt-4 flex justify-center rounded-lg bg-head p-3">
                    <img class="max-w-full" src="{{ $artwork[$labelKind] }}" alt="{{ $printTarget['descriptions'][$labelKind] }}">
                </div>
                <p class="mt-2 text-xs text-fg-muted break-all font-mono">QR · {{ $printTarget['qr'] }}</p>
            @endif
            @unless ($printerEnabled)
                <p class="mt-3"><a class="text-link hover:underline" href="{{ route('labels') }}">Set up a printer in Labels</a> before printing.</p>
            @endunless
            @error('print')<p role="alert" class="mt-2 text-neg">{{ $message }}</p>@enderror
        @endif
    </x-slot>
    <x-slot name="footer">
        <div class="flex flex-wrap justify-end gap-2">
            <button type="button" class="cmp-btn cmp-btn-secondary" wire:click="$set('showLabels', false)">Cancel</button>
            @if ($printerEnabled)
                <button type="button" @class(['cmp-btn', 'cmp-btn-secondary' => !$printTarget['batch']])
                        wire:click="printLabel(true)" wire:loading.attr="disabled" @disabled(!isset($artwork[$labelKind]))>{{ isset($this->labelBatch?->items[$printTarget['id']]) ? 'Update in batch' : 'Add to batch' }}</button>
            @endif
            @unless ($printTarget['batch'])
                <button type="button" class="cmp-btn" wire:click="printLabel" wire:loading.attr="disabled" @disabled(!$printerEnabled || !isset($artwork[$labelKind]))>Print {{ $labelKind === 'fault' ? 'fault label' : $labelKind }}</button>
            @endunless
        </div>
    </x-slot>
</x-dialog-modal>
