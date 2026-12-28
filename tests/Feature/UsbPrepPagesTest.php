<?php

namespace Tests\Feature;

use App\Http\Livewire\UsbPrepPanel;
use App\Http\Livewire\UsbPrepSettings;
use App\Models\Cm;
use App\Models\Image;
use App\Models\Project;
use App\Models\Setting;
use App\Models\UsbPrepBoard;
use App\Models\User;
use App\Services\UsbPrep;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\TestCase;

/** The button on the Dashboard, the list of the boards it prepared, and its card in Settings → USB Prep */
class UsbPrepPagesTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\FakesUsbPrepBootService;

    protected $dir;
    private array $uploads = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/cmprovision-prep-pages-' . uniqid();
        mkdir($this->dir . '/default', 0755, true);
        $this->fakeRpiboot($this->dir);
        config(['cmprovision.firmware_dir' => $this->dir]);
        file_put_contents($this->dir . '/default/pieeprom-2026-09-23.bin', ProjectActivationTest::eepromImage("[all]\nBOOT_UART=0\n"));
        @unlink(public_path('uploads/pieeprom-usbprep.bin'));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        File::delete($this->uploads);
        @unlink(public_path('uploads/pieeprom-usbprep.bin'));
        parent::tearDown();
    }

    protected function board(array $extra = []): Cm
    {
        return Cm::create(array_merge(['serial' => '10000000e611110c', 'mac' => 'e4:5f:01:62:9f:d3', 'phase' => 'done',
            'usb_prep_at' => now()->subMinutes(2), 'provisioning_complete_at' => now()->subMinute()], $extra));
    }

    /* The button says what it does and its name for a screen reader says what for: the title of the tile says the rest */
    protected function assertButton(string $text, string $name, string $html): void
    {
        $this->assertMatchesRegularExpression('/<button\b[^>]*aria-label="'.preg_quote($name, '/').'"[^>]*>\s*'.preg_quote($text, '/').'\s*<\/button>/', $html);
    }

    public function test_the_dashboard_has_the_button_and_it_starts_and_stops_the_mode()
    {
        $this->actingAs(User::factory()->create());
        $page = $this->get('/dashboard')->assertOk()->assertSeeLivewire(UsbPrepPanel::class)->assertSee('No active project')
            ->assertSeeHtml('href="'.route('settings', ['tab' => 'usb-prep']).'#usb-prep"');
        $this->assertButton('Bootloader only', 'Bootloader only', $page->getContent());
        $page->assertSee('Choose project')->assertDontSee('Flash active project');

        $panel = Livewire::test(UsbPrepPanel::class)->call('start');
        $this->assertTrue(app(UsbPrep::class)->active());
        $this->assertButton('Stop', 'Stop USB prep', $panel->html());
        $panel->assertSee('Bootloader only')->assertSee('60 min left')->assertDontSee('USB → ETH')
            ->assertSee('Connect a board over USB')->assertSee('Waiting for a board')
            ->assertSee('Normal USB boot may erase new boards');

        $panel->call('stop');
        $panel->assertDontSee('Normal USB boot may erase new boards');
        $this->assertFalse(app(UsbPrep::class)->active());
        $this->assertSame(['start', 'stop'], $this->rpibootActions);
        $this->assertButton('Bootloader only', 'Bootloader only', $panel->html());
        $panel->assertDontSee('Connect a board over USB');
    }

    public function test_without_a_firmware_the_button_is_off_and_says_why()
    {
        File::deleteDirectory($this->dir . '/default');

        $panel = Livewire::test(UsbPrepPanel::class)->assertSee('There is no EEPROM firmware in the store')->assertSeeHtml('disabled')
            ->assertSeeHtml('aria-describedby="usb-prep-note"')->assertDontSeeHtml('title="There is no EEPROM firmware');   // the reason is on the page, not in a tooltip
        $panel->call('start');

        $this->assertFalse(app(UsbPrep::class)->active());
        $panel->assertSee('There is no EEPROM firmware in the store');
    }

    private function project(): Project
    {
        $bytes = str_repeat('x', 512);
        $compressed = gzencode($bytes);
        $image = new Image;
        $image->forceFill(['filename' => 'sensor-test.img.gz', 'filename_on_server' => basename($this->dir).'.img.gz',
            'filename_extension' => 'gz', 'sha256' => hash('sha256', $compressed),
            'uncompressed_sha256' => hash('sha256', $bytes), 'uncompressed_size' => strlen($bytes)])->save();
        $this->uploads[] = $image->imagepath();
        file_put_contents($image->imagepath(), $compressed);
        return Project::create(['name' => 'Sensor test', 'device' => 'cm4', 'storage' => '/dev/mmcblk0',
            'image_id' => $image->id, 'label_moment' => 'never']);
    }

    private function currentBatch(): array
    {
        $batch = app(UsbPrep::class)->batch();
        $this->assertNotNull($batch);
        $this->uploads[] = public_path($batch['eeprom_path']);
        return $batch;
    }

    private function batchBoard(array $batch, int $number, string $state, ?string $hostname = null): UsbPrepBoard
    {
        $serial = sprintf('%016x', $number);
        $mac = sprintf('02:00:00:00:00:%02x', $number);
        $cid = sprintf('%032x', $number);
        Cm::create(['serial' => $serial, 'mac' => $mac, 'cid' => $cid, 'hostname' => $hostname, 'phase' => $state]);
        return UsbPrepBoard::create(['batch_id' => $batch['id'], 'project_id' => $batch['project_id'],
            'serial' => $serial, 'mac' => $mac, 'cid' => $cid, 'hostname' => $hostname, 'state' => $state, 'attempt' => 1,
            'image_sha' => $batch['image_sha'], 'origin' => 'https://provisioner.example.test', 'run' => hash('sha256', $serial)]);
    }

    public function test_usb_chooser_skips_the_active_cm5_project(): void
    {
        $this->actingAs(User::factory()->create());
        $project = $this->project();
        $network = $project->replicate();
        $network->name = 'Network only';
        $network->device = 'cm5';
        $network->save();
        Setting::updateOrCreate(['key' => 'active_project'], ['value' => (string) $network->id]);
        Livewire::test(UsbPrepPanel::class)->assertSee('Choose project')->assertDontSee($network->name)
            ->call('chooseProject')->assertSet('projectId', null)->assertSee($project->name)->assertDontSee($network->name);
        $this->assertSame([], $this->rpibootActions);
    }

    public function test_usb_chooser_skips_station_setup_projects_even_when_active(): void
    {
        $this->actingAs(User::factory()->create());
        $project = $this->project();
        $station = $project->replicate();
        $station->name = 'Station setup only';
        $station->station_setup = ['hostname' => 'station-a'];
        $station->save();
        Setting::updateOrCreate(['key' => 'active_project'], ['value' => (string) $station->id]);
        Livewire::test(UsbPrepPanel::class)->assertSee('Choose project')->assertDontSee($station->name)
            ->call('chooseProject')->assertSet('projectId', null)->assertSee($project->name)->assertDontSee($station->name);
        $this->assertSame([], $this->rpibootActions);
    }

    public function test_active_project_opens_review_and_can_be_changed_before_any_write(): void
    {
        $this->actingAs(User::factory()->create());
        $project = $this->project();
        Setting::updateOrCreate(['key' => 'active_project'], ['value' => (string) $project->id]);
        $panel = Livewire::test(UsbPrepPanel::class)
            ->assertSee($project->name)->assertSee('Flash active project')->assertSee('Bootloader only')
            ->call('chooseProject')->assertSee('USB → ETH')->assertSee('sensor-test.img.gz')
            ->assertSee('Start batch and erase eMMC')->assertSee('Change project');
        $this->assertFalse(app(UsbPrep::class)->active());
        $this->assertSame([], $this->rpibootActions);
        $panel->call('editProject')->assertSet('projectId', $project->id)->assertSee('Review write')
            ->call('cancelProject')->assertSee('Flash active project');
        $this->assertFalse(app(UsbPrep::class)->active());
    }

    public function test_unavailable_active_image_leaves_the_picker_open_without_starting_prep(): void
    {
        $this->actingAs(User::factory()->create());
        $project = $this->project();
        Setting::updateOrCreate(['key' => 'active_project'], ['value' => (string) $project->id]);
        File::delete($this->uploads[0]);

        Livewire::test(UsbPrepPanel::class)->call('chooseProject')
            ->assertSet('review', null)->assertSeeHtml('role="alert"')
            ->assertSeeHtml('for="usb-prep-project"')->assertDontSee('Start batch and erase eMMC');
        $this->assertSame([], $this->rpibootActions);
        $this->assertFalse(app(UsbPrep::class)->active());
    }

    public function test_the_operator_reviews_the_image_and_eeprom_once_before_starting_a_usb_batch(): void
    {
        $this->actingAs(User::factory()->create());
        $project = $this->project();
        $prep = app(UsbPrep::class);
        $review = $prep->reviewProject($project->id);
        $panel = Livewire::test(UsbPrepPanel::class)->assertSee('Choose project')
            ->call('chooseProject')->assertSeeHtml('for="usb-prep-project"')->assertDontSeeHtml('wire:model="serial"')
            ->call('startProject')->assertSee('Review the project and image first')
            ->set('projectId', $project->id)->call('reviewProject')
            ->assertSee('Sensor test')->assertSee('sensor-test.img.gz')->assertSee($review['image_sha'])
            ->assertSee($review['firmware'])->assertSee($review['eeprom_sha'])
            ->assertSee('This will erase eMMC on each new USB-connected CM4 and write the reviewed image until you select Stop.')
            ->assertSee('Start batch and erase eMMC')->call('cancelProject')->call('startProject');
        $this->assertNull($prep->batch());
        $this->assertSame([], $this->rpibootActions);

        $panel->call('chooseProject')->set('projectId', $project->id)->call('reviewProject')
            ->call('editProject')->assertSee('Select a project')->call('reviewProject')->call('startProject')
            ->assertSee('USB → ETH')->assertSee('Accepting USB boards')->assertSee('Waiting for the first USB board')->assertDontSee('min left')
            ->assertSee('Normal USB boot may erase new boards');
        $batch = $this->currentBatch();
        $this->assertSame($project->id, $batch['project_id']);
        $panel->call('stop', $batch['id'])->assertDontSee('Release board')->assertSee('Choose project');
        $this->assertNull($prep->batch());
    }

    private function usbPort(string $port, bool $rom = false, int $age = 0): string
    {
        config(['cmprovision.usb_diag_sys' => $this->dir.'/sys', 'cmprovision.usb_status_run' => $this->dir.'/run']);
        $path = $this->dir.'/sys/'.$port;
        File::ensureDirectoryExists($path);
        foreach (['idVendor' => $rom ? '0a5c' : '1d6b', 'idProduct' => $rom ? '2711' : '0104',
            'product' => 'cmprovision diagnostics', 'manufacturer' => 'cmprovision', 'devnum' => '9',
            'serial' => $rom ? '00000001' : '0000000000000001'] as $name => $value)
            file_put_contents("$path/$name", $value."\n");
        touch($path, now()->timestamp - $age);
        return $path;
    }

    public function test_discovery_before_the_first_request_never_creates_a_run_or_reuses_an_old_done(): void
    {
        $this->actingAs(User::factory()->create());
        $prep = app(UsbPrep::class);
        $prep->start($prep->reviewProject($this->project()->id));
        $batch = $this->currentBatch();
        $old = $this->batchBoard(['id' => (string) \Illuminate\Support\Str::uuid()] + $batch, 1, 'done');
        $path = $this->usbPort('1-2.3', true);
        $panel = Livewire::test(UsbPrepPanel::class)->assertSee('USB 1-2.3')->assertSee('Boot ROM')
            ->assertDontSee('Waiting for the first USB board')->assertDontSee($old->mac);
        File::deleteDirectory($path);
        File::ensureDirectoryExists($this->dir.'/run/cmprovision-usb-boot-1-2.3');
        $panel->call('$refresh')->assertSee('Waiting for Utility OS');
        touch($this->dir.'/run/cmprovision-usb-boot-1-2.3', now()->timestamp - 75);
        $port = $this->dir.'/sys/1-2:1.0/1-2-port3';
        File::ensureDirectoryExists($port);
        file_put_contents($port.'/state', 'default');
        $panel->call('$refresh')->assertSee('Waiting for Utility OS');
        file_put_contents($port.'/state', 'not attached');
        $panel->call('$refresh')->assertSee('Waiting for the first USB board');
        $path = $this->usbPort('1-2.3');
        $panel->call('$refresh')->assertSee('Utility OS detected')->assertSee($old->mac)
            ->assertDontSeeText($old->serial)->assertDontSee('Flash again')->assertDontSee('Waiting for Utility OS');
        touch($path, now()->timestamp - 65);
        $panel->call('$refresh')->assertSee('Waiting for USB fallback');
        $dir = $this->dir.'/run/cmprovision-usb-link-7';
        mkdir($dir);
        file_put_contents($dir.'/status', '1-2.3 8 stalled');
        $panel->call('$refresh')->assertDontSee('USB transmission stalled');
        file_put_contents($dir.'/status', '1-2.3 9 stalled');
        $panel->call('$refresh')->assertSee('USB transmission stalled')->assertDontSee('Waiting for the first USB board');
        $snap = app(\App\Support\WallboardSnapshot::class)->current(cacheOnly: true);
        $this->assertSame([['port' => '1-2.3', 'mac' => $old->mac, 'stage' => 'stalled']], $snap['usb_pending']);
        $this->assertSame(0, $snap['counts']['running']);
        $this->assertCount(0, $prep->boards($batch['id']));
        $this->assertSame('done', $old->fresh()->state);
        $old->update(['batch_id' => $batch['id'], 'state' => 'running']);
        $panel->call('$refresh')->assertSee('Writing')->assertDontSee('USB transmission stalled');
        $old->update(['state' => 'done']);
        $panel->call('$refresh')->assertSee('Flash again')->assertDontSee('Waiting for USB fallback');
        file_put_contents($path.'/devnum', '10');
        touch($path, now()->timestamp + 1);
        $this->travel(2)->seconds();
        $panel->call('$refresh')->assertSee('Already done')->assertSee('Flash again');
    }

    public function test_one_waiting_usb_board_does_not_also_appear_as_an_observation_or_a_previous_done(): void
    {
        $prep = app(UsbPrep::class);
        $prep->start($prep->reviewProject($this->project()->id));
        $this->usbPort('1-2.3', age: 130);
        $serial = '0000000000000001';
        $mac = '02:00:00:00:00:01';
        \App\Models\UsbDiagnosticReport::create(['serial' => $serial, 'boot_id' => 'test',
            'event_id' => 'report', 'mac' => $mac, 'usb_path' => '1-2.3', 'received_at' => now(),
            'report' => ['source' => 'usb'] + \App\Support\ModuleDiagnostics::parse(
                "CMPROVISION_DIAGNOSTICS_V1\ncontext=discovery\nserial=$serial\ntarget=/dev/mmcblk0\n"
                ."block=present\ncontroller=present\nthrottled=0x0\n")]);
        $snapshot = app(\App\Support\WallboardSnapshot::class);
        $data = $snapshot->current(cacheOnly: true);
        $this->assertSame([['port' => '1-2.3', 'mac' => $mac, 'stage' => 'timeout']], $data['usb_pending']);
        $this->assertSame([], $data['modules']);
        $this->assertSame(0, $data['counts']['unknown']);

        touch($this->dir.'/sys/1-2.3', now()->timestamp - 2);
        $cm = Cm::create(['serial' => $serial, 'mac' => $mac, 'phase' => 'done']);
        $cm->forceFill(['polled_at' => now()->subSeconds(5)])->save();
        $data = $snapshot->current(cacheOnly: true);
        $this->assertSame([], $data['modules']);
        $this->assertSame(0, $data['counts']['done']);
        $this->assertSame('utility', $data['usb_pending'][0]['stage']);
        // A parked board may keep polling the LEDs after the new attachment.
        foreach (['failed', 'done'] as $phase) {
            $cm->forceFill(['phase' => $phase, 'polled_at' => now()])->save();
            $data = $snapshot->current(cacheOnly: true);
            $this->assertSame([], $data['modules']);
            $this->assertCount(1, $data['usb_pending']);
        }
        $cm->forceFill(['phase' => 'write', 'provisioning_started_at' => now()])->save();
        $this->assertSame(1, $snapshot->current(cacheOnly: true)['counts']['running']);
    }

    public function test_reattached_failed_board_waits_for_flash_again_unless_storage_was_missing(): void
    {
        $this->actingAs(User::factory()->create());
        $prep = app(UsbPrep::class);
        $prep->start($prep->reviewProject($this->project()->id));
        $board = $this->batchBoard($this->currentBatch(), 1, 'failed');
        $this->travel(150)->seconds();
        $this->usbPort('1-2.3', age: 130);
        $panel = Livewire::test(UsbPrepPanel::class)->assertSee('Awaiting retry')
            ->assertSee('Flash again')->assertDontSee('No provisioning request');
        $board->update(['state' => 'blocked']);
        $this->travel(150)->seconds();
        touch($this->dir.'/sys/1-2.3', now()->timestamp - 130);
        $panel->call('$refresh')->assertSee('Awaiting retry')->assertDontSee('No provisioning request');
        $board->update(['state' => 'failed', 'cid' => '']);
        $this->travel(150)->seconds();
        touch($this->dir.'/sys/1-2.3', now()->timestamp - 130);
        $panel->call('$refresh')->assertDontSee('Awaiting retry')->assertSee('Power cycle to retry');
    }

    public function test_prep_discovery_ignores_other_usb_devices_and_releases_a_removed_board(): void
    {
        $this->actingAs(User::factory()->create());
        app(UsbPrep::class)->start();
        $path = $this->usbPort('1-2.4');
        file_put_contents($path.'/manufacturer', 'unrelated');
        $panel = Livewire::test(UsbPrepPanel::class)->assertSee('Waiting for a board')->assertDontSee('USB 1-2.4');
        $other = $this->usbPort('1-2.3', false, 130);
        $panel->call('$refresh')->assertSee('USB 1-2.3')->assertSee('No provisioning request')
            ->assertDontSee('Waiting for a board')->assertDontSee('USB 1-2.4');
        File::deleteDirectory($other);
        $panel->call('$refresh')->assertSee('Waiting for a board')->assertDontSee('USB 1-2.3');
    }

    public function test_each_board_shows_its_reported_identity_status_and_own_retry_action(): void
    {
        $this->actingAs(User::factory()->create());
        $prep = app(UsbPrep::class);
        $prep->start($prep->reviewProject($this->project()->id));
        $batch = $this->currentBatch();
        $done = $this->batchBoard($batch, 1, 'done', 'sensor-one');
        $done->update(['origin' => \App\Support\ModuleTransport::USB_HOST]);
        $failed = $this->batchBoard($batch, 2, 'failed');
        $failed->update(['error' => 'Image verification failed.']);

        $panel = Livewire::test(UsbPrepPanel::class)->assertSeeText('sensor-one')
            ->assertSeeText($done->mac)->assertSeeText($failed->mac)
            ->assertDontSeeText($done->serial)->assertDontSeeText($failed->serial)
            ->assertSee('USB fallback · No Ethernet link at start')
            ->assertSeeHtml('href="'.route('cm', $done->mac).'"')->assertSee('Done')->assertSee('Failed')
            ->assertSee('Image verification failed.')->assertSee('Flash again');
        foreach ([$done, $failed] as $board) {
            $action = "flashAgain('".$batch['id']."', '".$board->serial."', 1)";
            $this->assertStringContainsString($action, html_entity_decode($panel->html(), ENT_QUOTES));
        }

        $panel->call('flashAgain', $batch['id'], $failed->serial, 1)->assertSee('Retry requested');
        $this->assertSame('retry', $failed->refresh()->state);
        $this->assertSame('done', $done->refresh()->state);
        $failed->update(['state' => 'issued', 'attempt' => 2]);
        $panel->call('$refresh')->assertSee('Waiting to start');
        $failed->update(['state' => 'running']);
        $panel->call('$refresh')->assertSee('Writing');
        $failed->update(['state' => 'done']);
        $panel->call('flashAgain', $batch['id'], $failed->serial, 1)->assertSee('Check the current status');
        $this->assertSame('done', $failed->refresh()->state, 'A delayed click cannot authorize a later attempt.');
    }

    public function test_only_silent_writes_show_recovery_even_after_switching_to_bootloader_only(): void
    {
        $this->actingAs(User::factory()->create());
        $prep = app(UsbPrep::class);
        $prep->start($prep->reviewProject($this->project()->id));
        $batch = $this->currentBatch();
        $board = $this->batchBoard($batch, 1, 'running');
        $cm = Cm::where('serial', $board->serial)->firstOrFail();
        $cm->update(['report_token' => $board->serial, 'project_id' => $board->project_id,
            'phase' => 'write', 'progress_updated_at' => now()]);
        $report = $cm->progress_updated_at->timestamp;
        $panel = Livewire::test(UsbPrepPanel::class)->assertSee('Writing')->assertDontSee('Mark interrupted');
        $cm->update(['phase' => 'verify']);
        $panel->call('$refresh')->assertSee('Verifying')->assertSeeHtml('cmp-chip-verify')->assertDontSee('Writing');
        $this->travel(2)->minutes();
        $cm->update(['polled_at' => now()]);
        $panel->call('$refresh')->assertSee('No report')->assertSee('Mark interrupted')->assertDontSee('Flash again');
        $panel->call('stop', $batch['id'])->assertSee('Mark interrupted');
        $panel->call('start')->assertSee('Bootloader only')->assertSee($board->mac)->assertSee('Mark interrupted');

        $cm->update(['progress_updated_at' => now()]);
        $panel->call('markInterrupted', $batch['id'], $board->serial, 1, $report)
            ->assertSee('Check the current status')->assertDontSee('Mark interrupted');
        $this->assertSame('running', $board->refresh()->state);
        $this->travel(2)->minutes();
        $panel->call('markInterrupted', $batch['id'], $board->serial, 1, $cm->progress_updated_at->timestamp)
            ->assertDontSee('Mark interrupted')->assertSee('Bootloader only')->assertSee('Reconnect');
        $this->assertSame('failed', $board->refresh()->state);
        $this->assertSame('failed', $cm->refresh()->phase);
    }

    public function test_an_automatically_interrupted_board_explains_how_to_retry(): void
    {
        $this->actingAs(User::factory()->create());
        $prep = app(UsbPrep::class);
        $prep->start($prep->reviewProject($this->project()->id));
        $batch = $this->currentBatch();
        $board = $this->batchBoard($batch, 1, 'interrupted');
        Livewire::test(UsbPrepPanel::class)->assertSee('Interrupted')->assertSee('retry automatically')
            ->assertDontSee('Mark interrupted')->assertSee('Flash again')
            ->call('flashAgain', $batch['id'], $board->serial, 1)->assertSee('Retry requested');
    }

    public function test_flash_again_rejects_a_changed_image_before_queueing_a_retry(): void
    {
        $this->actingAs(User::factory()->create());
        $project = $this->project();
        $prep = app(UsbPrep::class);
        $prep->start($prep->reviewProject($project->id));
        $batch = $this->currentBatch();
        $board = $this->batchBoard($batch, 1, 'done');
        $pending = $this->batchBoard($batch, 2, 'done');
        $this->assertTrue($prep->allowRetry($batch['id'], $pending->serial, 1));
        file_put_contents($project->image->imagepath(), 'replacement');
        $prep->reconcileRpiboot();

        Livewire::test(UsbPrepPanel::class)->assertSee('Retry blocked')->assertSee('Stop the batch and review it again')
            ->call('flashAgain', $batch['id'], $board->serial, 1)
            ->assertSet('error', 'The approved USB project changed. Stop the batch and review it again.')
            ->assertDontSee('Retry requested');
        $this->assertSame('done', $board->fresh()->state);
    }

    public function test_a_button_from_a_previous_batch_cannot_retry_a_board_or_stop_its_new_batch(): void
    {
        $this->actingAs(User::factory()->create());
        $prep = app(UsbPrep::class);
        $review = $prep->reviewProject($this->project()->id);
        $prep->start($review);
        $old = $this->currentBatch();
        $board = $this->batchBoard($old, 1, 'done');
        $panel = Livewire::test(UsbPrepPanel::class)->assertSee('Flash again');
        $prep->stop($old['id']);
        $prep->start($review);
        $new = $this->currentBatch();
        $board->update(['batch_id' => $new['id']]);

        $panel->call('flashAgain', $old['id'], $board->serial, 1)->assertSee('Check the current status');
        $this->assertSame('done', $board->refresh()->state);
        $panel->call('stop', $old['id'])->assertSee('Accepting USB boards');
        $this->assertSame($new['id'], $prep->batch()['id']);
    }

    public function test_usb_prep_shows_the_flashrom_diagnosis_and_keeps_the_return_code(): void
    {
        $panel = Livewire::test(UsbPrepPanel::class)->call('start');
        $this->board(['phase' => 'failed', 'phase_detail' => 'Error during preinstall. Return code 1.',
            'eeprom_result' => 'failed', 'pre_script_output' => "private log line\nNo EEPROM/flash device found.\n"]);
        $panel->call('$refresh')->assertSee('SPI flash not detected (flashrom)')
            ->assertSee('Error during preinstall. Return code 1.')->assertDontSee('private log line');
    }

    public function test_usb_batch_only_explains_the_matching_attempt(): void
    {
        $this->actingAs(User::factory()->create());
        $prep = app(UsbPrep::class);
        $prep->start($prep->reviewProject($this->project()->id));
        $batch = $this->currentBatch();
        $board = $this->batchBoard($batch, 1, 'failed');
        $board->update(['error' => 'Error during preinstall. Return code 1.']);
        $cm = $board->module;
        $cm->update(['phase_detail' => $board->error, 'report_token' => $board->serial, 'project_id' => $batch['project_id'],
            'eeprom_result' => 'failed', 'pre_script_output' => "private log line\nNo EEPROM/flash device found.\n"]);

        $panel = Livewire::test(UsbPrepPanel::class)->assertSee('SPI flash not detected (flashrom)')
            ->assertSee($board->error)->assertDontSee('private log line');
        $cm->update(['report_token' => 'another-attempt']);
        $panel->call('$refresh')->assertDontSee('SPI flash not detected')->assertSee($board->error);
    }

    public function test_the_tile_says_what_to_do_next_for_the_board_prepared_last()
    {
        $panel = Livewire::test(UsbPrepPanel::class)->call('start');

        $ready = $this->board();   // done
        $panel->call('$refresh')->assertSee('ready')->assertSee('Unplug USB and power, plug it into the PoE switch')->assertSee('e4:5f:01:62:9f:d3')
            ->assertSeeHtml('href="'.route('cm', $ready->mac).'"');

        $ready->update(['usb_prep_at' => now()->subMinutes(30)]);
        $this->board(['serial' => '10000000e611110e', 'mac' => 'e4:5f:01:62:9f:d5', 'phase' => 'postinstall', 'provisioning_complete_at' => null, 'usb_prep_at' => now()->subMinute()]);
        $panel->call('$refresh')->assertSee('flashing')->assertSee('Wait for ready, or both LEDs fading in turn')->assertSee('e4:5f:01:62:9f:d5')
            ->assertSee('+1 more')->assertDontSee('e4:5f:01:62:9f:d3');

        $this->board(['serial' => '10000000e611110d', 'mac' => 'e4:5f:01:62:9f:d4', 'phase' => 'failed', 'phase_detail' => 'Error during preinstall. Return code 1.',
            'usb_prep_at' => now()]);
        $panel->call('$refresh')->assertSee('failed')->assertSee('Error during preinstall. Return code 1.')->assertSee('+2 more')->assertDontSee('flashing');
    }

    public function test_the_boards_are_for_the_time_the_mode_is_on_and_only_those_waiting_for_the_switch()
    {
        $this->board();
        $this->board(['serial' => '10000000e611110f', 'mac' => 'e4:5f:01:62:9f:d6', 'usb_prep_at' => now()->subHours(3)]);
        $this->board(['serial' => '1000000000000001', 'mac' => 'e4:5f:01:62:9f:d7', 'usb_prep_at' => null]);

        $this->assertStringNotContainsString('e4:5f:01:62:9f:d3', Livewire::test(UsbPrepPanel::class)->html(), 'nothing of it while the mode is off');
        $html = Livewire::test(UsbPrepPanel::class)->call('start')->html();
        $this->assertStringContainsString('e4:5f:01:62:9f:d3', $html);
        $this->assertStringNotContainsString('e4:5f:01:62:9f:d6', $html, 'prepared hours ago: not the tile\'s business');
        $this->assertStringNotContainsString('e4:5f:01:62:9f:d7', $html, 'an ordinary board is not a prepared one');
        $this->assertStringNotContainsString('more', $html, 'one board: nothing to count');
    }

    public function test_a_board_that_went_quiet_while_flashing_says_so()
    {
        $this->board(['phase' => 'postinstall', 'provisioning_complete_at' => null, 'provisioning_started_at' => now()->subMinutes(30),
            'progress_updated_at' => now()->subMinutes(30)]);

        Livewire::test(UsbPrepPanel::class)->call('start')->assertSee('no report')->assertSee('check the board and its cables')->assertDontSee('flashing');
    }

    public function test_the_tile_is_the_last_cell_of_the_summary_row_and_a_prepared_board_is_ready_in_the_main_table()
    {
        $this->actingAs(User::factory()->create());
        $this->board(['phase_started_at' => now()->subMinute()]);
        $html = $this->get('/dashboard')->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'USB prep</h2>'), 'the tile is on the page once');
        $this->assertLessThan(strpos($html, 'class="cmp-card cmp-card-scroll"'), strpos($html, 'USB prep</h2>'), 'above the main table');
        $this->assertStringContainsString('grid-cols-1', $html, 'with no batch the tile is alone in its row');
        $this->assertStringContainsString('Ready (USB prep)', $html, 'a board that only had its bootloader set is not "Done"');
    }

    public function test_the_card_in_settings_shows_the_defaults_with_the_network_first()
    {
        $this->actingAs(User::factory()->create());

        $this->get('/settings?tab=usb-prep')->assertOk()->assertSeeLivewire(UsbPrepSettings::class)->assertSee('USB prep');
        Livewire::test(UsbPrepSettings::class)
            ->assertSet('firmware', 'default/pieeprom-2026-09-23.bin')
            ->assertSee('BOOT_ORDER=0xf12');
    }

    public function test_saving_makes_the_image_and_a_bad_firmware_is_said_not_stored()
    {
        $card = Livewire::test(UsbPrepSettings::class)
            ->set('settings', "[all]\r\nBOOT_ORDER=0xf2")
            ->call('save')
            ->assertSee('Saved: boards prepared from now on get this bootloader.');

        $this->assertSame("[all]\nBOOT_ORDER=0xf2\n", app(UsbPrep::class)->settings());
        $this->assertFileExists(public_path('uploads/pieeprom-usbprep.bin'));
        $card->assertSee('Image checksum ' . app(UsbPrep::class)->imageSha());

        $card->set('firmware', 'default/pieeprom-1999-01-01.bin')->call('save')->assertSee('no longer available in the firmware store');
        $this->assertSame('default/pieeprom-2026-09-23.bin', app(UsbPrep::class)->firmware(), 'the saved one stays');
    }

    public function test_the_defaults_button_brings_the_network_first_text_back()
    {
        Livewire::test(UsbPrepSettings::class)
            ->set('settings', "[all]\nBOOT_ORDER=0xf41\n")
            ->call('useDefaults')
            ->assertSet('settings', UsbPrep::DEFAULT_SETTINGS);
    }
}
