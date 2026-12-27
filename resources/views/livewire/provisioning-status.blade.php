@php($fmt = \App\Http\Livewire\ProvisioningStatus::class)
<div @if ($activeCount) wire:poll.2s @else wire:poll.10s @endif class="flex flex-col gap-[var(--gap)]">
    @if ($restartMessage)
        <div class="rounded px-4 py-2 text-sm font-semibold {{ $restartError ? 'bg-neg-bg text-neg' : 'bg-pos-bg text-pos' }}" role="status">{{ $restartMessage }}</div>
    @endif
    {{-- the summary tiles and, at the end of the row, the USB prep tile (a child component: its own poll and its own state);
         under 1440 px the tile takes a row of its own under the batch tile --}}
    <div @class([
        'grid gap-[var(--gap)]',
        'grid-cols-3 lg:grid-cols-[repeat(3,minmax(0,160px))_minmax(0,1fr)] min-[1440px]:grid-cols-[repeat(3,minmax(0,160px))_minmax(0,1fr)_minmax(0,320px)]' => $summary,
        'grid-cols-1' => !$summary,
    ])>
    @if ($summary)
            <div class="cmp-tile"><div class="num text-info">{{ $summary->running }}</div><div class="label">running</div></div>
            <div class="cmp-tile"><div class="num text-pos">{{ $summary->counts['done'] }}</div><div class="label">done</div></div>
            <div @class(['cmp-tile', 'cmp-tile-fail' => $summary->counts['failed']])><div class="num text-neg">{{ $summary->counts['failed'] }}</div><div class="label">failed</div></div>
            <div class="cmp-tile cmp-batch-summary col-span-3 lg:col-span-1 flex items-center gap-4">
                <div class="min-w-0">
                    <div class="font-bold">
                        @if ($summary->open)
                            Project {{ $summary->project?->name }} · batch since {{ $fmt::clock($summary->batch->started_at) }}
                        @else
                            @php($closed = ($summary->batch->closed_at ?? $summary->batch->last_event_at)->local())
                            Last batch, closed {{ $closed->isToday() ? 'at '.$closed->format('H:i') : 'on '.$closed->format('d.m').' at '.$closed->format('H:i') }} · project {{ $summary->project?->name }}
                        @endif
                    </div>
                    {{-- one string (escaped parts, the silent ones in the warning colour): Livewire's markers would split a sentence of inline ifs --}}
                    @php($facts = array_filter([e($summary->modules->count().($summary->modules->count() === 1 ? ' module' : ' modules')), $summary->averageSeconds ? e($fmt::duration($summary->averageSeconds).' per module') : null, $summary->silent ? '<span class="text-warn">'.$summary->silent.' no report</span>' : null, $summary->open && $summary->slow ? '<span class="text-warn">'.count($summary->slow).' slower than the rest</span>' : null, $summary->open && $summary->leftSeconds !== null ? e('the running ones finish in '.($summary->leftSeconds < 60 ? 'under a minute' : 'about '.ceil($summary->leftSeconds / 60).' min')) : null]))
                    <div class="text-fg-muted">{!! implode(' · ', $facts) !!}</div>
                    <a class="text-sm text-link hover:underline" href="{{ route('production') }}">Production statistics</a>
                </div>
                @if ($summary->open)
                    <div class="ml-auto flex flex-wrap gap-2">
                        @if ($failedToRestart)
                            <button type="button" wire:click="restartFailed" wire:confirm="{{ \App\Services\Switch\PoeRestart::confirmFailed($failedToRestart, $resumingToRestart) }}" wire:loading.attr="disabled" class="cmp-btn cmp-btn-danger">
                                <span wire:loading.remove wire:target="restartFailed">Restart failed ({{ $failedToRestart }})</span>
                                <span wire:loading wire:target="restartFailed">Restarting…</span>
                            </button>
                        @endif
                        <button type="button" wire:click="newBatch" wire:confirm="Close this batch? The next module starts a new one, here and in the bots." class="cmp-btn cmp-btn-secondary">New batch</button>
                    </div>
                @endif
            </div>
    @endif
        <livewire:usb-prep-panel :key="'usb-prep'" />
    </div>

    @include('livewire.partials.label-batch')
    @if ($printTarget)
        @include('livewire.partials.sensor-label-dialog', ['printerEnabled' => \App\Services\SensorLabelPrinter::settings()['mode'] !== 'off'])
    @endif
    {{-- cmp-card-scroll: narrower than xl the table scrolls sideways inside the card (app.css) --}}
    <div class="cmp-card cmp-card-scroll">
        @if ($modules->isEmpty())
            <div class="px-4 py-3 text-fg-muted">No modules are being provisioned.</div>
        @else
            {{-- Keep the progress track in place when the phase, counters or actions change. --}}
            <table class="cmp-table cmp-provisioning">
                <colgroup>
                    <col class="w-[18%]">
                    <col class="w-[17em]">
                    <col class="w-[14%]">
                    <col>
                    <col class="w-[12em]">
                    <col class="w-[8em]">
                </colgroup>
                <thead>
                    <tr>
                        <x-sort-th column="board" :sort="$sortKey" :dir="$sortDir">Board</x-sort-th>
                        <x-sort-th column="module" :sort="$sortKey" :dir="$sortDir">Module</x-sort-th>
                        <x-sort-th column="step" :sort="$sortKey" :dir="$sortDir">Step</x-sort-th>
                        <x-sort-th column="progress" :sort="$sortKey" :dir="$sortDir">Progress</x-sort-th>
                        <x-sort-th column="time" :sort="$sortKey" :dir="$sortDir">Time</x-sort-th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                @foreach ($modules as $m)
                    @php($run = $m->runProgress())
                    @php($percent = $run->percent)
                    @php($silent = $m->silentFor())
                    @php($slow = $summary?->slow[$m->id] ?? null)
                    @php($speed = $m->bytesPerSecond())
                    @php($left = $run->eta)
                    @php($failure = $m->phase === 'failed' ? \App\Support\ShortCause::webFailure($m) : null)
                    @php($step = !empty($failure['detail']) ? 'Failed: '.$failure['detail'] : $m->phaseLabel())
                    <tr wire:key="cm-{{ $m->id }}" class="{{ $m->phase === 'failed' ? 'bg-neg-bg' : '' }}">
                        <td class="text-fg-muted">@if ($m->board_pending_since)<span title="looking up the switch port">…</span>@else{{ $m->provisioning_board }}@endif</td>
                        <td class="mono">
                            <div class="flex items-center gap-1.5">
                                <a href="{{ route('cm', $m->mac) }}" class="text-link hover:underline whitespace-normal">{{ $m->displayName() }}</a>
                                @include('livewire.partials.emmc-health', ['hw' => \App\Support\ModuleHardware::forModule($m)])
                            </div>
                            @if (trim((string) $m->hostname) !== '')<div class="text-fg-muted">{{ $m->mac ?: $m->serial }}</div>@endif
                        </td>
                        {{-- Long reasons wrap to two lines, with the full text in the tooltip and on the module card. --}}
                        <td>
                            <div class="line-clamp-2" title="{{ $step }}">
                                @if ($m->phase === 'done')
                                    {{-- a board that only had its bootloader set over USB (USB prep) is ready to move to the PoE switch, not provisioned --}}
                                    <span class="text-pos font-semibold">{{ $m->usb_prep_at ? 'Ready (USB prep)' : 'Done' }}</span>
                                @elseif ($m->phase === 'failed')
                                    <span class="text-neg font-semibold">Failed</span>@if ($failure['label'])<span class="text-neg">: {{ $failure['label'] }}</span>@endif
                                @elseif ($m->phase === 'verify' && !$silent)
                                    <span class="text-verify font-semibold">{{ $m->phaseLabel() }}</span>
                                @else
                                    {{ $m->phaseLabel() }}
                                @endif
                                @if ($silent)
                                    <span class="cmp-chip cmp-chip-stale ml-1">No report for {{ intdiv($silent, 60) }} min</span>
                                @elseif ($m->slowWrite())
                                    @include('livewire.partials.slow-write')
                                @elseif ($slow !== null)
                                    {{-- well past what the finished modules of the batch took as a rule --}}
                                    <span class="cmp-chip cmp-chip-stale ml-1" title="The finished modules of this batch took {{ $fmt::duration($summary->typicalSeconds) }} as a rule">Slow +{{ $fmt::duration($slow) }}</span>
                                @endif
                            </div>
                        </td>
                        <td>
                            @if ($percent !== null)
                                <div class="flex flex-wrap items-center gap-x-2 tabular-nums">
                                    @php($bar = match ($m->phase) {
                                        'failed' => 'bg-neg-bar', 'done' => 'bg-pos-bar',
                                        default => $silent ? 'bg-warn-bar' : ($m->phase === 'verify' ? 'bg-verify-bar' : 'bg-info-bar'),
                                    })
                                    @if ($m->isActive() && $run->stages)
                                        @include('livewire.partials.run-progress', ['module' => $m, 'track' => $bar])
                                    @else
                                        <div class="flex items-center gap-2">
                                            <div class="cmp-bar"><span class="{{ $bar }}" style="width: {{ $percent }}%"></span></div>
                                            <span>{{ $percent }}%</span>
                                        </div>
                                        @if ($m->progress_total && $m->phase === 'done')
                                            <span class="text-fg-muted">{{ $fmt::bytes($m->progress_total) }}</span>
                                        @elseif ($m->progress_total && $m->progress_bytes !== null)
                                            <span class="text-fg-muted whitespace-nowrap">{{ $fmt::bytes($m->progress_bytes) }} of {{ $fmt::bytes($m->progress_total) }}</span>
                                        @endif
                                    @endif
                                    @if ($speed && $m->isStreaming() && !$silent)
                                        <span class="text-fg-muted whitespace-nowrap">{{ $fmt::speed($speed) }}@if (!$run->stages && $left !== null) · {{ $fmt::duration($left) }} left in step @endif</span>
                                    @endif
                                </div>
                            @elseif ($m->isStreaming() && $m->progress_bytes)
                                <span class="text-fg-muted">{{ $fmt::bytes($m->progress_bytes) }} @if ($speed) · {{ $fmt::speed($speed) }} @endif</span>
                            @endif
                        </td>
                        <td class="tabular-nums">
                            @if ($m->provisioning_started_at)
                                @if ($m->phase === 'done' && $m->provisioning_complete_at)
                                    took {{ $fmt::duration($m->provisioning_complete_at->getTimestamp() - $m->provisioning_started_at->getTimestamp()) }} <span class="text-fg-faint">at {{ $fmt::clock($m->provisioning_complete_at) }}</span>
                                @elseif ($m->phase === 'failed' && $m->phase_started_at)
                                    failed after {{ $fmt::duration($m->phase_started_at->getTimestamp() - $m->provisioning_started_at->getTimestamp()) }} <span class="text-fg-faint">at {{ $fmt::clock($m->phase_started_at) }}</span>
                                @else
                                    {{ $fmt::duration(now()->getTimestamp() - $m->provisioning_started_at->getTimestamp()) }} <span class="text-fg-faint">since {{ $fmt::clock($m->provisioning_started_at) }}</span>
                                @endif
                            @endif
                        </td>
                        <td class="text-right">
                            <div class="flex flex-wrap items-center justify-end gap-1">
                                @include('livewire.partials.sensor-label-action', ['module' => $m])
                                @if ($canRestart($m) && ($m->phase === 'failed' || $silent))
                                    <button type="button" wire:click="restart({{ $m->id }})" wire:confirm="{{ \App\Services\Switch\PoeRestart::confirm($m, $m->provisioning_board, $activeProject) }}" wire:loading.attr="disabled" wire:target="restart({{ $m->id }})" class="cmp-btn cmp-btn-secondary cmp-btn-small">
                                        <span wire:loading.remove wire:target="restart({{ $m->id }})">Restart</span>
                                        <span wire:loading wire:target="restart({{ $m->id }})">Restarting…</span>
                                    </button>
                                @endif
                                @if ($m->canIdentify())
                                    @if ($m->isIdentifying())
                                        <span class="text-xs font-semibold text-info">blinking</span>
                                        <button type="button" wire:click="stopIdentify({{ $m->id }})" class="cmp-btn cmp-btn-secondary cmp-btn-small">Stop</button>
                                    @else
                                        <button type="button" wire:click="identify({{ $m->id }})" class="cmp-btn cmp-btn-secondary cmp-btn-small">Identify</button>
                                    @endif
                                @endif
                            </div>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </div>
</div>
