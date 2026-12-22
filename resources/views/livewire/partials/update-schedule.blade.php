@php
    $schedule = $status['schedule'] ?? null;
    $week = [1 => 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
    $parts = ['application' => 'Application', 'utility-os' => 'Utility OS'];
@endphp
<details wire:ignore.self class="cmp-card cmp-update-window" x-data="{ changed: false }"
    x-on:input="changed = true" x-on:schedule-saved.window="changed = false">
    <summary class="cursor-pointer text-sm font-bold">
        Automatic installation
        <span x-cloak x-show="changed" class="cmp-chip cmp-chip-stale ml-1">Unsaved</span>
        @if ($schedule)
            <span x-show="!changed" class="cmp-chip cmp-chip-ok ml-1">On</span>
            <span x-show="!changed" class="block text-fg-muted font-normal mt-1">
                {{ implode(' + ', array_intersect_key($parts, array_flip($schedule['components']))) }} ·
                {{ count($schedule['days']) === 7 ? 'Every day' : implode(', ', array_intersect_key($week, array_flip($schedule['days']))) }} ·
                {{ $schedule['start'] }}–{{ $schedule['end'] }} {{ $schedule['zone'] }}
            </span>
        @else
            <span x-show="!changed" class="cmp-chip cmp-chip-idle ml-1">Off</span>
        @endif
    </summary>
    <div class="space-y-3 text-sm mt-3">
        <label class="inline-flex items-center gap-2"><x-checkbox wire:model="automatic" />Install signed stable releases on this station</label>
        <div x-cloak x-show="$wire.automatic" class="space-y-3">
            <fieldset>
                <legend class="font-bold mb-1">Components</legend>
                <div class="flex flex-wrap gap-x-4 gap-y-2">
                    @foreach ($parts as $key => $name)
                        <label class="inline-flex items-center gap-2"><x-checkbox wire:model="installParts" value="{{ $key }}" />{{ $name }}</label>
                    @endforeach
                </div>
            </fieldset>
            <fieldset>
                <legend class="font-bold mb-1">Start on</legend>
                <div class="flex flex-wrap gap-1">
                    @foreach ($week as $day => $name)
                        <label class="cmp-update-day"><input type="checkbox" class="sr-only" wire:model.number="installDays" value="{{ $day }}"><span>{{ $name }}</span></label>
                    @endforeach
                </div>
            </fieldset>
            <div class="flex flex-wrap items-end gap-3">
                <label class="grid gap-1">From<input type="time" class="cmp-field" wire:model="startTime"></label>
                <label class="grid gap-1">Until<input type="time" class="cmp-field" wire:model="endTime"></label>
                <span class="text-fg-muted pb-1">{{ config('app.display_timezone') }}<span x-show="$wire.endTime < $wire.startTime"> · Ends next day</span></span>
            </div>
            <p class="text-fg-muted">Allow at least 30 minutes. The station checks for the latest signed release and waits for an idle stand. If the window closes, it skips the start. An installation in progress finishes normally.</p>
            <p class="text-fg-muted">Application includes FPMS Lite if installed. Services may briefly disconnect. Each component keeps its latest recovery point for up to 7 days.</p>
        </div>
        @if ($errors->any())<p class="text-neg" role="alert">{{ $errors->first() }}</p>@endif
        <div class="flex flex-wrap items-center gap-3">
            <x-confirms-password wire:then="saveSchedule">
                <button type="button" class="cmp-btn cmp-btn-secondary" :disabled="blocked() || !@js($available)" wire:loading.attr="disabled">Save schedule</button>
            </x-confirms-password>
            @if ($scheduleMessage)<span x-show="!changed" class="text-pos" role="status">{{ $scheduleMessage }}</span>@endif
        </div>
    </div>
</details>
