<?php

namespace App\Support;

use App\Models\EthernetSwitch;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;

/** Presentation only. Stand discovery must keep its stable resolution of duplicate switches. */
final class SwitchDisplayOrder
{
    private const KEY = 'switch_display_order';

    public static function ranks(): array
    {
        $ids = json_decode(Setting::find(self::KEY)?->value ?? '[]', true);
        return is_array($ids) && array_is_list($ids) ? array_flip(array_filter($ids, 'is_int')) : [];
    }

    public static function compare(array $ranks, int $a, int $b): int
    {
        return ($ranks[$a] ?? PHP_INT_MAX) <=> ($ranks[$b] ?? PHP_INT_MAX);
    }

    public static function all()
    {
        $ranks = self::ranks();
        return EthernetSwitch::all()->sort(static fn ($a, $b) =>
            self::compare($ranks, $a->id, $b->id) ?: strnatcasecmp($a->hostname(), $b->hostname()) ?: $a->id <=> $b->id);
    }

    public static function move(int $id, int $neighbor, int $step): bool
    {
        if (!in_array($step, [-1, 1], true)) return false;
        return DB::transaction(function () use ($id, $neighbor, $step) {
            $ids = self::all()->values()->modelKeys();
            $index = array_search($id, $ids, true);
            if ($index === false || ($ids[$index + $step] ?? null) !== $neighbor) return false;
            $ids[$index] = $neighbor;
            $ids[$index + $step] = $id;
            Setting::updateOrCreate(['key' => self::KEY], ['value' => json_encode($ids, JSON_THROW_ON_ERROR)]);
            return true;
        });
    }
}
