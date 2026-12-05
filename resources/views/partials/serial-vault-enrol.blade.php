<dialog class="sc-sheet" id="vault-enrol" aria-labelledby="vault-enrol-title">
    @include('partials.serial-vault-heading', ['sheet' => 'vault-enrol', 'context' => 'SSH inventory', 'title' => 'Enrol switch'])
    <form method="post" id="vault-enrol-form" class="sc-sheet-body sc-vault-fields" action="{{ route('serial-console.accounts.change', 'enroll') }}">
        @csrf
        <label class="sc-field">Registered switch
            <select class="cmp-field" name="id" required data-vault-focus>
                @foreach ($available as $switch)
                    <option value="{{ $switch->id }}">{{ $switch->hostname() }} · {{ $switch->host }}</option>
                @endforeach
            </select>
        </label>
        <input type="hidden" name="id" disabled>
        <p id="vault-enrol-switch" hidden></p>
        <label class="sc-field">SSH port <input class="cmp-field" type="number" min="1" max="65535" name="port" value="22" required></label>
        <label class="sc-field">Account
            <select class="cmp-field" name="profile" required>
                @foreach ($profiles as $profile)
                    <option value="{{ $profile['id'] }}" @selected($vault['default'] === $profile['id'])>{{ $profile['label'] }}</option>
                @endforeach
            </select>
        </label>
        <label class="sc-field">Username override (optional) <input class="cmp-field" name="username" maxlength="128" autocomplete="off"></label>
        <label class="sc-field">Verified host key fingerprint
            <input class="cmp-field" name="pin" placeholder="SHA256:…" required autocomplete="off" spellcheck="false" aria-describedby="vault-pin-help">
        </label>
        <p class="sc-help" id="vault-pin-help">Verify this fingerprint on the switch console or in your trusted inventory.</p>
        <p class="sc-help" id="vault-enrol-history" hidden>Saving this enrolment starts a new SSH inventory record for this switch.</p>
    </form>
    <footer class="sc-sheet-foot">
        <button type="button" class="cmp-btn cmp-btn-secondary sc-sheet-danger" id="vault-enrol-remove" data-vault-open="vault-remove" data-kind="enrolment" aria-haspopup="dialog" hidden>Remove enrolment…</button>
        <button type="button" class="cmp-btn cmp-btn-secondary" data-vault-close>Cancel</button>
        <button type="submit" class="cmp-btn" form="vault-enrol-form">Save enrolment</button>
    </footer>
</dialog>
