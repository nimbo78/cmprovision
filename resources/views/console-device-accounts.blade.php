<x-app-layout title="Switch accounts">
    <link rel="stylesheet" href="{{ asset('css/serial-console.css') }}?v={{ @filemtime(public_path('css/serial-console.css')) }}">
    <div class="sc-page sc-remote" id="switch-accounts" data-nonce="{{ $form['nonce'] ?? '' }}" data-spki="{{ $form['spki'] ?? '' }}">
        <h1 class="sc-page-title">Serial console</h1>
        @include('partials.serial-console-nav', ['current' => 'accounts'])

        <div class="sc-settings-layout">
            @if (session('vaultNotice'))
                <p class="sc-remote-notice" data-state="success" role="status">{{ session('vaultNotice') }}</p>
            @endif
            @if (session('vaultError'))
                <p class="sc-remote-notice" data-state="error" role="alert">{{ session('vaultError') }}</p>
            @endif
            @if (!$confirmed)
                <form class="cmp-card sc-remote-card" method="post" action="{{ route('serial-console.accounts.confirm') }}">
                    @csrf
                    <h2>Confirm your web password</h2>
                    <label class="sc-field">Web password <input class="cmp-field" type="password" name="password" required autocomplete="current-password"></label>
                    <div><button type="submit" class="cmp-btn">Continue</button></div>
                </form>
            @elseif (!($vault['ok'] ?? false))
                <p class="sc-remote-notice" data-state="error" role="alert">{{ $vault['message'] }}</p>
            @elseif (!($form['ok'] ?? false))
                <p class="sc-remote-notice" data-state="error" role="alert">{{ $form['message'] ?? 'Reopen this page to get a new password form.' }}</p>
            @else
                @php
                    $unlocked = $vault['state'] === 'unlocked';
                    $newVault = $vault['state'] === 'uninitialized';
                    $action = $unlocked ? 'lock' : ($newVault ? 'initialize' : 'unlock');
                    $actionLabel = $unlocked ? 'Lock vault' : ($newVault ? 'Create vault' : 'Unlock vault');
                @endphp
                <section class="cmp-card sc-station-strip" aria-labelledby="vault-label">
                    <div class="sc-vault-label">
                        @include('partials.serial-vault-icon', ['name' => 'lock'])
                        <h2 id="vault-label">Device vault</h2>
                        <span class="sc-status" data-state="{{ $unlocked ? 'connected' : 'busy' }}">{{ $unlocked ? 'Unlocked' : ($newVault ? 'Not set up' : 'Locked') }}</span>
                    </div>
                    <button @if ($unlocked) type="submit" form="vault-access-form" @else type="button" @endif
                            class="cmp-btn {{ $unlocked ? 'cmp-btn-secondary' : '' }}" data-vault-open="vault-access" aria-haspopup="dialog">
                        @include('partials.serial-vault-icon', ['name' => 'lock'])
                        {{ $actionLabel }}
                    </button>
                </section>
                @if (!$unlocked)
                    <p class="sc-help">{{ $newVault ? 'Create a vault to save switch accounts.' : 'Unlock the vault to manage accounts and resume scheduled SSH inventory.' }}</p>
                @endif
                <dialog class="sc-sheet" id="vault-access" aria-labelledby="vault-access-title">
                    @include('partials.serial-vault-heading', ['sheet' => 'vault-access', 'context' => 'Switch accounts',
                        'title' => $unlocked ? 'Lock device vault?' : ($newVault ? 'Create a device vault' : 'Unlock the device vault')])
                    <form id="vault-access-form" class="sc-sheet-body sc-vault-fields" method="post" action="{{ route('serial-console.accounts.change', $action) }}"
                          @if (!$unlocked) data-seal="{{ $action }}" @endif>
                        @csrf
                        @if ($unlocked)
                            <p>Scheduled SSH inventory pauses until the vault is unlocked.</p>
                        @else
                            <label class="sc-field">Master passphrase
                                <input class="cmp-field" type="password" data-password data-vault-focus required maxlength="1024" minlength="{{ $newVault ? 16 : 1 }}" autocomplete="off">
                            </label>
                            @if ($newVault)
                                <label class="sc-field">Repeat master passphrase <input class="cmp-field" type="password" data-repeat required autocomplete="off"></label>
                            @endif
                            <p class="sc-remote-notice" data-state="error" role="alert" data-vault-error hidden></p>
                        @endif
                    </form>
                    <footer class="sc-sheet-foot">
                        <button type="button" class="cmp-btn cmp-btn-secondary" data-vault-close @if ($unlocked) data-vault-focus @endif>Cancel</button>
                        <button type="submit" class="cmp-btn" form="vault-access-form" @if (!$unlocked) data-seal-submit disabled @endif>{{ $actionLabel }}</button>
                    </footer>
                </dialog>

                @if ($unlocked)
                    @php
                        $profiles = collect($vault['profiles'])->keyBy('id');
                        $targets = collect($vault['targets'])->keyBy('id');
                        $registered = $switches->keyBy('id');
                        $available = $registered->except($targets->keys()->all());
                        $canEnrol = $profiles->isNotEmpty() && $available->isNotEmpty();
                    @endphp
                    <div class="sc-accounts-grid">
                        <section class="cmp-card" aria-labelledby="vault-accounts-label">
                            <header class="sc-card-head">
                                <h2 id="vault-accounts-label">Saved accounts</h2>
                                <button type="button" class="cmp-btn cmp-btn-secondary" data-vault-open="vault-account" aria-haspopup="dialog">
                                    @include('partials.serial-vault-icon', ['name' => 'add']) Add account
                                </button>
                            </header>
                            @forelse ($profiles as $profile)
                                <div class="sc-account-row">
                                    <div>
                                        <div class="sc-row-title">
                                            <strong>{{ $profile['label'] }}</strong>
                                            @if ($vault['default'] === $profile['id']) <span class="sc-vault-badge">Default</span> @endif
                                            @if ($profile['paused']) <span class="sc-status" data-state="busy">SSH paused</span> @endif
                                        </div>
                                        <p>{{ $profile['username'] ?: 'Password only' }}</p>
                                    </div>
                                    <button type="button" class="cmp-btn cmp-btn-secondary" data-vault-open="vault-account" aria-haspopup="dialog"
                                            aria-label="Edit {{ $profile['label'] }}" data-id="{{ $profile['id'] }}" data-label="{{ $profile['label'] }}"
                                            data-username="{{ $profile['username'] }}" data-default="{{ (int) ($vault['default'] === $profile['id']) }}"
                                            data-paused="{{ (int) $profile['paused'] }}" data-in-use="{{ (int) $targets->contains('profile', $profile['id']) }}">
                                        @include('partials.serial-vault-icon', ['name' => 'edit']) Edit
                                    </button>
                                </div>
                            @empty
                                <p class="sc-empty-row">No saved accounts.</p>
                            @endforelse
                        </section>
                        <section class="cmp-card" aria-labelledby="vault-inventory-label">
                            <header class="sc-card-head">
                                <h2 id="vault-inventory-label">SSH inventory</h2>
                                <button type="button" class="cmp-btn cmp-btn-secondary" data-vault-open="vault-enrol" aria-haspopup="dialog" @disabled(!$canEnrol)
                                        @if (!$canEnrol) title="{{ $profiles->isEmpty() ? 'Add a saved account first.' : ($registered->isEmpty() ? 'Register a switch in Settings first.' : 'All registered switches are enrolled.') }}" @endif>
                                    @include('partials.serial-vault-icon', ['name' => 'add']) Enrol switch
                                </button>
                            </header>
                            @forelse ($targets as $target)
                                @include('partials.serial-vault-target', ['switch' => $registered->get($target['id']), 'account' => $profiles->get($target['profile'])])
                            @empty
                                <p class="sc-empty-row">No switches enrolled.
                                    @if ($profiles->isEmpty()) Add a saved account first.
                                    @elseif ($registered->isEmpty()) Register a switch in Settings to enrol it.
                                    @endif
                                </p>
                            @endforelse
                        </section>
                    </div>
                    @include('partials.serial-vault-account')
                    @if ($profiles->isNotEmpty() && $registered->isNotEmpty())
                        @include('partials.serial-vault-enrol')
                    @endif
                    <dialog class="sc-sheet" id="vault-remove" aria-labelledby="vault-remove-title" aria-describedby="vault-remove-description">
                        @include('partials.serial-vault-heading', ['sheet' => 'vault-remove', 'context' => 'Switch accounts', 'title' => 'Confirm removal'])
                        <form id="vault-remove-form" class="sc-sheet-body" method="post" data-account-action="{{ route('serial-console.accounts.change', 'delete') }}"
                              data-enrolment-action="{{ route('serial-console.accounts.change', 'remove') }}">
                            @csrf
                            <input type="hidden" name="id">
                            <p id="vault-remove-description"></p>
                        </form>
                        <footer class="sc-sheet-foot">
                            <button type="button" class="cmp-btn cmp-btn-secondary" data-vault-close data-vault-focus>Cancel</button>
                            <button type="submit" class="cmp-btn cmp-btn-danger" form="vault-remove-form" id="vault-remove-submit">Remove</button>
                        </footer>
                    </dialog>
                @endif
                <p id="vault-browser-error" class="sc-remote-notice" data-state="error" role="alert" hidden></p>
                <noscript>Enable JavaScript to manage the device vault and encrypt passwords in this browser.</noscript>
                <script defer src="{{ asset('js/device-vault.js') }}?v={{ @filemtime(public_path('js/device-vault.js')) }}"></script>
            @endif
        </div>
    </div>
</x-app-layout>
