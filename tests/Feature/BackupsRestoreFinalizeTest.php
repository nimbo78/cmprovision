<?php

namespace Tests\Feature;

use App\Jobs\PrintSensorLabel;
use App\Jobs\SyncNetBoxDevice;
use App\Models\SensorPrint;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class BackupsRestoreFinalizeTest extends TestCase
{
    use RefreshDatabase;

    public function test_both_restore_paths_retire_outbound_work_without_replaying_it(): void
    {
        foreach (['--usb-prep-only', ''] as $option) {
            $tickets = [];
            foreach (SensorPrint::PENDING as $state) {
                $tickets[] = SensorPrint::create(['run' => 'sample', 'kind' => 'probe', 'state' => $state]);
            }
            foreach ([PrintSensorLabel::class, SyncNetBoxDevice::class, 'unrelated'] as $job) {
                DB::table('jobs')->insert(['queue' => 'default', 'payload' => json_encode(['displayName' => $job]),
                    'attempts' => 0, 'reserved_at' => null, 'available_at' => time(), 'created_at' => time()]);
            }
            $this->artisan(trim('backups:restore-finalize '.$option))->assertSuccessful();
            $this->assertSame($option ? ['unrelated'] : [], DB::table('jobs')->pluck('payload')
                ->map(fn ($payload) => json_decode($payload)->displayName)->all());
            foreach ($tickets as $ticket) {
                $this->assertSame('unknown', $ticket->refresh()->state);
                $this->assertStringContainsString('Check the printout', $ticket->summary());
            }
            $this->assertFalse(SensorPrint::whereIn('state', SensorPrint::PENDING)->exists());
        }
    }

    public function test_restored_runtime_state_is_inert_and_missing_payloads_disable_project(): void
    {
        Setting::updateOrCreate(['key' => 'active_project'], ['value' => '78']);
        Setting::updateOrCreate(['key' => 'usb_prep_until'], ['value' => '9999999999']);
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null, 'available_at' => time(), 'created_at' => time()]);
        $this->artisan('backups:restore-finalize --deactivate-project')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertNull(Setting::find('active_project'));
        $this->assertSame('0', Setting::find('usb_prep_until')->value);
    }

    public function test_cli_restore_revokes_only_the_legacy_permission_and_probes_the_installed_command(): void
    {
        if (!is_executable('/bin/sh') || !is_executable('/usr/bin/php')) $this->markTestSkipped('Requires POSIX sh and PHP CLI.');
        $dir = sys_get_temp_dir().'/cmprovision-restore-usb-'.bin2hex(random_bytes(6));
        mkdir($dir.'/database', 0755, true);
        try {
            $script = str_replace("\r\n", "\n", file_get_contents(base_path('tools/restore.sh')));
            $this->assertSame(1, preg_match('/^retire_restored_usb_prep\(\)\n\{.*?^\}\n/ms', $script, $matches));
            $run = <<<'SH'
set -eu
APP=$1
runuser() {
    [ "$1 $2 $3" = "-u www-data --" ] || exit 70
    shift 3
    "$@"
}
SH;
            $run .= "\n".$matches[0]."\nretire_restored_usb_prep";
            file_put_contents($dir.'/artisan', <<<'SH'
#!/bin/sh
case "$*" in
    "help backups:restore-finalize") [ -f "$0.supported" ] && echo '  --usb-prep-only   Clear USB attempts';;
    "backups:restore-finalize --usb-prep-only") [ -f "$0.supported" ] && touch "$0.called";;
    *) exit 71;;
esac
SH);
            chmod($dir.'/artisan', 0755);
            $db = new \PDO('sqlite:'.$dir.'/database/database.sqlite');
            $db->exec('CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT); CREATE TABLE cms (serial TEXT PRIMARY KEY, report_token TEXT, phase TEXT, phase_detail TEXT)');
            $serial = '0000000000000001';
            $token = 'current-test-token';
            foreach ([[null, true], ['armed', true], ['issued', true], ['running', true], ['running', false]] as [$state, $matchesRun]) {
                $db->exec('DELETE FROM settings; DELETE FROM cms');
                $put = $db->prepare('INSERT INTO settings (key, value) VALUES (?, ?)');
                $put->execute(['usb_prep_until', '9999999999']);
                $db->prepare('INSERT INTO cms VALUES (?, ?, ?, ?)')->execute([$serial, $token, 'write', 'Current write']);
                if ($state !== null) {
                    $put->execute(['usb_prep_project', json_encode(['serial' => $serial, 'state' => $state,
                        'run' => hash('sha256', $matchesRun ? $token : 'previous-test-token')])]);
                }
                (new Process(['/bin/sh', '-c', $run, 'restore-fixture', $dir]))->mustRun();
                $this->assertFileDoesNotExist($dir.'/artisan.called');
                $this->assertFalse($db->query("SELECT value FROM settings WHERE key='usb_prep_project'")->fetchColumn());
                $this->assertSame($state === null ? '9999999999' : '0', $db->query("SELECT value FROM settings WHERE key='usb_prep_until'")->fetchColumn());
                [$after, $phase] = $db->query('SELECT report_token, phase FROM cms')->fetch(\PDO::FETCH_NUM);
                $revoked = $matchesRun && in_array($state, ['issued', 'running'], true);
                $this->assertSame($revoked, $after !== $token);
                $this->assertSame($revoked ? 'failed' : 'write', $phase);
            }
            touch($dir.'/artisan.supported');
            (new Process(['/bin/sh', '-c', $run, 'restore-fixture', $dir]))->mustRun();
            $this->assertFileExists($dir.'/artisan.called');
        } finally {
            File::deleteDirectory($dir);
        }
    }
}
