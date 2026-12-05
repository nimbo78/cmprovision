<nav class="sc-section-nav" aria-label="Serial console">
    <a href="{{ route('serial-console.index') }}" @if ($current === 'terminal') aria-current="page" @endif>Terminal</a>
    @can('manage-serial-console')
        <a href="{{ route('serial-console.remote-access') }}" @if ($current === 'remote') aria-current="page" @endif>Remote access</a>
        <a href="{{ secure_url('/console/device-accounts') }}" @if ($current === 'accounts') aria-current="page" @endif>Switch accounts</a>
    @endcan
</nav>
