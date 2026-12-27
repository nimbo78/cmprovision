<?php

namespace App\Models;

use App\Support\ShortCause;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** One accepted project start, including refusals. Progress reports and resumed pieces share its id. */
class ProductionAttempt extends Model
{
    public $timestamps = false;
    protected $casts = ['started_at' => 'datetime', 'confirmed_at' => 'datetime'];

    public static function begin(Cm $cm, ?Project $project, bool $imported = false): ?int
    {
        if ($cm->production_attempt_id) {
            static::whereKey($cm->production_attempt_id)->where('outcome', 'unfinished')
                ->update(['outcome' => 'interrupted', 'cause' => 'Replaced by a new start']);
        }
        if ($cm->usb_prep_at) return null;

        return static::query()->insertGetId([
            'serial' => strtolower($cm->serial), 'mac' => $cm->mac_unreported ? null : $cm->mac,
            'project_id' => $cm->project_id, 'project_name' => $project?->name,
            'started_at' => $cm->provisioning_started_at, 'imported' => $imported,
        ] + self::result($cm));
    }

    private static function result(Cm $cm): array
    {
        $outcome = 'unfinished';
        $cause = $seconds = null;
        if ($cm->phase === 'done' || (!$cm->phase && $cm->provisioning_complete_at)) {
            $outcome = 'done';
            $end = $cm->provisioning_complete_at ?? $cm->phase_started_at;
            if ($end && $end->gte($cm->provisioning_started_at))
                $seconds = $end->getTimestamp() - $cm->provisioning_started_at->getTimestamp();
        } elseif ($cm->phase === 'failed') {
            $interrupted = Str::startsWith((string) $cm->phase_detail, [
                'USB batch write interrupted', 'Operator marked the USB batch write as interrupted',
                'USB Prep stopped before', 'The USB board stopped reporting', 'Interrupted:',
                'Interrupted before station backup restoration', 'Installed OS access canceled',
            ]);
            $outcome = $interrupted ? 'interrupted' : 'failed';
            $cause = $interrupted ? 'Interrupted' : ShortCause::for($cm)['cause'];
        }
        return compact('outcome', 'cause', 'seconds');
    }

    public static function recordResult(Cm $cm): void
    {
        if (!$cm->production_attempt_id || !$cm->phase) return;
        $finished = in_array($cm->phase, ['failed', 'done'], true);
        $resumed = $cm->wasChanged('phase') && $cm->phase === 'write' && $cm->getRawOriginal('phase') === 'failed';
        if (!$resumed && (!$finished || !$cm->wasChanged(['phase', 'phase_detail', 'provisioning_complete_at',
            'storage_diagnostics', 'eeprom_result', 'pre_script_output', 'post_script_output', 'os_check_output']))) return;
        $result = self::result($cm);
        // A resumed attempt can fail later for a different reason. Don't carry an old verdict forward.
        if ($resumed) $result += ['confirmed_at' => null, 'confirmed_by' => null];
        static::whereKey($cm->production_attempt_id)->update($result);
    }
}
