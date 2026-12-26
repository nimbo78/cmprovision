<p class="text-xs text-fg-muted">Potential release counts eligible recovery files. The updater checks free space again when the operation starts.</p>
@foreach ($space['volumes'] as $volume)
    <div class="border border-line rounded-lg p-3">
        <p class="text-sm font-semibold text-fg break-all">{{ $volume['location'] }}</p>
        <dl class="grid grid-cols-2 sm:flex justify-between gap-2 mt-2 text-xs">
            @foreach (['required' => 'Required', 'free' => 'Free now', 'reclaimable' => 'Potential release', 'shortfall' => 'Shortfall'] as $field => $name)
                @php($bytes = $volume[$field])
                <div>
                    <dt>{{ $name }}</dt>
                    <dd @class(['font-semibold', 'text-neg' => $field === 'shortfall' && $bytes > 0]) title="{{ number_format($bytes) }} bytes">
                        @if ($bytes >= 1073741824){{ number_format($bytes / 1073741824, 2) }} GiB
                        @elseif ($bytes >= 1048576){{ number_format($bytes / 1048576, 1) }} MiB
                        @else{{ number_format($bytes) }} B
                        @endif
                    </dd>
                </div>
            @endforeach
        </dl>
    </div>
@endforeach
@if (isset($space['error']))
    <p class="text-neg" role="alert">Disk space estimate unavailable. {{ $space['error'] }}</p>
@elseif (!$space['sufficient'])
    <p class="text-neg" role="alert">Free the shortfall on each affected filesystem, then recheck space.</p>
@endif
