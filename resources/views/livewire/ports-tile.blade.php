{{-- free ports of the uplinks block are not counted by the summary chips, so a chip never lights them --}}
@php($never = $t['state'] === 'uplink' || ($t['aside'] && $t['state'] === 'free'))
@php($verifying = $t['filter'] === 'run' && ($t['modules'][0]->phase ?? null) === 'verify')
@php($peer = $peers[$t['key']] ?? null)
@php($traced = $peer && ($selected === $t['key'] || $selected === $peer['key']))
{{-- another cmprovision station (its lldpd says so, StandMap::station()): what the tile calls it --}}
@php($station = empty($t['server']) && !empty($t['station']) ? ($t['station']['provisioner'] ? 'the provisioner of the stand' : 'another cmprovision station') : null)
<button type="button" wire:click="select('{{ $t['key'] }}')" wire:key="{{ $t['key'] }}"
        class="ports-tile ports-{{ $verifying ? 'verify' : $t['filter'] }} {{ $t['sfp'] ? 'cage' : '' }} {{ $t['combo'] ? 'combo' : '' }} {{ !empty($t['server']) ? 'server' : '' }} {{ $station ? 'station' : '' }} {{ $selected === $t['key'] ? 'selected' : '' }}{{ $traced && $selected !== $t['key'] ? ' peer-target' : '' }}"
        data-idle="{{ \App\Support\StandMap::idlePort($t) ? 'true' : 'false' }}"
        @unless ($traced) x-bind:class="{ 'dim': dim(@js($t['filters']), {{ $never ? 'true' : 'false' }}) }" @endunless
        aria-pressed="{{ $selected === $t['key'] ? 'true' : 'false' }}"
        @if ($t['connector']) aria-description="{{ $t['connector'] }}" @endif
        @if ($peer)
        data-peer="{{ $peer['switch'] }}" data-interface="{{ \App\Support\PortLinks::tag($peer['switch_id']) }} · {{ $peer['name'] }}"
        data-rate="{{ \App\Support\PortLinks::rate($t, $peer) }}"
        aria-label="{{ $t['label'] }} · link to {{ $peer['label'] }}"
        @else
        title="{{ $t['label'] }}{{ !empty($t['server']) ? ' · the provisioner' : ($station ? ' · '.$station : '') }}{{ $t['link'] ? ' · link to '.$t['link'] : '' }}{{ $t['alias'] !== '' ? ' · '.$t['alias'] : '' }}{{ $t['combo'] ? ' · combo: RJ45 or SFP' : ($t['connector'] ? ' · '.$t['connector'] : '') }}"
        aria-label="{{ $t['label'] }}: {{ !empty($t['server']) ? 'the provisioner' : ($station ?? ($t['link'] ? 'link to '.$t['link'] : ($verifying ? 'Verifying' : ($words[$t['filter']] ?? $t['filter'])))) }}"
        @endif>
    @if (($t['poe']['state'] ?? null) === 'delivering')<span class="bolt" aria-hidden="true">⚡</span>@endif
    @if ($t['combo'])<span class="{{ $t['transceiver'] ? 'combo-cage filled' : 'combo-cage' }}" aria-hidden="true"></span>@endif
    @if ($peer)
        <span class="short">{{ \App\Support\PortLinks::tag($peer['switch_id']) }}</span>
        <span class="ports-peer-socket">@include('livewire.ports-link-icon') {{ \App\Support\PortLinks::socket($peer) }}</span>
    @elseif (!empty($t['server']) || $station)
        {{-- the provisioner's own port and another station's: the mark of the top bar instead of "UP"; this station has the warm background; another station uses the grey uplink background (app.css) --}}
        <span class="short" aria-hidden="true"><x-application-mark :gradient="'cmp-ports-'.$t['key']" aria-hidden="true" class="ports-logo" /></span>
    @else
        <span class="short">{{ $t['short'] }}</span>
    @endif
    @unless ($peer)<span class="mark">{{ $t['mark'] }}</span>@endunless
</button>
