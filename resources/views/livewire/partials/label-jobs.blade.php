@use('App\Services\SensorLabelPrinter')
<section x-show="labelTab === 'jobs'" x-cloak aria-label="Print jobs">
    <div class="mb-3 flex flex-wrap items-center gap-2">
        <p class="text-fg-muted mr-auto">Check the printout before retrying a job without confirmation.</p>
        <button type="button" class="cmp-btn cmp-btn-secondary" wire:click="$refresh" wire:loading.attr="disabled">Refresh</button>
    </div>
    <div class="cmp-card divide-y divide-line" @if ($recent->whereIn('state', \App\Models\SensorPrint::PENDING)->isNotEmpty()) wire:poll.visible.4s @endif>
        @forelse ($recent as $ticket)
            <div class="cmp-label-job" wire:key="sensor-print-{{ $ticket->id }}">
                <time class="text-fg-muted tabular-nums" datetime="{{ $ticket->created_at->toAtomString() }}">{{ $ticket->created_at->local()->format('M j H:i:s') }}</time>
                <div>
                    @if ($ticket->cm)
                        <a class="font-mono text-link hover:underline" title="Review module and reprint" href="{{ route('cms', ['printJob' => $ticket->id]) }}">{{ $ticket->cm->mac }}</a>
                    @endif
                    <span class="block font-semibold">{{ SensorLabelPrinter::NAMES[$ticket->kind] }}</span>
                </div>
                <div class="text-fg-muted">{{ $ticket->printer ?? 'Printer not recorded' }}
                    <span class="block text-xs">{{ $ticket->automatic ? 'Automatic' : 'Manual' }}</span>
                </div>
                <div @class(['md:text-right', 'text-neg' => $ticket->state === 'failed', 'text-pos' => $ticket->state === 'sent',
                             'text-link' => $ticket->state === 'observed', 'text-warn' => in_array($ticket->state, ['submitted', 'unknown']),
                             'text-fg-muted' => $ticket->state === 'skipped'])>
                    {{ $ticket->summary() }}
                </div>
            </div>
        @empty
            <p class="p-5 text-fg-muted">No print jobs yet. Connection checks and B1 print jobs will appear here.</p>
        @endforelse
    </div>
    @if ($recent->hasPages())
        <div class="mt-3 flex justify-end items-center gap-3">
            <button type="button" class="cmp-btn cmp-btn-secondary" wire:click="previousPage('printPage')" @disabled($recent->onFirstPage())>Newer</button>
            <span>{{ $recent->currentPage() }}</span>
            <button type="button" class="cmp-btn cmp-btn-secondary" wire:click="nextPage('printPage')" @disabled(!$recent->hasMorePages())>Older</button>
        </div>
    @endif
</section>
