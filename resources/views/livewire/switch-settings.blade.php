@php($input = 'cmp-field w-full')
@php($label = 'block text-fg text-sm font-bold mb-2')
<x-settings-card title="Ethernet switches" id="switches" description="Managed switches tell each module the switch and port it is plugged into." data-wizard-form data-wizard-editor="{{ $form ? 'open' : 'closed' }}" wire:loading.attr="data-wizard-saving">
    @if (!$form)
        <x-slot name="actions">
            <button type="button" wire:click="add" class="cmp-btn cmp-btn-secondary">Add switch</button>
        </x-slot>
    @endif
    <x-slot name="help">
        With managed switches, each module gets the switch and port it is plugged into as its board ("sw01 Gi0/3"): the
        server reads the switches' MAC address tables over SNMP when the module starts. A port that leads to another
        switch of the list is never a module's port. Without an enabled switch, the board comes from the jumpers.
        Disable pauses SNMP and SSH polling and removes the switch from the active stand. Settings and port power stay unchanged.
    </x-slot>

    @if ($notice)
        <div class="rounded px-4 py-2 mb-4 text-sm font-semibold {{ $noticeIsError ? 'bg-neg-bg text-neg' : 'bg-pos-bg text-pos' }}" role="status">{{ $notice }}</div>
    @endif
    @foreach ($same as $text)
        <div class="bg-warn-bg border-l-4 border-warn-bar text-warn px-4 py-3 rounded mb-4" role="status">{{ $text }}</div>
    @endforeach
    @foreach ($duplicates as $name)
        <div class="bg-warn-bg border-l-4 border-warn-bar text-warn px-4 py-3 rounded mb-4" role="status">
            Two switches are called {{ $name }}: their boards look the same. Rename one on the switch.
        </div>
    @endforeach

    @if ($switches)
        <ul class="switch-list">
            @foreach ($switches as $s)
                <li wire:key="switch-{{ $s['id'] }}" @class(['bg-head' => $form && (int) $editingId === $s['id'], 'text-fg-muted' => !$s['enabled']])>
                    <div class="switch-identity">
                        <div class="flex flex-wrap gap-2 items-center">
                            <strong>{{ $s['name'] }}</strong>
                            @if (!$s['enabled'])<span class="switch-disabled">Disabled</span>@endif
                        </div>
                        <div class="text-sm text-fg-muted">
                            @if ($s['host'] !== $s['name'])<span class="font-mono">{{ $s['host'] }}</span> · @endif
                            SNMP {{ $s['version'] }} · {{ $s['writable'] ? 'PoE restart' : 'Read only' }}
                        </div>
                        @if ($s['enabled'])<div class="text-sm text-fg-muted">{{ $s['state'] }}</div>@endif
                    </div>
                    @if (count($switches) > 1)
                        <div class="switch-order" role="group" aria-label="Display order for {{ $s['name'] }}">
                            @foreach ([-1 => 'up', 1 => 'down'] as $step => $direction)
                                @php($adjacent = $switches[$loop->parent->index + $step]['id'] ?? null)
                                <x-row-action :icon="$direction" :label="'Move '.$s['name'].' '.$direction" :title="'Move '.$direction.' on Ports and station screens'"
                                    :disabled="!$adjacent" wire:loading.attr="disabled"
                                    wire:click="moveSwitch({{ $s['id'] }}, {{ $adjacent ?? 0 }}, {{ $step }})" />
                            @endforeach
                        </div>
                    @endif
                    <div class="switch-actions cmp-row-actions" role="group" aria-label="Actions for {{ $s['name'] }}">
                        @if ($s['enabled'])
                            <button type="button" wire:click="testSwitch({{ $s['id'] }})" class="cmp-btn cmp-btn-secondary cmp-btn-small">Test</button>
                            <button type="button" wire:click="checkSwitch({{ $s['id'] }})" class="cmp-btn cmp-btn-secondary cmp-btn-small">Check write access</button>
                        @endif
                        <x-row-action icon="edit" :label="'Edit switch '.$s['name']" wire:click="edit({{ $s['id'] }})" />
                        <x-row-action icon="delete" :label="'Delete switch '.$s['name']" wire:click="delete({{ $s['id'] }})"
                            wire:confirm="Remove {{ $s['name'] }} ({{ $s['host'] }}) from the stand? Its modules keep their boards." />
                    </div>
                    <button type="button" class="switch-polling cmp-btn cmp-btn-secondary cmp-btn-small" wire:loading.attr="disabled"
                            wire:click="setEnabled({{ $s['id'] }}, {{ $s['enabled'] ? 'false' : 'true' }})"
                            aria-label="{{ $s['enabled'] ? 'Disable' : 'Enable' }} polling for {{ $s['name'] }}"
                            title="{{ $s['enabled'] ? 'Pause polling and keep settings and port power unchanged' : 'Resume polling on this station' }}">
                        <svg viewBox="0 0 16 16" width="14" height="14" fill="currentColor" aria-hidden="true">
                            @if ($s['enabled'])<path d="M3 2h3v12H3zm7 0h3v12h-3z"/>@else<path d="M4 2v12l10-6z"/>@endif
                        </svg>
                        {{ $s['enabled'] ? 'Disable' : 'Enable' }}
                    </button>
                </li>
            @endforeach
        </ul>
    @else
        <p class="text-sm text-fg-muted mb-4">No switch yet: boards come from the jumpers.</p>
    @endif

    @if ($form)
    <div class="border-t border-pline pt-4">
    <div class="font-bold mb-3">{{ $editingId ? 'Edit switch' : 'New switch' }}</div>
    <div class="flex mb-4">
        <div class="w-full" style="margin-right: 1rem">
            <label class="{{ $label }}">Switch address</label>
            <input type="text" wire:model="host" class="{{ $input }}" placeholder="192.0.2.10">
            @error('host') <span class="text-neg text-sm">{{ $message }}</span> @enderror
        </div>
        <div style="min-width: 9rem">
            <label class="{{ $label }}">SNMP</label>
            <select wire:model.live="version" class="{{ $input }}">
                <option value="2c">v2c</option>
                <option value="3">v3</option>
            </select>
        </div>
    </div>

    @if ($version === '2c')
        <div class="mb-4">
            <label class="{{ $label }}">Community (read-only)</label>
            <input type="password" wire:model="community" class="{{ $input }}" autocomplete="new-password"
                   placeholder="{{ ($stored['community'] ?? false) ? 'leave empty to keep the stored community' : 'e.g. public' }}">
            @error('community') <span class="text-neg text-sm">{{ $message }}</span> @enderror
        </div>
    @else
        <div class="mb-4">
            <label class="{{ $label }}">User</label>
            <input type="text" wire:model="user" class="{{ $input }}">
            @error('user') <span class="text-neg text-sm">{{ $message }}</span> @enderror
        </div>
        <div class="flex mb-4">
            <div style="min-width: 9rem; margin-right: 1rem">
                <label class="{{ $label }}">Authentication</label>
                <select wire:model.live="authProtocol" class="{{ $input }}">
                    <option value="">none</option>
                    @foreach (\App\Services\Snmp\PhpSnmpClient::authProtocols() as $p)<option value="{{ $p }}">{{ $p }}</option>@endforeach
                </select>
            </div>
            <div class="w-full">
                <label class="{{ $label }}">Authentication password</label>
                <input type="password" wire:model="authPassword" class="{{ $input }}" autocomplete="new-password"
                       placeholder="{{ ($stored['auth_password'] ?? false) ? 'leave empty to keep the stored password' : 'at least 8 characters' }}">
                @error('authPassword') <span class="text-neg text-sm">{{ $message }}</span> @enderror
            </div>
        </div>
        <div class="flex mb-4">
            <div style="min-width: 9rem; margin-right: 1rem">
                <label class="{{ $label }}">Privacy</label>
                <select wire:model.live="privProtocol" class="{{ $input }}">
                    <option value="">none</option>
                    @foreach (\App\Services\Snmp\PhpSnmpClient::PRIV_PROTOCOLS as $p)<option value="{{ $p }}">{{ $p }}</option>@endforeach
                </select>
            </div>
            <div class="w-full">
                <label class="{{ $label }}">Privacy password</label>
                <input type="password" wire:model="privPassword" class="{{ $input }}" autocomplete="new-password"
                       placeholder="{{ ($stored['priv_password'] ?? false) ? 'leave empty to keep the stored password' : 'at least 8 characters' }}">
                @error('privPassword') <span class="text-neg text-sm">{{ $message }}</span> @enderror
            </div>
        </div>
    @endif

    <div class="mb-4">
        <label class="{{ $label }}">Lookup method</label>
        <select wire:model="method" class="{{ $input }}">
            <option value="auto">automatic (tries all{{ ($stored['detected'] ?? null) ? ', last worked: '.\App\Services\SwitchPortFinder::METHODS[$stored['detected']] : '' }})</option>
            @foreach (\App\Services\SwitchPortFinder::METHODS as $key => $title)<option value="{{ $key }}">{{ $title }}</option>@endforeach
        </select>
    </div>

    <div class="mb-4 border-t border-pline pt-4">
        <div class="font-bold">Write access (PoE restart)</div>
        <p class="text-sm text-fg-muted mb-3">Lets cmprovision switch a module's PoE port off and on again. Empty: no PoE restarts.</p>
        @if ($version === '2c')
            <label class="{{ $label }}">Write community</label>
            <input type="password" wire:model="writeCommunity" class="{{ $input }}" autocomplete="new-password"
                   placeholder="{{ ($stored['write_community'] ?? false) ? 'leave empty to keep the stored write community' : 'empty: no PoE restarts' }}">
            @error('writeCommunity') <span class="text-neg text-sm">{{ $message }}</span> @enderror
        @else
            <div class="mb-4">
                <label class="{{ $label }}">Write user</label>
                <input type="text" wire:model="writeUser" class="{{ $input }}" placeholder="empty: no PoE restarts">
                @error('writeUser') <span class="text-neg text-sm">{{ $message }}</span> @enderror
            </div>
            <div class="flex mb-4">
                <div style="min-width: 9rem; margin-right: 1rem">
                    <label class="{{ $label }}">Authentication</label>
                    <select wire:model.live="writeAuthProtocol" class="{{ $input }}">
                        <option value="">none</option>
                        @foreach (\App\Services\Snmp\PhpSnmpClient::authProtocols() as $p)<option value="{{ $p }}">{{ $p }}</option>@endforeach
                    </select>
                </div>
                <div class="w-full">
                    <label class="{{ $label }}">Authentication password</label>
                    <input type="password" wire:model="writeAuthPassword" class="{{ $input }}" autocomplete="new-password"
                           placeholder="{{ ($stored['write_auth_password'] ?? false) ? 'leave empty to keep the stored password' : 'at least 8 characters' }}">
                    @error('writeAuthPassword') <span class="text-neg text-sm">{{ $message }}</span> @enderror
                </div>
            </div>
            <div class="flex">
                <div style="min-width: 9rem; margin-right: 1rem">
                    <label class="{{ $label }}">Privacy</label>
                    <select wire:model.live="writePrivProtocol" class="{{ $input }}">
                        <option value="">none</option>
                        @foreach (\App\Services\Snmp\PhpSnmpClient::PRIV_PROTOCOLS as $p)<option value="{{ $p }}">{{ $p }}</option>@endforeach
                    </select>
                </div>
                <div class="w-full">
                    <label class="{{ $label }}">Privacy password</label>
                    <input type="password" wire:model="writePrivPassword" class="{{ $input }}" autocomplete="new-password"
                           placeholder="{{ ($stored['write_priv_password'] ?? false) ? 'leave empty to keep the stored password' : 'at least 8 characters' }}">
                    @error('writePrivPassword') <span class="text-neg text-sm">{{ $message }}</span> @enderror
                </div>
            </div>
        @endif
        @if (($stored['write_community'] ?? false) || $writeUser !== '')
            <button type="button" wire:click="forgetWrite" wire:confirm="Remove the write access? PoE restarts stop working."
                    class="cmp-btn cmp-btn-danger cmp-btn-soft cmp-btn-small mt-3">Remove write access</button>
        @endif
    </div>

    @if ($editingDisabled)
        <p class="text-sm text-fg-muted mb-3">Polling is disabled. Save changes without contacting this switch.</p>
    @else
        <button wire:click="test()" wire:loading.attr="disabled" class="cmp-btn cmp-btn-secondary">Test</button>
        <button wire:click="checkWrite()" wire:loading.attr="disabled" class="cmp-btn cmp-btn-secondary ml-2">Check write access</button>
    @endif
    <button wire:click="save()" wire:loading.attr="disabled" class="cmp-btn ml-2">Save</button>
    <button type="button" wire:click="cancel" class="cmp-btn cmp-btn-secondary ml-2">Cancel</button>
    <span wire:loading wire:target="test,checkWrite,save" class="text-sm text-fg-muted ml-2">{{ $editingDisabled ? 'Saving…' : 'Asking the switch…' }}</span>
    </div>
    @endif

    @if ($result)
        <div class="mt-4 text-sm">
            @if ($result['name'] || $result['mac'])
                <div class="mb-2">The switch calls itself <span class="font-semibold">{{ $result['name'] ?? 'nothing' }}</span>@if ($result['mac']), base MAC <span class="font-mono">{{ $result['mac'] }}</span>@endif.</div>
            @endif
            @if ($result['method'])
                <div class="mb-2">MAC table read with <span class="font-semibold">{{ $result['method'] }}</span>: {{ count($result['rows']) }} addresses.</div>
            @endif
            @if ($result['rows'])
                <div class="cmp-card-scroll">
                    <table class="cmp-table mb-2">
                        <thead><tr>
                            <th>Port</th><th>MAC</th>
                            <th>VLAN</th><th>Module</th>
                        </tr></thead>
                        <tbody>
                        @foreach ($result['rows'] as $row)
                            <tr>
                                <td >{{ $row['port'] }}</td>
                                <td class="font-mono">{{ $row['mac'] }}</td>
                                <td >{{ $row['vlan'] }}</td>
                                <td class="font-mono">{{ $row['serial'] }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            <div class="text-xs text-fg-muted">
                @foreach ($result['tried'] as $method => $answer)
                    <div>{{ $method }}: {{ $answer }}</div>
                @endforeach
            </div>
        </div>
    @endif

    @include('livewire.switch-snmp-hints')
</x-settings-card>
