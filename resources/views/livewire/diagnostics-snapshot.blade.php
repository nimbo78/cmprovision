        @php
            $diagnosticColor = static fn ($result) => match (true) {
                ($result['status'] ?? '') === 'critical' => 'cmp-text-critical',
                $result['severity'] === 'error' => 'text-neg',
                $result['severity'] === 'warning' => 'text-warn',
                default => 'text-fg',
            };
        @endphp
        @isset($diagnosis['status'])
            <div class="flex flex-wrap items-center gap-2 mb-2" aria-label="USB Diag result">
                <x-diagnostic-badge :status="$diagnosis['status']" />
                <span class="text-sm font-semibold">{{ $diagnosis['breakdown'] }}</span>
            </div>
        @endisset
        @if (!isset($diagnosis['status']) || $diagnosis['issues'])
            <p class="font-semibold {{ $diagnosticColor($diagnosis) }}">{{ $diagnosis['title'] }}</p>
        @endif
        <p class="text-sm text-fg-muted mb-2">Snapshot received {{ $receivedAt->local()->format('d.m.Y H:i:s') }} · {{ $report['context'] }} · via {{ ($report['source'] ?? 'ethernet') === 'usb' ? 'USB' : 'Ethernet' }}</p>
        <div class="grid sm:grid-cols-2 gap-2 mb-3">
            @foreach ($diagnosis['checks'] as $check)
                <div class="bg-head rounded p-2 text-sm min-w-0">
                    <div class="flex flex-wrap items-center justify-between gap-1 text-fg-muted">
                        <span>{{ $check['label'] }}</span>
                        @isset($check['status'])<x-diagnostic-badge :status="$check['status']" />@endisset
                    </div>
                    <p class="break-words {{ $diagnosticColor($check) }}">{{ $check['value'] }}</p>
                    @if (!isset($check['status']) && $check['severity'] !== 'info')<span class="text-xs font-semibold">{{ $check['severity'] === 'error' ? 'Error reported' : 'Warning reported' }}</span>@endif
                </div>
            @endforeach
        </div>
        @if (isset($report['collected_at']))<p class="text-xs text-fg-muted mb-2">Collected approximately {{ \Illuminate\Support\Carbon::parse($report['collected_at'])->local()->format('d.m.Y H:i:s') }} (from boot uptime).</p>@endif
        @forelse ($diagnosis['issues'] as $issue)
            <div class="mb-3 text-sm">
                @if (!$loop->first)<p class="font-semibold">{{ $issue['title'] }}</p>@endif
                <p>{{ $issue['advice'] }}</p>
                @if ($issue['evidence'])<p class="font-mono text-xs break-words mt-1">{{ $issue['evidence'] }}</p>@endif
            </div>
        @empty
            <p class="text-sm text-fg-muted mb-2">No warnings in the collected snapshot. Unavailable readings are not a pass. This snapshot is not a storage, RAM or network stress test.</p>
        @endforelse
        @php($facts = $report['facts'])
        <details class="mb-2">
            <summary class="cursor-pointer text-sm font-semibold">Device facts and kernel output</summary>
            <div class="cmp-card-scroll mt-2">
                <table class="cmp-table text-sm">
                    @if (($facts['sensor_profile'] ?? '') === 'extended')
                        <tr><th colspan="2" class="text-left">USB Diag measurements</th></tr>
                        @foreach (['ram_mib' => 'RAM sample (MiB)', 'read_us' => '64 MiB direct read (µs)',
                            'throttled_before' => 'Firmware flags before checks', 'wifi_sdio' => 'SDIO Wi-Fi ID'] as $key => $label)
                            <tr><td>{{ $label }}</td><td>{{ $facts[$key] ?? 'Not reported' }}</td></tr>
                        @endforeach
                        @for ($i = 1; $i <= (int) ($facts['pcie_count'] ?? 0); ++$i)
                            <tr><td>PCIe {{ $i }} · ID, class, GT/s, lanes</td><td>{{ $facts['pcie_'.$i] ?? 'Not reported' }}</td></tr>
                        @endfor
                    @endif
                    <tr><th colspan="2" class="text-left">Hardware identity</th></tr>
                    @php($hardwareFacts = \App\Support\ModuleHardware::fromFacts($facts))
                    @foreach (['model' => 'Model', 'revision' => 'PCB revision', 'ram' => 'RAM', 'emmc' => 'eMMC', 'wifi' => 'Built-in Wi-Fi', 'sku' => 'Inferred SKU'] as $key => $label)
                        <tr><td class="text-fg-muted">{{ $label }}</td><td class="break-words"><div class="flex flex-wrap items-center gap-x-1.5">{{ $hardwareFacts[$key] }}
                            @if ($key === 'emmc')
                                @include('livewire.partials.emmc-health', ['hw' => $hardwareFacts])
                            @endif
                        </div></td></tr>
                    @endforeach
                    @foreach ([
                        'Storage' => ['target' => 'Storage path', 'block' => 'Block device', 'controller' => 'MMC controller', 'host' => 'MMC host',
                            'sectors' => 'Size (512-byte sectors)', 'card_type' => 'Card type', 'card_name' => 'Card name', 'manfid' => 'Manufacturer ID',
                            'cid' => 'CID', 'fwrev' => 'Card firmware', 'life_time' => 'eMMC lifetime estimate', 'pre_eol_info' => 'eMMC pre-EOL', 'readonly' => 'Read-only'],
                        'Power & temperature' => ['throttled' => 'Firmware flags (current and since boot)', 'thermal_sensor' => 'Temperature sensor',
                            'temperature_mc' => 'Temperature (millidegrees Celsius)', 'thermal_trip_mc' => 'Lowest passive / hot / critical trip (millidegrees Celsius)'],
                        'Memory' => ['mem_total_kb' => 'Total RAM (KiB)', 'mem_available_kb' => 'Available RAM (KiB)'],
                        'Ethernet · eth0' => ['ethernet' => 'Interface', 'eth_carrier' => 'Carrier (1 = up)', 'eth_operstate' => 'Operational state',
                            'eth_speed_mbps' => 'Speed (Mbps)', 'eth_duplex' => 'Duplex', 'eth_rx_errors' => 'RX errors', 'eth_tx_errors' => 'TX errors',
                            'eth_rx_dropped' => 'RX dropped', 'eth_tx_dropped' => 'TX dropped'],
                        'Boot & system' => ['kernel' => 'Kernel', 'architecture' => 'Architecture', 'model' => 'Model',
                            'revision_code' => 'Raw revision code', 'board_revision_ext' => 'Raw extended attributes',
                            'emmc' => 'MMC inventory', 'emmc_sectors' => 'Detected MMC size (512-byte sectors)', 'utility_os' => 'Utility OS',
                            'bootloader_version' => 'Running bootloader Git version', 'uptime_seconds' => 'Uptime (seconds)',
                            'boot_id' => 'Boot ID', 'event_id' => 'Snapshot ID', 'mac' => 'Ethernet MAC', 'network_stage' => 'Last network boot stage',
                            'last_http_code' => 'Last script HTTP status', 'last_curl_exit' => 'Last script curl exit'],
                    ] as $group => $fields)
                        <tr><th colspan="2" class="text-left">{{ $group }}</th></tr>
                        @foreach ($fields as $key => $label)
                            <tr><td class="text-fg-muted">{{ $label }}</td><td class="font-mono {{ $key === 'model' ? 'break-words' : 'break-all' }}">{{ ($facts[$key] ?? '') !== '' ? $facts[$key] : 'not reported' }}</td></tr>
                        @endforeach
                    @endforeach
                    <tr><td class="text-fg-muted">Boot mode</td><td>{{ \App\Support\ModuleDiagnostics::bootMode($facts['boot_mode'] ?? null) }}</td></tr>
                    <tr><td class="text-fg-muted">EEPROM before this run</td><td>{{ $cm?->eepromVersionBefore() ?? 'not reported' }}</td></tr>
                    <tr><td class="text-fg-muted">EEPROM after this run</td><td>{{ $cm?->eepromVersionAfter() ?? 'not reported' }}</td></tr>
                </table>
            </div>
            <p class="text-xs text-fg-muted mt-2">Ethernet counters are totals since interface initialization. A non-zero count alone does not diagnose a faulty cable. The running bootloader may have been supplied over USB; EEPROM dates above use the separate EEPROM report.</p>
            @foreach (['kernel' => 'Relevant kernel messages', 'partitions' => 'Block devices', 'mmc_ios' => 'MMC bus state', 'network' => 'IPv4 addresses and routes on eth0'] as $key => $label)
                <div class="text-sm text-fg-muted mt-2">{{ $label }}</div>
                <pre class="text-xs font-mono bg-head rounded p-2 overflow-x-auto" style="max-height: 18rem">{{ ($report['sections'][$key] ?? '') ?: 'not reported' }}</pre>
            @endforeach
        </details>
