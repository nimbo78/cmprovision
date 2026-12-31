@php
    $latest = $boards->first();
@endphp
<div class="contents" @if ($diag || $active) wire:poll.5s @else wire:poll.30s @endif>
    <section @class(['cmp-tile cmp-usb-prep col-span-full min-w-0', 'cmp-usb-expanded' => $batch || $choosing, 'min-[1440px]:col-span-1' => !$batch && !$choosing]) aria-labelledby="usb-prep-title">
        <div class="flex items-center justify-between gap-2">
            <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                <h2 id="usb-prep-title" class="font-bold">USB prep</h2>
                @if ($diag || ($diagnosing && !$active))
                    <span class="cmp-chip cmp-chip-run">USB Diag</span>
                @elseif ($batch || (!$active && $choosing))
                    <span class="cmp-chip cmp-chip-stale">USB → ETH</span>
                @elseif ($active)
                    <span class="cmp-chip cmp-chip-run"><span class="dot"></span>Bootloader only</span>
                @endif
                @if ($active)
                    <span class="text-sm text-fg-muted">{{ $batch ? 'Accepting USB boards' : $minutes.' min left' }}</span>
                @endif
            </div>
            @if ($diag)
                <button type="button" class="cmp-btn cmp-btn-secondary cmp-btn-small" wire:click="stopDiagnostics(@js($diag['id']))" wire:loading.attr="disabled" aria-describedby="usb-diag-stop-note">Stop USB Diag</button>
            @elseif ($active)
                <button type="button" wire:key="usb-prep-stop-{{ $batch['id'] ?? 'bootloader' }}" wire:click="stop(@js($batch['id'] ?? null))" wire:loading.attr="disabled" class="cmp-btn cmp-btn-secondary" aria-label="Stop USB prep" aria-describedby="usb-prep-stop-note">Stop</button>
            @elseif ($choosing || $diagnosing)
                <button type="button" wire:click="cancelProject" wire:loading.attr="disabled" class="cmp-btn cmp-btn-secondary">Cancel</button>
            @else
                <a href="{{ route('settings', ['tab' => 'usb-prep']) }}#usb-prep" class="text-sm text-link hover:underline">Bootloader settings</a>
            @endif
        </div>
        <div class="mt-1 text-sm" aria-live="polite">
            @if ($error)
                <p class="text-neg" role="alert">{{ $error }}</p>
            @elseif (session('usbInterrupted'))
                <p class="text-fg-muted">{{ session('usbInterrupted') }}</p>
            @endif
            @if ($active)
                <p id="usb-prep-stop-note" class="text-fg-muted">Stop ends this mode only. Active writes continue. Normal USB boot may erase new boards if it was already enabled.</p>
            @endif
            @foreach ($pending as $device)
                @php
                    [$badge, $message] = match ($device['stage']) {
                        'boot' => ['Boot ROM', 'USB boot detected. Preparing to start Utility OS.'],
                        'starting' => ['USB boot', 'Waiting for Utility OS to reconnect.'],
                        'utility' => ['Utility OS detected', 'Waiting for the first request. USB fallback starts after 60 s without Ethernet.'],
                        'fallback' => ['Waiting for USB fallback', 'The station replies automatically. No operator confirmation required.'],
                        'stalled' => ['USB transmission stalled', 'The station cannot send replies. Check the USB data cable and power supply.'],
                        'repeat' => ['Already done', 'To write this board again, select Flash again in its row below.'],
                        'retry' => ['Awaiting retry', 'Check the previous error and select Flash again in the row below.'],
                        'timeout' => ['No provisioning request', 'Utility OS connected over USB more than 2 min ago. Check Ethernet, USB and power.'],
                        'diagnosing' => ['USB Diag', 'Utility OS detected. Waiting for a read-only report.'],
                    };
                    $warning = in_array($device['stage'], ['stalled', 'timeout'], true);
                @endphp
                <div class="my-3 border-t border-line pt-2" wire:key="usb-discovery-{{ $device['port'] }}">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="font-mono text-fg-muted">USB {{ $device['port'] }}</span>
                        @if ($device['mac'])<span class="font-mono">{{ $device['mac'] }}</span>@endif
                        <span class="cmp-chip {{ $warning ? 'cmp-chip-stale' : 'cmp-chip-run' }}"><span class="dot"></span>{{ $badge }}</span>
                    </div>
                    <p class="mt-1 text-fg-muted">{{ $message }}</p>
                </div>
            @endforeach
            @if ($diag)
                @if ($diagStatus === 'ready')
                    @if (!$pending)
                        <p class="font-bold">Ready for USB · Read-only</p>
                        <p>Connect a CM4 with BOOT and OTG set for USB device mode. For an Ethernet link check, use a switch port with PoE off.</p>
                    @endif
                    @if ($diag['full'])
                        <p class="text-fg-muted">Full SHA-256 check · Two reads of eMMC and EEPROM. Keep USB connected until the report arrives.</p>
                    @endif
                @elseif ($diagStatus === 'preparing')
                    <p>Preparing USB Diag. Wait for Ready before connecting a module.</p>
                @else
                    <p class="text-neg">USB Diag unavailable. Keep modules disconnected. Check the Utility OS and USB services.</p>
                @endif
                @if ($diagReport)
                    <p class="mt-2 flex flex-wrap items-center gap-2">
                        Latest report
                        <a class="text-link hover:underline" href="{{ route('diagnostics', $diagReport->id) }}">{{ ($diagReport->report['facts']['mac'] ?? '') ?: 'View sensor check' }}</a>
                        @if ($status = $diagReport->sensorStatus())<x-diagnostic-badge :status="$status" />@endif
                    </p>
                    @if ($comparison === 'matched')
                        <p class="text-pos">eMMC and EEPROM SHA-256 matched</p>
                    @elseif ($comparison === 'mismatch')
                        <p class="text-neg">Storage SHA-256 mismatch</p>
                    @elseif ($diag['full'])
                        <p class="text-warn">Incomplete storage comparison</p>
                    @endif
                @endif
                <p id="usb-diag-stop-note" class="mt-2 text-fg-muted">Disconnect the module before Stop. This restores the previous USB boot service.</p>
            @elseif (!$active && $diagnosing)
                <p><strong>Read-only CM4 check.</strong> Test RAM and eMMC read speed. Inspect PCIe, Wi-Fi, Ethernet and power without installing a project or updating EEPROM.</p>
                <label class="mt-2 flex items-center gap-2">
                    <x-checkbox wire:model="compareStorage" />
                    <span>Compare eMMC and EEPROM with SHA-256 before and after the check (two full reads)</span>
                </label>
                <p class="mt-2 text-fg-muted">Disconnect all modules. Connect a CM4 only when USB Diag is ready.</p>
                <button type="button" wire:click="startDiagnostics" wire:loading.attr="disabled" class="cmp-btn cmp-btn-secondary mt-2">Start USB Diag</button>
            @elseif (!$active && $choosing)
                <p class="mb-2 text-fg-muted">Boot over USB and write over Ethernet. If there is no link after 60 seconds, compatible Utility OS builds can write over USB. Keep USB connected until Done.</p>
                @if (!$review)
                    <label for="usb-prep-project" class="block font-bold">Project</label>
                    <select id="usb-prep-project" class="cmp-field w-full min-h-[44px]" wire:model="projectId">
                        <option value="">Select a project</option>
                        @foreach ($projects as $project)<option value="{{ $project->id }}">{{ $project->name }}</option>@endforeach
                    </select>
                    <button type="button" class="cmp-btn cmp-btn-secondary mt-2" wire:click="reviewProject" wire:loading.attr="disabled">Review write</button>
                @else
                    <p class="font-bold break-words">{{ $review['project'] }}</p>
                    <dl class="mt-2 grid gap-2 lg:grid-cols-2">
                        <div class="min-w-0">
                            <dt class="font-bold">Image</dt>
                            <dd class="break-all">{{ $review['image'] }}</dd>
                            <dt class="text-fg-muted">Image SHA-256 (uncompressed)</dt>
                            <dd class="font-mono text-xs break-all">{{ $review['image_sha'] }}</dd>
                        </div>
                        <div class="min-w-0">
                            <dt class="font-bold">EEPROM firmware</dt>
                            <dd class="break-all">{{ $review['firmware'] }}</dd>
                            <dt class="text-fg-muted">EEPROM SHA-256</dt>
                            <dd class="font-mono text-xs break-all">{{ $review['eeprom_sha'] }}</dd>
                        </div>
                    </dl>
                    <p id="usb-prep-erase" class="mt-3 font-semibold">This will erase eMMC on each new USB-connected CM4 and write the reviewed image until you select Stop. Interrupted boards retry automatically on a new USB boot.</p>
                    <div class="cmp-usb-actions mt-2">
                        <button type="button" class="cmp-btn cmp-btn-secondary" wire:click="editProject" wire:loading.attr="disabled">Change project</button>
                        <button type="button" class="cmp-btn cmp-btn-danger" wire:click="startProject" aria-describedby="usb-prep-erase" wire:loading.attr="disabled">Start batch and erase eMMC</button>
                    </div>
                @endif
            @elseif (!$active)
                <div class="cmp-usb-options">
                    <p class="min-w-0 break-words text-fg-muted">
                        @if ($activeProject)
                            Active project · <strong class="text-fg">{{ $activeProject->name }}</strong>
                        @else
                            No active project for USB
                        @endif
                    </p>
                    <div class="cmp-usb-actions">
                        <button type="button" class="cmp-btn cmp-btn-secondary cmp-btn-small" wire:click="chooseProject" wire:loading.attr="disabled"
                            title="{{ $activeProject ? 'Flash active project' : 'Choose project' }}"
                            aria-label="USB → ETH · {{ $activeProject ? 'Flash active project' : 'Choose project' }}">USB → ETH</button>
                        <button type="button" wire:key="usb-prep-toggle" wire:click="start" wire:loading.attr="disabled" class="cmp-btn cmp-btn-secondary cmp-btn-small" aria-label="Bootloader only"
                            @disabled($problem !== null) @if ($problem) aria-describedby="usb-prep-note" @endif>Bootloader only</button>
                        <button type="button" wire:click="chooseDiagnostics" wire:loading.attr="disabled" class="cmp-btn cmp-btn-secondary cmp-btn-small" title="Read-only CM4 diagnostics">USB Diag</button>
                    </div>
                </div>
                @if ($problem)
                    <p id="usb-prep-note" class="text-warn" role="status">{{ $problem }}</p>
                @endif
            @elseif ($batch)
                <p class="font-bold break-words">{{ $batch['project'] }}</p>
                <p class="break-all">Image · {{ $batch['image'] }}</p>
                <p class="text-fg-muted">Keep the cables connected until Done. USB fallback requires a compatible Utility OS.</p>
                @if ($batchBoards->isEmpty())
                    @if (!$pending)<p class="mt-2">Waiting for the first USB board</p>@endif
                @else
                    <div class="mt-2">
                        <table class="cmp-table cmp-usb-boards" aria-label="USB batch boards">
                            <thead><tr><th scope="col">Board</th><th scope="col">Status</th><th scope="col"><span class="sr-only">Action</span></th></tr></thead>
                            <tbody>
                                @foreach ($batchBoards as $board)
                                    @php
                                        $silent = $silentWrites->get($board->serial);
                                        [$chip, $status] = match ($board->state) {
                                            'issued' => ['cmp-chip-idle', 'Waiting to start'],
                                            'running' => $silent ? ['cmp-chip-stale', 'No report']
                                                : ($verifying->has($board->serial) ? ['cmp-chip-verify', 'Verifying'] : ['cmp-chip-run', 'Writing']),
                                            'done' => ['cmp-chip-ok', 'Done'],
                                            'failed' => ['cmp-chip-fail', 'Failed'],
                                            'interrupted' => ['cmp-chip-stale', 'Interrupted'],
                                            'blocked' => ['cmp-chip-fail', 'Retry blocked'],
                                            'retry' => ['cmp-chip-stale', 'Retry requested'],
                                        };
                                    @endphp
                                    <tr wire:key="usb-prep-{{ $batch['id'] }}-{{ $board->serial }}-{{ $board->attempt }}">
                                        <td id="usb-board-{{ $board->serial }}">
                                            <a href="{{ route('cm', $board->mac ?: $board->serial) }}" class="text-link hover:underline">
                                                @if ($board->hostname)<span class="block">{{ $board->hostname }}</span>@endif
                                                <span @class(['font-mono', 'text-xs text-fg-muted' => $board->hostname])>{{ $board->mac ?: $board->serial }}</span>
                                            </a>
                                        </td>
                                        <td>
                                            <span class="cmp-chip {{ $chip }}"><span class="dot"></span>{{ $status }}</span>
                                            @if ($board->origin === \App\Support\ModuleTransport::USB_HOST)
                                                <div class="mt-1 text-xs text-fg-muted">USB fallback · No Ethernet link at start</div>
                                            @endif
                                            @if ($silent || $board->state === 'interrupted')
                                                <div class="mt-1 text-xs text-fg-muted">Removed boards retry automatically on a new USB boot.</div>
                                            @elseif ($board->error)
                                                @php($failure = $batchFailures[$board->serial] ?? null)
                                                <p class="text-neg break-words" title="{{ $failure['detail'] ?? $board->error }}">{{ $failure['label'] ?? $board->error }}</p>
                                            @endif
                                        </td>
                                        <td class="text-right">
                                            @if ($silent)
                                                @include('livewire.partials.usb-interrupted-action')
                                            @elseif ($board->missingStorage())
                                                <span class="text-xs text-fg-muted">Power cycle to retry</span>
                                            @elseif ($board->canRetry())
                                                <button type="button" wire:click="flashAgain(@js($batch['id']), @js($board->serial), {{ $board->attempt }})" wire:loading.attr="disabled" aria-describedby="usb-board-{{ $board->serial }}" class="cmp-btn cmp-btn-secondary">Flash again</button>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            @elseif (!$latest && !$pending && $silentWrites->isEmpty())
                <p>Connect a board over USB</p>
                <p class="text-fg-muted">Waiting for a board · <a href="{{ route('settings', ['tab' => 'usb-prep']) }}#usb-prep" class="text-link hover:underline">Settings</a></p>
            @elseif ($latest)
                @if ($pending)<p class="mt-2 text-fg-muted">Last bootloader request</p>@endif
                <p>
                    @if ($latest->phase === 'done')
                        <span class="cmp-chip cmp-chip-ok"><span class="dot"></span>ready</span>
                    @elseif ($latest->phase === 'failed')
                        <span class="cmp-chip cmp-chip-fail"><span class="dot"></span>failed</span>
                    @elseif ($latest->silentFor())
                        <span class="cmp-chip cmp-chip-stale"><span class="dot"></span>no report</span>
                    @else
                        <span class="cmp-chip cmp-chip-run"><span class="dot"></span>flashing</span>
                    @endif
                    <a href="{{ route('cm', $latest->mac) }}" class="mono text-link hover:underline">{{ $latest->mac }}</a>
                    @if ($boards->count() > 1)<span class="text-fg-muted whitespace-nowrap">+{{ $boards->count() - 1 }} more</span>@endif
                </p>
                @if ($latest->usb_fallback)
                    <p class="text-fg-muted">USB fallback · No Ethernet link at start</p>
                @endif
                @if ($latest->phase === 'done')
                    <p class="text-fg-muted">Unplug USB and power, plug it into the PoE switch</p>
                @elseif ($latest->phase === 'failed')
                    @php($failure = \App\Support\ShortCause::webFailure($latest))
                    <p class="text-neg line-clamp-2" title="{{ $failure['detail'] }}">{{ $failure['label'] }}</p>
                @elseif ($latest->silentFor())
                    <p class="text-fg-muted">No report for {{ intdiv($latest->silentFor(), 60) }} min: check the board and its cables</p>
                @else
                    <p class="text-fg-muted">Wait for ready, or both LEDs fading in turn</p>
                @endif
            @endif
            @foreach ($silentWrites->where('batch_id', '!=', $batch['id'] ?? null) as $silent)
                <div class="cmp-usb-options mt-2" wire:key="usb-previous-{{ $silent->batch_id }}-{{ $silent->serial }}-{{ $silent->attempt }}">
                    <div class="min-w-0">
                        <div class="text-warn">Previous USB → ETH batch · No report</div>
                        <a class="text-link hover:underline break-all" href="{{ route('cm', $silent->mac) }}">{{ $silent->mac }}</a>
                    </div>
                    @include('livewire.partials.usb-interrupted-action')
                </div>
            @endforeach
        </div>
    </section>
</div>
