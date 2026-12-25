@push('modals')
    <script src="{{ asset('js/ports.js') }}?v={{ @filemtime(public_path('js/ports.js')) }}"></script>
@endpush
<div wire:poll.5s x-data="portsMap" class="ports-page">
@php($fmt = \App\Http\Livewire\ProvisioningStatus::class)
@php($words = ['ok' => 'done', 'run' => 'running', 'fail' => 'failed', 'stale' => 'silent', 'unknown' => 'unknown', 'boot' => 'booting', 'foreign' => 'unrecognized', 'recognized' => 'our sensor', 'free' => 'free'])
<div class="cmp-page">
    <livewire:poe-outages />
    @include('livewire.partials.label-batch')
    @if ($printTarget)
        @include('livewire.partials.sensor-label-dialog', ['printerEnabled' => \App\Services\SensorLabelPrinter::settings()['mode'] !== 'off'])
    @endif
    @if ($restartMessage)
        <div class="rounded px-4 py-2 text-sm font-semibold {{ $restartError ? 'bg-neg-bg text-neg' : 'bg-pos-bg text-pos' }}" role="status">{{ $restartMessage }}</div>
    @endif

@if (!$configured)
    <div class="cmp-card px-4 py-3 text-fg">
        @if ($disabled->isNotEmpty())
        All switches are disabled. Resume polling under
        <a href="{{ route('settings', ['tab' => 'switches']) }}#switches" class="text-link hover:underline">Settings → Ethernet switches</a>.
        @else
        No switch is set up. Add one under
        <a href="{{ route('settings', ['tab' => 'switches']) }}#switches" class="text-link hover:underline">Settings → Ethernet switches</a>
        to see the stand by its ports.
        @endif
    </div>
@else
    @foreach ($duplicates as $name)
        <div class="bg-warn-bg border-l-4 border-warn-bar text-warn px-4 py-3 rounded" role="status">
            Two switches are called {{ $name }}: their boards look the same. Rename one on the switch.
        </div>
    @endforeach

    @if ($hasLivePorts)
        @php($s = $map['summary'])
        <div class="ports-heading">
            <h2>Ports</h2>
            <span>{{ $s['answering'] }} of {{ $s['switches'] }} switches online</span>
        </div>
        @php($verdictColor = ['running' => 'bg-info-bg text-info', 'failed' => 'bg-neg-bg text-neg', 'done' => 'bg-pos-bg text-pos', 'empty' => 'bg-head text-fg', 'incomplete' => 'bg-warn-bg text-warn'][$s['verdict']])
        <section class="cmp-card px-4 py-3 grid gap-3 items-center ports-summary" aria-label="The stand now">
            <div class="font-bold">
                {{ $s['modules'] }} {{ $s['counts']['recognized'] ? 'local ' : '' }}{{ $s['modules'] === 1 ? 'module' : 'modules' }} {{ $s['verdict'] === 'incomplete' ? 'on reporting switches' : 'on the stand' }}
                <span class="text-fg-muted font-semibold">· {{ $s['counts']['free'] }} of {{ $s['ports'] }} ports free</span>
            </div>
            <div class="flex flex-wrap gap-2 items-center" role="group" aria-label="Show only">
                @foreach ($words as $key => $word)
                    {{-- a chip at zero stays only while the filter holds it, so the operator can let it go --}}
                    <button type="button" class="ports-chip ports-{{ $key }}" x-on:click="toggle('{{ $key }}')"
                            @if (!$s['counts'][$key]) x-show="filter.includes('{{ $key }}')" style="display: none" @endif
                            x-bind:aria-pressed="filter.includes('{{ $key }}') ? 'true' : 'false'"
                            x-bind:class="{ 'pressed': filter.includes('{{ $key }}'), 'faded': filter.length > 0 && !filter.includes('{{ $key }}') }">
                        <span class="dot"></span><span class="label">{{ $s['counts'][$key] }} {{ $key === 'recognized' && $s['counts'][$key] !== 1 ? 'our sensors' : $word }}</span>
                    </button>
                @endforeach
                <button type="button" x-show="filter.length > 0" x-cloak x-on:click="filter = []" class="text-sm font-semibold text-link px-2">Show all</button>
            </div>
            {{-- one-line php directives only: Blade would read a php block here, or even its closing word in a comment, as running from the first one-line directive above --}}
            @php($unknown = $s['counts']['unknown'] ? ', '.$s['counts']['unknown'].' without data' : '')
            @php($failures = $s['counts']['fail'] + $unmappedFailed)
            @php($verdict = ['running' => $s['busy'].' still in progress, '.$failures.' failed: keep the batch on the stand', 'failed' => 'All finished, '.$failures.' failed'.$unknown.($unmappedFailed ? '.' : ': restart or replace them'), 'done' => 'All done: the batch can be replaced', 'empty' => $s['counts']['recognized'] ? 'No local modules on the stand' : 'No modules on the stand', 'incomplete' => $s['answering'].' of '.$s['switches'].' switches reporting. Batch status is incomplete.'][$s['verdict']])
            <div class="ports-verdict text-sm font-bold rounded px-3 py-2 {{ $verdictColor }}">
                {{ $verdict }}
                @if ($unmappedFailed)
                    <span>OS check failed on {{ $unmappedFailed }} {{ $unmappedFailed === 1 ? 'module' : 'modules' }} without a known port. Check the log.</span>
                @endif
                @if ($pending)
                    <span>· Waiting for OS check on {{ $pending }} {{ $pending === 1 ? 'module' : 'modules' }} without a known port</span>
                @endif
            </div>
            @if ($writable && $failed)
                <button type="button" wire:click="restartFailed" wire:confirm="{{ \App\Services\Switch\PoeRestart::confirmFailed($failed) }}" wire:loading.attr="disabled"
                        class="cmp-btn cmp-btn-danger cmp-btn-small justify-self-start">
                    <span wire:loading.remove wire:target="restartFailed">Restart failed ({{ $failed }})</span>
                    <span wire:loading wire:target="restartFailed">Restarting…</span>
                </button>
            @endif
            @if ($cables)
                <div class="ports-routes" role="group" aria-label="Switch links">
                    <button type="button" wire:click="select(null)" aria-pressed="{{ $trace ? 'false' : 'true' }}">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true">
                            <rect x="2" y="3" width="20" height="7" rx="1.5"/><rect x="2" y="14" width="20" height="7" rx="1.5"/>
                            <path d="M6 6.5h.2M6 17.5h.2"/>
                        </svg>
                        All switches
                    </button>
                    @foreach ($cables as [$a, $b])
                        <button type="button" wire:key="route-{{ $a['key'] }}-{{ $b['key'] }}" wire:click="select('{{ $a['key'] }}')"
                                aria-label="Trace {{ $a['label'] }} to {{ $b['label'] }}" aria-pressed="{{ ($trace[0]['key'] ?? null) === $a['key'] ? 'true' : 'false' }}">
                            @foreach ([$a, $b] as $end)
                                @if (!$loop->first) @include('livewire.ports-link-icon') @endif
                                <span>{{ \App\Support\PortLinks::tag($end['switch_id']) }} · {{ \App\Support\PortLinks::socket($end) }}</span>
                            @endforeach
                        </button>
                    @endforeach
                </div>
            @endif
        </section>
    @else
        <p class="cmp-card px-4 py-3 text-sm text-fg-muted" role="status">Live port counts and batch status are unavailable.</p>
    @endif

        <div class="ports-stack" wire:key="layout-{{ $trace[0]['key'] ?? 'all' }}-{{ $trace[1]['key'] ?? '' }}">
            @foreach ($switches as $sw)
            @php($inTrace = $trace && $loop->iteration <= 2)
            @php($collapsed = $trace && !$inTrace && !$sw['offline'] && !$sw['placeholder'])
            <section wire:key="switch-{{ $sw['id'] }}" @class(['cmp-card ports-switch min-w-0', 'ports-switch-industrial' => $sw['industrial'] && !$sw['offline'] && !$inTrace,
                     'trace-top' => $inTrace && $loop->first, 'trace-bottom' => $inTrace && !$loop->first]) aria-label="{{ $sw['name'] }}">
                @if ($sw['offline'] !== null)
                    <p class="flex items-baseline gap-1 text-sm" title="{{ $sw['offline'] }}">
                        <span class="ports-led" data-state="offline" aria-hidden="true"></span>
                        <span class="min-w-0 overflow-x-auto whitespace-nowrap">{{ $sw['offlineLine'] }}</span>
                        <span class="shrink-0 font-semibold text-warn">· Offline</span>
                    </p>
                @else
                @if ($sw['noMacTable'] && !$collapsed)
                    <div class="bg-warn-bg border-l-4 border-warn-bar text-warn px-4 py-3 rounded mb-3" role="status">
                        The switch gave no MAC address table, so modules cannot be matched to its ports. Check the MAC table method under
                        <a href="{{ route('settings', ['tab' => 'switches']) }}#switches" class="underline">Settings → Ethernet switches</a>.
                    </div>
                @endif
                <header class="ports-switch-info">
                    <div class="ports-switch-title">
                        <span class="ports-tag">{{ \App\Support\PortLinks::tag($sw['id']) }}</span>
                        <span class="ports-indicator" role="img" tabindex="0" aria-label="{{ $sw['pollLabel'] }}">
                            <span class="ports-led" data-state="{{ $sw['poll'] }}" aria-hidden="true"></span>
                        </span>
                        <h3>{{ $sw['name'] }}</h3>
                        @if ($collapsed)
                            <button type="button" class="ports-reveal" wire:click="select(null)">Show all</button>
                        @elseif ($sw['mac'] || array_intersect(['Software', 'Patch', 'CPU', 'RAM', 'Temp', 'PoE'], array_keys($sw['facts'])))
                            <button type="button" class="ports-reveal" aria-label="Switch details for {{ $sw['name'] }}"
                                    aria-controls="switch-details-{{ $sw['id'] }}" x-bind:aria-expanded="!!expanded[{{ $sw['id'] }}]"
                                    x-on:click="expanded[{{ $sw['id'] }}] = !expanded[{{ $sw['id'] }}]">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                            </button>
                        @endif
                    </div>
                    @if ($sw['model'] || $sw['host'] !== $sw['name'] || $sw['serial'] || $sw['mac'])
                        <div class="ports-switch-meta">
                            @if ($sw['model'])<span>{{ $sw['model'] }}</span>@endif
                            @if ($sw['host'] !== $sw['name'])<span>{{ filter_var($sw['host'], FILTER_VALIDATE_IP) ? 'IP' : 'Host' }} {{ $sw['host'] }}</span>@endif
                            @if ($sw['serial'])<span>S/N {{ $sw['serial'] }}</span>@endif
                        </div>
                    @endif
                    <div class="ports-extra" id="switch-details-{{ $sw['id'] }}" x-cloak x-show="expanded[{{ $sw['id'] }}]">
                    @if ($sw['mac'])<span>MAC {{ $sw['mac'] }}</span>@endif
                    @foreach (['Switch software' => ['Software', 'Patch'], 'Switch telemetry' => ['CPU', 'RAM', 'Temp', 'PoE']] as $group => $labels)
                        @if (array_intersect($labels, array_keys($sw['facts'])))
                            <dl class="ports-switch-readings" aria-label="{{ $group }}">
                                @foreach ($labels as $label)
                                    @isset($sw['facts'][$label])
                                        <div><dt>{{ $label }}</dt> <dd>{{ $sw['facts'][$label] }}</dd></div>
                                    @endisset
                                @endforeach
                            </dl>
                        @endif
                    @endforeach
                    </div>
                </header>
                @unless ($collapsed)
                <div class="ports-face">
                    <div class="ports-chassis">
                        @if ($sw['power_inputs'])
                            <div class="ports-supplies" role="group" aria-label="Power inputs">
                                @foreach ($sw['power_inputs'] as $label => $value)
                                    <span class="ports-indicator" role="img" tabindex="0" aria-label="{{ $label }}: {{ $value }}">
                                        <span class="ports-led" data-state="{{ $value }}" aria-hidden="true"></span>
                                        <span aria-hidden="true">{{ $label }}</span>
                                    </span>
                                @endforeach
                            </div>
                        @endif
                        @if ($sw['placeholder'])
                            <p class="ports-empty">{{ $sw['placeholder'] }}</p>
                        @endif
                        @if (!$sw['industrial'] && !empty($sw['part']['blocks']))
                            <div @class([$sw['part']['panel'] ? 'sr-only' : 'ports-layout-label'])>{{ $sw['part']['panel'] ? 'Front panel · view from the front' : 'Automatic port order' }}</div>
                        @endif
                        @if ($sw['part']['panel'] ?? null)
                            @include('livewire.ports-panel')
                        @else
                        @foreach ($sw['part']['blocks'] ?? [] as $block)
                            <div class="ports-block {{ $block['uplinks'] ? 'uplinks' : '' }}">
                                {{-- groups of four ports: on a narrow panel a group wraps as a whole (app.css) --}}
                                @foreach (array_chunk($block['tiles'], 4) as $group)
                                    @if ($block['rows'] === 1)
                                        <div class="ports-group one-row" style="grid-template-columns: repeat({{ count($group) }}, var(--tile))">
                                            @foreach ($group as $t)@include('livewire.ports-number', ['t' => $t])@endforeach
                                            @foreach ($group as $t)@include('livewire.ports-tile', ['t' => $t])@endforeach
                                        </div>
                                    @else
                                        <div class="ports-group">
                                            @foreach (array_chunk($group, 2) as $pair)
                                                @include('livewire.ports-number', ['t' => $pair[0]])
                                                @include('livewire.ports-tile', ['t' => $pair[0]])
                                                @if (isset($pair[1]))
                                                    @include('livewire.ports-tile', ['t' => $pair[1]])
                                                    @include('livewire.ports-number', ['t' => $pair[1]])
                                                @else
                                                    <span></span><span></span>
                                                @endif
                                            @endforeach
                                        </div>
                                    @endif
                                @endforeach
                            </div>
                        @endforeach
                        @endif
                    </div>
                </div>
                @endunless
                @endif
            </section>
            @if ($inTrace && $loop->first)
                @include('livewire.ports-trace')
            @endif
            @if ($tile && ($trace ? $loop->iteration === 2 : $tile['switch_id'] === $sw['id']))
            <aside class="cmp-card px-4 py-3 text-sm ports-inspector" aria-live="polite" wire:key="inspector-{{ $tile['key'] }}">
                    <button type="button" wire:click="select(null)" class="ports-reveal float-right" aria-label="Close port details">✕</button>
                    <h3 class="ports-serial font-bold text-base">{{ $tile['label'] }}</h3>
                    <div class="text-fg-muted mb-3">{{ $tile['alias'] !== '' ? $tile['alias'] : 'no description' }}</div>
                    <dl class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 mb-3">
                        <dt class="text-fg-muted">Link</dt>
                        <dd>
                            @if ($tile['link_up'] === null) unknown
                            @elseif (!$tile['up']) down
                            @elseif ($tile['speed']) {{ $tile['speed'] >= 1000 ? ($tile['speed'] / 1000).' Gbit/s' : $tile['speed'].' Mbit/s' }}
                            @else up
                            @endif
                        </dd>
                        @if ($tile['sfp'] || $tile['combo'])
                            {{-- what the cage holds, when the switch tells it --}}
                            @php($connector = $tile['combo'] ? ['combo: RJ45 or SFP', ', SFP in', ', no SFP'] : [($tile['connector'] ?? 'SFP').' cage', ', module in', ', empty'])
                            <dt class="text-fg-muted">Connector</dt>
                            <dd>{{ $connector[0] }}{{ $tile['stack'] ? ' · STACK' : '' }}{{ $tile['transceiver'] === null ? '' : $connector[$tile['transceiver'] ? 1 : 2] }}</dd>
                        @endif
                        <dt class="text-fg-muted">PoE</dt>
                        <dd>
                            @if (!$tile['poe']) {{ $tile['sfp'] || !empty($tile['management']) ? 'none' : 'no reading' }}
                            @elseif ($tile['poe']['state'] === 'delivering') delivering{{ $tile['poe']['watts'] !== null ? ' '.number_format($tile['poe']['watts'], 1).' W' : '' }}{{ $tile['poe']['class'] !== null ? ', class '.$tile['poe']['class'] : '' }}
                            @elseif ($tile['poe']['state'] === 'searching') looking for a device
                            @elseif ($tile['poe']['state'] === 'fault') fault
                            @elseif ($tile['poe']['state'] === 'disabled') off
                            @else {{ $tile['poe']['state'] }}
                            @endif
                        </dd>
                    </dl>
                    @foreach ($tile['modules'] as $cm)
                        @php($advice = \App\Support\FailureAdvice::for($cm))
                        <dl class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 mb-3">
                            <dt class="text-fg-muted">Module</dt>
                            <dd>
                                <a href="{{ route('cm', $cm->mac) }}" class="ports-serial font-bold text-link hover:underline">{{ $cm->mac ?: $cm->serial }}</a>
                                @if (trim((string) $cm->hostname) !== '')<span class="text-fg-muted">{{ $cm->hostname }}</span>@endif
                            </dd>
                            @php($storage = \App\Support\ModuleHardware::forModule($cm))
                            @if (array_key_exists('reserve', $storage))
                                <dt class="self-center text-fg-muted">Storage</dt>
                                <dd>@include('livewire.partials.emmc-health', ['hw' => $storage])</dd>
                            @endif
                            <dt class="text-fg-muted">Step</dt>
                            <dd @class(['text-verify font-semibold' => $cm->phase === 'verify' && !$cm->silentFor()])>
                                @if ($cm->phase)
                                    {{ $cm->phaseLabel() }}
                                    @if ($cm->isActive())
                                        @include('livewire.partials.run-progress', ['module' => $cm, 'run' => $cm->runProgress()])
                                    @endif
                                @elseif ($cm->provisioning_complete_at)
                                    Finished; no details from before 1.6.6
                                @else
                                    Nothing is known about its runs
                                @endif
                            </dd>
                            @if ($cm->isStreaming() && $cm->bytesPerSecond())
                                <dt class="text-fg-muted">Speed</dt>
                                <dd>{{ $fmt::speed($cm->bytesPerSecond()) }}
                                    @if ($cm->slowWrite())
                                        @include('livewire.partials.slow-write')
                                    @endif
                                </dd>
                            @endif
                            @if ($cm->phase === 'done' && $cm->provisioning_started_at && $cm->provisioning_complete_at)
                                <dt class="text-fg-muted">Result</dt>
                                <dd>took {{ $fmt::duration($cm->provisioning_complete_at->getTimestamp() - $cm->provisioning_started_at->getTimestamp()) }}@if ($cm->eeprom_result) · EEPROM {{ $cm->eeprom_result }} @endif</dd>
                            @endif
                        </dl>
                        @if ($advice)
                            <p class="mb-2 font-semibold {{ $cm->phase === 'failed' ? 'text-neg' : 'text-warn' }}">{{ $advice['advice'] }}</p>
                        @endif
                        @if ($loop->count > 1)
                            <div class="ports-actions mb-3" role="group" aria-label="Actions for {{ $cm->mac ?: $cm->serial }}">
                                @include('livewire.ports-module-actions', ['cm' => $cm])
                            </div>
                        @endif
                    @endforeach
                    @php($singleModule = count($tile['modules']) === 1 ? head($tile['modules']) : null)
                    @php($canRestart = $writable && $restart['blocker'] === null)
                    @if ($singleModule || $reprovisionUrl || $canRestart)
                        <div class="ports-actions mb-3" role="group" aria-label="Actions for {{ $tile['label'] }}">
                            @if ($singleModule)
                                @include('livewire.ports-module-actions', ['cm' => $singleModule])
                            @endif
                            @if ($reprovisionUrl)
                                <a href="{{ $reprovisionUrl }}" class="cmp-btn cmp-btn-secondary cmp-btn-small">Re-provision…</a>
                            @endif
                            @if ($canRestart)
                                <button type="button" wire:click="restart('{{ $tile['key'] }}')" wire:confirm="{{ $restart['confirm'] }}" wire:loading.attr="disabled"
                                        aria-describedby="ports-restart-note" class="cmp-btn cmp-btn-secondary cmp-btn-small">
                                    <span wire:loading.remove wire:target="restart">Restart PoE</span>
                                    <span wire:loading wire:target="restart">Restarting…</span>
                                </button>
                            @endif
                        </div>
                    @endif
                    @if ($canRestart)
                        <p id="ports-restart-note" class="mb-3 text-xs text-fg-muted">PoE off for {{ \App\Services\Switch\PoeRestart::OFF_SECONDS }} s, then on</p>
                    @elseif ($writable)
                        <p class="mb-3 text-xs text-fg-muted">No PoE restart: {{ $restart['blocker'] }}</p>
                    @endif
                    @if ($tile['state'] === 'foreign')
                        <div class="mb-3">
                            <p class="font-semibold mb-1">{{ $tile['filter'] === 'recognized' ? 'Our sensor' : 'Unrecognized device' }}</p>
                            @if (!empty($tile['flashed_by']))
                                <p class="mb-2">Flashed by cmprovision on {{ $tile['flashed_by']['station'] }}: boot {{ $tile['flashed_by']['boot'] }} of the {{ $tile['flashed_by']['boots'] }} it marks itself for.
                                    {{ $tile['flashed_by']['verified'] === true ? 'The mark is genuine: it matches the mark key of this provisioner.'
                                       : ($tile['flashed_by']['verified'] === false ? 'The mark does not match the mark key of this provisioner: another key, or a text copied from another device.'
                                       : 'This provisioner has no mark key to check it (sensor:mark-key).') }}</p>
                            @endif
                            @if ($usbReport)
                                <p class="mb-2"><a href="{{ route('diagnostics', $usbReport->id) }}" class="text-link hover:underline">USB diagnostic report: {{ $usbReport->serial }}</a>
                                    · {{ $usbReport->received_at->local()->format('H:i:s') }}</p>
                            @else
                                <p class="mb-2"><a href="{{ route('diagnostics') }}" class="text-link hover:underline">USB diagnostic reports</a></p>
                            @endif
                            <p class="mb-2">The switch reports these MAC addresses, but none is matched to a module in cmprovision:
                                <span class="ports-serial break-all">{{ implode(', ', $tile['macs']) }}</span></p>
                            @if ($tile['changed'] !== null && $tile['changed'] > \App\Support\StandMap::BOOT_SECONDS)
                                <p class="mb-2 text-fg-muted">The initial 3-minute discovery window has passed. This does not prove a hardware fault.</p>
                            @endif
                            <p class="mb-2">A new module is added automatically when its utility OS reports to the server. No manual registration is needed.</p>
                            @if ($utilityOs)
                                <p class="font-semibold">The utility OS of this stand ({{ $utilityOs }}) runs on it, and it has not asked the server for its script. Check that it got an address (DHCP) and can reach the server; its console on tty2 shows what it waits for.</p>
                            @else
                                <p class="text-fg-muted">The device may have booted its installed OS or stopped before reaching the provisioning server. Check DHCP and boot-file delivery on the provisioner, then the target console or USB recovery if needed.</p>
                            @endif
                        </div>
                    @elseif ($tile['state'] === 'boot' && $tile['macs'])
                        <p class="mb-2">A Raspberry Pi is on this port and has not asked the server yet: <span class="ports-serial">{{ implode(', ', $tile['macs']) }}</span></p>
                        @if ($utilityOs)
                            <p class="mb-2">The utility OS of this stand ({{ $utilityOs }}) is already running on it.</p>
                        @endif
                    @elseif ($tile['state'] === 'boot')
                        <p class="mb-2">Link up, nothing has talked to the server from this port yet.</p>
                    @elseif ($tile['state'] === 'quiet')
                        <p class="mb-2">Link up for {{ \Carbon\CarbonInterval::seconds($tile['changed'])->cascade()->forHumans(['parts' => 1]) }}, and nothing has talked from this port: a quiet device, a member of a link aggregation, or the provisioner's own port after a long idle time.</p>
                    @elseif ($tile['state'] === 'free' && ($tile['poe']['state'] ?? null) === 'delivering')
                        <p class="mb-2">PoE is delivering power without an Ethernet link. The connected device cannot be identified.</p>
                    @elseif ($tile['link'])
                        <p class="mb-2">The link to {{ $tile['link'] }}: {{ $tile['mac_count'] }} MAC {{ $tile['mac_count'] === 1 ? 'address' : 'addresses' }} behind it.</p>
                    @elseif ($tile['state'] === 'uplink' && !empty($tile['server']))
                        <p class="mb-2">The provisioner (this server) is on this port.{{ $tile['mac_count'] > 1 ? ' '.$tile['mac_count'].' MAC addresses behind it.' : '' }}</p>
                    @elseif ($tile['state'] === 'uplink' && !empty($tile['station']))
                        <p class="mb-2">{{ $tile['station']['provisioner'] ? 'The provisioner of the stand' : 'Another cmprovision station' }} is on this port: {{ implode(' ', array_filter([$tile['station']['name'], $tile['station']['address'] ? '('.$tile['station']['address'].')' : ''])) }}, cmprovision {{ $tile['station']['version'] }}.</p>
                    @elseif ($tile['state'] === 'uplink')
                        <p class="mb-2">Uplink: {{ $tile['mac_count'] }} MAC {{ $tile['mac_count'] === 1 ? 'address' : 'addresses' }} behind it.</p>
                    @endif
                    @if (!empty($tile['neighbors']))
                        {{-- what the device itself says over LLDP or CDP; the texts are the device's own and escaped --}}
                        <div class="mb-3">
                            <p class="font-semibold mb-1">Says about itself</p>
                            @foreach ($tile['neighbors'] as $neighbor)
                                <dl class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 mb-2">
                                    <dt class="text-fg-muted">{{ strtoupper($neighbor['protocol']) }}</dt>
                                    <dd class="break-all">{{ $neighbor['name'] !== '' ? $neighbor['name'] : ($neighbor['chassis'] !== '' ? $neighbor['chassis'] : 'no name') }}</dd>
                                    @if ($neighbor['description'] !== '')
                                        <dt class="text-fg-muted">System</dt>
                                        <dd class="break-words">{{ $neighbor['description'] }}</dd>
                                    @endif
                                    @if ($neighbor['platform'] !== '')
                                        <dt class="text-fg-muted">Platform</dt>
                                        <dd class="break-words">{{ $neighbor['platform'] }}</dd>
                                    @endif
                                    @if ($neighbor['port'] !== '')
                                        <dt class="text-fg-muted">Its port</dt>
                                        <dd class="break-all">{{ $neighbor['port'] }}</dd>
                                    @endif
                                    @if ($neighbor['address'])
                                        <dt class="text-fg-muted">Address</dt>
                                        <dd class="ports-serial break-all">{{ $neighbor['address'] }}</dd>
                                    @endif
                                    @if ($neighbor['mac'])
                                        <dt class="text-fg-muted">MAC</dt>
                                        <dd class="ports-serial break-all">{{ $neighbor['mac'] }}</dd>
                                    @endif
                                    @if ($neighbor['capabilities'])
                                        <dt class="text-fg-muted">Is a</dt>
                                        <dd>{{ implode(', ', $neighbor['capabilities']) }}</dd>
                                    @endif
                                </dl>
                            @endforeach
                        </div>
                    @endif
                    @if ($vendors)
                        <p class="mb-3 text-fg-muted">Made by, from the MAC address:
                            @foreach ($vendors as $mac => $vendor)<span class="ports-serial break-all">{{ $mac }}</span> {{ $vendor }}{{ $loop->last ? '' : '; ' }}@endforeach
                        </p>
                    @endif
            </aside>
            @endif
            @endforeach
            @if ($hasLivePorts)
                <div class="ports-legend">
                    <span>@include('livewire.ports-link-icon') Switch link</span>
                    <span>⚡ PoE</span><span>Dashed outline · SFP / SFP+</span>
                    <span>Orange cm · this station</span><span>Grey cm · another station</span>
                    <details><summary>Port labels</summary>
                        A module shows the last four characters of its MAC and the result or progress.
                        OURS marks a verified sensor flashed with the same key. Look for a dashed corner: a combo port, RJ45 or SFP, filled when an SFP is in.
                        An arrow alone points towards a switch whose remote port is unconfirmed.
                    </details>
                </div>
            @endif
        </div>
@endif
@if ($disabled->isNotEmpty())
    <ul class="cmp-card ports-disabled" aria-label="Disabled switches">
        @foreach ($disabled as $switch)
            <li wire:key="disabled-{{ $switch->id }}">
                <span class="font-mono text-xs">{{ \App\Support\PortLinks::tag($switch->id) }}</span>
                <span class="min-w-0"><strong>{{ $switch->hostname() }}</strong>@if ($switch->hostname() !== $switch->host) · {{ $switch->host }}@endif</span>
                <a class="switch-disabled" href="{{ route('settings', ['tab' => 'switches']) }}#switches" aria-label="{{ $switch->hostname() }} disabled. Manage switches">Disabled</a>
            </li>
        @endforeach
    </ul>
@endif
</div>
<div x-ref="peerTip" class="ports-peer-tip" role="tooltip" wire:ignore hidden></div>
</div>
