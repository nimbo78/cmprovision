{{-- The same base for the dashboard, module and port. The button also works with focus or tap. --}}
@php($format = \App\Http\Livewire\ProvisioningStatus::class)
@if ($run->stages)
    <span class="inline-flex max-w-full align-middle tabular-nums" x-data="{ open: false }" x-id="['run-tip']"
          @pointerenter="if ($event.pointerType === 'mouse') open = true"
          @pointerleave="if ($event.pointerType === 'mouse') open = false"
          @keydown.escape.window="open = false" @click.outside="open = false">
        <button type="button" class="inline-flex flex-wrap items-center gap-x-2 py-0.5 cursor-help rounded focus-visible:ring-2 focus-visible:ring-accent"
                data-run="{{ $module->phase }}" data-percent="{{ $run->percent }}" data-eta="{{ $run->eta }}"
                x-ref="meter" :aria-describedby="$id('run-tip')" :aria-expanded="open"
                @focus="if ($el.matches(':focus-visible')) open = true" @blur="open = false"
                @click="open = $event.pointerType === 'touch' ? !open : true">
            <span class="inline-flex items-center gap-2">
                @if (isset($track))
                    <span class="cmp-bar"><span class="{{ $track }}" style="width: {{ $run->percent }}%"></span></span>
                @endif
                <span class="font-semibold">{{ $run->percent }}%</span>
            </span>
            @if ($run->eta !== null)
                <span class="whitespace-nowrap text-fg-muted">ETA {{ $format::duration($run->eta) }}</span>
            @endif
        </button>
        <span role="tooltip" :id="$id('run-tip')" x-cloak x-show="open" x-anchor.fixed.top="open && $refs.meter"
              class="cmp-pop right-auto max-w-[calc(100vw-1rem)] whitespace-normal text-left text-xs font-normal text-fg">
            <strong class="flex justify-between gap-2 text-sm mb-2">
                <span>Overall · {{ $run->percent }}%</span>
                <span>{{ $run->eta === null ? 'Awaiting report' : 'To Done ~'.$format::duration($run->eta) }}</span>
            </strong>
            @foreach ($run->stages as $phase => $part)
                @php($current = $part['state'] === 'active')
                <span @class(['flex justify-between gap-2 py-0.5', 'text-fg-muted' => !$current, 'font-bold' => $current,
                             'text-verify' => $current && $phase === 'verify', 'text-info' => $current && $phase !== 'verify'])>
                    <span>{{ \App\Models\Cm::PHASE_LABELS[$phase].($current && $module->progressPercent() !== null ? ' · '.$module->progressPercent().'%' : '') }}</span>
                    <span>
                        @if ($part['state'] === 'complete')
                            ✓ {{ $part['seconds'] === null ? 'Done' : $format::duration($part['seconds']) }}
                        @elseif ($part['seconds'] === null)
                            Waiting
                        @else
                            ~{{ $format::duration($part['seconds']) }}{{ $current ? ' left' : '' }}
                        @endif
                    </span>
                </span>
            @endforeach
            @if ($module->isStreaming() && $module->progress_bytes !== null && $module->progress_total)
                <span class="block text-fg-muted mt-2">{{ $format::bytes($module->progress_bytes) }} of {{ $format::bytes($module->progress_total) }} this step</span>
            @endif
        </span>
    </span>
@elseif ($run->percent !== null)
    {{ $run->percent }}%
@endif
