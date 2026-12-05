<label class="sc-field">
    Management address
    <select class="cmp-field" name="bind" required>
        <option value="">Choose an address</option>
        @if ($selected && !$knownBinding)
            <option value="{{ $selected }}" selected>{{ $pair['address'] }} · {{ $pair['interface'] }} · unavailable</option>
        @endif
        @foreach ($bindings as $bind)
            @php($value = $bind['interface'].'|'.$bind['address'])
            <option value="{{ $value }}" @selected($selected === $value)>{{ $bind['address'] }} · {{ $bind['interface'] }}</option>
        @endforeach
    </select>
    @if (($state['binding']['source'] ?? null) === 'cmprovision')
        <input type="hidden" name="inherited" value="1" data-sc-inherited="{{ $selected }}">
        <span class="sc-help">Suggested by cmprovision</span>
    @endif
</label>
<label class="sc-field">
    Allowed client IPv4 addresses
    <textarea class="cmp-field" name="clients" rows="3" maxlength="2048" spellcheck="false"
              placeholder="192.0.2.10" required>{{ implode(', ', $saved['clients'] ?? []) }}</textarea>
    <span class="sc-help">Enter up to 32 addresses, CIDR prefixes (192.0.2.0/24) or ranges (192.0.2.40-192.0.2.49), separated by commas or new lines. The station always excludes the provisioning and Rescue AP networks.</span>
</label>
<label class="sc-remote-toggle">
    <input type="checkbox" name="enabled" value="1" @checked($state['active'] || $state['enabled'])>
    Enable access and start at boot
</label>
