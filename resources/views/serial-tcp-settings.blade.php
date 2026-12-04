<x-app-layout title="Remote console access">
    <link rel="stylesheet" href="{{ asset('css/serial-console.css') }}?v={{ @filemtime(public_path('css/serial-console.css')) }}">
    <div class="sc-page sc-remote">
        @php
            $state = $status['ok'] ? $status['result'] : null;
        @endphp
        <header class="sc-remote-heading">
            <a class="text-link sc-remote-back" href="{{ route('serial-console.index') }}"><span aria-hidden="true">←</span> Serial console</a>
            <h1>Remote console access</h1>
        </header>

        @if ($errors->any())
            <ul class="sc-remote-notice" data-state="error" role="alert">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        @endif
        @if (session('status'))
            <p class="sc-remote-notice" data-state="success" role="status">{{ session('status') }}</p>
        @endif
        @if (!$state)
            <p class="sc-remote-notice" data-state="error" role="alert">{{ $status['error'] }}</p>
        @else
            @php
                $saved = $state['config'];
                $bindings = collect($state['addresses']);
                $pair = $saved ?? ($state['binding']['pair'] ?? null);
                $selected = $pair ? $pair['interface'].'|'.$pair['address'] : null;
                $knownBinding = $bindings->contains(fn ($item) => $item['interface'].'|'.$item['address'] === $selected);
                $attached = array_column($adapters, null, 'id');
                $defaultIdleTimeoutMinutes = 30;
                $default = ['adapter' => '', 'port' => 17701, 'baud' => 9600, 'frame' => '8n1',
                    'idle_timeout_minutes' => $defaultIdleTimeoutMinutes,
                    'protocol' => 'ssh', 'keys' => '', 'has_password' => false, 'keep_password' => false, 'password' => '', 'uid' => 0];
                $rows = array_map(fn ($entry, $index) => [
                    'adapter' => $entry['adapter'], 'port' => $entry['port'], 'baud' => $entry['baud'], 'frame' => $entry['frame'],
                    'protocol' => $entry['protocol'] ?? 'raw', 'keys' => implode("\n", $entry['ssh_keys'] ?? []),
                    'idle_timeout_minutes' => $entry['idle_timeout_minutes'] ?? $defaultIdleTimeoutMinutes,
                    'has_password' => $entry['has_password'], 'keep_password' => $entry['has_password'], 'password' => '',
                    'saved_adapter' => $entry['adapter'], 'uid' => $index,
                ], $saved['ports'] ?? [], array_keys($saved['ports'] ?? []));
            @endphp
            @if (isset($state['binding']['reason']))
                <p class="sc-remote-notice" data-state="error" role="status">{{ $state['binding']['reason'] }}</p>
            @endif
            @if (!$saved)
                @include('partials.serial-console-binding', ['consoleNetwork' => $state, 'inline' => false])
            @endif

            @if ($state['active'] || $state['enabled'])
                <form id="sc-disable-remote" method="post" action="{{ route('serial-console.remote-access.disable') }}">
                    @csrf
                    <input type="hidden" name="revision" value="{{ $state['revision'] }}">
                </form>
            @endif
            <form method="post" action="{{ route('serial-console.remote-access.save') }}" class="sc-remote-grid"
                  x-data="{ next: {{ count($rows) ?: 1 }}, rows: @js($rows ?: [$default]), blank: @js($default), applying: false }"
                  @submit="applying = true">
                @csrf
                <input type="hidden" name="revision" value="{{ $state['revision'] }}">
                @if (($state['binding']['source'] ?? null) === 'cmprovision')
                    <input type="hidden" name="inherited" value="1" x-ref="inherited">
                @endif

                <section class="cmp-card sc-remote-card sc-remote-network" aria-labelledby="sc-remote-network">
                    <div class="sc-remote-card-header">
                        <h2 id="sc-remote-network">Network access</h2>
                        <span class="sc-status" data-state="{{ $state['active'] ? 'connected' : 'stopped' }}">{{ $state['active'] ? 'Listening' : 'Stopped' }}</span>
                    </div>
                    <label class="sc-remote-toggle">
                        <input type="checkbox" name="enabled" value="1" @checked($state['active'] || $state['enabled'])>
                        Enable access and start at boot
                    </label>
                    <label class="sc-field">
                        Management address
                        <select class="cmp-field" name="bind" required @change="if ($refs.inherited) $refs.inherited.disabled = true">
                            <option value="">Choose an address</option>
                            @if ($selected && !$knownBinding)
                                <option value="{{ $selected }}" selected>{{ $pair['address'] }} · {{ $pair['interface'] }} · unavailable</option>
                            @endif
                            @foreach ($bindings as $bind)
                                @php
                                    $value = $bind['interface'].'|'.$bind['address'];
                                @endphp
                                <option value="{{ $value }}" @selected($selected === $value)>{{ $bind['address'] }} · {{ $bind['interface'] }}</option>
                            @endforeach
                        </select>
                        @if (($state['binding']['source'] ?? null) === 'cmprovision')
                            <span class="sc-help">Suggested by cmprovision</span>
                        @endif
                    </label>
                    <label class="sc-field">
                        Allowed client IPv4 addresses
                        <textarea class="cmp-field" name="clients" rows="2" maxlength="2048" spellcheck="false"
                                  placeholder="192.0.2.10" required>{{ implode(', ', $saved['clients'] ?? []) }}</textarea>
                        <span class="sc-help">Enter up to 32 addresses, CIDR prefixes (192.0.2.0/24) or ranges (192.0.2.40-192.0.2.49), separated by commas or new lines. The station always excludes the provisioning and Rescue AP networks.</span>
                    </label>
                    @if ($state['active'] || $state['enabled'])
                        <div class="sc-remote-network-footer">
                            <button class="cmp-btn cmp-btn-secondary" type="submit" form="sc-disable-remote" :disabled="applying">Disable access</button>
                        </div>
                    @endif
                </section>

                <section class="cmp-card sc-remote-card sc-remote-ports" aria-labelledby="sc-remote-ports">
                    <div class="sc-remote-card-header">
                        <h2 id="sc-remote-ports">Console ports</h2>
                        <button class="cmp-btn cmp-btn-secondary" type="button" :disabled="applying || rows.length >= 16"
                                @click="rows.push({...blank, uid: next++, port: Math.min(65535, Number(rows[rows.length - 1].port) + 1)})">Add port</button>
                    </div>
                    <template x-for="(row, index) in rows" :key="row.uid">
                        <fieldset class="sc-remote-port">
                            <legend class="sr-only" x-text="'USB console ' + (index + 1)">USB console</legend>
                            <div class="sc-remote-port-fields">
                                <label class="sc-field">
                                    USB cable
                                    <select class="cmp-field" :name="'ports[' + index + '][adapter]'" x-model="row.adapter"
                                            @change="row.keep_password = row.has_password && row.saved_adapter === row.adapter" required>
                                        <option value="">Choose a connected cable</option>
                                        @foreach ($attached as $adapter)
                                            <option value="{{ $adapter['id'] }}">{{ $adapter['label'] ?: ($adapter['hostname'] ?: 'USB '.$adapter['usb'].' · '.$adapter['driver']) }}</option>
                                        @endforeach
                                        @foreach ($rows as $item)
                                            @if (!isset($attached[$item['adapter']]))
                                                <option value="{{ $item['adapter'] }}">{{ $item['adapter'] }} · saved</option>
                                            @endif
                                        @endforeach
                                    </select>
                                </label>
                                <label class="sc-field">
                                    Protocol
                                    <select class="cmp-field" :name="'ports[' + index + '][protocol]'" x-model="row.protocol">
                                        <option value="ssh">SSH</option>
                                        <option value="raw">Raw TCP</option>
                                    </select>
                                </label>
                                <label class="sc-field">
                                    TCP port
                                    <input class="cmp-field" type="number" min="1024" max="65535"
                                           :name="'ports[' + index + '][port]'" x-model="row.port" required>
                                </label>
                                <label class="sc-field">
                                    Idle timeout (min)
                                    <input class="cmp-field" type="number" min="1" step="1"
                                           :name="'ports[' + index + '][idle_timeout_minutes]'"
                                           x-model="row.idle_timeout_minutes" required>
                                </label>
                            </div>
                            <details class="sc-remote-disclosure">
                                <summary><span>Serial line</span><span class="sc-remote-summary" x-text="row.baud + ' baud · ' + row.frame.toUpperCase()"></span></summary>
                                <div class="sc-remote-disclosure-body">
                                    <div class="sc-remote-line-fields">
                                        <label class="sc-field">
                                            Baud rate
                                            <select class="cmp-field" :name="'ports[' + index + '][baud]'" x-model="row.baud">
                                                @foreach ([9600, 19200, 38400, 57600, 115200] as $baud)
                                                    <option value="{{ $baud }}">{{ $baud }}</option>
                                                @endforeach
                                            </select>
                                        </label>
                                        <label class="sc-field">
                                            Frame
                                            <select class="cmp-field" :name="'ports[' + index + '][frame]'" x-model="row.frame">
                                                @foreach (['8n1', '8n2', '7e1', '8e1', '7o1', '8o1'] as $frame)
                                                    <option value="{{ $frame }}">{{ strtoupper($frame) }}</option>
                                                @endforeach
                                            </select>
                                        </label>
                                    </div>
                                    <code x-show="row.adapter" x-text="row.adapter"></code>
                                </div>
                            </details>
                            <details class="sc-remote-disclosure" x-show="row.protocol === 'ssh'"
                                     x-init="$el.open = !row.has_password && !row.keys.trim()">
                                <summary>
                                    <span>SSH authentication</span>
                                    <span class="sc-remote-summary" x-text="[
                                        row.password || (row.keep_password && row.adapter === row.saved_adapter) ? 'Password' : '',
                                        row.keys.trim() ? 'Ed25519' : ''
                                    ].filter(Boolean).join(' · ') || 'Setup required'"></span>
                                </summary>
                                <div class="sc-remote-disclosure-body">
                                    <p>SSH user <code>console</code>. Set a password, add public keys, or use both.</p>
                                    <label class="sc-field">
                                        OpenSSH Ed25519 public keys, one per line
                                        <textarea class="cmp-field" rows="3" maxlength="8192" spellcheck="false"
                                                  :name="'ports[' + index + '][keys]'" :disabled="row.protocol !== 'ssh'" x-model="row.keys"></textarea>
                                    </label>
                                    <label class="sc-field">
                                        New SSH password
                                        <input class="cmp-field" type="password" minlength="12" maxlength="128" autocomplete="new-password"
                                               :name="'ports[' + index + '][password]'" :disabled="row.protocol !== 'ssh'" x-model="row.password"
                                               @invalid="$el.closest('details').open = true">
                                    </label>
                                    <label class="sc-remote-toggle" x-show="row.has_password && row.adapter === row.saved_adapter">
                                        <input type="checkbox" value="1" :name="'ports[' + index + '][keep_password]'"
                                               :disabled="row.protocol !== 'ssh' || row.adapter !== row.saved_adapter || row.password !== ''"
                                               x-model="row.keep_password">
                                        Keep saved password
                                    </label>
                                </div>
                            </details>
                            <p x-show="row.protocol === 'raw'">Raw TCP sends serial traffic in clear text. Use a trusted management network.</p>
                            <button class="cmp-btn cmp-btn-secondary sc-remote-remove" type="button" x-show="rows.length > 1"
                                    :disabled="applying" @click="rows.splice(index, 1)">Remove port</button>
                        </fieldset>
                    </template>
                </section>

                @if (($state['active'] && !empty($saved['ports'])) || $state['ssh_fingerprint'])
                    <section class="cmp-card sc-remote-card sc-remote-connection" aria-labelledby="sc-remote-connection">
                        <h2 id="sc-remote-connection">Connection details</h2>
                        @if ($state['active'])
                            @foreach ($saved['ports'] ?? [] as $entry)
                                @php
                                    $ssh = ($entry['protocol'] ?? 'raw') === 'ssh';
                                    $command = $ssh ? 'ssh -p '.$entry['port'].' console@'.$saved['address'] : $saved['address'].':'.$entry['port'];
                                @endphp
                                <div class="sc-remote-command" x-data="{ copied: false }">
                                    <code x-ref="command">{{ $command }}</code>
                                    <button class="cmp-btn cmp-btn-secondary" type="button" aria-live="polite"
                                            @click="const selectCommand = () => {
                                                const range = document.createRange();
                                                range.selectNodeContents($refs.command);
                                                const selection = window.getSelection();
                                                selection.removeAllRanges();
                                                selection.addRange(range);
                                            };
                                            if (navigator.clipboard) {
                                                navigator.clipboard.writeText($refs.command.textContent).then(() => copied = true, selectCommand)
                                            } else { selectCommand(); copied = document.execCommand('copy') }"
                                            x-text="copied ? 'Copied' : 'Copy'">Copy</button>
                                </div>
                            @endforeach
                        @endif
                        @if ($state['ssh_fingerprint'])
                            <details class="sc-remote-disclosure">
                                <summary>SSH host key</summary>
                                <div class="sc-remote-disclosure-body"><code>{{ $state['ssh_fingerprint'] }}</code></div>
                            </details>
                        @endif
                    </section>
                @endif

                <footer class="sc-remote-actions">
                    @if ($state['active'])
                        <p>Applying changes can close active network console sessions.</p>
                    @endif
                    <button class="cmp-btn" type="submit" :disabled="applying" x-text="applying ? 'Applying…' : 'Apply settings'">Apply settings</button>
                </footer>
                <noscript>Enable JavaScript to edit network console settings.</noscript>
            </form>
        @endif
    </div>
</x-app-layout>
