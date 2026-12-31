<div class="cmp-page" wire:poll.10s>
    <section class="cmp-card p-4">
        <h1 class="font-bold text-lg mb-2">USB diagnostics</h1>
        <p class="text-sm text-fg-muted">Dedicated sensor checks report directly over USB. During provisioning, the USB receiver requests a snapshot after 90 seconds without the expected network report.
            A report can arrive before a module is registered; it does not start provisioning or count as a successful run.</p>
        <p class="text-sm text-fg-muted mt-2">The target needs a utility OS with the USB diagnostic agent and a USB data connection to the provisioner.
            Check the receiver under <a href="{{ route('settings') }}" class="text-link hover:underline">Settings → Services &amp; logs</a>.
            Reports are kept for 14 days, up to 2,000 snapshots; the latest 50 are listed here.</p>
    </section>
    <section class="cmp-card p-4" aria-label="USB report list">
        <div class="cmp-card-scroll">
            <table class="cmp-table text-sm whitespace-nowrap">
                <thead><tr>
                    <x-sort-th column="mac" :sort="$sortKey" :dir="$sortDir">Ethernet MAC</x-sort-th>
                    <x-sort-th column="serial" :sort="$sortKey" :dir="$sortDir">Serial</x-sort-th>
                    <x-sort-th column="received" :sort="$sortKey" :dir="$sortDir">Received</x-sort-th>
                    <x-sort-th column="context" :sort="$sortKey" :dir="$sortDir">Context</x-sort-th>
                </tr></thead>
                <tbody>
                @forelse ($rows as $item)
                    <tr>
                        <td><button wire:click="select({{ $item->id }})" class="font-mono text-link hover:underline">{{ $item->mac ?: 'not reported' }}</button></td>
                        <td class="font-mono text-fg-muted">{{ $item->serial }}</td>
                        <td>{{ $item->received_at->local()->format('d.m.Y H:i:s') }}</td>
                        @if ($status = $item->sensorStatus())
                            <td>Sensor check <x-diagnostic-badge :status="$status" /></td>
                        @else
                            <td>{{ $item->report['context'] }}</td>
                        @endif
                    </tr>
                @empty
                    <tr><td colspan="4" class="text-fg-muted">No USB fallback reports received yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </section>
    @if ($row)
        <section class="cmp-card p-4" aria-label="USB diagnostic snapshot">
            @if (\App\Support\ModuleDiagnostics::sensorCheck($row->report))
                <p class="text-sm font-bold mb-2">Sensor check · read-only USB boot</p>
                <p class="text-sm text-fg-muted mb-2">This check is separate from provisioning. Ethernet is optional. Detecting a Wi-Fi adapter does not test its radio or network access.</p>
                @if ($comparison = \App\Support\ModuleDiagnostics::comparison($row->report))
                    <details class="text-sm mb-2">
                        <summary class="cursor-pointer">SHA-256 · {{ $comparison }} · Before and after</summary>
                        @foreach (\App\Support\ModuleDiagnostics::STORAGE_PARTS as $part => $label)
                            <p class="mt-2 font-bold">{{ $label }}</p>
                            @foreach (['before', 'after'] as $stage)
                                <p class="font-mono text-xs break-all">{{ ucfirst($stage) }} · {{ $row->report['facts'][$part.'_'.$stage] ?? 'Unavailable' }}</p>
                            @endforeach
                        @endforeach
                    </details>
                @endif
            @endif
            <h2 class="font-bold mb-2 break-all">{{ $row->mac ?: $row->serial }}@if ($row->mac) <span class="font-normal text-fg-muted text-sm">serial {{ $row->serial }}</span>@endif</h2>
            <p class="text-sm text-fg-muted mb-2">USB connection {{ $row->usb_path }} · {{ $cm ? 'A module record exists; this report may describe another boot.' : 'No provisioning record yet.' }}</p>
            @include('livewire.diagnostics-snapshot', ['report' => $row->report, 'receivedAt' => $row->received_at, 'cm' => null])
            <button wire:click="download({{ $row->id }})" class="cmp-btn cmp-btn-secondary cmp-btn-small">Download report</button>
            <a href="{{ route('diagnostics.report', ['id'=>$row->id, 'format'=>'html']) }}" class="cmp-btn cmp-btn-secondary cmp-btn-small">Device report</a>
            <a href="{{ route('diagnostics.report', ['id'=>$row->id, 'format'=>'json']) }}" class="cmp-btn cmp-btn-secondary cmp-btn-small">JSON</a>
            @if ($cm)<a href="{{ route('cm', $cm->mac) }}" class="cmp-btn cmp-btn-secondary cmp-btn-small">Module card</a>@endif
        </section>
    @endif
</div>
