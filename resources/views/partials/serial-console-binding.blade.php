<section @class(['cmp-card sc-remote-card' => empty($inEditor)]) aria-labelledby="sc-binding-title">
    <h2 id="sc-binding-title" @class(['sr-only' => !empty($inEditor)])>Management address</h2>
    <form method="post" action="{{ route('serial-console.remote-access.binding') }}" class="sc-field">
        @csrf
        <input type="hidden" name="revision" value="{{ $consoleNetwork['revision'] }}">
        @if ($inline)
            <input type="hidden" name="return_to" value="console">
        @endif
        @if ($consoleNetwork['addresses'])
            <label class="sc-field">
                Interface and IPv4
                <select class="cmp-field" name="choice">
                    @unless (count($consoleNetwork['addresses']) === 1)
                        <option value="">Choose an address</option>
                    @endunless
                    @foreach ($consoleNetwork['addresses'] as $candidate)
                        <option value="{{ $candidate['interface'] }}|{{ $candidate['address'] }}"
                            @selected(($consoleNetwork['binding']['pair'] ?? null) === $candidate)>
                            {{ $candidate['interface'] }} · {{ $candidate['address'] }}
                        </option>
                    @endforeach
                </select>
            </label>
        @else
            <p class="sc-help">There is no management IPv4 address available.</p>
        @endif
        <div class="sc-actions">
            @if ($consoleNetwork['addresses'])
                <button class="cmp-btn">Save address</button>
            @endif
            <button class="cmp-btn cmp-btn-secondary" name="choice" value="web_only">Use web terminal only</button>
        </div>
    </form>
</section>
