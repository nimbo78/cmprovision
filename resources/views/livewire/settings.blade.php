<div class="cmp-page cmp-settings">
    @if($logModalOpen)
        @include('livewire.viewlog')
    @elseif($staticModalOpen)
        @include('livewire.addstaticip')
    @endif

    <aside class="cmp-settings-menu">
        <h1>Settings</h1>
        <nav aria-label="Settings sections" x-data x-init="
            const active = $el.querySelector('[aria-current=page]');
            if (active && active.offsetTop + active.offsetHeight > $el.parentElement.clientHeight)
                $el.parentElement.scrollTop = active.offsetTop - $el.parentElement.clientHeight / 2;
        ">
            @foreach ($groups as $group => $sections)
                <h2>{{ $group }}</h2>
                @foreach ($sections as $key => $name)
                    <a href="{{ route('settings', ['tab' => $key]) }}" @if ($tab === $key) aria-current="page" @endif>
                        <x-settings-icon :name="$key" />
                        {{ $name }}
                    </a>
                @endforeach
            @endforeach
        </nav>
        <select class="cmp-field" aria-label="Settings section" x-data x-on:change="window.location.assign($event.target.value)">
            @foreach ($groups as $group => $sections)
                <optgroup label="{{ $group }}">
                    @foreach ($sections as $key => $name)
                        <option value="{{ route('settings', ['tab' => $key]) }}" @selected($tab === $key)>{{ $name }}</option>
                    @endforeach
                </optgroup>
            @endforeach
        </select>
    </aside>

    <div class="cmp-settings-content">
        @include('livewire.settings.'.$tab)
    </div>

    <script src="{{ asset('js/settings-anchors.js') }}?v={{ @filemtime(public_path('js/settings-anchors.js')) }}"></script>
</div>
