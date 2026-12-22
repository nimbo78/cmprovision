@php($input = 'cmp-field w-full')
@php($label = 'block text-fg text-sm font-bold mb-2')
@php($small = 'cmp-btn cmp-btn-secondary cmp-btn-small')
@assets
    <script src="{{ asset('js/wifi-certificates.js') }}?v={{ @filemtime(public_path('js/wifi-certificates.js')) }}"></script>
@endassets
<x-settings-card title="Wi-Fi networks" id="wifi" description="The networks the provisioner connects to, the preferred first." data-wizard-form data-wizard-editor="{{ $form ? 'open' : 'closed' }}" wire:loading.attr="data-wizard-saving">
    @if ($available && !$form)
        <x-slot name="actions">
            <button type="button" wire:click="showLog" class="cmp-btn cmp-btn-secondary">Changes log</button>
            <button type="button" wire:click="add" class="cmp-btn">Add network</button>
        </x-slot>
    @endif
    <x-slot name="help">
        The M.2 card carries the traffic. Check now tests a network on the idle built-in adapter if it supports
        that security mode. A saved password is never shown again.
    </x-slot>

    @if ($logModalOpen)
        @include('livewire.viewlog')
    @endif

    @if (!$available)
        <p class="text-sm text-fg-muted">Wi-Fi is not managed by NetworkManager here: its networks are set up with the system's own tools.</p>
    @else
        @if ($notice)
            <div class="rounded px-4 py-2 mb-4 text-sm font-semibold {{ $noticeIsError ? 'bg-neg-bg text-neg' : 'bg-pos-bg text-pos' }}" role="status">{{ $notice }}</div>
        @endif

        @if ($networks || $others)
            <div class="cmp-card-scroll cmp-action-list cmp-wifi-list mb-4">
                <table class="cmp-table">
                    <thead><tr><th>Order</th><th>Network</th><th>Security</th><th>State</th><th>Check</th><th></th></tr></thead>
                    <tbody>
                    @foreach ($networks as $i => $n)
                        @php($spareWarning = $n['security'] === 'eap-tls-192' ? $suiteBWarning : null)
                        <tr wire:key="wifi-{{ $n['uuid'] }}">
                            <td><div class="cmp-row-actions">
                                @if ($i > 0)
                                    <x-confirms-password wire:then="moveUp('{{ $n['uuid'] }}')">
                                        <x-row-action icon="up" :label="'Move '.$n['ssid'].' up'" />
                                    </x-confirms-password>
                                @endif
                                @if ($i < count($networks) - 1)
                                    <x-confirms-password wire:then="moveDown('{{ $n['uuid'] }}')">
                                        <x-row-action icon="down" :label="'Move '.$n['ssid'].' down'" />
                                    </x-confirms-password>
                                @endif
                            </div></td>
                            <td class="cmp-network-name">{{ $n['ssid'] }} @if ($n['hidden'])<span class="text-fg-muted">· hidden</span>@endif</td>
                            <td>
                                {{ $securities[$n['security']] }}
                                @if ($spareWarning)
                                    <div class="text-warn text-sm mt-1">{{ $spareWarning }}</div>
                                @endif
                            </td>
                            <td>{{ $n['devices'] ? 'in use · '.implode(', ', $n['devices']) : 'saved' }}</td>
                            <td>
                                @isset($checks[$n['uuid']])
                                    <span class="{{ $checks[$n['uuid']]['ok'] ? 'text-pos' : 'text-neg' }}">{{ $checks[$n['uuid']]['at'] }}: {{ $checks[$n['uuid']]['text'] }}</span>
                                @endisset
                            </td>
                            <td><div class="cmp-row-actions">
                                @if ($blocker === null && !$spareWarning)
                                    <x-confirms-password wire:then="checkNow('{{ $n['uuid'] }}')">
                                        <button type="button" class="{{ $small }}" wire:loading.attr="disabled">Check now</button>
                                    </x-confirms-password>
                                @else
                                    <button type="button" class="{{ $small }}" disabled title="Check now: {{ $spareWarning ?? $blocker }}">Check now</button>
                                @endif
                                <x-row-action icon="edit" :label="'Edit '.$n['ssid']" wire:click="edit('{{ $n['uuid'] }}')" />
                                @if ($n['devices'])
                                    <x-row-action icon="delete" :label="'Delete '.$n['ssid']" disabled :title="$n['ssid'].' is in use: connect another network first'" />
                                @else
                                    <x-confirms-password wire:then="delete('{{ $n['uuid'] }}')">
                                        <x-row-action icon="delete" :label="'Delete '.$n['ssid']" x-on:click="if (!confirm($el.getAttribute('aria-label') + '?')) $event.stopPropagation()" />
                                    </x-confirms-password>
                                @endif
                            </div></td>
                        </tr>
                    @endforeach
                    @foreach ($others as $o)
                        <tr class="text-fg-faint">
                            <td></td>
                            <td>{{ $o['ssid'] !== '' ? $o['ssid'] : $o['name'] }}</td>
                            <td colspan="4">managed outside cmprovision ({{ $o['why'] }})</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            @if ($blocker !== null)
                <p class="text-sm text-fg-muted mb-4">Check now is not available: {{ $blocker }}.</p>
            @endif
        @endif

        @if ($form)
            {{-- Credentials go only in the confirmed save request. No Livewire snapshots or temporary server uploads. --}}
            <div wire:key="wifi-editor-{{ $editingUuid ?? 'new' }}" class="border-t border-pline pt-4" x-data="cmWifiForm()" x-init="$watch('$wire.security', (mode, old) => {
                if (!(mode.startsWith('eap-tls') && old?.startsWith('eap-tls'))) resetFiles()
            })">
                <div class="font-bold mb-3">{{ $editingUuid ? 'Edit network' : 'New network' }}</div>
                <div class="mb-4">
                    <label class="{{ $label }}" for="wifi-ssid">Network name (SSID)</label>
                    <div class="flex">
                        <input id="wifi-ssid" type="text" wire:model="ssid" class="{{ $input }}" autocomplete="off">
                        <button type="button" wire:click="findNetworks" wire:loading.attr="disabled" class="cmp-btn cmp-btn-secondary ml-2 whitespace-nowrap">Find networks</button>
                    </div>
                    @error('ssid') <div class="text-neg text-sm mt-1">{{ $message }}</div> @enderror
                    @if ($found)
                        <div class="cmp-card-scroll mt-2">
                            <table class="cmp-table">
                                <thead><tr><th>Network</th><th>Signal</th><th>Security</th><th>Band</th><th></th></tr></thead>
                                <tbody>
                                @foreach ($found as $f)
                                    <tr wire:key="found-{{ $loop->index }}">
                                        <td>{{ $f['ssid'] }}</td>
                                        <td>{{ $f['signal'] }}%</td>
                                        <td>{{ $securities[$f['security']] ?? (['enterprise' => 'Enterprise (802.1X)', 'open' => 'open: not supported'][$f['security']] ?? $f['security']) }}</td>
                                        <td>{{ implode(', ', $f['bands']) }}</td>
                                        <td>
                                            @if (isset($securities[$f['security']]) || $f['security'] === 'enterprise')
                                                <button type="button" wire:click="pick({{ $loop->index }})" class="{{ $small }}">{{ $f['security'] === 'enterprise' ? 'Use EAP-TLS' : 'Use' }}</button>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
                <div class="mb-4">
                    <label class="{{ $label }}" for="wifi-security">Security</label>
                    <select id="wifi-security" wire:model.live="security" class="{{ $input }}">
                        @foreach ($securities as $value => $name)
                            <option value="{{ $value }}">{{ $name }}</option>
                        @endforeach
                    </select>
                    @error('security') <div class="text-neg text-sm mt-1">{{ $message }}</div> @enderror
                </div>
                @if ($strict)
                    <p class="text-sm text-fg-muted mt-2">GCMP-256 · Protected management frames required</p>
                    @if ($suiteBWarning)
                        <div class="rounded bg-warn-bg text-warn text-sm p-3 mt-2" role="status">
                            <strong>Check now unavailable</strong>
                            <p>{{ $suiteBWarning }} You can still save the profile for a compatible adapter.</p>
                        </div>
                    @endif
                @endif
                @if ($tls)
                @if (request()->isSecure())
                <fieldset class="mb-4 space-y-3 min-w-0" wire:key="wifi-tls">
                    <legend class="font-bold">Client authentication</legend>
                    <p class="text-sm text-fg-muted">Select three PEM files, up to 64 KiB each. The client certificate can fill in Identity.
                        @if ($editingUuid) Leave all files empty to keep the current certificates. @endif
                    </p>
                    @foreach (['ca' => 'Server CA certificate', 'client' => 'Client certificate', 'key' => 'Client private key (unencrypted)'] as $name => $title)
                        <label class="block min-w-0" wire:key="wifi-pem-{{ $name }}">{{ $title }}
                            <input type="file" class="cmp-cert-file block w-full text-sm mt-1" accept=".pem,.crt,.cer,.key" x-on:change="readPem('{{ $name }}', $el)">
                            <span class="text-neg text-sm" role="alert" x-cloak x-show="invalid.{{ $name }}">Choose a readable PEM file up to 64 KiB.</span>
                        </label>
                    @endforeach
                    @error('pem') <p role="alert" class="text-neg text-sm">{{ $message }}</p> @enderror
                    @foreach (['identity' => 'Identity', 'server' => 'RADIUS server name'] as $field => $title)
                        <div wire:key="wifi-tls-{{ $field }}">
                            <div class="flex flex-wrap items-center justify-between gap-2 mb-1">
                                <label for="wifi-{{ $field }}">{{ $title }}</label>
                                @if ($field === 'server')
                                    <button type="button" class="{{ $small }}" x-on:click="$refs.radius.click()">From certificate…</button>
                                    <input type="file" hidden x-ref="radius" accept=".pem,.crt,.cer" aria-label="Public RADIUS server certificate"
                                        x-on:change="readPem('server', $el)">
                                @endif
                            </div>
                            <input id="wifi-{{ $field }}" type="text" class="{{ $input }}" wire:model="{{ $field }}" required
                                @if ($field === 'server') list="wifi-radius-names" @endif
                                autocomplete="off" spellcheck="false" autocapitalize="none"
                                placeholder="{{ $field === 'identity' ? 'device@example.test' : 'radius.example.test' }}">
                            @if ($field === 'server')
                                <datalist id="wifi-radius-names">
                                    @foreach (array_unique(array_filter(array_column($networks, 'server'))) as $savedName)
                                        <option value="{{ $savedName }}"></option>
                                    @endforeach
                                </datalist>
                            @endif
                            <div class="text-sm text-fg-muted mt-1" aria-live="polite">
                                <span x-cloak x-show="names.{{ $field }}?.length === 0">No usable {{ $field === 'server' ? 'DNS name' : 'identity' }} found. Enter it manually.</span>
                                <span x-cloak x-show="filled.{{ $field }} && filled.{{ $field }} === $wire.{{ $field }}">From certificate. Edit if needed.</span>
                                <button type="button" class="text-link break-all text-left" x-cloak
                                    x-show="names.{{ $field }}?.length === 1 && names.{{ $field }}[0] !== $wire.{{ $field }}"
                                    x-on:click="$wire.{{ $field }} = names.{{ $field }}[0]">
                                    Use <span x-text="names.{{ $field }}?.[0]"></span>
                                </button>
                                <select class="{{ $input }} mt-1" aria-label="{{ $title }} from certificate" x-cloak
                                    x-show="names.{{ $field }}?.length > 1"
                                    x-on:change="if ($el.value) { $wire.{{ $field }} = $el.value; $el.value = '' }">
                                    <option value="">Choose from certificate…</option>
                                    <template x-for="value in names.{{ $field }} || []" :key="value">
                                        <option :value="value" x-text="value"></option>
                                    </template>
                                </select>
                            </div>
                            @error($field) <p role="alert" class="text-neg text-sm">{{ $message }}</p> @enderror
                        </div>
                    @endforeach
                    <p class="text-sm text-fg-muted">Enter the exact DNS name or read it from a trusted RADIUS server certificate (PEM). This optional file stays in your browser.</p>
                </fieldset>
                @else
                    <p role="alert" class="text-warn mb-4">Open Settings over HTTPS to manage EAP-TLS certificates.</p>
                @endif
                @elseif ($security === 'owe')
                    <p class="text-sm text-fg-muted mb-4">OWE encrypts the wireless link without a password. It does not verify the access point’s identity.</p>
                @else
                <div class="mb-4" wire:key="wifi-personal">
                    <label class="{{ $label }}" for="wifi-password">Password</label>
                    <input id="wifi-password" type="password" x-model="secret" class="{{ $input }}" autocomplete="new-password"
                           placeholder="{{ $editingUuid ? 'leave empty to keep' : '' }}">
                    @error('password') <div class="text-neg text-sm mt-1">{{ $message }}</div> @enderror
                </div>
                @endif
                <label class="flex items-center mb-4 text-sm text-fg">
                    <input type="checkbox" wire:model="hidden" class="form-checkbox h-6 w-6 text-accent mr-2">
                    Hidden network: the provisioner looks for it by name
                </label>
                <p class="text-sm text-fg-muted mb-4">
                    The provisioner joins the first network of the list it finds when it connects; it does not leave a
                    working network for a higher one.
                    @if ($tls)
                        The private key is stored on the station with root-only access.
                    @elseif ($security !== 'owe')
                        The password is stored on the server and never shown again.
                    @endif
                </p>
                @if (!$tls || request()->isSecure())
                <x-confirms-password wire:then="save(secret, pem)">
                    <button type="button" class="cmp-btn" :disabled="blocked" wire:loading.attr="disabled">Save</button>
                </x-confirms-password>
                @if ($blocker === null && (!$strict || !$suiteBWarning))
                    <x-confirms-password wire:then="saveAndCheck(secret, pem)">
                        <button type="button" class="cmp-btn cmp-btn-secondary ml-2" :disabled="blocked" wire:loading.attr="disabled">Save and check</button>
                    </x-confirms-password>
                @endif
                @endif
                <button type="button" wire:click="cancel" class="cmp-btn cmp-btn-secondary ml-2">Cancel</button>
            </div>
        @endif
    @endif
</x-settings-card>
