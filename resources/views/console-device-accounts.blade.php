<x-app-layout title="Switch accounts">
    <link rel="stylesheet" href="{{ asset('css/serial-console.css') }}?v={{ @filemtime(public_path('css/serial-console.css')) }}">
    <div class="sc-page sc-remote" id="switch-accounts" data-nonce="{{ $form['nonce'] ?? '' }}" data-spki="{{ $form['spki'] ?? '' }}">
        <header class="sc-remote-heading">
            <a class="text-link sc-remote-back" href="{{ route('serial-console.index') }}">← Serial console</a>
            <h1>Switch accounts</h1>
        </header>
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
                <button class="cmp-btn">Continue</button>
            </form>
        @elseif (!($vault['ok'] ?? false))
            <p class="sc-remote-notice" role="alert">{{ $vault['message'] }}</p>
        @elseif (!($form['ok'] ?? false))
            <p class="sc-remote-notice" role="alert">{{ $form['message'] ?? 'Reopen this page to get a new password form.' }}</p>
        @elseif ($vault['state'] !== 'unlocked')
            @php($new = $vault['state'] === 'uninitialized')
            <form class="cmp-card sc-remote-card" method="post" data-seal="{{ $new ? 'initialize' : 'unlock' }}" action="{{ route('serial-console.accounts.change', $new ? 'initialize' : 'unlock') }}">
                @csrf
                <h2>{{ $new ? 'Create a device vault' : 'Unlock the device vault' }}</h2>
                <p class="sc-help">Unlock once after the station starts. The switches share the accounts you save here.</p>
                <label class="sc-field">Master passphrase <input class="cmp-field" type="password" data-password required maxlength="1024" minlength="{{ $new ? 16 : 1 }}" autocomplete="off"></label>
                @if ($new)
                    <label class="sc-field">Repeat master passphrase <input class="cmp-field" type="password" data-repeat required autocomplete="off"></label>
                @endif
                <button class="cmp-btn" disabled>{{ $new ? 'Create vault' : 'Unlock' }}</button>
            </form>
        @else
            <div class="sc-remote-grid">
                <section class="cmp-card sc-remote-card">
                    <div class="sc-remote-card-header">
                        <h2>Saved accounts</h2>
                        <form method="post" action="{{ route('serial-console.accounts.change', 'lock') }}">@csrf
                            <button class="cmp-btn cmp-btn-secondary">Lock vault</button>
                        </form>
                    </div>
                    @foreach ([...$vault['profiles'], null] as $profile)
                        <details @if (!$vault['profiles']) open @endif>
                            <summary>{{ $profile['label'] ?? 'Add account' }} {{ $profile && $vault['default'] === $profile['id'] ? ' · Default' : '' }}
                                {{ ($profile['paused'] ?? false) ? ' · SSH paused' : '' }}</summary>
                            <form method="post" data-seal="profile" class="sc-remote-card" action="{{ route('serial-console.accounts.change', 'profile') }}">@csrf
                                @if ($profile)<input type="hidden" name="id" value="{{ $profile['id'] }}">@endif
                                <label class="sc-field">Account name <input class="cmp-field" name="label" required maxlength="80" value="{{ $profile['label'] ?? '' }}"></label>
                                <label class="sc-field">Username <input class="cmp-field" name="username" maxlength="128" value="{{ $profile['username'] ?? '' }}" autocomplete="off"></label>
                                <label class="sc-field">{{ $profile ? 'Replace password (optional)' : 'Device password' }}
                                    <input class="cmp-field" type="password" data-password maxlength="512" autocomplete="new-password" @required(!$profile)>
                                </label>
                                <label class="sc-remote-toggle"><input type="checkbox" name="default" value="1" @checked($profile && $vault['default'] === $profile['id'])>Use as default</label>
                                <button class="cmp-btn" disabled>Save account</button>
                            </form>
                            @if ($profile)
                                <div class="sc-actions">
                                    @foreach (($profile['paused'] ? ['resume' => 'Resume SSH polling'] : []) + ['delete' => 'Remove account'] as $action => $label)
                                        <form method="post" action="{{ route('serial-console.accounts.change', $action) }}">@csrf
                                            <input type="hidden" name="id" value="{{ $profile['id'] }}"><button class="cmp-btn cmp-btn-secondary">{{ $label }}</button>
                                        </form>
                                    @endforeach
                                </div>
                            @endif
                        </details>
                    @endforeach
                </section>
                <section class="cmp-card sc-remote-card">
                    <h2>SSH inventory</h2>
                    @forelse ($vault['targets'] as $target)
                        @php($sw = $switches->firstWhere('id', $target['id']))
                        <details>
                            <summary>{{ $sw?->hostname() ?? $target['address'] }} · {{ $target['approved'] ? str_replace('_', ' ', $target['result']) : 'Review enrolment' }}</summary>
                            <p>{{ $target['address'] }} · {{ $target['pin'] }}</p>
                            @if ($target['result'] === 'partial' && ($attempt = $target['partial'] ?? null))
                                <p>Partial read · {{ implode(' · ', array_filter([$attempt['hostname'], $attempt['model'], $attempt['version'], $attempt['device_serial']])) }}</p>
                                <p class="sc-help">SSH · {{ date('Y-m-d H:i:s T', $attempt['observed_at']) }}</p>
                            @endif
                            @if ($obs = $target['observation'])
                                <p>{{ implode(' · ', array_filter([$obs['hostname'], $obs['model'], $obs['version'], $obs['device_serial']])) }}</p>
                                <p class="sc-help">SSH · {{ date('Y-m-d H:i:s T', $obs['observed_at']) }}</p>
                            @endif
                            <form method="post" action="{{ route('serial-console.accounts.change', 'remove') }}">@csrf
                                <input type="hidden" name="id" value="{{ $target['id'] }}"><button class="cmp-btn cmp-btn-secondary">Remove enrolment</button>
                            </form>
                        </details>
                    @empty
                        <p class="sc-help">Enrol a registered switch to read its inventory every 30 minutes.</p>
                    @endforelse
                    @if (count($vault['profiles']) && $switches->isNotEmpty())
                        <details>
                            <summary>Enrol or reverify a switch</summary>
                            <form method="post" class="sc-remote-card" action="{{ route('serial-console.accounts.change', 'enroll') }}">@csrf
                                <label class="sc-field">Registered switch <select class="cmp-field" name="id">@foreach ($switches as $sw)
                                    <option value="{{ $sw->id }}">{{ $sw->hostname() }} · {{ $sw->host }}</option>
                                @endforeach</select></label>
                                <label class="sc-field">SSH port <input class="cmp-field" type="number" min="1" max="65535" name="port" value="22" required></label>
                                <label class="sc-field">Verified host key fingerprint <input class="cmp-field" name="pin" placeholder="SHA256:…" required></label>
                                <p class="sc-help">Verify this fingerprint on the switch console or in your trusted inventory.</p>
                                <label class="sc-field">Account <select class="cmp-field" name="profile">@foreach ($vault['profiles'] as $p)
                                    <option value="{{ $p['id'] }}" @selected($vault['default'] === $p['id'])>{{ $p['label'] }}</option>
                                @endforeach</select></label>
                                <label class="sc-field">Username override (optional) <input class="cmp-field" name="username" maxlength="128"></label>
                                <button class="cmp-btn">Save enrolment</button>
                            </form>
                        </details>
                    @endif
                </section>
            </div>
        @endif
        @if ($form['ok'] ?? false)
            <p id="vault-browser-error" role="alert" hidden></p>
            <noscript>Enable JavaScript to encrypt passwords in this browser.</noscript>
            <script defer src="{{ asset('js/device-vault.js') }}?v={{ @filemtime(public_path('js/device-vault.js')) }}"></script>
        @endif
    </div>
</x-app-layout>
