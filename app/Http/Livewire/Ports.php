<?php

namespace App\Http\Livewire;

use App\Models\Cm;
use App\Models\EthernetSwitch;
use App\Models\PoeOutage;
use App\Services\OuiVendors;
use App\Services\Snmp\SnmpClient;
use App\Services\Switch\PoeControl;
use App\Services\Switch\PoeRestart;
use App\Services\Switch\Stand;
use App\Support\PortLinks;
use App\Support\StandMap;
use App\Support\SwitchCard;
use App\Support\SwitchDisplayOrder;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The stand by its switches' ports (docs/operations.md#switches-and-poe-restart): each switch's front panel with
 * its line and the module in each port, one summary of the stand, the status filter (Alpine, in the browser)
 * and one port's details.
 */
#[Title('Ports')]
class Ports extends Component
{
    use Concerns\PrintsSensorLabels;

    /** key of the port whose details are open, e.g. "s1p10003"; only select() sets it */
    #[Locked]
    public $selected = null;

    public $restartMessage = null, $restartError = false;

    public function select($key)
    {
        $this->selected = is_string($key) && preg_match('/^s\d+p\d+$/', $key) ? $key : null;
    }

    public function identify($id)
    {
        $cm = Cm::find($id);
        if ($cm && $cm->canIdentify())
            $cm->identify();
    }

    public function stopIdentify($id)
    {
        $cm = Cm::find($id);
        if ($cm)
            $cm->stopIdentify();
    }

    /* Switch the port's PoE off and on (PoeRestart); the port is checked again on a fresh snapshot */
    public function restart($key)
    {
        $this->report(PoeRestart::ports([(string) $key], auth()->user()->name ?? null));
    }

    /* Every failed or silent module on a port that may be restarted */
    public function restartFailed()
    {
        $stand = Stand::current();
        $cms = $stand && $stand['map'] ? self::failedOnStand($stand) : [];
        $this->report(PoeRestart::modules($cms, auth()->user()->name ?? null));
    }

    public function render()
    {
        $stand = Stand::current();
        $ranks = SwitchDisplayOrder::ranks();
        $disabled = EthernetSwitch::where('enabled', false)->orderBy('id')->get(['id', 'host', 'sys_name'])
            ->sort(static fn ($a, $b) => SwitchDisplayOrder::compare($ranks, $a->id, $b->id))->values();
        if (!$stand)
            return view('livewire.ports', ['configured' => false, 'disabled' => $disabled]);
        // a port left off that its switch shows switched on again was switched on at the switch
        foreach ($stand['switches'] as $state)
            if (Stand::answering($state))
                PoeOutage::closeSeenOn(app(SnmpClient::class, ['config' => $state['config']]), $state['switch']);

        $now = Carbon::now()->getTimestamp();
        $switches = [];
        foreach ($stand['switches'] as $id => $state)
            $switches[] = self::block($id, $state, $stand['map']['switches'][$id] ?? null, $now,
                $state['same_as'] ? $stand['switches'][$state['same_as']] : null);
        usort($switches, static fn ($a, $b) => ($a['offline'] !== null) <=> ($b['offline'] !== null)
            ?: SwitchDisplayOrder::compare($ranks, $a['id'], $b['id'])
            ?: strnatcasecmp($a['name'], $b['name']) ?: $a['id'] <=> $b['id']);
        $tile = $stand['map']['tiles'][$this->selected] ?? null;
        if ($tile && !Stand::answering($stand['switches'][$tile['switch_id']]))
            $tile = null;
        $liveMacs = [];
        foreach ($switches as $sw)
            if ($sw['poll'] === 'ok' && !$sw['same'])
                $liveMacs[$sw['id']] = array_map('strtolower', $stand['switches'][$sw['id']]['switch']->own_macs ?? []);
        $peers = PortLinks::peers($stand['map'] ?? ['tiles' => []], $liveMacs);
        $cables = [];
        foreach ($peers as $key => $peer) {
            $local = $stand['map']['tiles'][$key];
            if ($local['switch_id'] < $peer['switch_id'])
                $cables[] = [$local, $peer];
        }
        $trace = null;
        foreach ($cables as $pair)
            if (in_array($this->selected, array_column($pair, 'key'), true))
                $trace = $pair;
        if ($trace) {
            $order = array_flip(array_column($trace, 'switch_id'));
            usort($switches, fn ($a, $b) => ($order[$a['id']] ?? 2) <=> ($order[$b['id']] ?? 2));
        }
        $writable = (bool) array_filter($stand['switches'], function ($state) { return PoeControl::writable($state['config']); });
        // The verdict covers unassigned OS checks, while the filter chips count only selectable ports.
        $unmapped = $stand['map'] ? Stand::unmappedChecks($stand) : collect();
        $pending = $unmapped->where('phase', 'firstboot')->count();
        $unmappedFailed = $unmapped->where('phase', 'failed')->count();
        if ($pending || $unmappedFailed) {
            $stand['map']['summary']['busy'] += $pending;
            $stand['map']['summary']['modules'] += $pending + $unmappedFailed;
            if ($stand['map']['summary']['verdict'] !== 'incomplete')
                $stand['map']['summary']['verdict'] = $stand['map']['summary']['busy'] ? 'running' : 'failed';
        }
        return view('livewire.ports', [
            'configured' => true,
            'pending' => $pending,
            'unmappedFailed' => $unmappedFailed,
            'disabled' => $disabled,
            'switches' => $switches,
            'peers' => $peers,
            'cables' => $cables,
            'trace' => $trace,
            'hasLivePorts' => ($stand['map']['summary']['answering'] ?? 0) > 0,
            // two switches with one name give boards nobody can tell apart (one switch under two addresses says so itself)
            'duplicates' => array_keys(array_filter(array_count_values(array_column(array_filter($switches, function ($s) { return !$s['same']; }), 'name')),
                function ($n) { return $n > 1; })),
            'map' => $stand['map'],
            'tile' => $tile,
            // the utility OS of the stand runs on the device (it says so over LLDP): it booted and has not reached the server
            'utilityOs' => $tile ? StandMap::utilityOs($tile) : null,
            // who made the device behind a port that says nothing: only for the ports whose device is not a module
            'vendors' => $tile && in_array($tile['state'], ['foreign', 'boot', 'quiet'], true) && $tile['macs']
                ? array_filter(OuiVendors::names(array_slice($tile['macs'], 0, 8))) : [],
            'usbReport' => $tile && $tile['macs'] ? \App\Models\UsbDiagnosticReport::whereIn('mac', $tile['macs'])
                ->where('received_at', '>', now()->subMinutes(15))->orderByDesc('received_at')->first() : null,
            'reprovisionUrl' => self::reprovisionUrl($tile),
            'now' => $now,
            'writable' => $writable,
            'failed' => $writable && $stand['map'] ? count(self::failedOnStand($stand)) : 0,
            'restart' => $tile ? ['blocker' => PoeRestart::switchBlocker($stand['switches'][$tile['switch_id']] ?? null) ?? StandMap::restartBlocker($tile),
                                  'confirm' => PoeRestart::confirmPort($tile)] : null,
        ]);
    }

    private static function reprovisionUrl(?array $tile): ?string
    {
        if (!$tile || !$tile['up'] || $tile['state'] === 'uplink' || !empty($tile['link']) || !empty($tile['server'])
            || !empty($tile['station']) || $tile['mac_count'] !== 1 || count($tile['macs']) !== 1) return null;
        $hints = ['mac'=>$tile['macs'][0]];
        $ips = [];
        foreach ($tile['neighbors'] ?? [] as $neighbor) {
            $ip = $neighbor['address'] ?? null;
            if (is_string($ip) && filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)
                && \Symfony\Component\HttpFoundation\IpUtils::checkIp($ip,\App\Services\NetworkStatus::STAND_NETWORK)) $ips[$ip] = true;
        }
        if (count($ips) === 1) $hints['address'] = array_key_first($ips);
        return route('reprovision',$hints);
    }

    /* One switch's block: its line, what it says while silent, a placeholder before its first answer or instead of the
       ports of a switch that is in the list twice ($same: the state of the row that is drawn) */
    protected static function block(int $id, array $state, ?array $part, int $now, ?array $same = null): array
    {
        $snapshot = $state['snapshot'];
        $error = $state['error'];
        $offline = $placeholder = null;
        if ($same)
            $placeholder = 'Same switch as '.$same['switch']->hostname().' ('.$same['switch']->host
                .'): delete one of them under Settings → Ethernet switches.';
        elseif ($error)
            $offline = 'Not answering since '.self::clock($error['since']).': '.$error['message'];
        elseif (!$snapshot)
            // another page may hold the poll: its snapshot comes with the next refresh
            $placeholder = 'Asking the switch…';
        $card = SwitchCard::fromState($state, $part['panel'] ?? null, $now);
        $lastPoll = isset($snapshot['taken_at']) ? self::clock($snapshot['taken_at']) : null;
        return $card + ['id' => $id, 'industrial' => ($part['panel']['layout'] ?? null) === 'industrial-columns',
                'offlineLine' => implode(' · ', array_filter([$card['name'], $card['model'],
                    $card['serial'] ? 'S/N '.$card['serial'] : null])),
                'offline' => $offline, 'pollLabel' => match ($card['poll']) {
                    'offline' => $offline ?? 'Switch not responding',
                    'waiting' => 'Waiting for the first switch poll',
                    'late' => 'Switch poll overdue. Last response at '.$lastPoll,
                    default => 'Switch responding. Last poll at '.$lastPoll,
                },
                'facts' => [], 'power_inputs' => [],
                'placeholder' => $placeholder, 'part' => $part, 'same' => (bool) $same,
                'noMacTable' => $snapshot && $snapshot['mac_method'] === null && in_array(true, array_column($snapshot['ports'], 'up'), true)];
    }

    /* A moment as the page shows it: the time today, the day and time before */
    protected static function clock(int $at): string
    {
        $time = Carbon::createFromTimestamp($at)->local();
        return $time->format($time->isToday() ? 'H:i:s' : 'j M H:i');
    }

    /* Failed and silent modules on ports that may be restarted, on switches that may write and answer */
    protected static function failedOnStand(array $stand): array
    {
        $cms = [];
        foreach ($stand['map']['tiles'] as $tile)
            if (PoeRestart::switchBlocker($stand['switches'][$tile['switch_id']] ?? null) === null && StandMap::restartBlocker($tile) === null)
                foreach ($tile['modules'] as $cm)
                    if (in_array(StandMap::moduleState($cm), ['fail', 'stale'], true))
                        $cms[] = $cm;
        return $cms;
    }

    protected function report(array $result): void
    {
        ['text' => $this->restartMessage, 'error' => $this->restartError] = PoeRestart::message($result);
        $this->dispatch('poe-outages-changed');   // a port left off shows in the banner at once
    }
}
