@use('App\Services\SensorLabelPrinter')
<form wire:submit="save" class="cmp-card p-3 md:px-5 md:py-4" aria-labelledby="sensor-printer-title">
    <div class="cmp-label-connection">
        <h2 class="hidden md:flex items-center gap-2 font-bold" id="sensor-printer-title">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round" aria-hidden="true">
                <path d="M6 9V3h12v6M6 17H3V9h18v8h-3M6 14h12v7H6zM17 11.5h1"/>
            </svg>
            Station printer
        </h2>
        <label>Connection
            <select wire:model.live="mode" class="cmp-field">
                @foreach ($modes as $value => $name)
                    <option value="{{ $value }}">{{ $name }}</option>
                @endforeach
            </select>
        </label>
        @if ($brother)
            <label class="md:ml-auto">Tape
                <select wire:model.live.number="tape" class="cmp-field" aria-label="Laminated TZe tape">
                    <option value="24">TZe · 24 mm</option>
                    <option value="18">TZe · 18 mm</option>
                </select>
            </label>
        @else
            <span class="md:ml-auto text-sm text-fg-muted">{{ $mode === 'off' ? 'Sample roll' : 'Roll' }} <span class="block md:inline text-fg md:ml-2">40 × 20 mm</span></span>
        @endif
    </div>
    @if (in_array($mode, ['ble', 'e550w-wifi']))
        <div class="mt-3 flex flex-wrap items-end gap-2" wire:key="destination-{{ $mode }}">
            <label class="block min-w-0 w-full sm:max-w-xs text-sm">
                {{ $mode === 'ble' ? 'Printer Bluetooth address' : 'Printer IPv4 address' }}
                <input type="text" wire:model.live.debounce.300ms="address" maxlength="{{ $mode === 'ble' ? 17 : 15 }}"
                       class="cmp-field mt-1 w-full font-mono" autocomplete="off" spellcheck="false">
            </label>
            @if ($mode === 'ble')
                <button type="button" class="cmp-btn cmp-btn-secondary" wire:click="discover" wire:loading.attr="disabled">
                    <span wire:loading.remove wire:target="discover">Find B21S</span>
                    <span wire:loading wire:target="discover">Searching…</span>
                </button>
            @else
                <button type="button" class="cmp-btn cmp-btn-secondary" wire:click="detectTape" wire:loading.attr="disabled">
                    <span wire:loading.remove wire:target="detectTape">Detect tape</span>
                    <span wire:loading wire:target="detectTape">Checking…</span>
                </button>
            @endif
        </div>
        @if ($mode === 'ble' && $nearby)
            <div class="flex flex-wrap gap-2 mt-2" aria-label="Nearby printers">
                @foreach ($nearby as $printer)
                    <button class="cmp-btn cmp-btn-secondary" type="button" wire:click="$set('address', '{{ $printer['address'] }}')">
                        {{ $printer['model'] }} · {{ $printer['address'] }}
                    </button>
                @endforeach
            </div>
        @endif
    @endif
    <p class="mt-3 text-sm text-fg-muted">
        @switch($mode)
            @case('off') Preview layouts without a printer. Choose a connection to set up printing. @break
            @case('p700') Connect one PT-P700 by USB and switch off Editor Lite. Check connection verifies the loaded tape. @break
            @case('e550w') Connect one PT-E550W by USB. Match the width to its cassette. Check connection verifies the model only. @break
            @case('e550w-wifi') Use a trusted network and reserve the printer IP. TCP 9100 is unencrypted. The printer’s web pages show tape width and print activity. If unavailable, check the tape and printout manually. @break
            @case('ble') Turn on the printer and close the NIIMBOT app. Select a nearby printer or enter its address. Save and check the connection to verify the model. @break
            @case('usb') Connect one B21S with a USB data cable. Load a 40 × 20 mm roll with gaps. @break
        @endswitch
    </p>
    @if (!$unchanged || $mode !== 'off')
        <div class="flex flex-wrap items-center gap-2 mt-3">
            @unless ($unchanged)
                <button class="cmp-btn" type="submit" wire:loading.attr="disabled">{{ $mode === 'off' ? 'Turn off printing' : 'Save printer' }}</button>
                <button class="cmp-btn cmp-btn-secondary" type="button" wire:click="cancel" wire:loading.attr="disabled">Cancel</button>
                <span class="text-fg-muted text-sm">In use · {{ SensorLabelPrinter::description($saved) }}</span>
            @else
                <button class="cmp-btn cmp-btn-secondary" type="button" wire:click="test('probe')" wire:loading.attr="disabled">Check connection</button>
                <button class="cmp-btn cmp-btn-secondary" type="button" wire:click="test('test')" wire:loading.attr="disabled" @disabled($layoutChanged)>Print test case label</button>
            @endunless
        </div>
        @if (!$unchanged && $mode !== 'off' && $saved['projects'])
            <p class="text-warn text-sm mt-2">Saving applies this printer to existing automatic print rules.</p>
        @endif
    @endif
    @if ($message)<p role="status" class="text-fg-muted text-sm mt-2">{{ $message }}</p>@endif
    @foreach (['mode', 'address', 'tape', 'printer'] as $field)
        @error($field)<p role="alert" class="text-sm text-neg mt-2">{{ $message }}</p>@enderror
    @endforeach
    @if ($saved['printers'])
        <details class="mt-3 border-t border-line text-sm" x-data="{ expanded: false }" :open="expanded" @toggle="expanded = $el.open">
            <summary class="cursor-pointer pt-3 font-semibold">Saved printers ({{ count($saved['printers']) }})</summary>
            @foreach ($saved['printers'] as $key => $profile)
                <div class="flex flex-wrap items-center gap-2 mt-3" wire:key="printer-{{ $key }}">
                    <span>{{ SensorLabelPrinter::description($profile) }}</span>
                    @if ($profile['address'])<span class="font-mono text-fg-muted">{{ $profile['address'] }}</span>@endif
                    @if ($key === SensorLabelPrinter::profileId($saved))
                        <span class="cmp-chip cmp-chip-idle ml-auto">In use</span>
                    @else
                        <button class="cmp-btn cmp-btn-secondary ml-auto" type="button" wire:click="selectPrinter('{{ $key }}')">Select</button>
                        <x-row-action icon="delete" label="Forget saved printer" wire:click="forgetPrinter('{{ $key }}')" wire:confirm="Forget this saved connection?" />
                    @endif
                </div>
            @endforeach
        </details>
    @endif
</form>
