@php
    $sheet = 'vault-switch-'.$target['id'];
    $name = $switch?->hostname() ?? $target['address'];
    $observation = $target['observation'] ?? null;
    $partial = $target['result'] === 'partial' ? ($target['partial'] ?? null) : null;
    $last = $observation ?? $partial;
    $poll = match ($target['result']) {
        'ok' => 'Successful', 'pending' => 'Awaiting poll', 'partial' => 'Partial read',
        'key_changed' => 'Host key changed', 'unreachable' => 'Unreachable',
        'authentication_rejected' => 'Authentication rejected', 'username_required' => 'Username required',
        'inventory_unavailable' => 'Inventory unavailable', default => str_replace('_', ' ', $target['result']),
    };
    $addressChanged = $switch && inet_pton($switch->host) !== inet_pton($target['address']);
    $review = !$target['approved'] || $addressChanged || $target['result'] === 'key_changed';
    $status = match (true) {
        $switch && !$switch->enabled => 'Disabled in Settings',
        !$switch => 'Switch unregistered', $addressChanged => 'Address changed', !$target['approved'] => 'Review enrolment',
        $target['result'] === 'key_changed' => $poll,
        ($account['paused'] ?? false) => 'SSH paused',
        $target['result'] === 'ok' && ($target['next_check'] ?? 0) >= time() => 'Up to date',
        $target['result'] === 'ok' => 'Last read succeeded',
        default => $poll,
    };
@endphp
<div class="sc-account-row">
    <div>
        <div class="sc-row-title">
            <strong>{{ $name }}</strong>
            <span class="sc-status" data-state="{{ $status === 'Up to date' ? 'connected' : (in_array($status, ['Awaiting poll', 'Last read succeeded', 'Disabled in Settings']) ? 'waiting' : 'busy') }}">{{ $status }}</span>
        </div>
        @if ($last)
            <p>{{ implode(' · ', array_filter([$last['model'] ?? '', $last['device_serial'] ?? ''])) ?: 'No model or serial reported' }}</p>
            <p>{{ $observation ? 'Last read' : 'Last partial read' }}
                <time datetime="{{ date(DATE_ATOM, $last['observed_at']) }}">{{ date('d M · H:i', $last['observed_at']) }}</time>
            </p>
        @else
            <p>No inventory yet</p>
        @endif
    </div>
    <button type="button" class="cmp-btn cmp-btn-secondary" data-vault-open="{{ $sheet }}" aria-haspopup="dialog" aria-label="Details for {{ $name }}">
        @include('partials.serial-vault-icon', ['name' => 'info']) Details
    </button>
</div>
<dialog class="sc-sheet" id="{{ $sheet }}" aria-labelledby="{{ $sheet }}-title">
    @include('partials.serial-vault-heading', ['context' => 'SSH inventory', 'title' => $name])
    <div class="sc-sheet-body sc-vault-fields">
        <dl class="sc-kv">
            <dt>Inventory</dt><dd>{{ $status }}</dd>
            <dt>Last poll</dt><dd>{{ $poll }} @if (isset($target['checked_at'])) · {{ date('Y-m-d H:i:s T', $target['checked_at']) }} @endif</dd>
            <dt>Enrolled address</dt><dd>{{ $target['address'] }}</dd>
            @if ($addressChanged) <dt>Registered address</dt><dd>{{ $switch->host }}</dd> @endif
            <dt>SSH port</dt><dd>{{ $target['port'] }}</dd>
            <dt>Account</dt><dd>{{ $account['label'] ?? 'Unavailable' }}</dd>
            @if ($target['username'] ?? '') <dt>Username override</dt><dd>{{ $target['username'] }}</dd> @endif
            <dt>Saved host key</dt><dd><code>{{ $target['pin'] }}</code></dd>
        </dl>
        @if ($review && $switch)
            <p class="sc-help">Verify this switch’s current host key through its console or trusted inventory before saving the enrolment again.</p>
        @endif
        @foreach (['Partial read' => $partial, 'Last successful read' => $observation] as $heading => $read)
            @if ($read)
                <section class="sc-vault-fields">
                    <h3>{{ $heading }}</h3>
                    <dl class="sc-kv">
                        @foreach (['hostname' => 'Hostname', 'model' => 'Model', 'version' => 'Version', 'device_serial' => 'Device serial'] as $field => $label)
                            @if ($read[$field] ?? '') <dt>{{ $label }}</dt><dd>{{ $read[$field] }}</dd> @endif
                        @endforeach
                        <dt>Read via SSH</dt><dd>{{ date('Y-m-d H:i:s T', $read['observed_at']) }}</dd>
                    </dl>
                </section>
            @endif
        @endforeach
        @if ($account['paused'] ?? false)
            <form method="post" class="sc-vault-fields" action="{{ route('serial-console.accounts.change', 'resume') }}">
                @csrf
                <input type="hidden" name="id" value="{{ $account['id'] }}">
                <p>SSH polling is paused for every switch using {{ $account['label'] }}.</p>
                <div><button type="submit" class="cmp-btn cmp-btn-secondary">Resume SSH polling for this account</button></div>
            </form>
        @endif
    </div>
    <footer class="sc-sheet-foot">
        @if ($switch && $profiles->isNotEmpty())
            <button type="button" class="cmp-btn cmp-btn-secondary" data-vault-open="vault-enrol" aria-haspopup="dialog"
                    data-id="{{ $target['id'] }}" data-label="{{ $name }}" data-address="{{ $switch->host }}" data-port="{{ $target['port'] }}"
                    data-profile="{{ $target['profile'] }}" data-username="{{ $target['username'] ?? '' }}">
                {{ $review ? 'Reverify host key' : 'Edit enrolment' }}
            </button>
        @else
            <button type="button" class="cmp-btn cmp-btn-secondary sc-sheet-danger" data-vault-open="vault-remove" data-kind="enrolment"
                    data-id="{{ $target['id'] }}" data-label="{{ $name }}" aria-haspopup="dialog">Remove enrolment…</button>
        @endif
        <button type="button" class="cmp-btn cmp-btn-secondary" data-vault-close>Close</button>
    </footer>
</dialog>
