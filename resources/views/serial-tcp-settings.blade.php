<x-app-layout title="Remote console access">
    <div class="cmp-page">
        <div class="cmp-title">
            <h1>Remote console access</h1>
            <a class="cmp-btn cmp-btn-secondary" href="{{ route('serial-console.index') }}">Back to Console</a>
        </div>
        @foreach ($errors->all() as $error)
            <p class="cmp-note" role="alert">{{ $error }}</p>
        @endforeach
        @if (session('status'))
            <p class="cmp-note" role="status">{{ session('status') }}</p>
        @endif
        @if (!$status['ok'])
            <p class="cmp-note" role="alert">{{ $status['error'] }}</p>
        @else
            @php
                $state = $status['result'];
                $saved = $state['config'];
                $bindings = collect($state['addresses']);
                $selected = $saved ? $saved['interface'].'|'.$saved['address'] : null;
                $knownBinding = $bindings->contains(fn ($item) => $item['interface'].'|'.$item['address'] === $selected);
                $attached = array_column($adapters, null, 'id');
                $default = ['adapter' => '', 'port' => 17701, 'baud' => 9600, 'frame' => '8n1',
                    'protocol' => 'ssh', 'keys' => '', 'has_password' => false, 'keep_password' => false, 'password' => '', 'uid' => 0];
                $rows = array_map(fn ($entry, $index) => [
                    'adapter' => $entry['adapter'], 'port' => $entry['port'], 'baud' => $entry['baud'], 'frame' => $entry['frame'],
                    'protocol' => $entry['protocol'] ?? 'raw', 'keys' => implode("\n", $entry['ssh_keys'] ?? []),
                    'has_password' => $entry['has_password'], 'keep_password' => $entry['has_password'], 'password' => '',
                    'saved_adapter' => $entry['adapter'], 'uid' => $index,
                ], $saved['ports'] ?? [], array_keys($saved['ports'] ?? []));
            @endphp
            <section class="cmp-card space-y-4">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <p role="status">{{ $state['active'] ? 'Listening' : 'Stopped' }} · {{ $state['enabled'] ? 'Starts at boot' : 'Manual startup' }}</p>
                    @if ($state['active'] || $state['enabled'])
                        <form method="post" action="{{ route('serial-console.remote-access.disable') }}">
                            @csrf
                            <input type="hidden" name="revision" value="{{ $state['revision'] }}">
                            <button class="cmp-btn cmp-btn-secondary">Disable access</button>
                        </form>
                    @endif
                </div>
                @if ($state['ssh_fingerprint'])
                    <p>SSH host key <code>{{ $state['ssh_fingerprint'] }}</code></p>
                @endif
                @if ($state['active'])
                    <ul class="space-y-1">
                        @foreach ($saved['ports'] ?? [] as $entry)
                            <li>
                                @if (($entry['protocol'] ?? 'raw') === 'ssh')
                                    <code>ssh -p {{ $entry['port'] }} {{ 'console@'.$saved['address'] }}</code>
                                @else
                                    <code>{{ $saved['address'] }}:{{ $entry['port'] }}</code> · Raw TCP
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
                <form method="post" action="{{ route('serial-console.remote-access.save') }}" class="space-y-4"
                      x-data="{ next: {{ count($rows) ?: 1 }}, rows: @js($rows ?: [$default]), blank: @js($default) }">
                    @csrf
                    <input type="hidden" name="revision" value="{{ $state['revision'] }}">
                    <label class="block">
                        <input type="checkbox" name="enabled" value="1" @checked($state['active'] || $state['enabled'])>
                        Enable access and start at boot
                    </label>
                    <label class="block">
                        Management address
                        <select class="cmp-field block" name="bind" required>
                            <option value="">Choose an address</option>
                            @if ($selected && !$knownBinding)
                                <option value="{{ $selected }}" selected>{{ $saved['address'] }} · {{ $saved['interface'] }} · unavailable</option>
                            @endif
                            @foreach ($bindings as $bind)
                                @php($value = $bind['interface'].'|'.$bind['address'])
                                <option value="{{ $value }}" @selected($selected === $value)>{{ $bind['address'] }} · {{ $bind['interface'] }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="block">
                        Allowed client IPv4 addresses
                        <textarea class="cmp-field block" name="clients" rows="2" maxlength="640" spellcheck="false"
                                  placeholder="192.0.2.10, 192.0.2.11" required>{{ implode(', ', $saved['clients'] ?? []) }}</textarea>
                    </label>
                    <template x-for="(row, index) in rows" :key="row.uid">
                        <fieldset class="cmp-card space-y-3">
                            <legend>USB console</legend>
                            <div class="grid gap-3 md:grid-cols-2">
                                <label>
                                    USB cable
                                    <select class="cmp-field block" :name="'ports[' + index + '][adapter]'" x-model="row.adapter"
                                            @change="row.keep_password = row.has_password && row.saved_adapter === row.adapter" required>
                                        <option value="">Choose a connected cable</option>
                                        @foreach ($attached as $adapter)
                                            <option value="{{ $adapter['id'] }}">{{ $adapter['label'] ?: ($adapter['hostname'] ?: $adapter['id']) }}</option>
                                        @endforeach
                                        @foreach ($rows as $item)
                                            @if (!isset($attached[$item['adapter']]))
                                                <option value="{{ $item['adapter'] }}">{{ $item['adapter'] }} · saved</option>
                                            @endif
                                        @endforeach
                                    </select>
                                </label>
                                <label>
                                    Protocol
                                    <select class="cmp-field block" :name="'ports[' + index + '][protocol]'" x-model="row.protocol">
                                        <option value="ssh">SSH</option>
                                        <option value="raw">Raw TCP</option>
                                    </select>
                                </label>
                                <label>
                                    TCP port
                                    <input class="cmp-field block" type="number" min="1024" max="65535"
                                           :name="'ports[' + index + '][port]'" x-model="row.port" required>
                                </label>
                                <div class="flex flex-wrap gap-3">
                                    <label>
                                        Baud rate
                                        <select class="cmp-field block" :name="'ports[' + index + '][baud]'" x-model="row.baud">
                                            @foreach ([9600, 19200, 38400, 57600, 115200] as $baud)
                                                <option value="{{ $baud }}">{{ $baud }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                    <label>
                                        Frame
                                        <select class="cmp-field block" :name="'ports[' + index + '][frame]'" x-model="row.frame">
                                            @foreach (['8n1', '8n2', '7e1', '8e1', '7o1', '8o1'] as $frame)
                                                <option value="{{ $frame }}">{{ strtoupper($frame) }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                </div>
                            </div>
                            <div x-show="row.protocol === 'ssh'" class="space-y-3">
                                <p>SSH user <code>console</code>. Set a password, add public keys, or use both.</p>
                                <label class="block">
                                    OpenSSH Ed25519 public keys, one per line
                                    <textarea class="cmp-field block" rows="2" maxlength="8192" spellcheck="false"
                                              :name="'ports[' + index + '][keys]'" :disabled="row.protocol !== 'ssh'" x-model="row.keys"></textarea>
                                </label>
                                <label class="block" x-show="row.has_password && row.adapter === row.saved_adapter">
                                    <input type="checkbox" value="1" :name="'ports[' + index + '][keep_password]'"
                                           :disabled="row.protocol !== 'ssh' || row.adapter !== row.saved_adapter || row.password !== ''"
                                           x-model="row.keep_password">
                                    Keep saved password
                                </label>
                                <label class="block">
                                    New SSH password
                                    <input class="cmp-field block" type="password" minlength="12" maxlength="128" autocomplete="new-password"
                                           :name="'ports[' + index + '][password]'" :disabled="row.protocol !== 'ssh'" x-model="row.password">
                                </label>
                            </div>
                            <p x-show="row.protocol === 'raw'">Raw TCP sends serial traffic in clear text. Use a trusted management network.</p>
                            <button class="cmp-btn cmp-btn-secondary" type="button" x-show="rows.length > 1"
                                    @click="rows.splice(index, 1)">Remove port</button>
                        </fieldset>
                    </template>
                    <p>Applying changes can close active network console sessions.</p>
                    <div class="flex flex-wrap gap-3">
                        <button class="cmp-btn cmp-btn-secondary" type="button" :disabled="rows.length >= 16"
                                @click="rows.push({...blank, uid: next++, port: Math.min(65535, Number(rows[rows.length - 1].port) + 1)})">Add port</button>
                        <button class="cmp-btn" type="submit">Apply settings</button>
                    </div>
                    <noscript>Enable JavaScript to edit network console settings.</noscript>
                </form>
            </section>
        @endif
    </div>
</x-app-layout>
