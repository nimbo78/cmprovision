<?php

namespace App\Services\Switch;

use App\Models\Cm;
use App\Models\EthernetSwitch;
use App\Services\NetworkStatus;
use App\Support\StandMap;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The stand as the Ports page shows it, for every page that needs it (the Ports page, the module card, a PoE
 * restart): each switch's snapshot (SnapshotCache, shared by all pages, at most FRESH_SECONDS old) and one map of
 * them all (StandMap). Each switch's row keeps what it said about itself and the links found to the others.
 */
class Stand
{
    /* Modules are looked for on ports with at most this many MAC addresses: a desktop switch full of
       modules, not the office network behind an uplink */
    const LOOKUP_MACS = 48;

    /** ['switches' => [id => ['switch' => EthernetSwitch, 'config', 'snapshot', 'error', 'checked_at', 'same_as' => id of the
        row of the same switch, which is in the map instead]], 'map'] (a
        snapshot is null until its switch has answered once, the map until one of them has; checked_at: when the switch
        was last asked), or null without a switch. $notOlderThan and $wait go to SnapshotCache::current(); $extra:
        modules the database does not hold yet (one at its start). A cache-only reader builds the same map
        while a separate process refreshes the raw switch readings. An observer also leaves learned identities
        and link history to the poller. */
    public static function current(?int $notOlderThan = null, ?float $wait = null, iterable $extra = [],
                                   ?int $maxAge = null, bool $cacheOnly = false, bool $observeOnly = false): ?array
    {
        [$switches, $disabled] = EthernetSwitch::orderBy('id')->get()->partition->enabled;
        if ($switches->isEmpty())
            return null;
        $states = [];
        foreach ($switches as $switch)
        {
            $config = $switch->config();
            $cache = self::snapshotCache($config);
            $state = ($cacheOnly || $observeOnly) ? $cache->last() : $cache->current($notOlderThan, $wait ?? SnapshotCache::LOCK_WAIT, $maxAge);
            if (!$observeOnly && $state['snapshot'] && !$state['error'])
                self::remember($switch, $state['snapshot']);
            $states[$switch->id] = ['switch' => $switch, 'config' => $switch->config(), 'snapshot' => $state['snapshot'],
                                    'error' => $state['error'], 'checked_at' => $state['checked_at'], 'busy' => $state['busy'] ?? false,
                                    'deferred' => $state['deferred'] ?? false];
        }

        // one switch under two addresses (its IP and its name, say) answers with one base MAC: the later row stays out
        // of the map, or every module would tie between their twin ports
        $first = [];
        foreach ($states as $id => $state)
        {
            $mac = $state['snapshot']['identity']['mac'] ?? null;
            $states[$id]['same_as'] = $mac !== null && isset($first[$mac]) ? $first[$mac] : null;
            if ($mac !== null && !isset($first[$mac]))
                $first[$mac] = $id;
        }

        $parts = [];
        foreach ($states as $id => $state)
            if (!$state['same_as'])
                $parts[] = ['id' => $id, 'name' => $state['switch']->hostname(), 'snapshot' => $state['snapshot'],
                            'answering' => self::answering($state), 'own_macs' => $state['switch']->own_macs ?? [],
                            'links' => $state['switch']->links ?? [], 'powered_links' => $observeOnly
                                ? Cache::get('switch-powered-links:'.$id)['links'] ?? [] : self::poweredLinks($state)];
        $snapshots = array_values(array_filter(array_column($parts, 'snapshot')));
        $extra = is_array($extra) ? $extra : iterator_to_array($extra, false);
        $protected = $disabled->mapWithKeys(fn ($s) => [$s->id => [
            'name' => $s->hostname(),
            'own_macs' => array_map('strtolower', array_filter([...($s->own_macs ?? []), $s->base_mac])),
        ]])->all();
        $map = $snapshots
            ? (new StandMap($parts, array_merge(self::modulesOn($snapshots), $extra),
                app(NetworkStatus::class)->serverMac(), $protected))->build()
            : null;
        if ($map && !$observeOnly)
            foreach ($states as $id => $state)
                if (self::answering($state) && isset($map['switches'][$id]))
                    self::rememberLinks($state, $map['switches'][$id]['links'] + $map['switches'][$id]['protected_links']);
        return ['switches' => $states, 'map' => $map];
    }

    /** A reboot can flush the MAC table. USB-only runs may never appear there at all. */
    public static function unmappedChecks(array $stand, int $passedSeconds = 0): \Illuminate\Support\Collection
    {
        $mapped = [];
        foreach ($stand['map']['tiles'] as $tile)
            foreach ($tile['modules'] as $cm)
                $mapped[] = $cm->id;
        return Cm::whereNotIn('id', $mapped)
            ->where(fn ($q) => $q->whereNull('switch_id')->orWhereIn('switch_id', array_keys($stand['switches'])))
            ->where(function ($q) use ($passedSeconds) {
                $now = now()->toImmutable();
                $q->where('phase', 'firstboot')->where('os_check', 'waiting')
                    ->where('phase_started_at', '>', $now->subSeconds(Cm::FIRSTBOOT_SECONDS))->where('phase_started_at', '<=', $now);
                $q->orWhere(fn ($q) => $q->where('usb_fallback', true)->where(fn ($q) => $q
                    ->whereBetween('polled_at', [$now->subSeconds(Cm::ON_BENCH_SECONDS), $now])
                    ->orWhere(fn ($q) => $q->whereIn('phase', Cm::ACTIVE_PHASES)
                        ->whereBetween('provisioning_started_at', [$now->subHours(Cm::ACTIVE_HOURS), $now]))
                    ->orWhere(fn ($q) => $q->whereIn('phase', ['done', 'failed'])
                        ->whereBetween('phase_started_at', [$now->subSeconds(Cm::ON_BENCH_SECONDS), $now]))));
                if ($passedSeconds > 0)
                    $q->orWhere(fn ($q) => $q->where('phase', 'done')->where('os_check', 'passed')
                        ->where('os_checked_at', '>', $now->subSeconds($passedSeconds))->where('os_checked_at', '<=', $now));
                // A first-boot timeout records the failed phase without receiving an OS report.
                $q->orWhere(fn ($q) => $q->where('phase', 'failed')->where('os_check', 'failed')
                    ->whereRaw('COALESCE(os_checked_at, phase_started_at) > ? AND COALESCE(os_checked_at, phase_started_at) <= ?',
                        [$now->subSeconds(Cm::ON_BENCH_SECONDS), $now]));
            })->orderBy('serial')->limit(96)->get();
    }

    public static function refreshSnapshots(int $maxAge): void
    {
        foreach (EthernetSwitch::enabled()->orderBy('id')->get() as $switch)
            self::snapshotCache($switch->config())->current(null, 0, $maxAge);
    }

    private static function snapshotCache(array $config): SnapshotCache
    {
        return new SnapshotCache($config['host'], fn (?array &$inventory) => SwitchSnapshot::forConfig($config)->take($inventory));
    }

    /** The switch answered its last poll */
    public static function answering(array $state): bool
    {
        return $state['snapshot'] !== null && $state['error'] === null;
    }

    /** The port a module is on now: the one the map gives its MAC (StandMap::owners()), if the module is among the
        port's modules there. Never an uplink, a port without link or a port where the switch still lists its MAC next
        to the module now plugged in there (StandMap::present()); null when the switches do not show it */
    public static function tileOf(?array $map, Cm $cm): ?array
    {
        $key = $map && $cm->mac ? ($map['owners'][strtolower($cm->mac)]['key'] ?? null) : null;
        $tile = $key !== null ? ($map['tiles'][$key] ?? null) : null;
        if (!$tile)
            return null;
        $serials = array_map(function ($module) { return $module->serial; }, $tile['modules']);
        return in_array($cm->serial, $serials, true) ? $tile : null;
    }

    /** Why a module is not on the map: no switch shows it, and which switches could not be asked */
    public static function notSeen(array $stand): string
    {
        $silent = [];
        foreach ($stand['switches'] as $state)
            if (!self::answering($state))
                $silent[] = $state['switch']->hostname();
        return $silent ? 'not seen on the switches ('.implode(', ', $silent).' '.(count($silent) === 1 ? 'does' : 'do').' not answer)'
                       : 'not seen on the switch';
    }

    /* A link is found again while both switches answer; while its neighbour is silent the map keeps it from here. One
       snapshot without the neighbour's MAC on it does not forget it (a neighbour just back is learnt there with its
       next answers), the next one does, and so does the port's link going down */
    protected static function rememberLinks(array $state, array $found): void
    {
        $switch = $state['switch'];
        $takenAt = (int) $state['snapshot']['taken_at'];
        $up = array_column($state['snapshot']['ports'], 'up', 'ifIndex');
        $links = $found;
        foreach ($switch->links ?? [] as $ifIndex => $neighbour)
        {
            $miss = 'switch-link-miss:'.$switch->id.':'.$ifIndex;
            if (isset($found[$ifIndex]) || !($up[$ifIndex] ?? false))
            {
                Cache::forget($miss);
                continue;
            }
            $first = Cache::get($miss);
            if ($first === null || $first >= $takenAt)
            {
                Cache::put($miss, $first ?? $takenAt, 3600);
                $links[$ifIndex] = (int) $neighbour;
            }
            else
                Cache::forget($miss);
        }
        ksort($links);
        if ($links != ($switch->links ?? []))
            $switch->forceFill(['links' => $links])->save();
    }

    /* Safety-only memory: keep a known switch protected while it draws PoE without Ethernet. Unlike topology
       links, this evidence never classifies an up port or claims ownership of a module after a replacement. */
    protected static function poweredLinks(array $state): array
    {
        $key = 'switch-powered-links:'.$state['switch']->id;
        try
        {
            return Cache::lock($key.':lock', 5)->block(1, function () use ($state, $key) {
                $saved = Cache::get($key, ['taken_at' => -1, 'links' => []]);
                $takenAt = (int) ($state['snapshot']['taken_at'] ?? -1);
                // Readers finish out of order; an old up snapshot must not forget a newer powered-down link.
                if (!self::answering($state) || $takenAt <= $saved['taken_at'])
                    return $saved['links'];
                $links = [];
                foreach ($state['snapshot']['ports'] as $port)
                    if (!$port['up'] && ($port['poe']['state'] ?? null) === 'delivering')
                    {
                        $neighbour = $saved['links'][$port['ifIndex']] ?? ($state['switch']->links[$port['ifIndex']] ?? null);
                        if ($neighbour !== null)
                            $links[$port['ifIndex']] = (int) $neighbour;
                    }
                Cache::forever($key, ['taken_at' => $takenAt, 'links' => $links]);
                return $links;
            });
        }
        catch (\Illuminate\Contracts\Cache\LockTimeoutException $e)
        {
            // Contention cannot make a known switch eligible for a power cut.
            return (Cache::get($key)['links'] ?? []) + ($state['switch']->links ?? []);
        }
    }

    /* What the switch said about itself; a base MAC another row holds already stays unset (two rows for one switch) */
    protected static function remember(EthernetSwitch $switch, array $snapshot): void
    {
        $name = $snapshot['identity']['name'] ?? null;
        if ($name !== null)
            $switch->sys_name = $name;
        if (isset($snapshot['own_macs']))
            $switch->own_macs = $snapshot['own_macs'];
        if ($snapshot['mac_method'] ?? null)
            $switch->method_detected = $snapshot['mac_method'];
        $mac = $snapshot['identity']['mac'] ?? null;
        if ($mac && $mac !== $switch->base_mac && !EthernetSwitch::where('base_mac', $mac)->whereKeyNot($switch->id)->exists())
            $switch->base_mac = $mac;
        if ($switch->isDirty())
            $switch->save();
    }

    /* Modules behind ports with a link and few enough addresses to be devices, not uplinks */
    protected static function modulesOn(array $snapshots)
    {
        $macs = [];
        foreach ($snapshots as $snapshot)
            foreach ($snapshot['ports'] as $port)
                if ($port['up'] && ($port['mac_count'] ?? count($port['macs'])) <= self::LOOKUP_MACS)
                    foreach ($port['macs'] as $mac)
                        $macs[strtolower($mac)] = true;
        $modules = [];
        foreach (array_chunk(array_keys($macs), 500) as $chunk)
            foreach (Cm::whereIn(DB::raw('lower(mac)'), $chunk)->get() as $cm)
                $modules[] = $cm;
        return $modules;
    }
}
