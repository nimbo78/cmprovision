<x-app-layout title="Remote console access">
    <link rel="stylesheet" href="{{ asset('css/serial-console.css') }}?v={{ @filemtime(public_path('css/serial-console.css')) }}">
    <div class="sc-page sc-remote">
        <h1 class="sc-page-title">Serial console</h1>
        @include('partials.serial-console-nav', ['current' => 'remote'])
        @if ($errors->any())
            <ul class="sc-remote-notice" data-state="error" role="alert">
                @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
            </ul>
        @endif
        @if (session('status'))
            <p class="sc-remote-notice" data-state="success" role="status">{{ session('status') }}</p>
        @endif
        @if (!$status['ok'])
            <p class="sc-remote-notice" data-state="error" role="alert">{{ $status['error'] }}</p>
        @else
            @php
                $state = $status['result'];
                $saved = $state['config'];
                $bindings = collect($state['addresses']);
                $pair = $saved ?? ($state['binding']['pair'] ?? null);
                $selected = $pair ? $pair['interface'].'|'.$pair['address'] : null;
                $knownBinding = $bindings->contains(fn ($item) => $item['interface'].'|'.$item['address'] === $selected);
                $ports = array_map(fn ($entry) => $entry + ['protocol' => 'raw'], $saved['ports'] ?? []);
                $assigned = array_column($ports, 'adapter');
                $attached = [];
                $candidates = [];
                foreach ($adapters as $cable) {
                    $id = $cable['id'];
                    $label = ($cable['label'] ?? '') ?: ($cable['hostname'] ?? '');
                    $usbLocation = !empty($cable['usb']) ? 'USB '.$cable['usb'].(!empty($cable['driver']) ? ' · '.$cable['driver'] : '') : '';
                    $aliases = $cable['aliases'] ?? [$id];
                    foreach ($aliases as $alias) {
                        $location = $usbLocation ?: $alias;
                        $name = $label ?: $location;
                        $detail = $label ? $location : ($location !== $alias ? $alias : '');
                        $attached[$alias] = ['name' => $name, 'detail' => $detail, 'choice' => $name.($detail ? ' · '.$detail : '')];
                    }
                    if (!array_intersect($assigned, $aliases)) {
                        $candidates[$id] = $attached[$id];
                    }
                }
                $needAddress = !$pair && $bindings->isEmpty();
                $addUnavailable = match (true) {
                    count($ports) >= 16 => 'The limit is 16 console ports.',
                    $needAddress => 'Set up a management IPv4 address to add a port.',
                    !$candidates => 'Connect an unassigned USB cable to add a port.',
                    default => '',
                };
                $canAdd = $addUnavailable === '';
                $nextPort = 17701;
                $usedPorts = array_column($ports, 'port');
                while (in_array($nextPort, $usedPorts, true)) { $nextPort++; }
                $add = ['protocol' => 'ssh', 'port' => $nextPort, 'baud' => 9600, 'frame' => '8n1'];
            @endphp
            @if (isset($state['binding']['reason']))
                <p class="sc-remote-notice" data-state="error" role="status">{{ $state['binding']['reason'] }}</p>
            @endif
            <div class="sc-settings-layout">
                <section class="cmp-card sc-network-summary" aria-labelledby="sc-network-summary-title">
                    <div class="sc-kv sc-network-name">
                        <h2 id="sc-network-summary-title">Network access</h2>
                        <span class="sc-status" data-state="{{ $state['active'] ? 'connected' : ($state['enabled'] ? 'waiting' : 'stopped') }}">{{ $state['active'] ? 'Listening' : ($state['enabled'] ? 'Waiting for address or service' : 'Stopped') }}</span>
                    </div>
                    <div class="sc-kv"><span>Management address</span><strong>{{ $pair ? $pair['address'].' · '.$pair['interface'] : (($state['binding']['state'] ?? '') === 'web_only' ? 'Web terminal only' : 'Not selected') }}</strong></div>
                    <div class="sc-kv"><span>Allowed clients · all ports</span><code>{{ implode(', ', $saved['clients'] ?? []) ?: 'None configured' }}</code></div>
                    <a class="cmp-btn cmp-btn-secondary sc-network-edit" data-sc-icon="network" aria-haspopup="dialog" aria-controls="sc-network"
                       href="{{ route('serial-console.remote-access', ['edit' => 'network']) }}">Edit network</a>
                </section>
                <section class="cmp-card sc-port-table-card" aria-labelledby="sc-ports-title">
                    <div class="sc-card-head">
                        <h2 id="sc-ports-title">Console ports</h2>
                        @if ($canAdd)
                            <a class="cmp-btn {{ $ports ? 'cmp-btn-secondary' : '' }}" data-sc-icon="add" aria-haspopup="dialog" aria-controls="sc-add-port"
                               href="{{ route('serial-console.remote-access', ['edit' => 'add-port']) }}">Add port</a>
                        @else
                            <button class="cmp-btn cmp-btn-secondary" data-sc-icon="add" type="button" disabled title="{{ $addUnavailable }}">Add port</button>
                        @endif
                    </div>
                    @if ($ports)
                        <div class="sc-port-table">
                            @foreach ($ports as $index => $entry)
                                @php
                                    $id = $entry['adapter'];
                                    $cable = $attached[$id] ?? null;
                                    $ssh = $entry['protocol'] === 'ssh';
                                    $command = $ssh ? 'ssh -p '.$entry['port'].' console@'.$saved['address'] : $saved['address'].':'.$entry['port'];
                                @endphp
                                <div class="sc-port-row">
                                    <div class="sc-cable-cell"><strong>{{ $cable['name'] ?? $id }}</strong><small>{{ $cable['detail'] ?? 'Disconnected' }}</small></div>
                                    <div class="sc-port-connect">
                                        <strong>{{ $ssh ? 'SSH' : 'Raw TCP' }} · {{ $entry['port'] }}</strong>
                                        <div class="sc-command-line"><code>{{ $command }}</code>
                                            <button type="button" class="sc-copy" data-sc-icon="copy" aria-label="Copy {{ $ssh ? 'SSH command' : 'TCP address' }} for port {{ $entry['port'] }}">Copy</button>
                                        </div>
                                    </div>
                                    <div class="sc-kv sc-port-idle"><span>Idle timeout</span><span>{{ $entry['idle_timeout_minutes'] ?? 30 }} min</span></div>
                                    <a class="cmp-btn cmp-btn-secondary sc-edit-port" data-sc-icon="edit" aria-haspopup="dialog" aria-controls="sc-port-{{ $index }}"
                                       aria-label="Edit port {{ $entry['port'] }}" href="{{ route('serial-console.remote-access', ['edit' => 'port-'.$index]) }}">Edit</a>
                                </div>
                            @endforeach
                        </div>
                    @else
                        <p class="sc-empty-row">No remote ports configured. {{ $addUnavailable }}</p>
                    @endif
                </section>
                <p class="sr-only" role="status" data-sc-copy-status></p>
            </div>

            <x-serial-remote-editor editor="network" title="Network access">
                @if ($saved)
                    <form id="sc-form-network" class="sc-editor-fields" method="post" action="{{ route('serial-console.remote-access.save') }}">
                        @csrf
                        <input type="hidden" name="action" value="save-network">
                        <input type="hidden" name="revision" value="{{ $state['revision'] }}">
                        @include('partials.serial-remote-network-fields')
                        @if ($state['active'])<p>Applying changes can close active network console sessions.</p>@endif
                    </form>
                    <x-slot name="submit"><button class="cmp-btn" type="submit" form="sc-form-network">Save network</button></x-slot>
                @else
                    @include('partials.serial-console-binding', ['consoleNetwork' => $state, 'inline' => false, 'inEditor' => true])
                    <p class="sc-help">Set allowed clients and startup when adding the first console port.</p>
                @endif
                @if ($state['ssh_fingerprint'] ?? null)
                    <details class="sc-remote-disclosure"><summary>SSH host key</summary><div class="sc-remote-disclosure-body"><code>{{ $state['ssh_fingerprint'] }}</code></div></details>
                @endif
                @if ($state['active'] || $state['enabled'])
                    <details class="sc-remote-disclosure sc-sheet-danger">
                        <summary>Disable access…</summary>
                        <form class="sc-remote-disclosure-body" method="post" action="{{ route('serial-console.remote-access.disable') }}">
                            @csrf
                            <input type="hidden" name="revision" value="{{ $state['revision'] }}">
                            <p>Close all remote console sessions and stop listening? The saved ports will stay configured.</p>
                            <button class="cmp-btn cmp-btn-danger">Confirm disable</button>
                        </form>
                    </details>
                @endif
            </x-serial-remote-editor>
            @foreach ($ports as $index => $entry)
                @include('partials.serial-remote-port', ['editor' => 'port-'.$index, 'existing' => true])
            @endforeach
            @if ($canAdd)
                @include('partials.serial-remote-port', ['editor' => 'add-port', 'entry' => $add, 'existing' => false])
            @endif
        @endif
    </div>
    <script defer src="{{ asset('js/serial-remote.js') }}?v={{ @filemtime(public_path('js/serial-remote.js')) }}"></script>
</x-app-layout>
