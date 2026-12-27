<x-app-layout title="Serial console">
    <link rel="stylesheet" href="{{ asset('vendor/xterm/xterm.css') }}">
    <link rel="stylesheet" href="{{ asset('css/serial-console.css') }}?v={{ @filemtime(public_path('css/serial-console.css')) }}">
    <div class="sc-page" id="serial-console" data-base="{{ route('serial-console.index', [], false) }}"
         @can('manage-serial-console') data-reset-usb="1" @endcan>
        <h1 class="sc-page-title">Serial console</h1>
        @include('partials.serial-console-nav', ['current' => 'terminal'])
        @error('console')
            <p class="sc-remote-notice" data-state="error" role="alert">{{ $message }}</p>
        @enderror
        @can('manage-serial-console')
            @if (($consoleNetwork['binding']['state'] ?? null) === 'unset' && $consoleNetwork['addresses'])
                @if (time() - (int) session('auth.password_confirmed_at', 0) < config('auth.password_timeout'))
                    @include('partials.serial-console-binding', ['inline' => true])
                @else
                    <p class="sc-remote-notice">Web terminal ready. <a class="text-link" href="{{ route('serial-console.remote-access', ['edit' => 'network']) }}">Set up remote access</a></p>
                @endif
            @endif
        @endcan
        <noscript>Enable JavaScript to use the serial console.</noscript>
        <div id="sc-message" role="status" aria-live="polite"></div>
        <a class="text-link" id="sc-auth" href="{{ route('serial-console.index') }}" hidden>Reopen console</a>
        <div class="sc-workspace">
            @include('partials.serial-terminal')
                <template id="sc-saved-template">
                    <dialog id="sc-saved" class="sc-sheet" aria-labelledby="sc-saved-title">
                        <div class="sc-sheet-heading"><div><p id="sc-saved-context"></p><h2 id="sc-saved-title">Read inventory</h2></div>
                            <button type="button" class="cmp-btn cmp-btn-secondary" data-sc-close>Close</button>
                        </div>
                        <div class="sc-sheet-body">
                            <p id="sc-saved-check">Verify which switch is connected to this cable before sending its password.</p>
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
                            <p>The station reads the switch inventory and releases the cable.</p>
                            <p role="status" id="sc-saved-changed" hidden>The device prompt changed. Close this panel to check the terminal.</p>
                        </div>
                        <div class="sc-sheet-foot">
                            <button type="button" class="cmp-btn cmp-btn-secondary" data-sc-close>Cancel</button>
                            <button class="cmp-btn" type="button" id="sc-saved-start">Sign in and read inventory</button>
                        </div>
                    </dialog>
                </template>
        </div>
    </div>
    <script defer src="{{ asset('vendor/xterm/xterm.js') }}"></script>
    <script defer src="{{ asset('js/serial-console.js') }}?v={{ @filemtime(public_path('js/serial-console.js')) }}"></script>
</x-app-layout>
