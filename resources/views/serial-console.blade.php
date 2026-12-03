<x-app-layout title="Serial console">
    <link rel="stylesheet" href="{{ asset('vendor/xterm/xterm.css') }}">
    <link rel="stylesheet" href="{{ asset('css/serial-console.css') }}?v={{ @filemtime(public_path('css/serial-console.css')) }}">
    <div class="sc-page" id="serial-console" data-base="{{ route('serial-console.index', [], false) }}">
        <h1 class="sc-page-title">Serial console</h1>
        @error('console')
            <p class="sc-remote-notice" data-state="error" role="alert">{{ $message }}</p>
        @enderror
        @can('manage-serial-console')
            @if (($consoleNetwork['binding']['state'] ?? null) === 'unset' && $consoleNetwork['addresses'])
                @include('partials.serial-console-binding', ['inline' => true])
            @endif
        @endcan
        <noscript>Enable JavaScript to use the serial console.</noscript>
        <div id="sc-message" role="status" aria-live="polite"></div>
        <a class="text-link" id="sc-auth" href="{{ route('serial-console.index') }}" hidden>Reopen console and confirm your password</a>
        <div class="sc-workspace">
            @include('partials.serial-terminal')
                <template id="sc-saved-template">
                    <div id="sc-saved" class="sc-remote-notice" hidden>
                        <p class="sc-help" id="sc-saved-check">Verify which switch is connected to this cable before sending its password.</p>
                        <div class="sc-actions">
                            @if (($accounts['state'] ?? '') === 'unlocked' && count($accounts['profiles']))
                            <label class="sc-field" id="sc-saved-choice">Switch account <select class="cmp-field" id="sc-saved-profile">
                                @foreach ($accounts['profiles'] as $profile)
                                    <option value="{{ $profile['id'] }}" @selected($accounts['default'] === $profile['id'])>{{ $profile['label'] }}</option>
                                @endforeach
                            </select></label>
                            @endif
                            <label class="sc-field">Platform <select class="cmp-field" id="sc-saved-family">
                                <option value="auto">Auto</option><option value="ios">Cisco IOS</option><option value="huawei">Huawei</option>
                            </select></label>
                            <button class="cmp-btn" type="button" id="sc-saved-start">Sign in and read inventory</button>
                        </div>
                    </div>
                </template>
            @can('manage-serial-console')
                <nav class="sc-management-links" aria-label="Console management">
                <a class="sc-remote-entry" href="{{ route('serial-console.remote-access') }}">
                    Remote access <span aria-hidden="true">›</span>
                </a>
                <a class="sc-remote-entry" href="{{ secure_url('/console/device-accounts') }}">
                    Switch accounts <span aria-hidden="true">›</span>
                </a>
                </nav>
            @endcan
        </div>
    </div>
    <script defer src="{{ asset('vendor/xterm/xterm.js') }}"></script>
    <script defer src="{{ asset('js/serial-console.js') }}?v={{ @filemtime(public_path('js/serial-console.js')) }}"></script>
</x-app-layout>
