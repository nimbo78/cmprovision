<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\StationUpdates;

class UpdatesCheck extends Command
{
    protected $signature = 'updates:check {--timer : Also advance the opt-in installation schedule}';
    protected $description = 'Run station update checks and housekeeping';
    public function handle(StationUpdates $updates): int
    {
        try {
            if ($this->option('timer')) $updates->timer();
            else $updates->scheduled();
            return self::SUCCESS;
        }
        catch (\Throwable $error) { report($error); return self::FAILURE; }
    }
}
