<?php

namespace App\Console\Commands;

use App\Models\Cm;
use App\Services\ModuleOperationBusy;
use App\Services\StationSetup;
use Illuminate\Console\Command;

class CancelStationSetup extends Command
{
    protected $signature = 'station-setup:cancel {generation? : List active generations when omitted}';
    protected $description = 'Retire a live installed OS setup generation on this source station';

    public function handle(StationSetup $setup): int
    {
        $generation = $this->argument('generation');
        if ($generation === null) {
            $rows = Cm::where('station_setup_required', true)->whereIn('phase', Cm::ACTIVE_PHASES)
                ->orderBy('id')->get(['serial', 'mac', 'project_id', 'phase', 'diagnostics_token']);
            $this->table(['Serial', 'MAC', 'Project', 'Phase', 'Generation'],
                $rows->map(fn (Cm $cm) => [$cm->serial, $cm->mac, $cm->project_id, $cm->phase, $cm->stationSetupGeneration()])->all());
            return self::SUCCESS;
        }
        $target = $setup->target($generation);
        if (!$target) {
            $this->error('No unique active target matches this generation.');
            return self::FAILURE;
        }
        $this->line('Target '.$target->serial.'  MAC '.$target->mac.'  Project #'.$target->project_id);
        if (!$this->confirm('Retire this generation on the source station?')) return self::FAILURE;
        try {
            if ($setup->cancel($target, $generation)) {
                $this->info('Generation retired. Stop the previous target write before starting another.');
                return self::SUCCESS;
            }
        } catch (ModuleOperationBusy $e) {
            $this->warn('The module is busy. Retry this cancellation shortly.');
            return self::FAILURE;
        }
        $this->error('The generation changed before cancellation.');
        return self::FAILURE;
    }
}
