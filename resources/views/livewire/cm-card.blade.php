@php($fmt = \App\Http\Livewire\ProvisioningStatus::class)
<div @if ($cm->isActive()) wire:poll.5s @else wire:poll.15s @endif class="cmp-page">
    <div class="contents">
        <livewire:poe-outages />

        <div class="flex flex-wrap justify-end gap-2 mb-4">
            @if ($hasSetupCode)<a href="{{ route('cm.setup-code', $cm->mac) }}" class="cmp-btn cmp-btn-primary cmp-btn-small">Open setup code</a>@endif
            <a href="{{ route('cm.report', ['mac'=>$cm->mac, 'format'=>'html']) }}" class="cmp-btn cmp-btn-secondary cmp-btn-small">Download device report</a>
            <a href="{{ route('cm.report', ['mac'=>$cm->mac, 'format'=>'json']) }}" class="cmp-btn cmp-btn-secondary cmp-btn-small">JSON</a>
        </div>

        @if ($restartMessage)
            <div class="rounded px-4 py-2 mb-4 text-sm font-semibold {{ $restartError ? 'bg-neg-bg text-neg' : 'bg-pos-bg text-pos' }}" role="status">{{ $restartMessage }}</div>
        @endif

        @if ($advice)
            @if ($cm->phase === 'failed')
            <div class="bg-neg-bg border-t-4 border-neg-bar rounded-b text-neg px-4 py-3 shadow-md mb-6" role="alert">
                <p class="font-bold">Failed during {{ $advice['step'] ?? 'the start' }}</p>
                <p class="text-sm">{{ \App\Support\ModuleDiagnostics::failureDetail($cm) }}</p>
                <p class="text-sm mt-2">{{ $advice['advice'] }}</p>
            </div>
            @else
            <div class="bg-warn-bg border-t-4 border-warn-bar rounded-b text-warn px-4 py-3 shadow-md mb-6" role="alert">
                <p class="font-bold">No report during {{ $advice['step'] }}</p>
                <p class="text-sm mt-2">{{ $advice['advice'] }}</p>
            </div>
            @endif
        @endif

        <div class="cmp-card px-4 py-3">
            <div class="cmp-card-scroll">
                <table class="cmp-table text-sm">
                    <tr>
                        <td class="text-fg-muted">Status</td>
                        <td>
                            {{-- modules provisioned before 1.6.6 have no phase, only their start and completion --}}
                            @if ($cm->phase === 'done' || ($cm->phase === null && $cm->provisioning_complete_at))
                                <span class="font-semibold text-pos">Done</span>
                            @elseif ($cm->phase === 'failed')
                                <span class="font-semibold text-neg">Failed</span>
                            @elseif ($cm->isActive())
                                <span @class(['font-semibold', 'text-verify' => $cm->phase === 'verify' && !$cm->silentFor()])>{{ $cm->phaseLabel() }}</span>
                                @include('livewire.partials.run-progress', ['module' => $cm, 'run' => $cm->runProgress()])
                                @if ($cm->slowWrite())
                                    · {{ $fmt::speed($cm->bytesPerSecond()) }}
                                    @include('livewire.partials.slow-write')
                                @endif
                            @elseif ($cm->provisioning_started_at)
                                Not completed
                            @else
                                Not provisioned
                            @endif
                        </td>
                    </tr>
                    @if (in_array($cm->phase, ['done', 'failed'], true))
                    <tr>
                        <td class="text-fg-muted">On the bench</td>
                        <td>
                            @if ($cm->canIdentify())
                                yes
                                @if ($cm->isIdentifying())
                                    <button wire:click="stopIdentify" class="ml-2 cmp-btn cmp-btn-secondary cmp-btn-small">Stop</button>
                                    <span class="ml-2 font-semibold">Blinking until {{ $cm->identify_until->local()->format('H:i:s') }}</span>
                                @else
                                    <button wire:click="identify" class="ml-2 cmp-btn cmp-btn-secondary cmp-btn-small">Identify</button>
                                    <span class="ml-2 text-xs text-fg-muted">ACT and PWR alternate fast for {{ \App\Models\Cm::IDENTIFY_SECONDS }} s, or until Stop</span>
                                @endif
                                @if ($cm->os_checked_at)
                                    <div class="text-fg-muted">in its new system{{ $cm->hostname ? ' '.$cm->hostname : '' }}</div>
                                @endif
                            @elseif ($cm->os_checked_at)
                                <span class="text-fg-muted">in its new system{{ $cm->hostname ? ' '.$cm->hostname : '' }}, reported at {{ $cm->os_checked_at->local()->format('d.m.Y H:i:s') }}; no recent Identify heartbeat (disconnected, rebooted, or provisioned before 2.6.4)</span>
                            @else
                                <span class="text-fg-muted">not known: the module does not ask the server (switched off, started its own OS, or provisioned by a version before 1.6.9)</span>
                            @endif
                        </td>
                    </tr>
                    @endif
                    @if ($resumeFrom !== null && ($cm->phase === 'failed' || $cm->silentFor() !== null))
                    <tr>
                        <td class="text-fg-muted">Resume</td>
                        <td>
                            the next start continues from {{ \App\Support\ImagePieces::gb($resumeFrom) }} of {{ \App\Support\ImagePieces::gb((int) $cm->progress_total) }}
                            <button wire:click="startOver" wire:confirm="Write the image from the beginning at the next start?" class="ml-2 cmp-btn cmp-btn-secondary cmp-btn-small">Start over</button>
                        </td>
                    </tr>
                    @endif
                    @if ($power)
                    <tr>
                        <td class="text-fg-muted">Power (PoE)</td>
                        <td>
                            @if ($power['port']){{ $power['port'] }} · {{ \App\Support\StandMap::poeText($power['poe']) }}@endif
                            @if ($power['blocker'] === null)
                                <button wire:click="restart" wire:confirm="{{ $power['confirm'] }}" wire:loading.attr="disabled" class="ml-2 cmp-btn cmp-btn-secondary cmp-btn-small">
                                    <span wire:loading.remove wire:target="restart">Restart</span>
                                    <span wire:loading wire:target="restart">Restarting…</span>
                                </button>
                            @else
                                <span class="ml-2 text-fg-muted">no restart: {{ $power['blocker'] }}</span>
                            @endif
                        </td>
                    </tr>
                    @elseif ($powerPending)
                    {{-- the switch may be slow or silent: asked once the card shows --}}
                    <tr wire:init="loadPower">
                        <td class="text-fg-muted">Power (PoE)</td>
                        <td class="text-fg-muted">asking the switch…</td>
                    </tr>
                    @endif
                    <tr><td class="text-fg-muted">Re-provision</td><td><livewire:reprovision-dialog :serial="$cm->serial" :key="'reprovision-'.$cm->serial" /></td></tr>
                    <tr><td class="text-fg-muted">MAC</td><td class="font-mono">{{ $cm->mac }}</td></tr>
                    <tr><td class="text-fg-muted">Serial</td><td class="font-mono text-fg-muted">{{ $cm->serial }}</td></tr>
                    @foreach (['model' => 'Model', 'revision' => 'PCB revision', 'ram' => 'RAM', 'emmc' => 'eMMC', 'wifi' => 'Built-in Wi-Fi', 'sku' => 'Inferred SKU'] as $key => $label)
                    <tr><td class="text-fg-muted">{{ $label }}</td><td><div class="flex flex-wrap items-center gap-x-1.5">{{ $hardware[$key] }}
                        @if ($key === 'emmc')
                            @include('livewire.partials.emmc-health', ['hw' => $hardware])
                        @endif
                    </div></td></tr>
                    @endforeach
                    @if (array_key_exists('reserve', $hardware))
                        <tr><td class="text-fg-muted">NAND flash</td>
                            <td>{{ $hardware['emmc_chip'] ?? 'Unknown chip' }} · {{ $hardware['flash'] ?? 'Type unknown' }}</td></tr>
                    @endif
                    <tr><td class="text-fg-muted">Board</td><td>{{ $cm->board_pending_since ? 'looking up the switch port…' : $cm->provisioning_board }}</td></tr>
                    <tr><td class="text-fg-muted">Project</td><td>{{ $cm->project ? $cm->project->name : '' }}</td></tr>
                    <tr><td class="text-fg-muted">Image</td><td>{{ $cm->image_filename }} <span class="text-xs text-fg-muted font-mono break-all">{{ $cm->image_sha256 }}</span></td></tr>
                    <tr>
                        <td class="text-fg-muted">Started</td>
                        <td>{{ $cm->provisioning_started_at ? $cm->provisioning_started_at->local()->format('d.m.Y H:i:s') : '' }}</td>
                    </tr>
                    <tr>
                        <td class="text-fg-muted">Completed</td>
                        <td>
                            @if ($cm->provisioning_complete_at)
                                {{ $cm->provisioning_complete_at->local()->format('d.m.Y H:i:s') }}
                                &middot; took {{ $fmt::duration($cm->provisioning_complete_at->getTimestamp() - $cm->provisioning_started_at->getTimestamp()) }}
                            @else
                                no
                            @endif
                        </td>
                    </tr>
                    @if ($cm->os_check)
                    <tr>
                        <td class="text-fg-muted">OS check</td>
                        <td>
                            @if ($cm->os_check === 'pending')
                                after the image is written
                            @elseif ($cm->os_check === 'waiting')
                                waiting for the new system since {{ $cm->phase_started_at ? $cm->phase_started_at->local()->format('H:i:s') : '' }}
                            @elseif ($cm->os_check === 'skipped')
                                skipped: the module booted over USB
                            @else
                                {{ $cm->os_check }}
                                @if ($cm->hostname) &middot; <span class="font-mono">{{ $cm->hostname }}</span> @endif
                                @if ($cm->os_state) &middot; systemd {{ $cm->os_state }} @endif
                                @if ($cm->os_failed_units) &middot; failed units: <span class="font-mono">{{ $cm->os_failed_units }}</span> @endif
                                @if ($cm->os_checked_at) &middot; {{ $cm->os_checked_at->local()->format('H:i:s') }} @endif
                            @endif
                        </td>
                    </tr>
                    @endif
                    <tr>
                        <td class="text-fg-muted">Write target</td>
                        <td>{{ $cm->provisioning_storage ?: 'Unknown' }} &middot; {{ $cm->storage ? round($cm->storage / 1000 / 1000 / 1000, 1).' GB detected' : 'capacity not reported' }}</td>
                    </tr>
                    <tr><td class="text-fg-muted">Temperature</td><td>{{ $cm->temp1 }} at the start @if ($cm->temp2) &middot; {{ $cm->temp2 }} at the end @endif</td></tr>
                    <tr><td class="text-fg-muted">Utility OS</td><td>{{ $cm->utilityOsLabel() }}</td></tr>
                    <tr><td class="text-fg-muted">eMMC CID, CSD</td><td class="text-xs font-mono">{{ $cm->cid }} {{ $cm->csd }}</td></tr>
                    <tr><td class="text-fg-muted">First seen</td><td>{{ $cm->created_at ? $cm->created_at->local()->format('d.m.Y H:i:s') : '' }}</td></tr>
                </table>
            </div>
        </div>

        @include('livewire.module-diagnostics')

        <div class="cmp-card px-4 py-3">
            <div class="font-bold">Last run</div>
            <div class="text-sm text-fg-muted mb-2">Times in {{ $zone }}</div>
            @if ($cm->timeline === null)
                <div class="text-fg-muted">This module was provisioned before steps were recorded.</div>
            @elseif (empty($steps))
                <div class="text-fg-muted">No steps recorded yet.</div>
            @else
            <div class="cmp-card-scroll">
                <table class="cmp-table text-sm">
                    <thead>
                        <tr>
                            <th>Step</th>
                            <th>Started</th>
                            <th>Took</th>
                            <th>Speed</th>
                        </tr>
                    </thead>
                    <tbody>
                    @foreach ($steps as $s)
                        <tr @if ($s['phase'] === 'failed') class="bg-neg-bg" @endif>
                            <td >{{ $s['label'] }}@if ($s['detail'] !== null && $s['phase'] !== 'failed'): {{ $s['detail'] }}@endif</td>
                            <td class="font-mono">{{ $s['at']->local()->format('H:i:s') }}</td>
                            <td >{{ $s['seconds'] !== null ? $fmt::duration($s['seconds']) : '' }}</td>
                            <td >{{ $s['speed'] ? $fmt::speed($s['speed']) : '' }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            @endif
        </div>

        <div class="cmp-card px-4 py-3">
            <div class="font-bold mb-2">Bootloader (EEPROM)</div>
            <div class="cmp-card-scroll">
                <table class="cmp-table mb-2">
                    <tr><td class="text-fg-muted">Before</td><td class="font-mono">{{ $cm->eepromVersionBefore() ?? 'not reported' }}</td></tr>
                    <tr><td class="text-fg-muted">After</td><td class="font-mono">{{ $cm->eepromVersionAfter() ?? 'unknown' }}</td></tr>
                    <tr>
                        <td class="text-fg-muted">Result</td>
                        <td>
                            @if ($cm->eeprom_result === 'written')
                                written and verified by flashrom
                            @elseif ($cm->eeprom_result === 'identical')
                                unchanged: the EEPROM already held this image
                            @elseif ($cm->eeprom_result === 'failed')
                                <span class="text-neg">flashing failed</span>
                            @elseif ($cm->timeline === null)
                                not recorded for this run
                            @elseif ($cm->eeprom_config_after === null)
                                not flashed: the project has no EEPROM firmware
                            @else
                                not flashed yet
                            @endif
                        </td>
                    </tr>
                </table>
            </div>
            @if ($settings['before'] !== null || $settings['after'] !== null)
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                @foreach (['before' => 'Settings before', 'after' => 'Settings after'] as $side => $title)
                <div>
                    <div class="text-sm text-fg-muted">{{ $title }}</div>
                    <div class="text-xs font-mono bg-head rounded p-2">
                        @if ($settings[$side] === null)
                            <span class="text-fg-muted">{{ $side === 'before' ? 'not reported' : 'not flashed' }}</span>
                        @else
                            @forelse ($settings[$side] as $line)
                                <div class="{{ $line['changed'] ? ($side === 'before' ? 'text-neg line-through' : 'text-pos font-semibold') : '' }}" data-diff="{{ $line['changed'] ? ($side === 'before' ? 'removed' : 'added') : 'same' }}">{{ $line['text'] }}</div>
                            @empty
                                <span class="text-fg-muted">(empty: the defaults of the firmware)</span>
                            @endforelse
                        @endif
                    </div>
                </div>
                @endforeach
            </div>
            @endif
        </div>

        <div class="cmp-card px-4 py-3">
            <div class="font-bold mb-2">Logs of the last run</div>
            @foreach (array_filter(['Pre-install scripts' => $cm->pre_script_output, 'Post-install scripts' => $cm->post_script_output,
                                    'First boot (OS check)' => $cm->os_check && $cm->os_check !== 'skipped' ? $cm->os_check_output : false],
                                   function ($text) { return $text !== false; }) as $title => $text)
                <details class="mb-2" @if ($text && $cm->phase === 'failed') open @endif>
                    <summary class="cursor-pointer text-sm font-semibold">{{ $title }}@if (!$text) <span class="font-normal text-fg-muted">(none)</span>@endif</summary>
                    @if ($text)
                        <pre class="text-xs font-mono bg-head rounded p-2 overflow-x-auto" style="max-height: 24rem">{{ $text }}</pre>
                    @endif
                </details>
            @endforeach
            <div class="text-sm text-fg-muted">The output of a failed image write is in the history below.</div>
        </div>

        <div class="cmp-card px-4 py-3">
            <div class="font-bold mb-2">History</div>
            <div class="cmp-card-scroll">
                <table class="cmp-table text-sm">
                    <tbody>
                    @forelse ($history as $l)
                        <tr wire:key="log-{{ $l->id }}" @if ($l->loglevel == 'error') class="bg-neg-bg" @endif>
                            <td class="font-mono align-top whitespace-nowrap" style="width: 1%">{{ $l->created_at->local()->format('d.m.Y H:i:s') }}</td>
                            <td >{!! nl2br(e(\Illuminate\Support\Str::limit($l->msg, \App\Http\Livewire\CmCard::HISTORY_MESSAGE_LENGTH)), false) !!}</td>
                        </tr>
                    @empty
                        <tr><td class="text-fg-muted">No log entries.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
