<?php

namespace App\Console\Commands;

use App\Jobs\PrintSensorLabel;
use App\Jobs\SyncNetBoxDevice;
use App\Models\Cm;
use App\Models\SensorPrint;
use App\Models\Setting;
use App\Services\UsbPrep;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Invoked only as the application user after replacing the authenticated SQLite snapshot. */
class BackupsRestoreFinalize extends Command
{
    protected $signature = 'backups:restore-finalize {--deactivate-project} {--usb-prep-only}';
    protected $description = 'Clear restored runtime work without replaying provisioning or notifications';

    public function handle(): int
    {
        DB::transaction(function () {
            $reason = 'Interrupted before station backup restoration. Start a fresh run.';
            if (Schema::hasTable('usb_prep_boards')) app(UsbPrep::class)->cancelRestoredWrites($reason);
            // Either restore may be older than a completed physical print or an inventory update.
            if (Schema::hasTable('sensor_prints')) {
                SensorPrint::whereIn('state', SensorPrint::PENDING)->update([
                    'state' => 'unknown', 'note' => 'Restored from backup. Delivery is uncertain.',
                ]);
            }
            if ($this->option('usb-prep-only')) {
                if (Schema::hasTable('jobs')) {
                    DB::table('jobs')->whereRaw('json_valid(payload)')
                        ->whereIn('payload->displayName', [PrintSensorLabel::class, SyncNetBoxDevice::class])->delete();
                }
                return;
            }
            foreach (['jobs', 'failed_jobs', 'job_batches', 'sessions', 'cache', 'cache_locks', 'password_resets',
                'password_reset_tokens', 'configuration_transfer_operations', 'station_setup_runs'] as $table) {
                if (Schema::hasTable($table)) DB::table($table)->delete();
            }
            if (Schema::hasTable('production_attempts'))
                DB::table('production_attempts')->where('outcome', 'unfinished')->update(['outcome' => 'interrupted', 'cause' => 'Station restored']);
            Cm::whereIn('phase', Cm::ACTIVE_PHASES)->update(['phase' => 'failed', 'phase_detail' => $reason]);
            Setting::updateOrCreate(['key' => 'usb_prep_until'], ['value' => '0']);
            if ($this->option('deactivate-project')) Setting::destroy('active_project');
        });
        if (!$this->option('usb-prep-only')) Artisan::call('optimize:clear');
        $this->line('{"ok":true}');
        return self::SUCCESS;
    }
}
