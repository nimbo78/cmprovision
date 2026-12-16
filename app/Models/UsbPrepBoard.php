<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UsbPrepBoard extends Model
{
    // The single-board prototype issued its script with a project-specific EEPROM URL.
    public const LEGACY_BATCH = '00000000-0000-4000-8000-000000000000';

    protected $primaryKey = 'serial';
    protected $keyType = 'string';
    public $incrementing = false;
    protected $fillable = ['serial', 'batch_id', 'mac', 'cid', 'hostname', 'project_id', 'image_sha', 'origin', 'run', 'boot_id', 'state', 'attempt', 'error'];
    protected $casts = ['project_id' => 'integer', 'attempt' => 'integer'];
    protected $hidden = ['run'];
}
