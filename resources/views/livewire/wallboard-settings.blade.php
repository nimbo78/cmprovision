<x-settings-card title="HDMI display" id="hdmi-display" wire:poll.10s
    description="Show switch ports, provisioning progress and device diagnostics on a monitor connected to the station.">
    <x-slot name="help">
        No desktop or browser required. Auto starts the display at boot or when HDMI is connected, without login or key presses. Read-only display on tty8 (Alt+F8); Alt+F1 returns to the system console. Disconnecting HDMI in Auto stops the renderer; data collection stops when neither HDMI nor FPMS needs it. A TV in standby may still report HDMI connected.
    </x-slot>
    <form wire:submit="save" class="space-y-4">
        <p class="text-sm text-fg-muted">HDMI: {{ !empty($status['connected']) ? 'connected' : 'not detected' }} · Display: {{ $status['state'] }}@if(!empty($status['resolution'])) · {{ $status['resolution'] }}@endif</p>
        <div class="grid gap-4 md:grid-cols-2">
        <div>
            <label for="wallboard-mode" class="block text-sm text-fg mb-2">HDMI activation</label>
            <select id="wallboard-mode" wire:model="mode" class="cmp-field w-full">
                <option value="off">Off</option><option value="auto">Auto — when HDMI is connected</option><option value="on">On — always render</option>
            </select>
            @error('mode') <p class="text-sm text-neg" role="alert">{{ $message }}</p> @enderror
        </div>
        <div>
            <label for="wallboard-view" class="block text-sm text-fg mb-2">Screen</label>
            <select id="wallboard-view" wire:model="view" class="cmp-field w-full">
                @foreach(\App\Services\Wallboard::VIEWS as $value => $caption)
                    <option value="{{ $value }}">{{ $caption }}</option>
                @endforeach
            </select>
            @error('view') <p class="text-sm text-neg" role="alert">{{ $message }}</p> @enderror
        </div>
        <div>
            <label for="wallboard-style" class="block text-sm text-fg mb-2">Style</label>
            <select id="wallboard-style" wire:model="style" class="cmp-field w-full">
                <option value="warm">Warm</option><option value="neutral">Neutral</option>
            </select>
            @error('style') <p class="text-sm text-neg" role="alert">{{ $message }}</p> @enderror
            <p class="text-sm text-fg-muted mt-2">Same colors as the web UI; this display's settings are shared.</p>
        </div>
        <div>
            <label for="wallboard-color-mode" class="block text-sm text-fg mb-2">Color mode</label>
            <select id="wallboard-color-mode" wire:model="color_mode" class="cmp-field w-full">
                <option value="dark">Dark</option><option value="light">Light</option><option value="auto">Auto — sunrise and sunset</option>
            </select>
            @error('color_mode') <p class="text-sm text-neg" role="alert">{{ $message }}</p> @enderror
            <p class="text-sm text-fg-muted mt-2">Auto uses the station time zone; without a sunrise or sunset, it uses Dark.</p>
        </div>
        </div>
        <fieldset>
            <legend class="text-sm font-bold text-fg mb-2">Time per slide (5–60 seconds)</legend>
            <div class="grid gap-4 md:grid-cols-3">
                @foreach (['map' => ['map_rotation', 'Switch map'], 'device' => ['rotation', 'Device card'], 'diagnostics' => ['diagnostics_rotation', 'Device diagnostics']] as $type => [$field, $label])
                    <div>
                        <label for="wallboard-{{ $field }}" class="block text-sm text-fg mb-2">{{ $label }}</label>
                        <input id="wallboard-{{ $field }}" type="number" min="5" max="60" wire:model="{{ $field }}" class="cmp-field w-full" required>
                        @error($field) <p class="text-sm text-neg" role="alert">{{ $message }}</p> @enderror
                        <label class="flex items-center gap-2 mt-2 text-sm">
                            <input type="checkbox" wire:model="auto_slide_types" value="{{ $type }}" aria-label="Show {{ $label }} in Auto">
                            Show in Auto
                        </label>
                    </div>
                @endforeach
            </div>
            @error('auto_slide_types') <p class="text-sm text-neg mt-2" role="alert">Select at least one type for Auto.</p> @enderror
            @error('auto_slide_types.*') <p class="text-sm text-neg mt-2" role="alert">{{ $message }}</p> @enderror
        </fieldset>
        <button type="submit" class="cmp-btn" wire:loading.attr="disabled">Save display settings</button>
        @if($notice) <p class="text-sm text-pos" role="status">{{ $notice }}</p> @endif
    </form>
</x-settings-card>
