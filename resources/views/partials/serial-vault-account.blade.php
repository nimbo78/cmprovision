<dialog class="sc-sheet" id="vault-account" aria-labelledby="vault-account-title">
    @include('partials.serial-vault-heading', ['sheet' => 'vault-account', 'context' => 'Saved accounts', 'title' => 'Add account'])
    <div class="sc-sheet-body sc-vault-fields">
        <form method="post" id="vault-account-form" class="sc-vault-fields" data-seal="profile" action="{{ route('serial-console.accounts.change', 'profile') }}">
            @csrf
            <input type="hidden" name="id" disabled>
            <label class="sc-field">Account name <input class="cmp-field" name="label" required maxlength="80" data-vault-focus></label>
            <label class="sc-field">Device username <input class="cmp-field" name="username" maxlength="128" autocomplete="off"></label>
            <label class="sc-field"><span id="vault-password-label">Device password</span>
                <input class="cmp-field" type="password" data-password maxlength="512" autocomplete="new-password" required>
            </label>
            <label class="sc-remote-toggle" id="vault-account-default"><input type="checkbox" name="default" value="1"> Use as default</label>
            <p class="sc-help" id="vault-is-default" hidden>Default account</p>
            <p class="sc-remote-notice" data-state="error" role="alert" data-vault-error hidden></p>
        </form>
        <form method="post" id="vault-resume" class="sc-vault-fields" action="{{ route('serial-console.accounts.change', 'resume') }}" hidden>
            @csrf
            <input type="hidden" name="id">
            <p>SSH polling is paused for every switch using this account.</p>
            <div><button type="submit" class="cmp-btn cmp-btn-secondary">Resume SSH polling</button></div>
        </form>
        <p class="sc-help" id="vault-account-in-use" hidden>To remove this account, reassign or remove the switch enrolments that use it.</p>
    </div>
    <footer class="sc-sheet-foot">
        <button type="button" class="cmp-btn cmp-btn-secondary sc-sheet-danger" id="vault-account-remove" data-vault-open="vault-remove" data-kind="account" aria-haspopup="dialog" hidden>Remove account…</button>
        <button type="button" class="cmp-btn cmp-btn-secondary" data-vault-close>Cancel</button>
        <button type="submit" class="cmp-btn" form="vault-account-form" data-seal-submit disabled>Save account</button>
    </footer>
</dialog>
