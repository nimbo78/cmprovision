<x-serial-remote-editor :editor="$editor" :title="$existing ? 'Edit remote port' : 'Add remote port'">
    <form class="sc-editor-fields" id="sc-form-{{ $editor }}" method="post" action="{{ route('serial-console.remote-access.save') }}" data-sc-port-form>
        @csrf
        <input type="hidden" name="action" value="save-port">
        <input type="hidden" name="revision" value="{{ $state['revision'] }}">
        <input type="hidden" name="saved_adapter" value="{{ $entry['adapter'] ?? '' }}">
        <label class="sc-field">
            USB cable
            <select class="cmp-field" name="adapter" required>
                @if ($existing)
                    <option value="{{ $entry['adapter'] }}">{{ $attached[$entry['adapter']]['choice'] ?? $entry['adapter'].' · disconnected' }}</option>
                @endif
                @foreach ($candidates as $id => $cable)
                    <option value="{{ $id }}">{{ $cable['choice'] }}</option>
                @endforeach
            </select>
        </label>
        <div class="sc-field-pair">
            <label class="sc-field">
                Protocol
                <select class="cmp-field" name="protocol">
                    <option value="ssh" @selected($entry['protocol'] === 'ssh')>SSH</option>
                    <option value="raw" @selected($entry['protocol'] === 'raw')>Raw TCP</option>
                </select>
            </label>
            <label class="sc-field">
                TCP port
                <input class="cmp-field" name="port" type="number" min="1024" max="65535" value="{{ $entry['port'] }}" required>
            </label>
        </div>
        <label class="sc-field">
            Idle timeout (min)
            <input class="cmp-field" name="idle_timeout_minutes" type="number" min="1" step="1" value="{{ $entry['idle_timeout_minutes'] ?? 30 }}" required>
        </label>
        <fieldset class="sc-editor-fields" data-sc-auth>
            <legend>SSH authentication</legend>
            <p class="sc-help">SSH user <code>console</code>. Set a password, add public keys, or use both.</p>
            <label class="sc-field">OpenSSH Ed25519 public keys, one per line
                <textarea class="cmp-field" rows="3" maxlength="8192" name="keys" spellcheck="false">{{ implode("\n", $entry['ssh_keys'] ?? []) }}</textarea>
            </label>
            <label class="sc-field">New SSH password
                <input class="cmp-field" name="password" type="password" minlength="12" maxlength="128" autocomplete="new-password">
            </label>
            @if ($entry['has_password'] ?? false)
                <label class="sc-remote-toggle" data-sc-keep><input type="checkbox" name="keep_password" value="1" checked> Keep saved SSH password</label>
            @endif
        </fieldset>
        <p class="sc-help" data-sc-raw>Raw TCP sends serial traffic in clear text. Use a trusted management network.</p>
        <details class="sc-remote-disclosure">
            <summary>Serial line · {{ $entry['baud'] }} baud · {{ strtoupper($entry['frame']) }}</summary>
            <div class="sc-remote-disclosure-body sc-field-pair">
                <label class="sc-field">Baud rate
                    <select class="cmp-field" name="baud">
                        @foreach ([9600, 19200, 38400, 57600, 115200] as $baud)
                            <option value="{{ $baud }}" @selected($entry['baud'] == $baud)>{{ $baud }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="sc-field">Format
                    <select class="cmp-field" name="frame">
                        @foreach (['8n1', '8n2', '7e1', '8e1', '7o1', '8o1'] as $frame)
                            <option value="{{ $frame }}" @selected($entry['frame'] === $frame)>{{ strtoupper($frame) }}</option>
                        @endforeach
                    </select>
                </label>
            </div>
        </details>
        @if (!$saved)
            <fieldset class="sc-editor-fields"><legend>Network access for all ports</legend>
                @include('partials.serial-remote-network-fields')
            </fieldset>
        @endif
        @if ($state['active'])<p>Applying changes can close active network console sessions.</p>@endif
    </form>
    @if ($existing && count($ports) > 1)
        <details class="sc-remote-disclosure sc-sheet-danger">
            <summary>Remove port…</summary>
            <form class="sc-remote-disclosure-body" method="post" action="{{ route('serial-console.remote-access.save') }}">
                @csrf
                <input type="hidden" name="revision" value="{{ $state['revision'] }}">
                <input type="hidden" name="action" value="remove-port">
                <input type="hidden" name="saved_adapter" value="{{ $entry['adapter'] }}">
                <p>Remove TCP {{ $entry['port'] }} for {{ $entry['adapter'] }}?</p>
                <button class="cmp-btn cmp-btn-danger">Confirm removal</button>
            </form>
        </details>
    @endif
    <x-slot name="submit"><button class="cmp-btn" type="submit" form="sc-form-{{ $editor }}">{{ $existing ? 'Save port' : 'Add port' }}</button></x-slot>
</x-serial-remote-editor>
