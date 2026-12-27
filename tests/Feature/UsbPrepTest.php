<?php

namespace Tests\Feature;

use App\Events\CmProvisioningComplete;
use App\Events\CmProvisioningFailed;
use App\Events\CmProvisioningStarted;
use App\Http\Livewire\Cms;
use App\Http\Livewire\SensorPrinter;
use App\Http\Livewire\UsbPrepPanel;
use App\Models\Cm;
use App\Models\Cmlog;
use App\Models\Image;
use App\Models\Project;
use App\Models\Setting;
use App\Models\User;
use App\Services\Automation\Action;
use App\Services\Automation\StandUsb;
use App\Services\EepromImage;
use App\Services\FpmsLabels;
use App\Services\SensorLabelPrinter;
use App\Services\UsbPrep;
use App\Support\SensorLabel;
use App\Support\StandMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/** 2.12: a board connected over USB gets only the bootloader, with network boot first; the image is for the stand */
class UsbPrepTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\SendsModuleReports;
    use \Tests\Support\FakesUsbPrepBootService;

    const SERIAL = '10000000e611110c';
    const MAC = 'e4:5f:01:62:9f:d3';
    const USB = '/scriptexecute?serial=' . self::SERIAL . '&model=CM4&storagesize=62500000&mac=' . self::MAC . '&bootmode=3';
    const NET = '/scriptexecute?serial=' . self::SERIAL . '&model=CM4&storagesize=62500000&mac=' . self::MAC . '&bootmode=2';

    protected $dir;
    private ?string $projectImageFile = null;
    private ?string $projectEepromFile = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/cmprovision-prep-' . uniqid();
        mkdir($this->dir . '/default', 0755, true);
        $this->fakeRpiboot($this->dir);
        config(['cmprovision.firmware_dir' => $this->dir]);
        file_put_contents($this->dir . '/default/pieeprom-2026-09-23.bin', ProjectActivationTest::eepromImage("[all]\nBOOT_UART=0\n"));
        file_put_contents($this->dir . '/default/pieeprom-2025-05-08.bin', ProjectActivationTest::eepromImage("[all]\nBOOT_UART=0\n"));
        @unlink(public_path('uploads/pieeprom-usbprep.bin'));
    }

    protected function tearDown(): void
    {
        foreach ([$this->projectImageFile, $this->projectEepromFile] as $file) {
            if ($file !== null) File::delete($file);
        }
        File::deleteDirectory($this->dir);
        @unlink(public_path('uploads/pieeprom-usbprep.bin'));
        parent::tearDown();
    }

    protected function prep(): UsbPrep
    {
        return $this->app->make(UsbPrep::class);
    }

    protected function activeProject(): Project
    {
        $image = new Image;
        $image->filename = 'wlanpi-os.img.gz';
        $image->filename_extension = 'gz';
        $image->filename_on_server = 'img.gz';
        $image->sha256 = str_repeat('a', 64);
        $image->uncompressed_sha256 = str_repeat('b', 64);
        $image->uncompressed_size = 8 * 1024 * 1024;
        $image->save();
        $project = Project::create(['name' => '78', 'device' => 'cm4', 'storage' => '/dev/mmcblk0', 'image_id' => $image->id,
            'label_moment' => 'never', 'verify' => false, 'eeprom_firmware' => null]);
        Setting::updateOrCreate(['key' => 'active_project'], ['value' => $project->id]);

        return $project;
    }

    public function test_enrolled_usb_prep_refuses_the_generic_eeprom_without_starting_a_run(): void
    {
        $this->prep()->start();
        $url = str_replace('/scriptexecute?', 'https://stand.test/scriptexecute/secure?', self::USB);
        $script = $this->get($url)->assertOk()->getContent();

        $this->assertStringContainsString('Enrolled boot cannot replace the station boot key', $script);
        $this->assertStringNotContainsString('pieeprom-usbprep.bin', $script);
        $this->assertDatabaseMissing('cms', ['serial' => self::SERIAL]);
    }

    private const BOOT = '00000000-0000-4000-8000-000000000001';

    private function startUsbBatch(bool $osCheck = false): Project
    {
        $project = $this->activeProject();
        if ($osCheck) $project->update(['os_check' => true]);
        $image = $project->image;
        $image->filename_on_server = basename($this->dir).'.img.gz';
        $image->save();
        $this->projectImageFile = $image->imagepath();
        file_put_contents($this->projectImageFile, gzencode(str_repeat('x', 512)));
        $this->prep()->start($this->prep()->reviewProject($project->id));
        $this->projectEepromFile = public_path($this->prep()->batch()['eeprom_path']);
        return $project;
    }

    private const LINK = 'http://169.254.77.1:8080';

    private function usbLink(string $serial = self::SERIAL): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '169.254.77.2', 'CMPROVISION_USB_SERIAL' => $serial,
            'SERVER_PORT' => '8080', 'HTTP_HOST' => '169.254.77.1']);
    }

    public function test_debian_fastcgi_supplies_the_usb_port_separately_and_does_not_trust_a_header(): void
    {
        $request = \Illuminate\Http\Request::create(self::LINK.'/usb-ready', 'GET', [], [], [],
            ['REMOTE_ADDR' => '169.254.77.2', 'CMPROVISION_USB_SERIAL' => self::SERIAL]);
        $request->headers->set('Host', '169.254.77.1');
        $this->assertSame('169.254.77.1', $request->getHttpHost());
        $this->assertSame(self::SERIAL, \App\Support\ModuleTransport::usbSerial($request));
        $request->server->set('SERVER_PORT', '80');
        $request->headers->set('Host', '169.254.77.1:8080');
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        \App\Support\ModuleTransport::usbSerial($request);
    }

    public function test_usb_link_only_serves_the_cabled_board_and_its_confirmed_batch_files(): void
    {
        $project = $this->startUsbBatch();
        $batch = $this->prep()->batch();
        $url = self::USB.'&cid='.str_repeat('7', 32).'&usb_fallback='.$batch['id'];
        $this->get($url)->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '169.254.77.2']);
        $this->get(self::LINK.'/usb-ready', ['Cmprovision-Usb-Serial' => self::SERIAL])->assertForbidden();
        $this->usbLink();
        $this->get(self::LINK.'/usb-ready')->assertOk()->assertContent('USB1 '.$batch['id']);
        $this->get(self::LINK.$this->secondUsbUrl($url))->assertForbidden();
        $this->get(self::LINK.self::USB)->assertForbidden();
        $this->get(self::LINK.self::NET.'&usb_fallback='.$batch['id'])->assertForbidden();
        $this->get(self::LINK.$url)->assertOk()->assertSeeText('cmprovision-usb-batch '.$batch['id'])
            ->assertSee('Verifying written image')->assertSee('usb_fallback='.$batch['id'])
            ->assertSee(self::LINK.'/uploads/'.$project->image->filename_on_server);
        $file = '/uploads/'.$project->image->filename_on_server;
        $this->get(self::LINK.$file)->assertForbidden();
        $this->moduleGet(self::LINK.'/scriptexecute?serial='.self::SERIAL.'&usb_project_begin=1&boot_id='.self::BOOT)->assertOk();
        $this->get(self::LINK.$file)->assertOk()->assertHeader('X-Accel-Redirect', '/_usb_files/'.$project->image->filename_on_server);
        $this->get(self::LINK.'/'.$batch['eeprom_path'])->assertOk();
        $this->get(self::LINK.'/uploads/another.img')->assertForbidden();
        $this->assertTrue(Cm::where('serial', self::SERIAL)->firstOrFail()->usb_fallback);
        $this->prep()->stop($batch['id']);
        $this->get(self::LINK.'/usb-ready')->assertStatus(409);
        $this->get(self::LINK.$url)->assertStatus(409);
        $this->get(self::LINK.$url.'&usb_batch='.$batch['id'])->assertGone();
        $next = $project->image->replicate();
        $next->filename_on_server = 'next.img.gz';
        $next->sha256 = hash('sha256', 'next');
        $next->save();
        $project->update(['image_id' => $next->id]);
        $this->get(self::LINK.'/uploads/next.img.gz')->assertForbidden();
        $this->get(self::LINK.$file)->assertOk();
        $this->finishUsbWrite(self::SERIAL, self::LINK);
        $this->get(self::LINK.$file)->assertForbidden();
        $this->assertDatabaseHas('usb_prep_boards', ['serial' => self::SERIAL, 'state' => 'done', 'attempt' => 1]);
    }

    public function test_usb_link_never_upgrades_bootloader_only_to_an_image(): void
    {
        $this->usbLink();
        $this->get(self::LINK.'/usb-ready')->assertStatus(409);
        $this->prep()->start();
        $this->get(self::LINK.'/usb-ready')->assertOk()->assertContent('USB1 bootloader');
        $this->get(self::LINK.self::USB.'&usb_fallback=bootloader')->assertOk()
            ->assertSeeText('cmprovision-usb-bootloader')->assertDontSee('blkdiscard');
        $this->get(self::LINK.'/'.UsbPrep::IMAGE)->assertOk();
        $this->get(self::LINK.'/uploads/another.img')->assertForbidden();
        $this->prep()->stop();
        $this->startUsbBatch();
        $this->get(self::LINK.self::USB.'&usb_fallback=bootloader')->assertStatus(409);
    }

    private function secondUsbUrl(string $url): string
    {
        return str_replace([self::SERIAL, self::MAC, str_repeat('7', 32)],
            ['0000000000000002', '02:00:00:00:00:02', str_repeat('8', 32)], $url);
    }

    private function finishUsbWrite(string $serial, string $origin = '', string $boot = self::BOOT): void
    {
        $url = $origin.'/scriptexecute?serial='.$serial;
        $run = \App\Models\UsbPrepBoard::findOrFail($serial)->run;
        $this->moduleGet($url.'&usb_project_begin=1&boot_id='.$boot)->assertOk()->assertContent('USB-BEGIN '.$run.' '.$boot."\n");
        $finish = $url.'&alldone=1&verify=1&boot_id='.$boot;
        $this->moduleGet($finish)->assertStatus(409);
        $this->modulePost($url.'&retcode=0&phase=preinstall',
            ['log' => UploadedFile::fake()->createWithContent('prep.log', "EEPROM_RESULT=identical\n")])->assertOk();
        $this->modulePost($url.'&retcode=0&phase=postinstall',
            ['log' => UploadedFile::fake()->createWithContent('verify.log', 'Computed SHA256: '.str_repeat('b', 64)."\nVerification successful!\n")])->assertOk();
        $this->moduleGet(str_replace($boot, '00000000-0000-4000-8000-000000000009', $finish))->assertStatus(409);
        $this->moduleGet($finish)->assertOk();
    }

    public function test_verified_usb_project_can_label_the_expected_name_before_first_boot(): void
    {
        $this->startUsbBatch(osCheck: true);
        $this->get(self::USB.'&cid='.str_repeat('7', 32))->assertOk()->assertSee('Verifying written image');
        $this->finishUsbWrite(self::SERIAL);

        $cm = Cm::sole();
        $this->assertSame('done', $cm->phase);
        $this->assertSame('skipped', $cm->os_check);
        $this->assertNull($cm->hostname);
        $this->assertSame('wlanpi-'.substr($cm->netBoxSerial(), -3), SensorLabel::data($cm, 'case')['host']);
    }

    public function test_reissuing_an_uncached_usb_script_preserves_the_original_production_attempt(): void
    {
        $this->startUsbBatch();
        $batch = $this->prep()->batch()['id'];
        $url = self::USB.'&cid='.str_repeat('7', 32);
        $this->get($url)->assertOk()->assertSee('Verifying written image');
        $cm = Cm::sole();
        $board = $this->prep()->boards($batch)->sole();
        $this->assertTrue(\Illuminate\Support\Facades\Cache::forget('usb-project-script:'.$board->run));
        $this->travel(20)->seconds();
        $this->get($url)->assertOk()->assertSee('Verifying written image');
        $this->assertNotSame($board->run, $board->fresh()->run);
        $this->assertSame($board->attempt, $board->fresh()->attempt);
        $this->assertDatabaseCount('production_attempts', 1);
        $this->assertSame($cm->production_attempt_id, $cm->fresh()->production_attempt_id);
        $this->assertTrue($cm->provisioning_started_at->eq($cm->fresh()->provisioning_started_at));
        $this->finishUsbWrite(self::SERIAL);
        $this->assertDatabaseHas('production_attempts', ['id' => $cm->production_attempt_id, 'outcome' => 'done']);
    }

    public function test_two_boards_receive_the_selected_usb_project_and_only_an_explicit_retry_repeats_a_completed_write(): void
    {
        $project = $this->startUsbBatch();
        $batch = $this->prep()->batch()['id'];
        $other = $project->replicate();
        $other->name = 'Another project';
        $other->save();
        Setting::where('key', 'active_project')->update(['value' => $other->id]);
        $standBatch = \App\Models\NotificationBatch::current($other);
        $url = self::USB.'&cid='.str_repeat('7', 32);
        $second = $this->secondUsbUrl($url);
        Cm::create(['serial' => self::SERIAL, 'mac' => self::MAC, 'cid' => str_repeat('7', 32), 'hostname' => 'sensor-example', 'phase' => 'done']);
        $this->travel(65)->minutes();
        $script = $this->get($url)->assertOk()->getContent();
        $this->assertStringContainsString('# cmprovision-usb-batch '.$batch, $script);
        $this->assertStringContainsString('/uploads/'.$project->image->filename_on_server, $script);
        $this->assertStringContainsString('Verifying written image', $script);
        $this->assertSame($script, $this->get($url)->assertOk()->getContent());
        $this->assertDatabaseHas('usb_prep_boards', ['serial' => self::SERIAL, 'hostname' => 'sensor-example']);
        $this->get($second)->assertOk()->assertSee('Verifying written image');
        $network = str_replace([self::SERIAL, self::MAC], ['0000000000000003', '02:00:00:00:00:03'], self::NET);
        $this->get($network)->assertOk()->assertSee('blkdiscard')->assertDontSee('# cmprovision-usb-batch ');
        $this->assertDatabaseHas('cms', ['serial' => '0000000000000003', 'project_id' => $other->id]);
        $this->assertDatabaseCount('usb_prep_boards', 2);
        $this->assertFalse($project->fresh()->verify);
        $this->assertNull($standBatch->fresh()->closed_at);
        $this->assertEquals($other->id, Project::getActiveId());
        $this->finishUsbWrite(self::SERIAL);
        $this->finishUsbWrite('0000000000000002');

        $poll = $url.'&usb_batch='.$batch.'&usb_after=1';
        $this->get($poll)->assertNoContent();
        $this->get($url)->assertOk()->assertDontSee('blkdiscard');
        $this->get(self::NET)->assertDontSee('blkdiscard');
        $before = Cm::where('serial', self::SERIAL)->value('report_token');
        $this->prep()->allowRetry($batch, self::SERIAL, 1);
        $next = $this->get($poll)->assertOk()->getContent();
        $this->assertStringContainsString('# cmprovision-usb-batch '.$batch, $next);
        $this->assertSame($next, $this->get($poll)->assertOk()->getContent());
        $this->assertNotSame($before, Cm::where('serial', self::SERIAL)->value('report_token'));
        $this->get($second.'&usb_batch='.$batch.'&usb_after=1')->assertNoContent();
        $this->finishUsbWrite(self::SERIAL);
        $this->get($poll)->assertStatus(410);
        $this->assertDatabaseHas('usb_prep_boards', ['serial' => self::SERIAL, 'batch_id' => $batch, 'attempt' => 2, 'state' => 'done']);
        $this->assertDatabaseHas('usb_prep_boards', ['serial' => '0000000000000002', 'attempt' => 1, 'state' => 'done']);
        $this->prep()->stop($batch);
        $this->get($url.'&usb_batch='.$batch.'&usb_after=2')->assertStatus(410);
        $this->get(self::NET)->assertOk()->assertSee('blkdiscard')->assertDontSee('# cmprovision-usb-batch ');
        $this->assertDatabaseHas('cms', ['serial' => self::SERIAL, 'project_id' => $other->id]);
    }

    private function usbHello(string $boot): void
    {
        app(\App\Services\UsbDiagnostics::class)->status([
            'serial' => self::SERIAL, 'descriptor_serial' => self::SERIAL, 'boot_id' => $boot,
            'event_id' => $boot, 'context' => 'discovery', 'age' => 0, 'collected' => 0, 'token' => '-',
        ]);
    }

    public function test_only_a_new_physical_usb_boot_can_repeat_a_silent_write_once(): void
    {
        $this->startUsbBatch();
        $batch = $this->prep()->batch()['id'];
        $url = self::USB.'&cid='.str_repeat('7', 32);
        $this->get($url)->assertOk()->assertSee('blkdiscard');
        $begin = '/scriptexecute?serial='.self::SERIAL.'&usb_project_begin=1&boot_id=';
        $old = $this->moduleReportHeaders($begin);
        $this->get($begin.self::BOOT, $old)->assertOk();
        $this->moduleGet('/scriptexecute?serial='.self::SERIAL.'&progress=verify&sectors=10')->assertOk();
        $poll = $url.'&usb_batch='.$batch.'&usb_after=1&usb_boot_id=';
        $next = '00000000-0000-4000-8000-000000000002';
        $this->usbHello($next);
        $this->get($poll.$next)->assertNoContent(); // the reboot was quicker than No report
        $this->travel(Cm::STALE_AFTER_STREAMING + 1)->seconds();
        $this->get($poll.$next)->assertNoContent(); // expired physical evidence
        $this->usbHello(self::BOOT);
        $this->get($poll.self::BOOT)->assertNoContent();
        $this->get($poll.$next)->assertNoContent(); // Ethernet alone cannot attest a new USB boot
        $this->usbHello($next);
        $this->get($url)->assertSee('usb_boot_id=', false)->assertDontSee('blkdiscard')
            ->assertSee("DIAG_TOKEN=''\n", false); // a new boot must not adopt the previous writer's diagnostics token
        $this->get(str_replace('usb_after=1', 'usb_after=0', $poll).$next)->assertStatus(410);
        $this->get(str_replace(str_repeat('7', 32), str_repeat('6', 32), $poll).$next)->assertDontSee('blkdiscard');
        $this->get($poll.'bad')->assertNoContent();
        $script = $this->get($poll.$next)->assertOk()->assertSee('Verifying written image')->assertSee('blkdiscard')->getContent();
        $this->assertSame($script, $this->get($poll.$next)->assertOk()->getContent());
        $this->get($poll.self::BOOT)->assertDontSee('blkdiscard');
        $this->get($begin.self::BOOT, $old)->assertStatus(409);
        $this->moduleGet($begin.self::BOOT)->assertStatus(409);
        $this->assertDatabaseHas('usb_prep_boards', ['serial' => self::SERIAL, 'state' => 'issued', 'attempt' => 2]);
        $this->finishUsbWrite(self::SERIAL, '', $next);
        $this->get($poll.$next)->assertStatus(410);
        $this->usbHello(self::BOOT);
        $this->get(str_replace('usb_after=1', 'usb_after=2', $poll).self::BOOT)->assertNoContent();
        $this->assertDatabaseHas('usb_prep_boards', ['serial' => self::SERIAL, 'state' => 'done', 'attempt' => 2]);
        $this->assertSame(1, Cmlog::where('cm', self::MAC)->where('msg', 'like', 'USB batch write interrupted%')->count());
    }

    public function test_automatic_recovery_cannot_write_a_changed_image_or_continue_after_stop(): void
    {
        $this->startUsbBatch();
        $batch = $this->prep()->batch()['id'];
        $url = self::USB.'&cid='.str_repeat('7', 32);
        $this->get($url)->assertOk()->assertSee('blkdiscard');
        $this->moduleGet('/scriptexecute?serial='.self::SERIAL.'&usb_project_begin=1&boot_id='.self::BOOT)->assertOk();
        $this->moduleGet('/scriptexecute?serial='.self::SERIAL.'&progress=write&sectors=10')->assertOk();
        $this->travel(Cm::STALE_AFTER_STREAMING + 1)->seconds();
        $boot = '00000000-0000-4000-8000-000000000003';
        $this->usbHello($boot);
        $poll = $url.'&usb_batch='.$batch.'&usb_after=1&usb_boot_id='.$boot;
        file_put_contents($this->projectImageFile, 'changed length');
        $this->get($poll)->assertNoContent();
        $this->assertDatabaseHas('usb_prep_boards', ['serial' => self::SERIAL, 'state' => 'blocked', 'attempt' => 1]);
        $this->get($url)->assertOk()->assertDontSee('blkdiscard');
        $this->prep()->stop($batch);
        $this->get($poll)->assertStatus(410);
    }

    public function test_manual_interruption_still_needs_explicit_retry_in_the_same_batch(): void
    {
        $this->startUsbBatch();
        $batch = $this->prep()->batch()['id'];
        $url = self::USB.'&cid='.str_repeat('7', 32);
        $this->get($url)->assertOk()->assertSee('blkdiscard');
        $begin = '/scriptexecute?serial='.self::SERIAL.'&usb_project_begin=1&boot_id='.self::BOOT;
        $headers = $this->moduleReportHeaders($begin);
        $this->get($begin, $headers)->assertOk();
        $this->moduleGet('/scriptexecute?serial='.self::SERIAL.'&progress=write&sectors=10')->assertOk();
        $cm = Cm::where('serial', self::SERIAL)->firstOrFail();
        $report = $cm->progress_updated_at->timestamp;
        $this->travel(Cm::STALE_AFTER_STREAMING + 1)->seconds();

        $this->get($url)->assertOk()->assertSee('usb_batch_poll')->assertDontSee('blkdiscard');
        $this->assertTrue($this->prep()->markInterrupted($batch, self::SERIAL, 1, $report));
        $this->get($begin, $headers)->assertStatus(409);
        $this->assertSame('failed', $cm->refresh()->phase);
        $this->assertNotSame($headers['X-Cmprovision-Run'], $cm->report_token);
        $poll = $url.'&usb_batch='.$batch.'&usb_after=1';
        $this->get($poll)->assertNoContent();
        $this->get($url)->assertDontSee('blkdiscard');
        $this->assertTrue($this->prep()->allowRetry($batch, self::SERIAL, 1));
        $this->get($poll)->assertOk()->assertSee('blkdiscard')->assertSee('Verifying written image');
        $this->assertDatabaseHas('usb_prep_boards', ['serial' => self::SERIAL, 'state' => 'issued', 'attempt' => 2]);
    }

    public function test_a_stopped_batch_can_be_retired_for_bootloader_only_without_an_image_write(): void
    {
        $this->startUsbBatch();
        $batch = $this->prep()->batch()['id'];
        $url = self::USB.'&cid='.str_repeat('7', 32);
        $this->get($url)->assertOk();
        $this->moduleGet('/scriptexecute?serial='.self::SERIAL.'&usb_project_begin=1&boot_id='.self::BOOT)->assertOk();
        $this->moduleGet('/scriptexecute?serial='.self::SERIAL.'&progress=write&sectors=10')->assertOk();
        $cm = Cm::where('serial', self::SERIAL)->firstOrFail();
        $report = $cm->progress_updated_at->timestamp;
        $this->prep()->stop($batch);
        $this->prep()->start();
        $this->travel(2)->minutes();
        $this->get($url)->assertSee('USB batch write is still running')->assertDontSee('blkdiscard');
        $this->assertTrue($this->prep()->markInterrupted($batch, self::SERIAL, 1, $report));
        $this->assertTrue($this->prep()->active());
        $this->assertNull($this->prep()->batch());
        $this->get($url)->assertOk()->assertSee(UsbPrep::IMAGE)->assertDontSee('blkdiscard');
        $this->assertNotNull($cm->refresh()->usb_prep_at);
    }

    public function test_an_image_change_between_retry_and_poll_parks_the_board_without_another_write(): void
    {
        $this->startUsbBatch();
        $batch = $this->prep()->batch()['id'];
        $url = self::USB.'&cid='.str_repeat('7', 32);
        $this->get($url)->assertOk();
        $this->finishUsbWrite(self::SERIAL);
        $this->assertTrue($this->prep()->allowRetry($batch, self::SERIAL, 1));
        file_put_contents($this->projectImageFile, 'changed length');

        $poll = $url.'&usb_batch='.$batch.'&usb_after=1';
        $this->get($poll)->assertNoContent();
        $this->get($poll)->assertNoContent();
        $this->get($url)->assertOk()->assertSee('usb_batch_poll')->assertDontSee('blkdiscard');
        $this->assertDatabaseHas('usb_prep_boards', ['serial' => self::SERIAL, 'state' => 'blocked', 'attempt' => 1]);
        $this->assertDatabaseHas('cms', ['serial' => self::SERIAL, 'phase' => 'done']);
    }

    public function test_stop_lets_the_running_board_finish_and_cancels_the_unstarted_board(): void
    {
        $this->startUsbBatch();
        $batch = $this->prep()->batch()['id'];
        $url = self::USB.'&cid='.str_repeat('7', 32);
        $this->get($url)->assertSee('Verifying written image');
        $this->get($this->secondUsbUrl($url))->assertSee('Verifying written image');
        $old = Cm::where('serial', '0000000000000002')->value('report_token');
        $this->moduleGet('/scriptexecute?serial='.self::SERIAL.'&usb_project_begin=1&boot_id='.self::BOOT)->assertOk();
        $this->prep()->stop($batch);
        $this->get('/scriptexecute?serial=0000000000000002&usb_project_begin=1&boot_id='.self::BOOT,
            ['X-Cmprovision-Run'=>$old])->assertStatus(409);
        $this->get($url)->assertDontSee('blkdiscard');
        $this->travel(Cm::ACTIVE_HOURS + 1)->hours();
        $this->moduleGet('/scriptexecute?serial='.self::SERIAL.'&progress=write&sectors=10')->assertOk();
        $this->prep()->reconcileRpiboot();
        $this->get(self::NET)->assertSee('USB batch write is still running')->assertDontSee('blkdiscard');
        $this->finishUsbWrite(self::SERIAL);
        $this->assertDatabaseHas('cms', ['serial' => self::SERIAL, 'phase' => 'done']);
        $this->get($url.'&usb_batch='.$batch.'&usb_after=1')->assertStatus(410);
    }

    private function withoutStorage(): string
    {
        return '/scriptexecute?serial='.self::SERIAL.'&model=Raspberry%20Pi%20Compute%20Module%204%20Rev%201.0'
            .'&storagesize=&mac='.self::MAC.'&memorysize=4000000&cid=&csd=&bootmode=3&uos=2026.12';
    }

    public function test_usb_batch_records_missing_storage_and_can_print_the_diagnosed_failure(): void
    {
        $project = $this->startUsbBatch();
        $batch = $this->prep()->batch()['id'];
        $script = $this->get($this->withoutStorage())->assertOk()->assertSee('Missing eMMC/SD card.')
            ->assertDontSee('blkdiscard')->assertDontSee('usb_project_begin')->assertDontSee('pieeprom-usb-batch-')->getContent();
        $cm = Cm::sole();
        $this->assertSame(self::MAC, $cm->mac);
        $this->assertSame($project->id, $cm->project_id);
        $this->assertNull($cm->cid);
        $this->assertSame('failed', $cm->phase);
        $this->assertNotEmpty($cm->diagnostics_token);
        $this->assertStringContainsString($cm->diagnostics_token, $script);
        $this->assertStringNotContainsString($cm->report_token, $script);
        $this->assertSame(['fault'], SensorLabel::kinds($cm));
        $this->assertNotNull(FpmsLabels::reference($cm));
        $this->assertSame('eMMC/SD not detected', SensorLabel::data($cm, 'fault')['cause']);
        $board = $this->prep()->boards($batch)->sole();
        $this->assertSame('failed', $board->state);
        $this->assertFalse($this->prep()->allowRetry($batch, self::SERIAL, $board->attempt));
        $status = app(StandUsb::class)->run(Action::UsbStatus, []);
        $this->assertFalse($status['boards'][0]['can_flash_again']);
        $this->post('/scriptexecute?serial='.self::SERIAL.'&diagnostics=1', [
            'diagnostics_token' => $cm->diagnostics_token,
            'diagnostics' => UploadedFile::fake()->createWithContent('snapshot.txt',
                "CMPROVISION_DIAGNOSTICS_V1\ncontext=failure\nserial=".self::SERIAL."\ntarget=/dev/mmcblk0\n"
                ."block=missing\nhost=mmc0\n[kernel]\n[3.77] mmc0: Card stuck being busy!\n[partitions]\n[mmc_ios]\n"),
        ])->assertNoContent();
        $label = SensorLabel::data($cm->fresh(), 'fault');
        $this->assertSame('MMC busy at startup', $label['cause']);
        $this->assertSame('storage', $label['icon']);
        Livewire::test(UsbPrepPanel::class)
            ->assertSee(self::MAC)->assertSee('Failed')->assertSee('MMC busy at startup')->assertDontSee('Flash again');
    }

    public function test_usb_failure_replaces_an_unrecognized_port_and_allows_one_manual_fault_label(): void
    {
        Queue::fake();
        $this->actingAs(User::factory()->create());
        $this->startUsbBatch();
        $port = ['ifIndex' => 2, 'name' => 'Gi0/2', 'alias' => '', 'up' => true, 'speed' => 1000, 'poe' => null, 'macs' => [self::MAC]];
        $parts = [['id' => 1, 'name' => 'test-switch', 'snapshot' => ['ports' => [2 => $port]]]];
        $state = fn () => (new StandMap($parts, Cm::all(), null))->build()['tiles']['s1p2']['filter'];
        $this->assertSame('foreign', $state());
        $this->get($this->withoutStorage())->assertOk();
        $this->assertSame('fail', $state());
        $cm = Cm::sole();
        $this->assertDatabaseCount('sensor_prints', 0);
        Livewire::test(SensorPrinter::class)->set('mode', 'usb')->call('save')->assertHasNoErrors();
        $printer = $this->mock(SensorLabelPrinter::class);
        $printer->shouldReceive('preview')->once()->withArgs(fn ($data) => $data['icon'] === 'storage'
            && $data['cause'] === 'eMMC/SD not detected')->andReturn('data:image/png;base64,AAAA');
        Livewire::test(Cms::class)
            ->assertSee('Print fault label for '.self::MAC)
            ->call('previewLabel', $cm->id, SensorLabel::run($cm))->assertSee('Print fault label')
            ->call('printLabel')->assertHasNoErrors();
        $this->assertDatabaseCount('sensor_prints', 1);
        $this->assertDatabaseHas('sensor_prints', ['cm_id' => $cm->id, 'kind' => 'fault']);
    }

    public function test_usb_missing_storage_cannot_grant_a_write_or_replace_an_identified_attempt(): void
    {
        $this->startUsbBatch();
        $batch = $this->prep()->batch()['id'];
        $missing = $this->withoutStorage();
        $valid = self::USB.'&cid='.str_repeat('7', 32);
        $origin = url('/');
        foreach (['&cid=invalid', '&csd=present', '&storagesize=1234', '&mac=invalid', '&mac=ff:ff:ff:ff:ff:ff',
            '&serial=0000000000000000', '&usb_batch='.$batch.'&usb_after=1'] as $suffix)
            $this->get($missing.$suffix)->assertSee('does not match')->assertDontSee('blkdiscard');
        $this->assertDatabaseCount('cms', 0);
        $this->assertDatabaseCount('usb_prep_boards', 0);
        $this->get($missing)->assertSee('Missing eMMC/SD card.');
        $this->get($missing)->assertSee('Missing eMMC/SD card.');
        $this->get($valid.'&usb_batch='.$batch.'&usb_after=1')->assertDontSee('blkdiscard');
        $this->get('http://other.example.test'.$valid)->assertSee('does not match')->assertDontSee('blkdiscard');
        $this->assertSame('failed', Cm::sole()->phase);
        $this->get($origin.$valid)->assertSee('Verifying written image');
        $board = $this->prep()->boards($batch)->sole();
        $this->assertSame('issued', $board->state);
        $this->assertTrue($board->matchesAttempt());
        $this->get($missing)->assertDontSee('blkdiscard')->assertSee('does not match');
        $this->assertSame($board->run, $board->fresh()->run);
        $this->assertSame($board->cid, Cm::sole()->cid);
    }

    public function test_usb_fallback_without_storage_needs_the_current_batch_and_returns_only_diagnostics(): void
    {
        $this->startUsbBatch();
        $this->usbLink();
        $url = self::LINK.$this->withoutStorage().'&usb_fallback=';
        $this->get($url.'expired')->assertStatus(409);
        $this->assertDatabaseCount('cms', 0);
        $batch = $this->prep()->batch()['id'];
        $response = $this->get($url.$batch)->assertOk()->assertSee('Missing eMMC/SD card.')
            ->assertDontSee('usb_project_begin')->assertDontSee('blkdiscard');
        $this->assertContains('# cmprovision-usb-batch '.$batch, array_slice(explode("\n", $response->getContent()), 0, 4));
        $this->assertTrue(Cm::sole()->usb_fallback);
        $this->assertSame('failed', Cm::sole()->phase);
    }

    public function test_empty_disk_fields_do_not_overwrite_a_known_module_or_change_its_boot_identity(): void
    {
        $this->startUsbBatch();
        $cm = Cm::create(['serial' => self::SERIAL, 'mac' => self::MAC, 'phase' => 'done', 'cid' => str_repeat('6', 32)]);
        $this->get($this->withoutStorage())->assertSee('does not match');
        $this->assertSame('done', $cm->fresh()->phase);
        $cm->update(['phase' => 'failed', 'cid' => null, 'phase_detail' => 'Prior failure']);
        $this->get($this->withoutStorage().'&mac=02:00:00:00:00:07')->assertSee('does not match');
        $this->get($this->withoutStorage().'&serial=0000000000000007')->assertSee('does not match');
        $this->assertSame('Prior failure', $cm->fresh()->phase_detail);
        $this->assertDatabaseCount('usb_prep_boards', 0);
    }

    public function test_a_batch_refuses_a_mismatched_known_cm4_unreadable_source_and_enrolled_boot(): void
    {
        Cm::create(['serial' => self::SERIAL, 'mac' => self::MAC, 'cid' => str_repeat('6', 32)]);
        $this->startUsbBatch();
        $url = self::USB.'&cid='.str_repeat('6', 32);
        $this->get(str_replace(str_repeat('6', 32), str_repeat('8', 32), $url))->assertDontSee('blkdiscard');
        $this->get(str_replace('/scriptexecute?', 'https://stand.test/scriptexecute/secure?', $url))
            ->assertSee('Enrolled boot cannot replace')->assertDontSee('blkdiscard');
        unlink($this->projectImageFile);
        $this->get('http://stand.test'.$url)->assertSee('image file is missing')->assertDontSee('blkdiscard');
        $this->assertDatabaseCount('usb_prep_boards', 0);
    }

    public function test_an_interrupted_download_cannot_fall_through_to_the_stand_project_after_stop(): void
    {
        $this->rpibootActive = 'active';
        $this->startUsbBatch();
        $batch = $this->prep()->batch()['id'];
        $url = self::USB.'&cid='.str_repeat('7', 32);
        $this->get($url)->assertOk()->assertSee('Verifying written image');
        $this->prep()->stop($batch);
        $receipt = $this->get($url)->assertOk()->assertDontSee('blkdiscard')->getContent();
        $this->assertSame($receipt, $this->get($url)->getContent());
        $this->assertSame(1, preg_match('/X-Cmprovision-Stop: ([a-f0-9]{64})/', $receipt, $matches));
        $ack = '/scriptexecute?serial='.self::SERIAL.'&usb_stop_receipt='.$batch;
        $this->post($ack)->assertStatus(409);
        $this->post($ack, [], ['X-Cmprovision-Stop' => $matches[1]])->assertNoContent();
        $this->post($ack, [], ['X-Cmprovision-Stop' => $matches[1]])->assertStatus(410);
        $this->get($url)->assertOk()->assertSee('blkdiscard')->assertDontSee('# cmprovision-usb-batch ');
    }

    public function test_a_lost_refusal_never_turns_into_permission_to_start_the_usb_write(): void
    {
        $project = $this->startUsbBatch();
        $url = self::USB.'&cid='.str_repeat('7', 32);
        $script = $this->get('http://stand.test'.$url)->assertOk()->getContent();
        $this->assertStringContainsString('# cmprovision-usb-batch ', $script);
        $this->get('http://other.test'.$url)->assertDontSee('blkdiscard');
        file_put_contents($this->projectImageFile, 'changed length');
        $begin = 'http://stand.test/scriptexecute?serial='.self::SERIAL.'&usb_project_begin=1&boot_id='.self::BOOT;
        $this->moduleGet($begin)->assertStatus(409)->assertSee('approved USB project changed');
        $this->moduleGet($begin)->assertStatus(409);
        $this->assertDatabaseHas('usb_prep_boards', ['serial' => self::SERIAL, 'state' => 'failed']);
        $this->assertDatabaseHas('cms', ['serial' => self::SERIAL, 'phase' => 'failed', 'project_id' => $project->id]);
    }

    public function test_enrolled_projects_can_write_images_after_usb_boot_and_must_preserve_the_boot_key(): void
    {
        $project = $this->activeProject();
        $usb = str_replace('/scriptexecute?', 'https://stand.test/scriptexecute/secure?', self::USB);
        $net = str_replace('/scriptexecute?', 'https://stand.test/scriptexecute/secure?', self::NET);
        $project->update(['eeprom_firmware' => 'pieeprom-2026-09-23.bin']);
        $refusal = $this->get($net)->assertOk()->getContent();
        $this->assertStringContainsString('Enrolled boot cannot replace the station boot key', $refusal);
        $this->assertStringNotContainsString('blkdiscard', $refusal);
        $this->assertDatabaseMissing('cms', ['serial' => self::SERIAL]);

        $project->update(['eeprom_firmware' => null]);
        $script = $this->get($usb)->assertOk()->getContent();
        $this->assertStringContainsString('/uploads/img.gz', $script);
        $this->assertStringContainsString('cmprovision-request', $script);
        $this->assertDatabaseHas('cms', ['serial' => self::SERIAL, 'pinned_transport' => true]);
    }

    public function test_the_enrolled_usb_profile_can_provision_after_prep_released_an_allowed_service(): void
    {
        $this->activeProject();
        $this->prep()->start();
        $this->travel(60)->minutes();
        $url = str_replace('/scriptexecute?', 'https://stand.test/scriptexecute/secure?', self::USB);

        $this->get($url)->assertSee('Finish USB Prep');
        $this->artisan('usb-prep:reconcile')->assertSuccessful();
        $this->get(self::USB)->assertSee('USB Prep ended');

        $this->rpibootLoad = 'masked';
        $this->get($url)->assertSee('enable USB boot in the station role');
        $this->assertDatabaseMissing('cms', ['serial' => self::SERIAL]);

        $this->rpibootLoad = 'loaded';
        $this->assertSame('inactive', $this->rpibootActive);
        $this->get($url)->assertSee('/uploads/img.gz');
        $this->assertDatabaseHas('cms', ['serial' => self::SERIAL, 'pinned_transport' => true]);
        $this->assertSame(['start', 'stop'], $this->rpibootActions);
    }

    public function test_it_is_off_until_somebody_starts_it_and_goes_off_by_itself_after_an_idle_hour()
    {
        $this->assertFalse($this->prep()->active());

        $this->prep()->start();
        $this->assertTrue($this->prep()->active());
        $this->travel(59)->minutes();
        $this->assertTrue($this->prep()->active());
        $this->travel(2)->minutes();
        $this->assertFalse($this->prep()->active(), 'an hour without a board and it is off');
    }

    public function test_a_board_that_is_prepared_gives_the_hour_a_new_start_and_stop_ends_it_at_once()
    {
        $this->prep()->start();
        $this->travel(50)->minutes();
        $this->prep()->touch();
        $this->travel(50)->minutes();
        $this->assertTrue($this->prep()->active());

        $this->prep()->stop();
        $this->assertFalse($this->prep()->active());
        $this->prep()->touch();
        $this->assertFalse($this->prep()->active(), 'touching a stopped one does not start it');
    }

    public function test_an_already_running_usb_boot_service_is_left_running_on_stop_and_expiry(): void
    {
        $this->rpibootActive = 'active';
        $this->prep()->start();
        $this->prep()->stop();
        $this->prep()->start();
        $this->travel(60)->minutes();
        $this->artisan('usb-prep:reconcile')->assertSuccessful();

        $this->assertFalse($this->prep()->active());
        $this->assertSame('active', $this->rpibootActive);
        $this->assertSame([], $this->rpibootActions);
    }

    public function test_the_timer_keeps_an_extended_lease_and_restores_the_stopped_service_at_expiry(): void
    {
        $this->prep()->start();
        $this->assertSame('active', $this->rpibootActive);
        $this->travel(50)->minutes();
        $this->prep()->touch();
        $this->travel(10)->minutes();
        $this->artisan('usb-prep:reconcile')->assertSuccessful();
        $this->assertSame(['start'], $this->rpibootActions);

        $this->travel(50)->minutes();
        $this->artisan('usb-prep:reconcile')->assertSuccessful();
        $this->artisan('usb-prep:reconcile')->assertSuccessful();
        $this->assertSame(['start', 'stop'], $this->rpibootActions);
        $this->assertSame('inactive', $this->rpibootActive);
        $this->assertSame('released', file_get_contents($this->dir.'/rpiboot'));
    }

    public function test_stop_releases_the_service_and_timer_retries_a_failed_stop(): void
    {
        $this->prep()->start();
        $this->rpibootFailure = 'stop';
        try {
            $this->prep()->stop();
            $this->fail('The failed stop was not reported');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('Could not stop', $error->getMessage());
        }
        $this->assertFalse($this->prep()->active());
        $this->assertFileExists($this->dir.'/rpiboot');

        $this->rpibootFailure = null;
        $this->artisan('usb-prep:reconcile')->assertSuccessful();
        $this->assertSame(['start', 'stop', 'stop'], $this->rpibootActions);
        $this->assertSame('inactive', $this->rpibootActive);
        $this->assertSame('released', file_get_contents($this->dir.'/rpiboot'));
    }

    public function test_usb_prep_rechecks_the_boot_image_before_starting_an_inactive_service(): void
    {
        $os = app(\App\Services\UtilityOs::class);
        $this->assertNotNull($os->forDisplay()->currentManifest());
        $image = $this->tree.'/scriptexecute64/usb/boot.img';
        $time = filemtime($image);
        file_put_contents($image, str_repeat('x', filesize($image)));
        touch($image, $time);
        $this->expectExceptionMessage('Verify the selected Utility OS');
        try {
            $this->prep()->start();
        } finally {
            $this->assertFalse($this->prep()->active());
            $this->assertSame([], $this->rpibootActions);
            $this->assertFileDoesNotExist($this->dir.'/rpiboot');
        }
    }

    public function test_failed_start_clears_the_mode_and_ownership(): void
    {
        $this->rpibootFailure = 'start';
        try {
            $this->prep()->start();
            $this->fail('The failed start was not reported');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('Could not start', $error->getMessage());
        }

        $this->assertFalse($this->prep()->active());
        $this->assertSame(['start', 'stop'], $this->rpibootActions);
        $this->assertSame('released', file_get_contents($this->dir.'/rpiboot'));
    }

    public function test_a_masked_service_preserves_the_mask_and_reports_why_it_cannot_start(): void
    {
        $this->rpibootLoad = $this->rpibootEnabled = 'masked';
        try {
            $this->prep()->start();
            $this->fail('The mask was ignored');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('USB boot service is masked', $error->getMessage());
        }

        $this->assertFalse($this->prep()->active());
        $this->assertSame([], $this->rpibootActions);
    }

    public function test_a_saved_active_deadline_is_reconciled_after_a_station_reboot(): void
    {
        Setting::create(['key' => 'usb_prep_until', 'value' => (string) now()->addMinutes(20)->timestamp]);
        $this->artisan('usb-prep:reconcile')->assertSuccessful();
        $this->assertTrue($this->prep()->active());
        $this->assertSame('active', $this->rpibootActive);
        $this->prep()->stop();
        $this->assertSame(['start', 'stop'], $this->rpibootActions);
        $this->assertSame('inactive', $this->rpibootActive);
    }

    public function test_a_later_explicit_boot_policy_change_takes_precedence(): void
    {
        $this->prep()->start();
        $this->rpibootEnabled = 'enabled';
        $this->prep()->stop();

        $this->assertSame(['start'], $this->rpibootActions);
        $this->assertSame('active', $this->rpibootActive);
        $this->assertSame('released', file_get_contents($this->dir.'/rpiboot'));
    }

    public function test_an_old_usb_boot_cannot_fall_through_to_a_project_when_the_temporary_service_expires(): void
    {
        $this->activeProject();
        $this->prep()->start();
        $this->travel(60)->minutes();

        $this->get(self::USB)->assertSee('USB Prep ended');
        $this->artisan('usb-prep:reconcile')->assertSuccessful();
        $this->get(self::USB)->assertSee('USB Prep ended');
        $this->assertDatabaseMissing('cms', ['serial' => self::SERIAL]);

        // An independent operator start makes ordinary USB provisioning available again.
        $this->rpibootActive = 'active';
        $this->get(self::USB)->assertOk()->assertDontSee('USB Prep ended');
        $this->assertDatabaseHas('cms', ['serial' => self::SERIAL, 'image_filename' => 'wlanpi-os.img.gz']);
    }

    public function test_it_offers_the_newest_default_firmware_and_boots_from_the_network_first()
    {
        $this->assertSame('default/pieeprom-2026-09-23.bin', $this->prep()->firmware());
        $this->assertStringContainsString("BOOT_ORDER=0xf12\n", $this->prep()->settings());
        $this->assertStringContainsString('[all]', $this->prep()->settings());
    }

    public function test_saving_builds_the_image_with_its_settings_and_remembers_what_it_is()
    {
        $this->prep()->save('default/pieeprom-2025-05-08.bin', "[all]\r\nBOOT_ORDER=0xf2");

        $image = file_get_contents(public_path('uploads/pieeprom-usbprep.bin'));
        $this->assertSame("[all]\nBOOT_ORDER=0xf2\n", EepromImage::getConfig($image));
        $this->assertSame(hash('sha256', $image), $this->prep()->imageSha());
        $this->assertSame('default/pieeprom-2025-05-08.bin', $this->prep()->firmware());
        $this->assertSame("[all]\nBOOT_ORDER=0xf2\n", $this->prep()->settings());
    }

    public function test_a_firmware_that_is_not_in_the_store_is_refused()
    {
        $this->expectException(\RuntimeException::class);
        $this->prep()->save('../../etc/passwd', "[all]\n");
    }

    public function test_it_cannot_start_without_a_firmware_and_says_why()
    {
        File::deleteDirectory($this->dir . '/default');

        $this->assertStringContainsString('firmware', strtolower((string) $this->prep()->problem()));
        try {
            $this->prep()->start();
            $this->fail('it started');
        } catch (\RuntimeException $e) {
            $this->assertFalse($this->prep()->active());
        }
    }

    public function test_starting_makes_the_image_again_when_it_is_gone()
    {
        $this->prep()->save('default/pieeprom-2026-09-23.bin', "[all]\nBOOT_ORDER=0xf12\n");
        unlink(public_path('uploads/pieeprom-usbprep.bin'));

        $this->prep()->start();

        $this->assertFileExists(public_path('uploads/pieeprom-usbprep.bin'));
    }

    public function test_a_board_that_boots_over_usb_gets_the_bootloader_and_nothing_else()
    {
        Event::fake([CmProvisioningStarted::class, CmProvisioningComplete::class, CmProvisioningFailed::class]);
        $this->activeProject();
        $this->prep()->start();

        $script = $this->get(self::USB)->assertOk()->getContent();

        $this->assertStringContainsString('Flash EEPROM firmware', $script);
        $this->assertStringContainsString('uploads/pieeprom-usbprep.bin', $script);
        $this->assertStringContainsString($this->prep()->imageSha(), $script);
        $this->assertStringContainsString('alldone=1', $script);
        $this->assertStringContainsString('finish done', $script);
        foreach (['blkdiscard', 'fetch_image', 'dd ', 'oscheck', 'reboot'] as $imageStep) {
            $this->assertStringNotContainsString($imageStep, $script, $imageStep);
        }

        $cm = Cm::sole();
        $this->assertStringContainsString("REPORT_TOKEN='".$cm->report_token."'", $script);
        $this->assertNotNull($cm->usb_prep_at);
        $this->assertSame(['preinstall', null, null, null], [$cm->phase, $cm->project_id, $cm->image_filename, $cm->notification_batch_id]);
        $this->assertSame($this->prep()->settings(), $cm->eeprom_config_after);
        Event::assertNothingDispatched();
        $this->assertSame('Flash EEPROM firmware (default/pieeprom-2026-09-23.bin)', $cm->phase_detail);
    }

    public function test_the_script_of_a_board_is_valid_shell_and_flashes_before_it_says_ready()
    {
        if (trim((string) shell_exec('command -v sh 2>/dev/null')) === '') {
            $this->markTestSkipped('needs sh');
        }
        $this->prep()->start();
        $script = $this->get(self::USB)->assertOk()->getContent();

        $process = new \Symfony\Component\Process\Process(['sh', '-n'], null, null, $script);
        $process->run();
        $this->assertSame('', $process->getErrorOutput() . $process->getOutput());
        $this->assertSame(0, $process->getExitCode());

        $order = array_map(fn ($needle) => strrpos($script, $needle), [
            'eeprom_version=@', 'sh -v /tmp/pre-0.sh', 'phase=preinstall', 'led_take_act', 'alldone=1', 'finish done']);
        $this->assertNotContains(false, $order);
        $sorted = $order;
        sort($sorted);
        $this->assertSame($sorted, $order, 'the bootloader is read, flashed and reported before the board is done');
    }

    public function test_the_card_of_a_prepared_board_knows_the_firmware_it_got()
    {
        $this->prep()->start();
        $this->get(self::USB)->assertOk();

        $this->assertSame('default/pieeprom-2026-09-23.bin', Cm::sole()->firmware);
    }

    public function test_a_firmware_that_arrives_while_the_mode_is_on_is_what_the_next_board_gets()
    {
        $this->prep()->start();
        $before = $this->prep()->imageSha();
        file_put_contents($this->dir . '/default/pieeprom-2026-10-01.bin', ProjectActivationTest::eepromImage("[all]\nBOOT_UART=0\n") . str_repeat("\xff", 16));

        $script = $this->get(self::USB)->assertOk()->getContent();

        $this->assertNotSame($before, $this->prep()->imageSha(), 'the image is made again');
        $this->assertStringContainsString($this->prep()->imageSha(), $script);
        $this->assertStringContainsString('pieeprom-2026-10-01.bin', $script);
        $this->assertSame('default/pieeprom-2026-10-01.bin', Cm::sole()->firmware);
    }

    public function test_settings_that_do_not_fit_the_bootloader_are_refused_and_what_was_saved_stays()
    {
        $this->prep()->save('default/pieeprom-2026-09-23.bin', "[all]\nBOOT_ORDER=0xf2\n");
        $sha = $this->prep()->imageSha();

        try {
            $this->prep()->save('default/pieeprom-2025-05-08.bin', "[all]\n" . str_repeat("# a comment line\n", 200));
            $this->fail('it was saved');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('2024', $e->getMessage());
        }

        $this->assertSame([$sha, 'default/pieeprom-2026-09-23.bin', "[all]\nBOOT_ORDER=0xf2\n"],
            [$this->prep()->imageSha(), $this->prep()->firmware(), $this->prep()->settings()]);
    }

    public function test_a_board_that_was_prepared_is_not_a_done_board_of_the_stand()
    {
        $cm = Cm::create(['serial' => self::SERIAL, 'mac' => self::MAC, 'phase' => 'done', 'usb_prep_at' => now(), 'polled_at' => now()]);
        $this->assertSame('unknown', \App\Support\StandMap::moduleState($cm));

        $module = collect(app(\App\Support\WallboardSnapshot::class)->current()['modules'])->firstWhere('serial', self::SERIAL);
        $this->assertSame(['ready', 'unknown'], [$module['phase'], $module['state']]);

        $cm->update(['usb_prep_at' => null]);
        $this->assertSame('ok', \App\Support\StandMap::moduleState($cm->fresh()));
    }

    public function test_a_board_on_the_network_is_provisioned_as_always_while_the_mode_is_on()
    {
        $this->activeProject();
        $this->prep()->start();

        $this->get(self::NET)->assertOk()->assertSee('blkdiscard', false);

        $this->assertNull(Cm::sole()->usb_prep_at);
        $this->assertNotNull(Cm::sole()->project_id);
    }

    public function test_with_the_mode_off_a_usb_board_is_provisioned_as_always()
    {
        $this->activeProject();

        $this->get(self::USB)->assertOk()->assertSee('blkdiscard', false);

        $this->assertNull(Cm::sole()->usb_prep_at);
    }

    public function test_when_it_is_done_the_board_is_done_and_the_stand_is_not_told()
    {
        Event::fake([CmProvisioningStarted::class, CmProvisioningComplete::class, CmProvisioningFailed::class]);
        $this->prep()->start();
        $this->get(self::USB)->assertOk();

        $this->moduleGet('/scriptexecute?serial=' . self::SERIAL . '&alldone=1&temp=45.0')->assertOk();

        $cm = Cm::sole()->fresh();
        $this->assertSame('done', $cm->phase);
        $this->assertStringContainsString('plug the board into the PoE switch', $cm->phase_detail);
        $this->assertNotNull($cm->provisioning_complete_at);
        $this->assertTrue(Cmlog::where('cm', self::MAC)->where('msg', 'like', 'USB prep completed%')->exists());
        Event::assertNothingDispatched();
    }

    public function test_a_flash_that_fails_fails_the_board_and_tells_nobody_but_the_log_and_the_leds()
    {
        Event::fake([CmProvisioningStarted::class, CmProvisioningComplete::class, CmProvisioningFailed::class]);
        $this->prep()->start();
        $this->get(self::USB)->assertOk();

        $log = UploadedFile::fake()->createWithContent('pre.log', "flashrom: Error: Could not open the device\n");
        $this->modulePost('/scriptexecute?serial=' . self::SERIAL . '&retcode=1&phase=preinstall', ['log' => $log])->assertOk();

        $cm = Cm::sole()->fresh();
        $this->assertSame(['failed', 'failed'], [$cm->phase, $cm->eeprom_result]);
        Event::assertNothingDispatched();
    }

    public function test_a_board_without_a_bootloader_to_flash_is_refused_with_the_reason()
    {
        Event::fake([CmProvisioningStarted::class, CmProvisioningComplete::class, CmProvisioningFailed::class]);
        $this->prep()->start();
        File::deleteDirectory($this->dir . '/default');
        unlink(public_path('uploads/pieeprom-usbprep.bin'));

        $this->get(self::USB)->assertOk()->assertSee('USB prep cannot flash the bootloader', false);

        $this->assertSame('failed', Cm::sole()->phase);
        Event::assertNothingDispatched();
    }

    public function test_each_prepared_board_gives_the_hour_a_new_start()
    {
        $this->prep()->start();
        $this->travel(55)->minutes();

        $this->get(self::USB)->assertOk();
        $this->travel(55)->minutes();

        $this->assertTrue($this->prep()->active());
    }

    public function test_the_board_that_was_prepared_is_provisioned_normally_later_and_is_not_a_prepared_one_any_more()
    {
        $this->activeProject();
        $this->prep()->start();
        $this->get(self::USB)->assertOk();
        $this->assertNotNull(Cm::sole()->usb_prep_at);

        $this->get(self::NET)->assertOk();

        $this->assertNull(Cm::sole()->usb_prep_at);
        $this->assertSame(1, Cm::count());
    }
}
