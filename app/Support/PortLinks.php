<?php

namespace App\Support;

/** Display-only cable pairs. Never use a traced endpoint as an owner or a PoE target. */
final class PortLinks
{
    public static function tag(int $id): string
    {
        return sprintf('SW%02d', $id);
    }

    public static function socket(array $tile): string
    {
        $number = $tile['panel_number'] ?? $tile['number'] ?? $tile['name'];
        return ($tile['sfp'] ? 'X' : '').$number;
    }

    public static function rate(array $a, array $b): ?string
    {
        $rate = $a['speed'];
        if (!$rate || $rate !== $b['speed'])
            return null;
        return $rate >= 1000 ? ($rate / 1000).' Gb/s' : $rate.' Mb/s';
    }

    /** @return array<string,array> Local tile key => the confirmed remote tile. */
    public static function peers(array $map, array $liveMacs): array
    {
        // StandMap may remember an offline switch or see multiple switches behind one MAC table entry.
        // A cable requires direct neighbour evidence from both live panels.
        $ends = [];
        foreach ($map['tiles'] as $key => $tile) {
            $id = $tile['switch_id'];
            $other = $map['switches'][$id]['links'][$tile['ifIndex']] ?? null;
            if (!$tile['up'] || $tile['link_up'] === false || !isset($liveMacs[$id], $liveMacs[$other])
                || count($tile['neighbors']) !== 1)
                continue;
            $neighbor = reset($tile['neighbors']);
            $mac = ($neighbor['mac'] ?? null) ?: ($neighbor['port_mac'] ?? null);
            if (!$mac || !in_array(strtolower($mac), $liveMacs[$other], true))
                continue;
            $ends[$id][$other][$key] = trim($neighbor['port'] ?? '');
        }

        $claims = [];
        foreach ($ends as $id => $destinations) {
            foreach ($destinations as $other => $local) {
                $remote = $ends[$other][$id] ?? [];
                foreach ($local as $key => $reported) {
                    // LLDP may carry an interface description shared by both ends of a cable.
                    // Never extract the last digits of a description or pair parallel links by order.
                    $matches = [];
                    foreach ($remote as $candidate => $_) {
                        $port = $map['tiles'][$candidate];
                        if ($reported === '' || strcasecmp($reported, $port['name']) === 0 || $reported === $port['alias'])
                            $matches[] = $candidate;
                    }
                    if (count($matches) === 1)
                        $claims[$key] = $matches[0];
                }
            }
        }
        $peers = [];
        $counts = array_count_values($claims);
        foreach ($claims as $key => $peer)
            if (($claims[$peer] ?? null) === $key && $counts[$key] === 1 && $counts[$peer] === 1)
                $peers[$key] = $map['tiles'][$peer];
        return $peers;
    }
}
