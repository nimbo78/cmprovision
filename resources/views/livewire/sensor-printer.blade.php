@use('App\Services\SensorLabelPrinter')
@use('App\Support\NetBoxLinks')
@php
    $width = $brother ? $tape : 20;
    $unchanged = $mode === $saved['mode'] && $address === $saved['address'] && (!$brother || $tape === $saved['tape']);
    $layoutChanged = $qrDomain !== $saved['netbox'] || $teamTag !== $saved['team_tag'];
    $layouts = [
        'case' => ['Case', 'Hostname, ID and QR code', 'M3 4h18v14h-6l-3 3-3-3H3zM6 12h3l2-4 3 7 2-3h2'],
        'box' => ['Box', 'Includes hardware specs', 'M3 7l9-5 9 5v10l-9 5-9-5zM3 7l9 5 9-5M12 12v10M7.5 4.5l9 5V13'],
        'fault' => ['Fault', 'Diagnostic and device ID', 'M10.3 4a2 2 0 0 1 3.4 0l8 14a2 2 0 0 1-1.7 3H4a2 2 0 0 1-1.7-3zM12 9v4M12 17h.01'],
    ];
@endphp
<div @label-tab.window="if ($event.detail.tab !== 'layouts') $wire.$refresh()">
    <section x-show="labelTab === 'layouts'" aria-label="Layouts" class="space-y-4">
        @include('livewire.partials.label-printer')
        @include('livewire.partials.label-batch', ['printer' => $saved, 'offerBatch' => $unchanged])

        <div class="cmp-card grid md:grid-cols-[minmax(240px,28%)_minmax(0,1fr)]">
            <aside class="min-w-0 p-3 pb-0 md:p-5 md:border-r border-line">
                <h2 class="hidden md:block text-lg font-bold mb-3">Label type</h2>
                <div class="flex gap-1 md:flex-col" role="group" aria-label="Label type">
                    @foreach ($layouts as $key => [$name, $caption, $path])
                        <button type="button" class="cmp-label-option" wire:click="$set('kind', '{{ $key }}')"
                                aria-pressed="{{ $key === $kind ? 'true' : 'false' }}">
                            <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                 stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="{{ $path }}"/>
                            </svg>
                            <span>{{ $name }}<span class="hidden md:block mt-1 text-[13px] text-fg-muted font-normal">{{ $caption }}</span></span>
                        </button>
                    @endforeach
                </div>
                @if ($kind === 'fault')
                    <select class="cmp-field w-full mt-3" aria-label="Sample fault" wire:model.live="fault">
                        @foreach ($faults as $key => $faultInfo)
                            <option value="{{ $key }}">{{ $faultInfo[0] }}</option>
                        @endforeach
                    </select>
                @endif
                <p class="hidden md:block border-t border-line mt-4 pt-4 text-sm text-fg-muted">
                    Select the printer icon in <a class="text-link hover:underline font-bold" href="{{ route('cms') }}">CMs</a> to print a label for a specific sensor.
                </p>
            </aside>
            <figure class="p-3 md:p-5 min-w-0">
                <figcaption class="flex flex-wrap gap-2 items-center mb-3">
                    <h2 class="text-base md:text-lg font-bold mr-auto">{{ $layouts[$kind][0] ?? 'Sample' }} label</h2>
                    <span class="cmp-chip cmp-chip-idle">40 × {{ $width }} mm</span>
                    <span class="text-sm text-fg-muted">{{ $brother ? 180 : 203 }} dpi</span>
                </figcaption>
                <div class="cmp-label-stage" aria-live="polite" wire:loading.class="opacity-60">
                    @if ($sample)
                        <img src="{{ $sample }}" alt="{{ $layouts[$kind][0] ?? 'Sample' }} label preview{{ $kind === 'fault' ? ' · '.($faults[$fault][1] ?? '') : '' }}{{ $teamTag !== '' ? ' · '.$teamTag : '' }}"
                             class="w-full max-w-[400px] rounded-sm shadow-pop [image-rendering:pixelated]">
                    @elseif ($errors->has('teamTag'))
                        <span class="text-fg-muted">Check the team tag below.</span>
                    @elseif ($errors->has('preview'))
                        <div role="alert">{{ $errors->first('preview') }} <button type="button" class="cmp-btn cmp-btn-secondary" wire:click="preview">Retry</button></div>
                    @else
                        <div wire:key="sample-{{ $mode }}-{{ $tape }}-{{ $kind }}-{{ $fault }}-{{ $qrDomain }}-{{ $teamTag }}" wire:init="preview" class="text-fg-muted">Rendering preview…</div>
                    @endif
                </div>
                <div class="flex flex-wrap items-center justify-between gap-1 mt-3 text-xs md:text-sm text-fg-muted">
                    <span class="inline-flex items-center gap-1">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true">
                            <path d="M3 3h7v7H3zM14 3h7v7h-7zM3 14h7v7H3zM14 14h3v3h4v4M14 21h2M21 14h.1"/>
                        </svg>
                        {{ $qrDomain !== '' ? 'QR opens NetBox by serial' : 'QR contains the Ethernet MAC' }}
                    </span>
                    <span>B1 · Sample data</span>
                </div>
                <form wire:submit="saveLayout" class="mt-3 pt-3 border-t border-line text-sm" aria-label="Label layout">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <label for="label-team-tag" class="font-semibold">Team tag</label>
                            <span class="text-xs text-fg-muted">Optional</span>
                            <p id="label-team-help" class="text-xs text-fg-muted">Up to 16 characters. Printed below the QR code.</p>
                        </div>
                        <input id="label-team-tag" class="cmp-field font-mono max-w-full" type="text"
                               wire:model.live.debounce.350ms="teamTag" maxlength="16" size="18" placeholder="lab-sensors"
                               autocomplete="off" autocapitalize="off" spellcheck="false" aria-describedby="label-team-help"
                               aria-invalid="{{ $errors->has('teamTag') ? 'true' : 'false' }}">
                    </div>
                    @error('teamTag')<p role="alert" class="mt-2 text-neg">{{ $message }}</p>@enderror
                    <div class="mt-3 flex flex-wrap items-center justify-between gap-2">
                        <label class="inline-flex items-center gap-2 font-semibold">
                            <input type="checkbox" class="form-checkbox" wire:model.live="netboxQr" @disabled(!$netboxHost)>
                            Link QR codes to NetBox
                        </label>
                        <a class="text-link hover:underline break-all" href="{{ route('settings', ['tab' => 'netbox']) }}#netbox">{{ $netboxHost ?: 'Set domain in Settings' }}</a>
                    </div>
                    @if ($qrDomain)
                        <p class="mt-2 text-xs font-mono break-all text-fg-muted">{{ NetBoxLinks::qrContent(SensorLabelPrinter::sample($kind)['id'], $qrDomain) }}</p>
                    @endif
                    @error('netboxHost')<p class="mt-2 text-neg" role="alert">{{ $message }}</p>@enderror
                    @if ($layoutChanged)
                        <div class="mt-3 flex flex-wrap items-center gap-2">
                            <button type="submit" class="cmp-btn" wire:loading.attr="disabled" @disabled($errors->has('teamTag'))>Save layout</button>
                            <button type="button" class="cmp-btn cmp-btn-secondary" wire:click="revertLayout" wire:loading.attr="disabled">Revert</button>
                            <span class="text-fg-muted">Applies to all B1 labels on this station.</span>
                        </div>
                    @elseif ($layoutSaved)
                        <p class="mt-2 text-pos" role="status">Layout saved.</p>
                    @endif
                </form>
            </figure>
        </div>
        <p class="md:hidden text-sm text-fg-muted">Print individual labels from <a class="text-link" href="{{ route('cms') }}">CMs</a>.</p>
    </section>
    @include('livewire.partials.label-rules')
    @include('livewire.partials.label-jobs')
</div>
