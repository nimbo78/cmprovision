<section id="services" aria-labelledby="services-title">
    <h2 class="text-lg font-bold" id="services-title">Services &amp; logs</h2>
    <p class="text-sm text-fg-muted mt-1">Start or stop a service until the station reboots or its role changes.</p>
    <x-confirm-password-dialog />
    <div aria-live="polite">
        @if ($serviceError)
            <p class="cmp-row text-sm text-neg" role="alert">{{ $serviceError }}</p>
        @elseif ($serviceNotice)
            <p class="cmp-row text-sm text-pos">{{ $serviceNotice }}</p>
        @endif
    </div>
    <ul class="cmp-card cmp-rows mt-4">
        <li class="cmp-row cmp-service cmp-service-head" aria-hidden="true">
            <span>Service</span><span>Status</span><span class="text-right">Actions</span>
        </li>
        @foreach ($services as $source => $service)
            <li class="cmp-row cmp-service" wire:key="service-{{ $source }}">
                <div class="cmp-service-name">
                    <span class="font-medium">{{ $service['title'] }}</span>
                    <span class="block text-xs text-fg-muted mt-0.5">{{ $service['description'] }}</span>
                </div>
                <span class="cmp-chip {{ $service['chip'] }}"><span class="dot"></span>{{ $service['status'] }}</span>
                <div class="cmp-service-actions">
                    @if ($action = $service['action'])
                        <span wire:key="service-{{ $source }}-{{ $action }}-{{ $service['reason'] ? 'locked' : 'ready' }}">
                            @if ($service['reason'])
                                <x-row-action :icon="$action" :label="ucfirst($action).' '.$service['label']"
                                              disabled :title="$service['reason']" aria-describedby="reason-{{ md5($service['reason']) }}" />
                            @else
                                <x-confirms-password wire:then="changeService('{{ $source }}', '{{ $action }}')">
                                    <x-row-action :icon="$action" :label="ucfirst($action).' '.$service['label']"
                                                  wire:loading.attr="disabled" />
                                </x-confirms-password>
                            @endif
                        </span>
                    @endif
                    <x-row-action icon="log" :label="'View log for '.$service['label']"
                                  wire:click="{{ $service['method'] }}()" />
                </div>
            </li>
        @endforeach
        @foreach ($serviceBlocks as $reason => $labels)
            <li class="cmp-row text-sm text-fg-muted" id="reason-{{ md5($reason) }}">
                {{ implode(', ', $labels) }} · {{ $reason }}
            </li>
        @endforeach
    </ul>
</section>
<livewire:utility-os-status :key="'boot-check-'.$bootCheck" />
