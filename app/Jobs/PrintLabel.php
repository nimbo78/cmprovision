<?php

namespace App\Jobs;

use App\Models\Cm;
use App\Services\LabelPrinter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/* A module's preinstall label once its board is known (ResolveBoards::settle()); what the printer says goes to the
   module's log (LabelPrinter) */
class PrintLabel implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $cmId;
    public ?string $generation = null;
    public $timeout = 80;   // under the database queue's retry_after (90 s): never printed twice

    public function __construct(int $cmId, ?string $generation = null)
    {
        $this->cmId = $cmId;
        $this->generation = $generation;
        $this->onQueue('boards');
    }

    public function handle(): void
    {
        $cm = Cm::find($this->cmId);
        if (!$cm || ($this->generation !== null && $this->generation !== $cm->stationSetupGeneration())) return;
        if ($cm->station_setup_required && (!$this->generation || !\App\Models\StationSetupRun::applied($cm)->exists())) return;
        LabelPrinter::print($cm);
    }
}
