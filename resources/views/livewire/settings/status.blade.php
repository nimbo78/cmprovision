<x-settings-card title="Services" description="Start or stop a service until the next reboot or role change. Startup settings stay the same." id="services" flush>
    <x-confirm-password-dialog />
    <div aria-live="polite">
        @if ($serviceError)
            <p class="cmp-row text-sm text-neg" role="alert">{{ $serviceError }}</p>
        @elseif ($serviceNotice)
            <p class="cmp-row text-sm text-pos">{{ $serviceNotice }}</p>
        @endif
    </div>
    <ul class="cmp-rows">
        @foreach ($services as $source => $service)
            <li class="cmp-row cmp-service" wire:key="service-{{ $source }}">
                <span class="cmp-service-name">{{ $service['label'] }}</span>
                <span class="cmp-chip {{ $service['chip'] }}"><span class="dot"></span>{{ $service['status'] }}</span>
                <div class="cmp-service-actions">
                    @if ($action = $service['action'])
                        <span wire:key="service-{{ $source }}-{{ $action }}-{{ $service['reason'] ? 'locked' : 'ready' }}">
                            @if ($service['reason'])
                                <button type="button" class="cmp-btn cmp-btn-secondary cmp-btn-small" disabled
                                        title="{{ $service['reason'] }}" aria-describedby="reason-{{ md5($service['reason']) }}">{{ ucfirst($action) }}</button>
                            @else
                                <x-confirms-password wire:then="changeService('{{ $source }}', '{{ $action }}')">
                                    <button type="button" class="cmp-btn cmp-btn-secondary cmp-btn-small" wire:loading.attr="disabled"
                                            aria-label="{{ ucfirst($action) }} {{ $service['label'] }}">{{ ucfirst($action) }}</button>
                                </x-confirms-password>
                            @endif
                        </span>
                    @endif
                    <button wire:click="{{ $service['method'] }}()" class="cmp-btn cmp-btn-secondary cmp-btn-small"
                            aria-label="View log for {{ $service['label'] }}">View log</button>
                </div>
            </li>
        @endforeach
        @foreach ($serviceBlocks as $reason => $labels)
            <li class="cmp-row text-sm text-fg-muted" id="reason-{{ md5($reason) }}">
                {{ implode(', ', $labels) }} · {{ $reason }}
            </li>
        @endforeach
        <li class="cmp-row">
            <span class="cmp-row-name">utility OS: {{ $utilityOs }}</span>
            <span class="cmp-chip {{ $utilityOs !== 'none' ? 'cmp-chip-ok' : 'cmp-chip-fail' }}"><span class="dot"></span>{{ $utilityOs !== 'none' ? 'present' : 'missing' }}</span>
            <a href="{{ route('settings', ['tab' => 'provisioning']) }}#utility-os" class="text-sm text-link hover:underline">Change</a>
        </li>
    </ul>
</x-settings-card>
