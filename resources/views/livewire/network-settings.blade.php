<x-settings-card :title="$section === 'role' ? 'Stand role' : 'Ethernet and VLAN profiles'" id="network-profiles" description="Connections, addressing, DNS and routes."
    :bare="$section !== 'all'" wire:loading.attr="data-wizard-saving">
    @if ($section !== 'all')<x-confirm-password-dialog />@endif
    @if ($section === 'all')
    <x-slot name="help">
        Changes are temporary until confirmed. If access is lost, the provisioner restores the previous profile automatically.
        The interface carrying the provisioning network is protected and cannot be edited here.
        @can('manage-serial-console')
            <a class="text-link" href="{{ route('serial-console.remote-access') }}">Remote console access</a>
        @endcan
    </x-slot>
    @endif
    @if ($notice)
        <div class="rounded px-4 py-2 mb-4 text-sm {{ $noticeIsError ? 'bg-neg-bg text-neg' : 'bg-pos-bg text-pos' }}" role="status">{{ $notice }}</div>
    @endif
    <x-wizard-disclosure title="Ethernet profiles" :enabled="$section === 'management' && $available && !$statusError && !($pending['pending'] ?? false)"
        :value="implode(', ', array_column($profiles ?? [], 'device'))" :open="(bool) $importedDraft">
    @if ($importedDraft && $available && !($pending['pending'] ?? false))
        <div id="network-import-form" data-wizard-form data-wizard-editor="closed" class="border border-pline rounded p-3 mb-4">
            <h3 class="font-bold">Imported network draft: {{ $importedDraft['data']['name'] }}</h3>
            <p class="text-sm text-fg-muted my-2">Receiving interface {{ $importedDraft['interface']['device'] }}.
                Select its saved profile to load the imported values into the editor. Create a disconnected Ethernet profile below if needed; create a missing VLAN in the VLAN section first.</p>
            <label for="import-target-profile" class="block text-sm font-bold mb-1">Receiving profile</label>
            <select id="import-target-profile" wire:model="importTarget" class="cmp-field w-full">
                <option value="">Choose a saved profile</option>
                @foreach ($savedProfiles ?? [] as $profile)
                    @if ($profile['device'] === $importedDraft['interface']['device'] && $profile['type'] === $importedDraft['data']['type'])
                        <option value="{{ $profile['uuid'] }}">{{ $profile['name'] }} · {{ $profile['device'] }}</option>
                    @endif
                @endforeach
            </select>
            <button type="button" class="cmp-btn cmp-btn-secondary mt-2" wire:click="loadImportedDraft" wire:loading.attr="disabled">Load draft into editor</button>
            <button type="button" class="cmp-btn cmp-btn-secondary mt-2" wire:click="discardDraft('network-import-form')" wire:loading.attr="disabled">Discard selection</button>
        </div>
    @endif
    @if (!$available)
        <p class="text-sm text-fg-muted">Network profile editing is unavailable on this system.</p>
    @elseif ($statusError)
        <p class="text-sm text-neg">{{ $statusError }}</p>
    @elseif ($pending['pending'] ?? false)
        @include('livewire.wizard.network-pending')
    @elseif ($device !== null)
        <div id="network-profile-editor" data-wizard-form data-wizard-editor="open">
        <div class="mb-3">
            <h3 class="font-bold">Edit {{ $device ?: 'saved profile' }}</h3>
            <p class="text-sm text-fg-muted">Reconnect using the new address and confirm within about two minutes; otherwise the change rolls back.</p>
            @if ($editingSaved && $device === '')
                <label for="edit-activation-device" class="block text-sm font-bold mt-3 mb-1">Ethernet interface</label>
                <select id="edit-activation-device" wire:model="activationDevice" class="cmp-field">
                    <option value="">Choose an interface</option>
                    @foreach ($ethernetDevices ?? [] as $interface)<option value="{{ $interface }}">{{ $interface }}</option>@endforeach
                </select>
            @endif
        </div>
        @foreach (['ipv4' => 'IPv4', 'ipv6' => 'IPv6'] as $family => $label)
            <fieldset class="border-t border-pline pt-4 mt-4">
                <legend class="font-bold">{{ $label }}</legend>
                <div class="grid gap-3 md:grid-cols-2">
                    <div><label for="{{ $family }}-method" class="block text-sm font-bold mb-1">Address assignment</label>
                        <select id="{{ $family }}-method" class="cmp-field w-full" wire:model="{{ $family }}.method">
                            <option value="auto">Automatic</option><option value="manual">Static</option>
                            @if ($family === 'ipv6') <option value="dhcp">DHCPv6</option><option value="ignore">Ignore</option> @endif
                            <option value="link-local">Link-local</option><option value="disabled">Disabled</option>
                        </select>
                        @error($family.'.method') <p class="text-neg text-sm">{{ $message }}</p> @enderror</div>
                    <div><label for="{{ $family }}-gateway" class="block text-sm font-bold mb-1">Gateway</label>
                        <input id="{{ $family }}-gateway" class="cmp-field w-full" wire:model="{{ $family }}.gateway" placeholder="Optional">
                        @error($family.'.gateway') <p class="text-neg text-sm">{{ $message }}</p> @enderror</div>
                    <div><label for="{{ $family }}-addresses" class="block text-sm font-bold mb-1">Addresses / prefix</label>
                        <textarea id="{{ $family }}-addresses" class="cmp-field w-full" rows="2" wire:model="{{ $family }}.addresses" placeholder="One address per line"></textarea>
                        @error($family.'.addresses') <p class="text-neg text-sm">{{ $message }}</p> @enderror</div>
                    <div><label for="{{ $family }}-dns" class="block text-sm font-bold mb-1">DNS servers</label>
                        <textarea id="{{ $family }}-dns" class="cmp-field w-full" rows="2" wire:model="{{ $family }}.dns" placeholder="One server per line"></textarea>
                        @error($family.'.dns') <p class="text-neg text-sm">{{ $message }}</p> @enderror</div>
                    <div><label for="{{ $family }}-routes" class="block text-sm font-bold mb-1">Routes</label>
                        <textarea id="{{ $family }}-routes" class="cmp-field w-full font-mono text-sm" rows="3" wire:model="{{ $family }}.routes" placeholder="Prefix via gateway metric N"></textarea>
                        <p class="text-xs text-fg-muted mt-1">One route per line. Optional attributes: table=100, mtu=1500, src=address, onlink=true, type=blackhole.</p>
                        @error($family.'.routes') <p class="text-neg text-sm">{{ $message }}</p> @enderror</div>
                    <div><label for="{{ $family }}-metric" class="block text-sm font-bold mb-1">Default route metric</label>
                        <input id="{{ $family }}-metric" type="number" min="-1" class="cmp-field w-full" wire:model="{{ $family }}.route_metric">
                        <p class="text-xs text-fg-muted mt-1">−1 uses NetworkManager's default metric.</p>
                        @error($family.'.route_metric') <p class="text-neg text-sm">{{ $message }}</p> @enderror</div>
                    <div><label for="{{ $family }}-table" class="block text-sm font-bold mb-1">Routing table</label>
                        <input id="{{ $family }}-table" type="number" min="0" max="4294967295" class="cmp-field w-full" wire:model="{{ $family }}.route_table">
                        <p class="text-xs text-fg-muted mt-1">0 uses the system default. A separate table needs a matching routing rule.</p>
                        @error($family.'.route_table') <p class="text-neg text-sm">{{ $message }}</p> @enderror</div>
                    <div><label for="{{ $family }}-dns-search" class="block text-sm font-bold mb-1">DNS search and routing domains</label>
                        <textarea id="{{ $family }}-dns-search" class="cmp-field w-full" rows="2" wire:model="{{ $family }}.dns_search" placeholder="example.internal"></textarea>
                        <p class="text-xs text-fg-muted mt-1">One domain per line. Prefix with ~ for DNS routing only; the system DNS resolver must support split DNS.</p>
                        @error($family.'.dns_search') <p class="text-neg text-sm">{{ $message }}</p> @enderror</div>
                    <div class="md:col-span-2"><label for="{{ $family }}-rules" class="block text-sm font-bold mb-1">Routing rules</label>
                        <textarea id="{{ $family }}-rules" class="cmp-field w-full font-mono text-sm" rows="3" wire:model="{{ $family }}.routing_rules" placeholder="priority 100 from {{ $family === 'ipv4' ? '192.0.2.0/24' : 'fd42::/64' }} table 100"></textarea>
                        <p class="text-xs text-fg-muted mt-1">One rule per line, with a distinct priority and numeric table. Optional selectors: from, to, fwmark, iif, oif. Lower priority numbers run first.</p>
                        @error($family.'.routing_rules') <p class="text-neg text-sm">{{ $message }}</p> @enderror</div>
                </div>
                <div class="flex flex-wrap gap-4 mt-3 text-sm">
                    <label><input type="checkbox" wire:model="{{ $family }}.never_default"> Never use as the default route</label>
                    <label><input type="checkbox" wire:model="{{ $family }}.ignore_auto_dns"> Ignore automatic DNS</label>
                    <label><input type="checkbox" wire:model="{{ $family }}.ignore_auto_routes"> Ignore automatic routes</label>
                </div>
            </fieldset>
        @endforeach
        <div class="flex gap-2 mt-4">
            <x-confirms-password wire:then="apply"><button type="button" class="cmp-btn" wire:loading.attr="disabled">{{ $editingSaved ? 'Apply and connect temporarily' : 'Apply temporarily' }}</button></x-confirms-password>
            <button type="button" class="cmp-btn cmp-btn-secondary" wire:click="close">Cancel</button>
        </div>
        </div>
    @elseif ($section !== 'role' && $profiles === null)
        <p class="text-sm text-fg-muted">NetworkManager information is unavailable.</p>
    @elseif ($section !== 'role' && !$profiles)
        <p class="text-sm text-fg-muted">No active Ethernet or VLAN profiles.</p>
    @elseif ($section !== 'role')
        <div class="cmp-card-scroll"><table class="cmp-table">
            <thead><tr><th>Interface</th><th>Type</th><th>Profile</th><th></th></tr></thead>
            <tbody>
                @foreach ($profiles as $profile)
                    <tr wire:key="network-profile-{{ $profile['device'] }}">
                        <td>{{ $profile['device'] }}</td><td>{{ $profile['type'] === 'vlan' ? 'Tagged VLAN'.(isset($profile['vlan_id']) ? ' '.$profile['vlan_id'] : '') : 'Ethernet' }}</td>
                        <td>{{ collect($savedProfiles ?? [])->firstWhere('uuid', $profile['uuid'])['name'] ?? $profile['uuid'] }}</td>
                        <td><button type="button" class="cmp-btn cmp-btn-secondary cmp-btn-small"
                            wire:click="edit('{{ $profile['device'] }}', '{{ $profile['uuid'] }}')">Edit</button>
                            @if (($stand['device'] ?? null) !== $profile['device'])
                                <x-confirms-password wire:then="deactivate('{{ $profile['device'] }}', '{{ $profile['uuid'] }}')"><button type="button" class="cmp-btn cmp-btn-secondary cmp-btn-small" wire:loading.attr="disabled">Disconnect</button></x-confirms-password>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table></div>
    @endif
    @if ($section !== 'role' && $available && !$statusError && !($pending['pending'] ?? false) && $device === null && $savedProfiles !== null)
        @php($inactiveProfiles = collect($savedProfiles)->reject(fn ($p) => in_array($p['uuid'], array_column($profiles ?? [], 'uuid'), true)))
        @if ($inactiveProfiles->isNotEmpty())
            <div id="network-saved-form" data-wizard-form data-wizard-editor="closed" class="border-t border-pline mt-4 pt-4">
                <h3 class="font-bold mb-2">Saved connections</h3>
                <p class="text-sm text-fg-muted mb-3">Connect a saved profile or edit its IP settings before connecting. Connecting replaces the current profile on the same interface. Confirm within two minutes or the previous connection is restored.</p>
                @if ($inactiveProfiles->contains(fn ($p) => $p['device'] === ''))
                    <label for="activation-device" class="block text-sm font-bold mb-1">Ethernet interface for profiles without a binding</label>
                    <select id="activation-device" wire:model="activationDevice" class="cmp-field mb-3">
                        <option value="">Choose an interface</option>
                        @foreach ($ethernetDevices ?? [] as $interface)<option value="{{ $interface }}">{{ $interface }}</option>@endforeach
                    </select>
                @endif
                <div class="cmp-card-scroll"><table class="cmp-table">
                    <thead><tr><th>Profile</th><th>Interface</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($inactiveProfiles as $profile)
                            <tr wire:key="saved-network-{{ $profile['uuid'] }}">
                                <td>{{ $profile['name'] }}</td><td>{{ $profile['device'] ?: 'Not bound' }}</td>
                                <td><button type="button" class="cmp-btn cmp-btn-secondary cmp-btn-small" wire:click="edit('{{ $profile['device'] }}', '{{ $profile['uuid'] }}', true)">Edit</button>
                                    <x-confirms-password wire:then="activate('{{ $profile['uuid'] }}')"><button type="button" class="cmp-btn cmp-btn-secondary cmp-btn-small" wire:loading.attr="disabled">Connect</button></x-confirms-password>
                                    <x-confirms-password wire:then="deleteProfile('{{ $profile['uuid'] }}')"><button type="button" class="cmp-btn cmp-btn-danger cmp-btn-small" wire:loading.attr="disabled" x-on:click="if (!confirm('Delete this saved connection and its settings?')) $event.stopPropagation()">Delete saved profile</button></x-confirms-password></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table></div>
                <button type="button" class="cmp-btn cmp-btn-secondary cmp-btn-small mt-2" wire:click="discardDraft('network-saved-form')" wire:loading.attr="disabled">Discard interface selection</button>
            </div>
        @endif
        <div id="network-new-profile-form" data-wizard-form data-wizard-editor="closed" class="border-t border-pline mt-4 pt-4">
            <h3 class="font-bold mb-2">New Ethernet profile</h3>
            <p class="text-sm text-fg-muted mb-3">Create a disconnected profile, then edit its addresses and connect. Add tagged networks in the VLAN section.</p>
            <div class="flex flex-wrap items-end gap-2">
                <div><label for="new-network-device" class="block text-sm font-bold mb-1">Interface</label>
                    <select id="new-network-device" wire:model="newDevice" class="cmp-field">
                        <option value="">Choose an interface</option>
                        @foreach ($ethernetDevices ?? [] as $interface)<option value="{{ $interface }}">{{ $interface }}</option>@endforeach
                    </select></div>
                <div><label for="new-network-name" class="block text-sm font-bold mb-1">Profile name</label>
                    <input id="new-network-name" wire:model="newProfileName" class="cmp-field" maxlength="64" placeholder="Management uplink"></div>
                <x-confirms-password wire:then="createProfile"><button type="button" class="cmp-btn cmp-btn-secondary" wire:loading.attr="disabled">Create profile</button></x-confirms-password>
                <button type="button" class="cmp-btn cmp-btn-secondary" wire:click="discardDraft('network-new-profile-form')" wire:loading.attr="disabled">Discard draft</button>
            </div>
            @error('device') <p class="text-neg text-sm">{{ $message }}</p> @enderror
            @error('name') <p class="text-neg text-sm">{{ $message }}</p> @enderror
        </div>
    @endif
    @if ($section !== 'management' && $available && !$statusError && !($pending['pending'] ?? false) && $device === null && $stand !== null)
        <x-wizard-disclosure :enabled="$section === 'role'" title="Move provisioning interface" :value="$stand['device']">
        <div id="network-move-form" data-wizard-form data-wizard-editor="closed" @class(['border-t border-pline mt-4 pt-4' => $section === 'all'])>
            <h3 class="font-bold">Provisioning network</h3>
            <p class="text-sm text-fg-muted mt-1 mb-3">{{ $stand['address'] }}/16 is on {{ $stand['device'] }}. Move it to another active interface on the same Ethernet port. Configure the corresponding tagged or untagged VLAN on the switch first.</p>
            <div class="flex flex-wrap items-end gap-2">
                <div><label for="stand-target" class="block text-sm font-bold mb-1">Target interface</label>
                    <select id="stand-target" class="cmp-field" wire:model="standTarget">
                        <option value="">Choose an interface</option>
                        @foreach ($profiles ?? [] as $profile)
                            @if ($profile['device'] !== $stand['device'])
                                <option value="{{ $profile['uuid'] }}">{{ $profile['device'] }} · {{ $profile['type'] === 'vlan' ? 'VLAN '.($profile['vlan_id'] ?? '?') : 'untagged Ethernet' }}</option>
                            @endif
                        @endforeach
                    </select></div>
                <x-confirms-password wire:then="moveStand"><button type="button" class="cmp-btn" wire:loading.attr="disabled">Move temporarily</button></x-confirms-password>
                <button type="button" class="cmp-btn cmp-btn-secondary" wire:click="discardDraft('network-move-form')" wire:loading.attr="disabled">Discard selection</button>
            </div>
            <p class="text-sm text-fg-muted mt-2">DHCP/TFTP stays enabled or disabled as it was. Confirm the move after checking connectivity; otherwise it rolls back.</p>
        </div>
        </x-wizard-disclosure>
    @endif
    @if ($section !== 'management' && $available && !$statusError && !($pending['pending'] ?? false) && $device === null)
        <div id="network-role-form" data-wizard-form data-wizard-editor="{{ $roleForm ? 'open' : 'closed' }}" @class(['border-t border-pline mt-4 pt-4' => $section === 'all', 'mb-3' => $section === 'role'])>
            @if (!$roleForm)
                <button type="button" class="cmp-btn cmp-btn-secondary" wire:click="prepareStand" wire:loading.attr="disabled">Configure station role</button>
            @else
                <h3 class="font-bold mb-2">Station role and provisioning network</h3>
                <p class="text-sm text-fg-muted mb-3">Choose the connected Ethernet or VLAN profile for the stand. This uses static IPv4 settings: dynamic leases on that interface are removed; existing static management addresses are retained. Keep an independent management connection while checking the change.</p>
                <div class="grid gap-3 md:grid-cols-2">
                    <div><label for="role-profile" class="block text-sm font-bold mb-1">Interface</label>
                        <select id="role-profile" wire:model="roleProfile" class="cmp-field w-full">
                            <option value="">Choose a connected profile</option>
                            @foreach ($profiles ?? [] as $profile)
                                <option value="{{ $profile['uuid'] }}">{{ $profile['device'] }} · {{ $profile['type'] === 'vlan' ? 'VLAN '.($profile['vlan_id'] ?? '?') : 'untagged Ethernet' }}</option>
                            @endforeach
                        </select></div>
                    @if ($section === 'role')
                        <fieldset class="space-y-1"><legend class="text-sm font-bold mb-1">Role</legend>
                            @foreach (['primary' => 'Primary · serve DHCP/TFTP', 'secondary' => 'Secondary · monitor the stand', 'disabled' => 'Disabled · stop boot services'] as $value => $label)
                                <label class="flex items-center gap-2 py-1 text-sm">
                                    <input type="radio" name="wizard-stand-role" wire:model.live="stationRole" value="{{ $value }}"> {{ $label }}
                                </label>
                            @endforeach
                        </fieldset>
                    @else
                    <div><label for="station-role" class="block text-sm font-bold mb-1">Role</label>
                        <select id="station-role" wire:model.live="stationRole" class="cmp-field w-full">
                            <option value="primary">Primary · 172.20.0.1 · DHCP/TFTP enabled</option>
                            <option value="secondary">Secondary · 172.20.0.2 · DHCP/TFTP disabled</option>
                            <option value="disabled">Disable provisioning network and boot services</option>
                        </select></div>
                    @endif
                </div>
                @if ($stationRole === 'primary')
                    <label class="block text-sm mt-3"><input type="checkbox" wire:model="standUsb"> Enable USB boot service</label>
                    <label class="block rounded bg-warn-bg text-warn p-3 text-sm mt-3"><input type="checkbox" wire:model.live="standIsolated"> This is an isolated provisioning network with no other DHCP server.</label>
                    @if ($needsProject)<p class="text-sm text-warn mt-2">Activate a ready project before enabling primary DHCP/TFTP.</p>@endif
                @else
                    <p class="text-sm text-fg-muted mt-3">DHCP/TFTP and USB boot will be stopped and disabled. Use an independent management connection during this change.</p>
                @endif
                <p class="text-sm text-fg-muted mt-3">The address and services are temporary until confirmed. If access is lost, the previous address and service settings are restored automatically.</p>
                <div class="flex gap-2 mt-3">
                    <x-confirms-password wire:then="configureStand"><button type="button" class="cmp-btn" wire:loading.attr="disabled"
                        @disabled($section === 'role' && $stationRole === 'primary' && (!$standIsolated || $needsProject))>Apply role temporarily</button></x-confirms-password>
                    <button type="button" class="cmp-btn cmp-btn-secondary" wire:click="$set('roleForm', false)">Cancel</button>
                </div>
            @endif
        </div>
    @endif
    @if ($section !== 'management')
    <x-wizard-disclosure :enabled="$section === 'role'" title="Primary web address" value="Optional">
    <div id="reprovision-primary" data-wizard-form data-wizard-editor="closed" class="border-t border-pline mt-4 pt-4">
        <h3 class="font-bold mb-2">Current primary web address</h3>
        <p class="text-sm text-fg-muted mb-3">Optional on a secondary station: Re-provision opens this server, which supplies its active project at the next network boot. This does not change roles or enable DHCP/TFTP.</p>
        <div class="flex flex-wrap items-end gap-2">
            <div class="flex-1"><label for="primary-web-url" class="block text-sm font-bold mb-1">Primary HTTP/HTTPS address</label>
                <input id="primary-web-url" type="url" wire:model="primaryWebUrl" maxlength="512" placeholder="http://primary.local" class="cmp-field w-full"></div>
            <x-confirms-password wire:then="savePrimaryUrl"><button type="button" class="cmp-btn cmp-btn-secondary" wire:loading.attr="disabled">Save primary address</button></x-confirms-password>
            <button type="button" class="cmp-btn cmp-btn-secondary" wire:click="discardDraft('reprovision-primary')" wire:loading.attr="disabled">Discard edits</button>
        </div>
        @error('primaryWebUrl') <p class="text-neg text-sm mt-2">{{ $message }}</p> @enderror
    </div>
    </x-wizard-disclosure>
    @endif
    </x-wizard-disclosure>
</x-settings-card>
