<?php

namespace Tests\Feature;

use App\Models\Cm;
use App\Models\Image;
use App\Models\Project;
use App\Models\Setting;
use App\Models\UsbPrepBoard;
use App\Services\Configuration\TransferWriter;
use App\Services\FpmsUsbPrep;
use App\Services\UsbDiagnostics;
use App\Services\UsbPrep;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\FakesUsbPrepBootService;
use Tests\TestCase;

class UsbPrepBatchStateTest extends TestCase
{
    use RefreshDatabase, FakesUsbPrepBootService;

    private string $dir;
    private UsbPrep $prep;
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/cmprovision-usb-batch-'.Str::uuid();
        mkdir($this->dir.'/uploads', 0755, true);
        mkdir($this->dir.'/default');
        $this->app->usePublicPath($this->dir);
        $this->fakeRpiboot($this->dir);
        config(['cmprovision.firmware_dir' => $this->dir]);
        file_put_contents($this->dir.'/default/pieeprom-example.bin', ProjectActivationTest::eepromImage("[all]\nBOOT_UART=0\n"));
        $bytes = str_repeat('x', 512);
        $source = gzencode($bytes);
        $image = Image::forceCreate(['filename' => 'example.img.gz', 'filename_on_server' => 'example.gz',
            'filename_extension' => 'gz', 'sha256' => hash('sha256', $source), 'uncompressed_sha256' => hash('sha256', $bytes),
            'uncompressed_size' => strlen($bytes)]);
        file_put_contents($image->imagepath(), $source);
        $this->project = Project::create(['name' => 'Fixture', 'device' => 'cm4', 'storage' => '/dev/mmcblk0',
            'label_moment' => 'never', 'image_id' => $image->id]);
        $this->prep = app(UsbPrep::class);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function startBatch(): array
    {
        $this->prep->start($this->prep->reviewProject($this->project->id));
        return $this->prep->batch();
    }

    private function panel(string $operation = 'usb-menu', array $fields = []): array
    {
        return app(FpmsUsbPrep::class)->handle(['operation' => $operation] + $fields);
    }

    public function test_panel_bootloader_only_borrows_and_restores_rpiboot_without_a_project(): void
    {
        $menu = $this->panel();
        $this->assertSame(['prep'], $menu['actions']);
        $this->assertFalse($this->prep->active());
        $this->assertSame('prep', $this->panel('usb-apply', ['action' => 'prep', 'token' => $menu['token']])['mode']);
        $this->assertNull($this->prep->batch());
        $active = $this->panel();
        $this->assertSame(60, $active['minutes']);
        $this->assertSame(['stop'], $active['actions']);
        $this->assertSame('off', $this->panel('usb-apply', ['action' => 'stop', 'token' => $active['token']])['mode']);
        $this->assertSame(['start', 'stop'], $this->rpibootActions);
    }

    public function test_panel_reviews_the_active_image_and_stops_a_batch_without_revoking_a_write(): void
    {
        Setting::updateOrCreate(['key' => 'active_project'], ['value' => $this->project->id]);
        $menu = $this->panel();
        $this->assertSame(['prep', 'batch'], $menu['actions']);
        $this->assertSame('Fixture', $menu['project']);
        $this->assertSame('example.img.gz', $menu['image']);
        $this->assertArrayNotHasKey('fingerprint', $menu);
        $this->assertFalse($this->prep->active());
        $this->assertSame('batch', $this->panel('usb-apply', ['action' => 'batch', 'token' => $menu['token']])['mode']);
        $batch = $this->prep->batch();
        $running = $this->board($batch, 1, 'running');
        $issued = $this->board($batch, 2, 'issued');
        Setting::destroy('active_project');
        $active = $this->panel();
        $this->assertSame('Fixture', $active['project']);
        $this->panel('usb-apply', ['action' => 'stop', 'token' => $active['token']]);
        $this->assertFalse($this->prep->active());
        $this->assertSame('running', $running->fresh()->state);
        $this->assertSame('cancelled', $issued->fresh()->state);
    }

    public function test_panel_rejects_stale_unavailable_cancelled_and_consumed_choices(): void
    {
        $reject = function ($token, $action) {
            try {
                $this->panel('usb-apply', compact('token', 'action'));
            } catch (\RuntimeException $error) {
                $this->assertNotSame('', $error->getMessage());
                return;
            }
            $this->fail('Stale USB confirmation accepted');
        };
        $reject($this->panel()['token'], 'batch');
        $token = $this->panel()['token'];
        $this->panel('usb-cancel', compact('token'));
        $reject($token, 'prep');
        $token = $this->panel()['token'];
        $this->travel(121)->seconds();
        $reject($token, 'prep');
        Setting::updateOrCreate(['key' => 'active_project'], ['value' => $this->project->id]);
        $token = $this->panel()['token'];
        Setting::destroy('active_project');
        $reject($token, 'batch');
        Setting::updateOrCreate(['key' => 'active_project'], ['value' => $this->project->id]);
        $reject($token, 'batch');
        $token = $this->panel()['token'];
        $this->project->update(['name' => 'Changed']);
        $reject($token, 'batch');
        $this->assertFalse($this->prep->active());
        $token = $this->panel()['token'];
        $this->prep->start();
        $reject($token, 'batch');
        $stop = $this->panel()['token'];
        $this->travel(5)->seconds();
        $this->prep->touch();
        $reject($stop, 'stop');
        $this->prep->stop();
        $first = $this->startBatch();
        $stop = $this->panel()['token'];
        $this->prep->stop($first['id']);
        $second = $this->startBatch();
        $reject($stop, 'stop');
        $this->assertSame($second['id'], $this->prep->batch()['id']);
    }

    private function board(array $batch, int $number, string $state): UsbPrepBoard
    {
        $token = Str::random(40);
        $cm = Cm::create(['serial' => sprintf('%016x', $number), 'mac' => sprintf('02:00:00:00:00:%02x', $number),
            'cid' => sprintf('%032x', $number), 'hostname' => 'cm-'.$number, 'report_token' => $token,
            'project_id' => $batch['project_id'], 'phase' => in_array($state, ['done', 'failed']) ? $state : 'preinstall',
            'provisioning_started_at' => now()]);
        return UsbPrepBoard::create(['serial' => $cm->serial, 'batch_id' => $batch['id'], 'project_id' => $batch['project_id'],
            'mac' => $cm->mac, 'cid' => $cm->cid, 'hostname' => $cm->hostname, 'state' => $state, 'attempt' => 1, 'image_sha' => $batch['image_sha'],
            'origin' => 'http://usb.example.test', 'run' => hash('sha256', $token),
            'boot_id' => $state === 'running' ? (string) Str::uuid() : null]);
    }

    public function test_a_confirmed_batch_survives_idle_hours_and_stop_only_revokes_unstarted_attempts(): void
    {
        $first = $this->startBatch();
        $snapshot = public_path($first['eeprom_path']);
        $this->assertSame($first['eeprom_sha'], hash_file('sha256', $snapshot));
        $this->travel(3)->hours();
        $this->prep->touch();
        $this->artisan('usb-prep:reconcile')->assertSuccessful();
        $this->assertSame($first, $this->prep->batch());
        $this->assertSame(0, $this->prep->until());
        $running = $this->board($first, 1, 'running');
        $issued = $this->board($first, 2, 'issued');
        $runningToken = Cm::where('serial', $running->serial)->value('report_token');
        $issuedToken = Cm::where('serial', $issued->serial)->value('report_token');
        Cache::put('usb-project-script:'.$issued->run, 'cached');
        $this->assertSame('cm-1', $this->prep->boards($first['id'])->firstWhere('serial', $running->serial)->hostname);

        $this->prep->stop($first['id']);
        $this->assertNull($this->prep->batch());
        $this->assertSame('cancelled', $issued->fresh()->state);
        $this->assertNotSame($issuedToken, Cm::where('serial', $issued->serial)->value('report_token'));
        $this->assertNull(Cache::get('usb-project-script:'.$issued->run));
        $this->assertSame('running', $running->fresh()->state);
        $this->assertSame($runningToken, Cm::where('serial', $running->serial)->value('report_token'));
        $this->assertFileExists($snapshot);
        $this->project->update(['eeprom_firmware' => 'default/pieeprom-example.bin', 'eeprom_settings' => "[all]\nBOOT_UART=1\n"]);
        $second = $this->startBatch();
        $this->assertNotSame($first['eeprom_path'], $second['eeprom_path']);
        $this->assertNotSame($first['eeprom_sha'], $second['eeprom_sha']);
        $this->assertSame($first['eeprom_sha'], hash_file('sha256', $snapshot));
        foreach ([$first['id'], null] as $staleTab) {
            try {
                $this->prep->stop($staleTab);
                $this->fail('A stale dashboard stopped the new batch.');
            } catch (\RuntimeException $error) {
                $this->assertStringContainsString('Refresh', $error->getMessage());
            }
        }
        $cm = Cm::where('serial', $running->serial)->firstOrFail();
        $cm->markFailed('Fixture stopped')->save();
        $this->prep->failedProject($cm);
        $this->assertSame('Fixture stopped', $running->fresh()->error);
        $this->assertFileDoesNotExist($snapshot);
        $this->assertFileExists(public_path($second['eeprom_path']));
        $this->prep->stop($second['id']);
        $this->assertFileDoesNotExist(public_path($second['eeprom_path']));
    }

    public function test_a_retry_is_bound_to_the_displayed_batch_serial_and_finished_attempt(): void
    {
        $batch = $this->startBatch();
        $done = $this->board($batch, 1, 'done');
        $failed = $this->board($batch, 2, 'failed');
        $running = $this->board($batch, 3, 'running');
        $this->assertFalse($this->prep->allowRetry((string) Str::uuid(), $done->serial, 1));
        $this->assertFalse($this->prep->allowRetry($batch['id'], $done->serial, 0));
        $this->assertFalse($this->prep->allowRetry($batch['id'], $running->serial, 1));
        $this->assertTrue($this->prep->allowRetry($batch['id'], $done->serial, 1));
        $this->assertTrue($this->prep->allowRetry($batch['id'], $done->serial, 1));
        $this->assertSame('retry', $done->fresh()->state);
        $this->assertSame('failed', $failed->fresh()->state);
        $done->update(['state' => 'issued', 'attempt' => 2]);
        $this->assertFalse($this->prep->allowRetry($batch['id'], $done->serial, 1));
        $this->assertTrue($this->prep->allowRetry($batch['id'], $failed->serial, 1));
        $this->prep->stop($batch['id']);
        $this->assertFalse($this->prep->allowRetry($batch['id'], $failed->serial, 1));
    }

    public function test_an_offline_retry_is_blocked_if_its_source_disappears_without_affecting_other_boards(): void
    {
        $batch = $this->startBatch();
        $board = $this->board($batch, 1, 'done');
        $other = $this->board($batch, 2, 'running');
        $this->assertTrue($this->prep->allowRetry($batch['id'], $board->serial, 1));
        $this->prep->reconcileRpiboot();
        $this->assertSame('retry', $board->fresh()->state);
        $path = $this->project->image->imagepath();
        rename($path, $path.'.offline');
        $this->prep->reconcileRpiboot();
        $this->assertSame('blocked', $board->refresh()->state);
        $this->assertStringContainsString('missing or unreadable', $board->error);
        $this->assertSame('running', $other->fresh()->state);
        $this->assertSame('done', Cm::where('serial', $board->serial)->value('phase'));
    }

    public function test_review_detects_an_equally_long_replacement_of_the_actual_split_source(): void
    {
        $image = $this->project->image;
        $image->forceFill(['split_filename' => 'pieces.gz', 'split_offsets' => '[0,8,16]', 'split_piece_mb' => 1])->save();
        $this->project->update(['split_image' => true]);
        file_put_contents($image->splitPath(), str_repeat('a', 16));
        $review = $this->prep->reviewProject($this->project->id);
        unlink($image->imagepath());
        $this->assertSame($review, $this->prep->reviewProject($this->project->id));
        File::replace($image->splitPath(), str_repeat('b', 16));
        $this->expectExceptionMessage('Review it again');
        $this->prep->start($review);
    }

    public function test_an_operator_can_only_close_the_exact_silent_write_seen_on_screen(): void
    {
        $batch = $this->startBatch();
        $board = $this->board($batch, 1, 'running');
        $other = $this->board($batch, 2, 'running');
        $cm = Cm::where('serial', $board->serial)->firstOrFail();
        $cm->update(['phase' => 'write', 'progress_updated_at' => now(), 'progress_bytes' => 4096]);
        $report = $cm->progress_updated_at->timestamp;
        $this->assertFalse($this->prep->markInterrupted($batch['id'], $board->serial, 1, $report));
        $this->travel(2)->minutes();
        $this->assertFalse($this->prep->markInterrupted((string) Str::uuid(), $board->serial, 1, $report));
        $this->assertFalse($this->prep->markInterrupted($batch['id'], $board->serial, 2, $report));
        $this->assertFalse($this->prep->markInterrupted($batch['id'], $board->serial, 1, $report - 1));
        $token = $cm->report_token;
        $cm->update(['report_token' => Str::random(40)]);
        $this->assertFalse($this->prep->markInterrupted($batch['id'], $board->serial, 1, $report));
        $cm->update(['report_token' => $token, 'cid' => str_repeat('c', 32)]);
        $this->assertFalse($this->prep->markInterrupted($batch['id'], $board->serial, 1, $report));
        $cm->update(['cid' => $board->cid]);
        $diagnostics = Str::random(40);
        $cm->update(['diagnostics_token' => $diagnostics, 'diagnostics_requested_at' => now()]);
        $this->assertTrue($this->prep->markInterrupted($batch['id'], $board->serial, 1, $report));
        $this->assertFalse($this->prep->markInterrupted($batch['id'], $board->serial, 1, $report));
        $this->assertSame(4096, $cm->refresh()->progress_bytes);
        $this->assertNull($cm->diagnostics_requested_at);
        $this->post('/scriptexecute?serial='.$cm->serial.'&diagnostics=1', ['diagnostics_token' => $diagnostics])->assertForbidden();
        $this->assertSame(['action' => 'ignored'], app(UsbDiagnostics::class)->accept(['status' => [
            'serial' => $cm->serial, 'descriptor_serial' => $cm->serial, 'boot_id' => $board->boot_id,
            'event_id' => (string) Str::uuid(), 'context' => 'failure', 'age' => 90, 'collected' => 0, 'token' => $diagnostics,
        ]]));
        $this->assertSame('running', $other->refresh()->state);
        $this->assertFileExists(public_path($batch['eeprom_path']));
        $this->assertDatabaseHas('cmlogs', ['cm' => $cm->mac, 'loglevel' => 'warning']);
    }

    public function test_interruption_expires_only_the_silent_attempt_and_preserves_a_recent_report_after_stop(): void
    {
        $batch = $this->startBatch();
        $silent = $this->board($batch, 1, 'running');
        $reporting = $this->board($batch, 2, 'running');
        $this->prep->stop($batch['id']);
        $this->travel(Cm::ACTIVE_HOURS + 1)->hours();
        // A reconnected, parked board still answers Identify while its interrupted write is silent.
        DB::table('cms')->where('serial', $silent->serial)->update(['polled_at' => now(), 'updated_at' => now()]);
        DB::table('cms')->where('serial', $reporting->serial)->update(['progress_updated_at' => now()]);
        $this->artisan('usb-prep:reconcile')->assertSuccessful();
        $this->assertSame('failed', $silent->fresh()->state);
        $this->assertSame('failed', Cm::where('serial', $silent->serial)->value('phase'));
        $this->assertSame('running', $reporting->fresh()->state);
        $this->assertFileExists(public_path($batch['eeprom_path']));
    }

    public function test_legacy_permission_never_arms_a_batch_and_an_authenticated_running_write_survives_migration(): void
    {
        $migration = require database_path('migrations/2026_12_14_000000_create_usb_prep_boards.php');
        $old = $this->board(['id' => (string) Str::uuid(), 'project_id' => $this->project->id, 'image_sha' => str_repeat('b', 64)], 1, 'running');
        $legacy = $old->getAttributes();
        $token = Cm::where('serial', $old->serial)->value('report_token');
        foreach (['armed', 'finished', 'running', 'issued'] as $state) {
            $migration->down();
            Setting::updateOrCreate(['key' => 'usb_prep_until'], ['value' => (string) now()->addHour()->timestamp]);
            Setting::create(['key' => 'usb_prep_project', 'value' => json_encode(array_merge($legacy, ['state' => $state]))]);
            $migration->up();
            $this->assertFalse($this->prep->active());
            $this->assertNull(Setting::find('usb_prep_project'));
            if ($state === 'running') {
                $this->assertDatabaseHas('usb_prep_boards', ['serial' => $old->serial, 'batch_id' => UsbPrepBoard::LEGACY_BATCH,
                    'run' => hash('sha256', $token), 'boot_id' => $old->boot_id, 'state' => 'running']);
            } else {
                $this->assertDatabaseCount('usb_prep_boards', 0);
            }
        }
        $this->assertNotSame($token, Cm::where('serial', $old->serial)->value('report_token'));
        $this->assertSame('failed', Cm::where('serial', $old->serial)->value('phase'));
    }

    public function test_restoring_a_snapshot_revokes_the_batch_and_tokens_from_already_started_writes(): void
    {
        $batch = $this->startBatch();
        $running = $this->board($batch, 1, 'running');
        $token = Cm::where('serial', $running->serial)->value('report_token');
        $this->artisan('backups:restore-finalize')->assertSuccessful();
        $this->assertFalse($this->prep->active());
        $this->assertSame('failed', $running->fresh()->state);
        $this->assertNotSame($token, Cm::where('serial', $running->serial)->value('report_token'));
    }

    public function test_cli_restore_retires_old_writers_and_preserves_a_separate_classic_timer(): void
    {
        $batch = $this->startBatch();
        $board = $this->board($batch, 1, 'running');
        $this->prep->stop($batch['id']);
        $this->prep->start();
        $until = $this->prep->until();
        $this->artisan('backups:restore-finalize --usb-prep-only')->assertSuccessful();
        $this->assertSame('failed', $board->fresh()->state);
        $this->assertSame($until, $this->prep->until());
        $this->assertStringContainsString('backups:restore-finalize --usb-prep-only', file_get_contents(base_path('tools/restore.sh')));
    }

    public function test_importing_usb_settings_revokes_issued_permissions_and_preserves_a_started_write(): void
    {
        $batch = $this->startBatch();
        $issued = $this->board($batch, 1, 'issued');
        $running = $this->board($batch, 2, 'running');
        $plan = ['firmware' => ['type' => 'firmware', 'action' => 'reuse', 'target' => 'default/pieeprom-example.bin',
            'selected' => true, 'data' => []],
            'settings' => ['type' => 'settings', 'action' => 'create', 'target' => null, 'selected' => true,
                'data' => ['group' => 'usb_prep', 'values' => ['firmware' => 'firmware', 'settings' => "[all]\nBOOT_UART=1\n"]]]];
        DB::transaction(fn () => app(TransferWriter::class)->apply($plan, []));
        $this->assertFalse($this->prep->active());
        $this->assertSame('cancelled', $issued->fresh()->state);
        $this->assertSame('running', $running->fresh()->state);
        $this->assertFileExists(public_path($batch['eeprom_path']));
    }
}
