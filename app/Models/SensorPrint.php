<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SensorPrint extends Model
{
    protected $fillable = ['cm_id', 'run', 'kind', 'automatic', 'state', 'completed', 'note', 'printer'];
    protected $casts = ['completed' => 'integer'];
    public const PENDING = ['queued', 'printing'];

    public function cm()
    {
        return $this->belongsTo(Cm::class);
    }

    public function summary(): string
    {
        $prefix = $this->kind === 'pair' && $this->completed === 1 ? 'Case acknowledged. Box: ' : '';
        return $prefix.match ($this->state) {
            'queued' => 'Queued',
            'printing' => 'Printing…',
            'sent' => $this->kind === 'probe' ? $this->note : 'Printer acknowledged',
            'observed' => 'Print cycle observed ('.$this->note.').'.($this->kind === 'pair' ? ' Check both labels.' : ''),
            'submitted' => 'Sent over Wi-Fi. Check the printout.',
            'unknown' => ($this->note ? $this->note.' ' : '').'Check the printout before retrying.',
            'skipped' => $this->note ?: 'Module or settings changed. Not sent.',
            default => $this->note ?: 'Printer not available.',
        };
    }
}
