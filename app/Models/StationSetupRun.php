<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;

class StationSetupRun extends Model
{
    protected $guarded = ['id'];
    protected $hidden = ['settings', 'run', 'host_key', 'web_setup_code', 'approved_fingerprint'];
    protected $casts = ['settings' => 'encrypted:array', 'web_setup_code' => 'encrypted', 'expires_at' => 'datetime'];

    public static function forTarget(Cm $cm): Builder
    {
        return self::where('cm_id', $cm->id)->where('run', $cm->diagnostics_token)
            ->where('target_mac', $cm->mac)->where('target_project_id', $cm->project_id)
            ->where('target_serial', $cm->serial)->where('target_cid', $cm->cid);
    }

    public static function applied(Cm $cm): Builder
    {
        return self::forTarget($cm)->where('state', 'applied')->whereNotNull('approved_fingerprint')
            ->where('expires_at', '>', now());
    }

    public static function availableCode(Cm $cm): Builder
    {
        return self::applied($cm)->whereNotNull('web_setup_code');
    }

    public function pendingGrant(Cm $cm, string $generation, string $fingerprint): Builder
    {
        return self::forTarget($cm)->whereKey($this->id)->where('run', $generation)->where('state', 'pending')
            ->where('approved_fingerprint', $fingerprint)->where('expires_at', '>', now())
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('cms')->whereColumn('cms.id', 'station_setup_runs.cm_id')
                ->whereColumn('cms.diagnostics_token', 'station_setup_runs.run')->where('cms.station_setup_required', true)
                ->where('cms.phase', 'postinstall'));
    }
}
