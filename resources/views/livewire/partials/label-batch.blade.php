@php
    $draft = $this->labelBatch;
@endphp
@if (session()->has('message'))
    <div class="cmp-flash" role="status">{{ session('message') }}</div>
@endif
@error('labelBatch')<p class="text-sm text-neg" role="alert">{{ $message }}</p>@enderror
@if ($draft || (($offerBatch ?? false) && $printer['mode'] !== 'off'))
    @php
        $destination = $printer ?? \App\Services\SensorLabelPrinter::settings();
        $endpoint = \App\Services\SensorLabelPrinter::endpoint($destination);
        $economy = \App\Services\SensorLabelPrinter::brother($destination['mode']);
        $limit = \App\Models\SensorLabelBatch::LIMIT;
    @endphp
    <section class="cmp-card px-4 py-3 text-sm" aria-label="Label batch" wire:key="labels-{{ $draft ? 'open' : 'start' }}">
        <div class="flex flex-wrap gap-3 items-center">
            <div class="mr-auto">
                <div class="flex flex-wrap items-center gap-2">
                    <strong>{{ $economy ? 'Economy mode' : 'Label batch' }}</strong>
                    @if ($draft)
                        <span class="cmp-chip" role="status">{{ count($draft->items) }} / {{ $limit }} selected</span>
                    @endif
                </div>
                <p class="text-fg-muted">
                    @if ($draft && $draft->endpoint !== $endpoint)
                        <span class="text-warn">Printer, tape or label layout changed. Restore the original settings or discard this batch.</span>
                    @elseif ($draft && ($layoutChanged ?? false))
                        <span class="text-warn">Revert the unsaved layout changes to finish this batch.</span>
                    @elseif (!$draft)
                        Select up to {{ $limit }} modules in <a class="text-link hover:underline" href="{{ route('cms') }}">CMs</a>.
                        {{ $economy ? 'One lead strip per batch. Labels are cut separately.' : 'Each label prints separately.' }}
                    @else
                        {{ \App\Services\SensorLabelPrinter::description($destination) }} ·
                        @if ($draft->items)
                            {{ $economy ? 'One job, separate cuts.' : 'Separate jobs.' }} Finish batch sends the selected labels.
                        @else
                            Select modules in <a class="text-link hover:underline" href="{{ route('cms') }}">CMs</a> or add a label from a preview.
                        @endif
                    @endif
                </p>
            </div>
            @if ($draft)
                <div class="flex flex-wrap gap-2">
                    <button type="button" class="cmp-btn cmp-btn-secondary cmp-btn-small" wire:click="removeLabel('{{ $draft->revision }}')" wire:loading.attr="disabled">{{ $draft->items ? 'Discard batch' : 'Cancel' }}</button>
                    <button type="button" class="cmp-btn cmp-btn-small" wire:click="finishLabelBatch('{{ $draft->revision }}')" wire:loading.attr="disabled"
                            @disabled(!$draft->items || $draft->endpoint !== $endpoint || ($layoutChanged ?? false))>Finish batch</button>
                </div>
            @else
                <button type="button" class="cmp-btn cmp-btn-secondary cmp-btn-small" wire:click="selectLabel('{{ $endpoint }}')" wire:loading.attr="disabled" @disabled($layoutChanged ?? false)>Start batch</button>
            @endif
        </div>
        @if ($draft?->items)
            <ul class="flex flex-wrap gap-2 mt-3">
                @foreach ($draft->items as $id => $item)
                    <li class="rounded-lg bg-head flex items-center gap-2 pl-3 pr-1 py-1 min-w-0" wire:key="batch-item-{{ $id }}">
                        <div class="min-w-0 break-all">
                            <span class="font-semibold">{{ $item['host'] }}</span>
                            <span class="font-mono text-xs text-fg-muted">{{ $item['serial'] }}</span>
                            <div @class(['text-xs', 'text-neg' => $item['kind'] === 'fault', 'text-fg-muted' => $item['kind'] !== 'fault'])>
                                {{ \App\Services\SensorLabelPrinter::NAMES[$item['kind']] }}{{ $item['cause'] ? ' · '.$item['cause'] : '' }}
                            </div>
                        </div>
                        <button type="button" class="cmp-btn cmp-btn-small cmp-btn-secondary" aria-label="Remove {{ $item['serial'] }} from batch"
                                wire:click="removeLabel('{{ $draft->revision }}', {{ $id }})" wire:loading.attr="disabled">×</button>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
@endif
