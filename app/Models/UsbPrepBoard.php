<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class UsbPrepBoard extends Model
{
    // The single-board prototype issued its script with a project-specific EEPROM URL.
    public const LEGACY_BATCH = '00000000-0000-4000-8000-000000000000';
    public const RETRYABLE = ['done', 'failed', 'blocked', 'interrupted'];

    protected $primaryKey = 'serial';
    protected $keyType = 'string';
    public $incrementing = false;
    protected $fillable = ['serial', 'batch_id', 'mac', 'cid', 'hostname', 'project_id', 'image_sha', 'origin', 'run', 'boot_id', 'state', 'attempt', 'error'];
    protected $casts = ['project_id' => 'integer', 'attempt' => 'integer'];
    protected $hidden = ['run'];

    public function module(): HasOne
    {
        return $this->hasOne(Cm::class, 'serial', 'serial');
    }

    /** A failed detection has no storage identity and no script listening for Flash again. */
    public function missingStorage(): bool
    {
        return $this->state === 'failed' && $this->cid === '';
    }

    public function canRetry(): bool
    {
        return !$this->missingStorage() && in_array($this->state, self::RETRYABLE, true);
    }

    /** A module can already describe a later run while this USB attempt is still listed. */
    public function matchesAttempt(): bool
    {
        $cm = $this->module;
        return $cm?->report_token && $this->run && hash_equals($this->run, hash('sha256', $cm->report_token))
            && $cm->mac === $this->mac && ($cm->cid ? strcasecmp($this->cid, $cm->cid) === 0 : $this->missingStorage())
            && $cm->project_id === $this->project_id;
    }

    /** Re-provision must check the same reservation before erasing the boot sector as at boot. */
    public function bootBlocker(?string $batchId, bool $usbBoot): ?string
    {
        if ($batchId !== null && $this->batch_id === $batchId)
            return $usbBoot ? null : 'This board is in the current USB batch. Stop USB Prep on the Dashboard before re-provisioning over Ethernet.';

        return $this->state === 'running' ? 'A USB batch write is still running on this board.' : null;
    }
}
