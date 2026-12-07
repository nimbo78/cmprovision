<?php

namespace App\Console\Commands;

use App\Services\ModuleOperationBusy;
use App\Services\StationSetup;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

class AuthorizeStationSetup extends Command
{
    protected $signature = 'station-setup:authorize {generation} {fingerprint}';
    protected $description = 'Authorize the exact target key verified through an independent physical channel';

    public function handle(StationSetup $setup): int
    {
        $generation = $this->argument('generation');
        $fingerprint = $this->argument('fingerprint');
        if (!preg_match('/^[A-Za-z0-9]{40}$/D', $generation) || !StationSetup::validFingerprint($fingerprint)) {
            $this->error('Enter the current generation and full OpenSSH SHA256 fingerprint read from the target.');
            return self::FAILURE;
        }
        $cm = $setup->target($generation);
        if (!$cm || $cm->phase !== 'postinstall') {
            $this->error('No unique target is waiting for this generation.');
            return self::FAILURE;
        }
        $name = preg_replace('/[[:cntrl:]]/', ' ', (string) $cm->project()->value('name'));
        $this->line('Project #'.$cm->project_id.' '.OutputFormatter::escape($name));
        $this->line('Target '.$cm->serial.'  MAC '.$cm->mac.'  CID '.$cm->cid);
        $this->line('Fingerprint '.$fingerprint);
        if (!$this->confirm('Authorize this physical target for this generation?')) return self::FAILURE;
        try {
            if ($setup->authorize($cm, $generation, $fingerprint)) {
                $this->info('Target authorized for this provisioning run.');
                return self::SUCCESS;
            }
        } catch (ModuleOperationBusy $e) {
            $this->warn('The module is busy. Retry this confirmation shortly.');
            return self::FAILURE;
        }
        $this->error('This authorization conflicts with the current target, or the run has expired.');
        return self::FAILURE;
    }
}
