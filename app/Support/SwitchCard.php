<?php

namespace App\Support;

use App\Services\Switch\HuaweiSwitchTelemetry;

/** Switch identity and readings shared by the web front panel and local displays. */
final class SwitchCard
{
    public static function fromState(array $state, ?array $panel, int $now): array
    {
        $snapshot = $state['snapshot'];
        $identity = $snapshot['identity'] ?? [];
        $name = $state['switch']->hostname();
        $host = $state['config']['host'];
        $model = $panel['model'] ?? $snapshot['model'] ?? '';
        $taken = $snapshot['taken_at'] ?? null;
        // Allow two display polls, or two slow polls plus one display interval.
        $grace = max(2 * WallboardSnapshot::WALLBOARD_SECONDS,
            2 * ($snapshot['duration'] ?? 0) + WallboardSnapshot::WALLBOARD_SECONDS);
        $poll = match (true) {
            $state['error'] !== null => 'offline',
            $taken === null => 'waiting',
            $now - $taken > $grace => 'late',
            default => 'ok',
        };
        $card = [
            'name' => $name, 'host' => $host,
            'model' => in_array($model, [$name, $host, $identity['name'] ?? null], true) ? '' : $model,
            'serial' => $identity['serial'] ?? null, 'mac' => $identity['mac'] ?? null,
            'poll' => $poll,
        ];
        if (!$snapshot || $state['error'] !== null || $state['same_as'])
            return $card;

        $facts = $snapshot['facts'] ?? [];
        if (!isset($facts['PoE']) && !empty($snapshot['poe'])) {
            $watts = array_column(array_column($snapshot['ports'], 'poe'), 'watts');
            $measured = array_filter($watts, 'is_numeric');
            if ($measured)
                $facts['PoE'] = number_format(array_sum($measured), 1, '.', '').' W';
        }
        // This chassis has two physical inputs, even when an optional SNMP reading is missing.
        $inputs = $model === HuaweiSwitchTelemetry::MODEL ? ['PWR1' => 'Unknown', 'PWR2' => 'Unknown'] : [];
        foreach ($facts as $label => $value)
            if (preg_match('/^(?:PWR|PSU)[1-9][0-9]?$/D', $label))
                $inputs[$label] = in_array($value, ['On', 'No input', 'Sleep'], true) ? $value : 'Unknown';
        if ($inputs)
            $card['power_inputs'] = $inputs;
        // Keep the original facts available to previously installed local display packages.
        if ($facts)
            $card['facts'] = $facts;
        return $card;
    }
}
