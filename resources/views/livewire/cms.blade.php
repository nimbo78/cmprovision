<div class="cmp-page" @if ($CMs->contains(fn ($module) => $module->isRunning()) || $prints->whereIn('state', \App\Models\SensorPrint::PENDING)->isNotEmpty()) wire:poll.5s @endif>
    <div class="cmp-title">
        <h1>CMs</h1>
        <a class="cmp-btn cmp-btn-secondary cmp-btn-small" href="{{ route('production') }}">Production</a>
        <span class="text-fg-muted">{{ $CMs->count() === $total ? number_format($total) : number_format($CMs->count()).' of '.number_format($total) }} {{ $total === 1 ? 'module' : 'modules' }}</span>
        <select wire:model.live="projectId" class="cmp-field pr-8" aria-label="Project">
            <option value="0">All projects</option>
            @foreach ($projects as $project)
                <option value="{{ $project->id }}">{{ $project->name }} ({{ $project->cms_count }})</option>
            @endforeach
        </select>
        <input type="search" wire:model.live.debounce.300ms="search" class="cmp-field w-60" placeholder="MAC, host name or serial" aria-label="Search by MAC, host name or serial">
        <div class="ml-auto flex flex-wrap gap-2">
            <a href="{{ route('reprovision') }}" class="cmp-btn cmp-btn-secondary">Re-provision…</a>
            {{-- a disclosure: Tab walks the files, Escape closes it and gives the focus back to the button --}}
            <div class="relative" x-data="{ open: false }" @keydown.escape.window="if (open) { open = false; $refs.netbox.focus() }" @click.outside="open = false">
                <button type="button" x-ref="netbox" class="cmp-btn cmp-btn-secondary" @click="open = ! open" aria-controls="cms-netbox-files" :aria-expanded="open.toString()">Export for NetBox ▾</button>
                <div id="cms-netbox-files" x-show="open" x-cloak class="cmp-menu" aria-label="Files for NetBox">
                    <p class="px-2.5 py-2 text-xs text-fg-muted">{{ $netboxCount === 0 ? 'No finished module in this list.' : $netboxCount.($netboxCount === 1 ? ' finished module' : ' finished modules').' of this list. Import in this order; the site, role and device type come from Settings → NetBox.' }}</p>
                    <button type="button" wire:click="exportNetBox('devices')" @click="open = false">1. Devices (CSV)</button>
                    <button type="button" wire:click="exportNetBox('interfaces')" @click="open = false">2. Interfaces (CSV)</button>
                    @if ($netboxMacFile)
                        <button type="button" wire:click="exportNetBox('macs')" @click="open = false">3. MAC addresses (CSV)</button>
                    @endif
                </div>
            </div>
            <button type="button" wire:click="exportCSV()" class="cmp-btn cmp-btn-secondary">Export CSV</button>
        </div>
    </div>

    @include('livewire.partials.label-batch', ['offerBatch' => true])
    @php($selectedLabels = $this->labelBatch?->items ?? [])

    <div class="cmp-card overflow-x-auto">
        <table class="cmp-table in-scroll">
            <thead>
                <tr>
                    <x-sort-th column="mac" :sort="$sortKey" :dir="$sortDir">MAC</x-sort-th>
                    <x-sort-th column="hostname" :sort="$sortKey" :dir="$sortDir">Host name</x-sort-th>
                    <x-sort-th column="serial" :sort="$sortKey" :dir="$sortDir">Serial</x-sort-th>
                    <x-sort-th column="model" :sort="$sortKey" :dir="$sortDir">Model</x-sort-th>
                    <x-sort-th column="project" :sort="$sortKey" :dir="$sortDir">Project</x-sort-th>
                    <x-sort-th column="board" :sort="$sortKey" :dir="$sortDir">Board</x-sort-th>
                    <x-sort-th column="result" :sort="$sortKey" :dir="$sortDir">Result</x-sort-th>
                    <x-sort-th column="finished" :sort="$sortKey" :dir="$sortDir">Finished</x-sort-th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                @forelse ($CMs as $c)
                    <tr wire:key="cm-{{ $c->id }}">
                        @php($hasName = trim((string) $c->hostname) !== '')
                        @php($storage = \App\Support\ModuleHardware::forModule($c))
                        @php($ticket = $prints->get($c->id))
                        <td class="mono">
                            <div class="flex items-center gap-1.5">
                                @if ($printer['mode'] !== 'off' && ($kinds = \App\Support\SensorLabel::kinds($c)))
                                    @php($picked = isset($selectedLabels[$c->id]))
                                    <input type="checkbox" class="form-checkbox" wire:key="label-{{ $c->id }}-{{ (int) $picked }}"
                                           aria-label="Select {{ $kinds[0] }} label for {{ $c->displayName() }}" @checked($picked)
                                           @if ($picked)
                                               wire:change="removeLabel('{{ $this->labelBatch->revision }}', {{ $c->id }})"
                                           @else
                                               wire:change="selectLabel('{{ \App\Services\SensorLabelPrinter::endpoint($printer) }}', {{ $c->id }}, '{{ \App\Support\SensorLabel::run($c) }}')"
                                               @disabled(count($selectedLabels) >= \App\Models\SensorLabelBatch::LIMIT)
                                           @endif
                                           wire:loading.attr="disabled">
                                @endif
                                @include('livewire.partials.sensor-label-action', ['module' => $c])
                                <a href="{{ route('cm', $c->mac) }}" class="text-link hover:underline">{{ $c->mac ?: $c->serial }}</a>
                                @unless ($hasName)
                                    @include('livewire.partials.emmc-health', ['hw' => $storage])
                                @endunless
                            </div>
                            @if ($ticket && $ticket->run === \App\Support\SensorLabel::run($c))
                                <div role="status" @class(['mt-1 text-xs max-w-[24em] whitespace-normal', 'text-neg' => in_array($ticket->state, ['failed', 'unknown']), 'text-fg-muted' => !in_array($ticket->state, ['failed', 'unknown'])])>
                                    {{ \App\Services\SensorLabelPrinter::NAMES[$ticket->kind] }} · {{ $ticket->summary() }}
                                </div>
                            @endif
                        </td>
                        <td class="mono">
                            @if ($hasName)
                                <div class="flex items-center gap-1.5 min-w-[14em] max-w-[24em]">
                                    <span class="whitespace-normal [overflow-wrap:anywhere]">{{ $c->hostname }}</span>
                                    @include('livewire.partials.emmc-health', ['hw' => $storage])
                                </div>
                            @endif
                        </td>
                        <td class="mono text-fg-muted">{{ $c->serial }}</td>
                        <td class="whitespace-nowrap">{{ $c->model }}</td>
                        <td>{{ $c->project?->name }}</td>
                        <td class="text-fg-muted whitespace-nowrap">{{ $c->provisioning_board }}</td>
                        <td>
                            @if ($c->phase === 'done')<span class="cmp-chip cmp-chip-ok">done</span>
                            @elseif ($c->phase === 'failed')
                                @php($failure = \App\Support\ShortCause::webFailure($c))
                                <div class="py-1">
                                    <span class="cmp-chip cmp-chip-fail">failed</span>
                                    @if ($failure['label'])
                                        <div class="min-w-[14em] max-w-[24em] text-neg text-xs line-clamp-2 [overflow-wrap:anywhere]" title="{{ $failure['detail'] }}">{{ $failure['label'] }}</div>
                                    @endif
                                </div>
                            @elseif ($c->slowWrite())
                                @include('livewire.partials.slow-write')
                            @elseif ($c->phase === 'verify' && $c->isRunning() && !$c->silentFor())<span class="cmp-chip cmp-chip-verify">Verifying</span>
                            @elseif ($c->isRunning())<span class="cmp-chip cmp-chip-run">running</span>
                            @else <span class="text-fg-faint">—</span>
                            @endif
                            @if ($c->isRunning() && $c->progress_plan)
                                @include('livewire.partials.run-progress', ['module' => $c, 'run' => $c->runProgress()])
                            @endif
                        </td>
                        <td class="tabular-nums text-fg-muted whitespace-nowrap">{{ $c->finishedAt() ? $c->finishedAt()->local()->format('Y-m-d H:i:s') : '—' }}</td>
                        <td class="text-right whitespace-nowrap">
                            <a href="{{ route('cm', $c->mac) }}" class="text-link font-semibold mr-3">View</a>
                            <x-row-action icon="delete" :label="'Delete CM '.$c->displayName()" wire:click="delete({{ $c->id }})" wire:confirm="Delete CM {{ $c->displayName() }}?" />
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="text-fg-muted">No entries</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($printTarget)
        @include('livewire.partials.sensor-label-dialog', ['printerEnabled' => $printer['mode'] !== 'off'])
    @endif
</div>
