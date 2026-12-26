<x-settings-card title="Storage" description="Local disk usage and recovery space" id="storage" wire:init="refreshStatus">
    <x-slot name="actions">
        <button type="button" wire:click="refreshStatus(true)" wire:loading.attr="disabled" class="cmp-btn cmp-btn-secondary">Refresh</button>
    </x-slot>
    @if ($error)<p class="cmp-flash text-neg" role="alert">{{ $error }}</p>@endif
    @if ($notice)<p class="cmp-flash" role="status">{{ $notice }}</p>@endif
    @php
        $size = fn ($bytes) => $bytes === null ? 'Unknown' : \App\Models\Image::size($bytes);
        $disk = $status['filesystem'] ?? null;
        $estimate = $status['snapshot'] ?? null;
        $copies = count($library['copies'] ?? []);
    @endphp
    @if ($disk && $disk['total'])
        @php($percent = (int) round(100 * (1 - $disk['free'] / $disk['total'])))
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <div class="text-fg-muted text-sm"><strong class="text-fg text-xl tabular-nums">{{ $size($disk['free']) }} free</strong> of {{ $size($disk['total']) }}</div>
            <span class="text-sm text-fg-muted tabular-nums">{{ $percent }}% in use</span>
        </div>
        <div class="cmp-progress mt-2" role="meter" aria-label="Station disk in use" aria-valuenow="{{ $percent }}" aria-valuemin="0" aria-valuemax="100">
            <span class="cmp-progress-bar" style="width: {{ $percent }}%"></span>
        </div>
    @elseif ($status)
        <p class="text-sm text-fg-muted">Disk capacity unknown</p>
    @endif
    <p wire:loading wire:target="refreshStatus" class="text-sm text-fg-muted" role="status">Measuring disk usage…</p>
    @if ($status)
        <div class="grid gap-5 md:grid-cols-2 my-5 text-sm">
            <section>
                <h3 class="font-bold mb-2">Image library <span class="cmp-chip cmp-chip-idle ml-1">{{ $library['count'] }}</span></h3>
                <dl class="space-y-2">
                    @foreach (['originals'=>'Original images', 'pieces'=>'Resume pieces', 'partial'=>'Partial downloads'] as $key=>$label)
                        <div class="flex justify-between gap-2"><dt>{{ $label }}</dt><dd class="tabular-nums whitespace-nowrap">{{ $size($library['bytes'][$key]) }}</dd></div>
                    @endforeach
                    @php($uploads = $status['categories']['uploads']['bytes'])
                    <div class="flex justify-between gap-2"><dt>Packages and other uploads</dt><dd class="tabular-nums whitespace-nowrap">{{ $size($uploads === null ? null : max(0, $uploads - array_sum($library['bytes']))) }}</dd></div>
                </dl>
                @if ($library['linked'])
                    <p class="text-xs mt-2 text-fg-muted">{{ $library['linked'] }} shared · counted once. Remove individually in Images. Space is released when the last rollback point expires.</p>
                @endif
            </section>
            <section>
                <h3 class="font-bold mb-2">Station and backups</h3>
                <dl class="space-y-2">
                    @foreach ($categories as $key=>$label)
                        @continue($key === 'uploads')
                        <div class="flex justify-between gap-2"><dt>{{ $label }}</dt><dd class="tabular-nums whitespace-nowrap">{{ $size($status['categories'][$key]['bytes']) }}</dd></div>
                    @endforeach
                </dl>
            </section>
        </div>
        <div class="flex flex-wrap items-center justify-between gap-3 bg-head rounded-lg p-3">
            <div>
                <p class="font-bold tabular-nums">{{ $size($library['available']) }} available for cleanup</p>
                <p class="text-sm text-fg-muted">{{ $library['unused']->count() }} unused · {{ $copies }} {{ $copies === 1 ? 'duplicate' : 'duplicates' }}</p>
            </div>
            <button type="button" wire:click="previewCleanup" wire:loading.attr="disabled" @disabled(!$library['unused']->count()) class="cmp-btn cmp-btn-secondary">Review cleanup</button>
        </div>
        <div class="flex flex-wrap items-center gap-2 mt-4 text-sm">
            <strong>Next application rollback point</strong>
            @unless (isset($estimate['error']))
                <span class="cmp-chip {{ $estimate['sufficient'] ? 'cmp-chip-ok' : 'cmp-chip-stale' }}">{{ $estimate['sufficient'] ? 'Space available' : 'Check space' }}</span>
            @endunless
        </div>
        @if ($estimate['shared'] ?? 0)
            <p class="mt-1 text-sm">{{ $size($estimate['shared']) }} of local images can be reused without copying.</p>
        @endif
        <section class="space-y-2 mt-2" aria-label="Disk space estimate">
            @include('livewire.partials.snapshot-space', ['space' => $estimate])
            <p class="text-xs text-fg-muted">Measured at {{ \Illuminate\Support\Carbon::createFromTimestamp($status['measured_at'])->local()->format('H:i:s') }}. Refresh to check again.</p>
        </section>
    @endif
    <x-slot name="help">
        Disk usage includes system files. Resume pieces let interrupted writes continue. Local rollback points can share protected image files until expiry. Full backups keep their own copies. Remote storage is excluded.
    </x-slot>
    @if ($previewOpen)
        <x-dialog-modal wire:model.live="previewOpen" maxWidth="lg">
            <x-slot name="title">Review storage cleanup</x-slot>
            <x-slot name="content">
                <p class="mb-3">Choose unused images to delete from this station. Project files, active transfers and rollback files are protected.</p>
                <div class="max-h-64 overflow-y-auto divide-y divide-pline">
                    @forelse ($preview as $item)
                        <label class="flex items-center gap-3 py-3 cursor-pointer text-fg" wire:key="cleanup-{{ $item['id'] }}">
                            <x-checkbox wire:model.live.number="selected" value="{{ $item['id'] }}" />
                            <span class="min-w-0 flex-1">
                                <span class="block break-all">{{ $item['name'] }}</span>
                                <span class="text-xs text-fg-muted">#{{ $item['id'] }} @if($item['copyOf']) · Copy of #{{ $item['copyOf'] }} @endif</span>
                            </span>
                            <span class="tabular-nums whitespace-nowrap">{{ $size($item['bytes']) }}</span>
                        </label>
                    @empty
                        <p>There are no unused images to remove.</p>
                    @endforelse
                </div>
                @if (count($preview) === 250)<p>Up to 250 items per review.</p>@endif
                <p class="mt-3 font-semibold text-fg" role="status">{{ $picked }} selected · {{ $size($pickedBytes) }}</p>
            </x-slot>
            <x-slot name="footer">
                <button type="button" wire:click="$set('previewOpen', false)" class="cmp-btn cmp-btn-secondary">Back</button>
                @if ($picked)
                    <x-confirms-password wire:then="clean"><button type="button" class="cmp-btn cmp-btn-danger" wire:loading.attr="disabled">Delete selected</button></x-confirms-password>
                @endif
            </x-slot>
        </x-dialog-modal>
    @endif
</x-settings-card>
