<x-settings-card title="NetBox" id="netbox" description="Configure device links, CSV export and sync after provisioning.">
    <x-slot name="help">
        On the CMs page, <strong>Export for NetBox</strong> gives CSV files of the modules that finished (the ones in the list on the screen):
        the devices, their interfaces and, for NetBox 4.2 and newer, the MAC addresses. In NetBox open Devices → Import, paste or choose the
        devices file, then the same for the interfaces and the MAC addresses, in this order. The site, role, manufacturer and device type
        must be there before: NetBox refuses a device whose site or type it does not know. A module is called by its host name when it has a
        plain one that no other module has, and <code>cm-</code> and its MAC address without the colons otherwise. The serial is the lowercase Ethernet MAC without separators.
    </x-slot>

    @if ($notice)
        <div class="rounded px-4 py-2 mb-4 text-sm font-semibold bg-pos-bg text-pos" role="status">{{ $notice }}</div>
    @endif

    <div class="mb-4 pb-4 border-b border-line">
        <label for="netbox-domain" class="block text-sm font-bold mb-2">NetBox domain <span class="font-normal text-fg-muted">(optional)</span></label>
        <input id="netbox-domain" type="text" wire:model="domain" maxlength="72" placeholder="netbox.example.org"
               class="cmp-field w-full sm:max-w-sm" autocomplete="off" autocapitalize="none" spellcheck="false">
        @error('domain') <p role="alert" class="text-neg text-sm mt-1">{{ $message }}</p> @enderror
        <p class="text-sm text-fg-muted mt-2">Device links use HTTPS. After changing the domain, enable QR links in <a class="text-link hover:underline" href="{{ route('labels') }}">Labels</a>. CSV export works without a domain.</p>
    </div>
    <h3 class="font-bold mb-3">NetBox export</h3>
    <div class="grid gap-4 sm:grid-cols-2">
        @foreach (['site' => 'Site', 'role' => 'Device role', 'manufacturer' => 'Manufacturer', 'device_type' => 'Device type (model)', 'interface' => 'Interface name', 'interface_type' => 'Interface type'] as $field => $label)
            <div>
                <label for="netbox-{{ $field }}" class="block text-fg text-sm font-bold mb-2">{{ $label }}</label>
                <input id="netbox-{{ $field }}" type="text" wire:model="{{ $field }}" maxlength="100" class="cmp-field w-full">
                @error($field) <span class="text-neg text-sm">{{ $message }}</span> @enderror
            </div>
        @endforeach
        <div>
            <label for="netbox-status" class="block text-fg text-sm font-bold mb-2">Status (CSV only)</label>
            <select id="netbox-status" wire:model="status" class="cmp-field w-full">
                @foreach ($statuses as $value)
                    <option value="{{ $value }}">{{ $value }}</option>
                @endforeach
            </select>
            @error('status') <span class="text-neg text-sm">{{ $message }}</span> @enderror
        </div>
        <div>
            <label for="netbox-mac-style" class="block text-fg text-sm font-bold mb-2">Version of NetBox</label>
            <select id="netbox-mac-style" wire:model="mac_style" class="cmp-field w-full">
                @foreach ($macStyles as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </select>
            @error('mac_style') <span class="text-neg text-sm">{{ $message }}</span> @enderror
        </div>
    </div>
    <div class="mt-4 pt-4 border-t border-line">
        <h3 class="font-bold mb-2">Sync after Done</h3>
        <p class="text-sm mb-2">
            @switch($syncMode)
                @case('preview')
                    <strong>Preview only.</strong> Check the module log for proposed changes. Nothing is written to NetBox.
                    @break
                @case('write')
                    <strong>Live sync.</strong> Each enabled project can create or update devices in NetBox.
                    @break
                @case('unavailable')
                    <strong class="text-warn">Sync paused.</strong> Check the saved domain, API host and token on this station.
                    @break
                @default
                    <strong>Sync off.</strong> Rules take effect once API access is enabled on this station.
            @endswitch
        </p>
        <p class="text-sm text-fg-muted mb-3">Choose a target status per project. New devices use the site, role, manufacturer and model above.
            Existing devices keep all fields except the status and the host name reported by a successful OS check.</p>
        <div class="grid gap-4 sm:grid-cols-2">
            @forelse ($projects as $id => $name)
                <div wire:key="netbox-project-{{ $id }}">
                    <label class="block text-fg text-sm font-bold mb-2" for="netbox-project-{{ $id }}">{{ $name }}</label>
                    <select class="cmp-field w-full" id="netbox-project-{{ $id }}" wire:model="projectStatus.{{ $id }}">
                        <option value="off">Off</option>
                        @foreach ($statuses as $value)
                            <option value="{{ $value }}">{{ $value }}</option>
                        @endforeach
                    </select>
                    @error("projectStatus.$id") <span class="text-neg text-sm">{{ $message }}</span> @enderror
                </div>
            @empty
                <p class="text-sm text-fg-muted">Add a project to configure a sync rule.</p>
            @endforelse
        </div>
        @error('projectStatus') <p role="alert" class="text-neg text-sm mt-1">{{ $message }}</p> @enderror
    </div>
    <div class="mt-4">
        <button type="button" wire:click="save" class="cmp-btn cmp-btn-secondary">Save</button>
        <button type="button" wire:click="useDefaults" class="cmp-btn cmp-btn-secondary ml-2">Defaults</button>
    </div>
</x-settings-card>
