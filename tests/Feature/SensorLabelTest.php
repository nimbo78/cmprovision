<?php

namespace Tests\Feature;

use App\Events\CmProvisioningComplete;
use App\Http\Livewire\Cms;
use App\Http\Livewire\ProvisioningStatus;
use App\Http\Livewire\NetboxSettings;
use App\Http\Livewire\SensorPrinter;
use App\Jobs\PrintSensorLabel;
use App\Models\Cm;
use App\Models\Image;
use App\Models\Project;
use App\Models\SensorLabelBatch;
use App\Models\SensorPrint;
use App\Models\User;
use App\Models\Setting;
use App\Services\FpmsLabels;
use App\Services\SensorLabelPrinter;
use App\Support\SensorLabel;
use App\Support\NetBoxLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class SensorLabelTest extends TestCase
{
    use RefreshDatabase;

    private function module(): Cm
    {
        $image = new Image;
        $image->forceFill(['filename' => 'example.img.gz', 'filename_extension' => 'gz', 'filename_on_server' => 'example.gz',
            'sha256' => str_repeat('a', 64), 'uncompressed_size' => 8388608])->save();
        $project = Project::create(['name' => 'Test sensors', 'device' => 'cm4', 'storage' => '/dev/mmcblk0',
            'image_id' => $image->id, 'label_moment' => 'never', 'verify' => true]);
        return Cm::create(['mac' => '06:1B:3C:74:9F:2A', 'serial' => '00000000abcd0001', 'model' => 'Compute Module 4',
            'hostname' => 'probe-lab-07', 'project_id' => $project->id, 'phase' => 'done', 'memory_in_gb' => 4,
            'provisioning_started_at' => now()->subMinutes(5), 'diagnostics_token' => str_repeat('x', 40),
            'storage_diagnostics' => ['facts' => ['emmc' => 'detected', 'emmc_sectors' => 61071360]]]);
    }

    private function enable(string $output = 'pair'): void
    {
        $project = Project::sole();
        $previous = SensorLabelPrinter::rule($project, SensorLabelPrinter::settings());
        Livewire::test(SensorPrinter::class)->set('mode', 'usb')
            ->call('save')->assertHasNoErrors()->assertSee('Printer settings saved.')
            ->call('saveRule', $project->id, $output, $previous)->assertHasNoErrors();
    }

    public function test_panel_preview_is_single_use_and_tracks_only_its_manual_job(): void
    {
        Queue::fake();
        $cm = $this->module();
        $panel = new FpmsLabels;
        $request = ['operation' => 'label-preview', 'ref' => FpmsLabels::reference($cm), 'kind' => 'box'];
        $this->assertSame('rejected', $panel->handle($request)['state']);
        $this->enable('off');
        $this->mock(SensorLabelPrinter::class)->shouldReceive('panelPreview')->once()->andReturn('pixels');
        $preview = $panel->handle($request);
        $this->assertSame('pixels', $preview['raster']);
        $this->assertSame($cm->netBoxSerial(), $preview['mac']);
        $this->assertArrayNotHasKey('address', $preview);
        $this->assertStringNotContainsString($cm->diagnostics_token, json_encode($preview));
        Queue::assertNothingPushed();
        $submit = ['operation' => 'label-print', 'token' => $preview['token']];
        $status = ['operation' => 'label-status', 'token' => $preview['token']];
        $this->assertSame('unknown', $panel->handle($status)['state']);
        $this->assertSame('queued', $panel->handle($submit)['state']);
        $ticket = SensorPrint::sole();
        $this->assertNull($ticket->automatic);
        $this->assertSame('box', $ticket->kind);
        $this->assertSame($cm->id, $ticket->cm_id);
        $ticket->update(['state' => 'observed', 'note' => 'private']);
        $this->assertSame(['state' => 'observed'], $panel->handle($status));
        $this->assertSame('rejected', $panel->handle($submit)['state']);
        Queue::assertPushed(PrintSensorLabel::class, 1);
    }

    public function test_panel_rechecks_module_run_contents_printer_and_expiry(): void
    {
        Queue::fake();
        $cm = $this->module();
        $this->enable('off');
        $this->mock(SensorLabelPrinter::class)->shouldReceive('panelPreview')->andReturn('pixels');
        $panel = new FpmsLabels;
        $request = ['operation' => 'label-preview', 'ref' => FpmsLabels::reference($cm), 'kind' => 'case'];
        $submit = fn ($token) => $panel->handle(['operation' => 'label-print', 'token' => $token])['state'];
        $token = $panel->handle($request)['token'];
        $cm->update(['hostname' => 'another-sensor']);
        $this->assertSame('rejected', $submit($token));
        $token = $panel->handle($request)['token'];
        $this->travel(91)->seconds();
        $this->assertSame('rejected', $submit($token));
        $token = $panel->handle($request)['token'];
        Livewire::test(SensorPrinter::class)->set('mode', 'p700')->call('save')->assertHasNoErrors();
        $this->assertSame('rejected', $submit($token));
        $token = $panel->handle($request)['token'];
        $cm->update(['provisioning_started_at' => now()]);
        $this->assertSame('rejected', $submit($token));
        $this->assertSame('rejected', $panel->handle($request)['state']);
        $cm->update(['phase' => 'failed']);
        $request['ref'] = FpmsLabels::reference($cm);
        $this->assertSame('rejected', $panel->handle($request)['state']);
        $request['kind'] = 'fault';
        $this->assertSame('preview', $panel->handle($request)['state']);
        $cm->phase = 'writing';
        $this->assertNull(FpmsLabels::reference($cm));
        $cm->phase = 'done';
        $cm->usb_prep_at = now();
        $this->assertNull(FpmsLabels::reference($cm));
        Queue::assertNothingPushed();
    }

    public function test_layout_samples_are_read_only_and_faults_are_allowlisted(): void
    {
        Queue::fake();
        $printer = $this->mock(SensorLabelPrinter::class);
        $printer->shouldReceive('preview')->times(10)->withArgs(function ($data, $settings) {
            $this->assertSame(18, $settings['tape']);
            if ($data['kind'] === 'box') $this->assertContains('32 GB eMMC', $data['spec']);
            if ($data['kind'] === 'fault') $this->assertArrayHasKey($data['icon'], SensorLabelPrinter::FAULTS);
            return true;
        })->andReturn('data:image/png;base64,AAAA');
        $page = Livewire::test(SensorPrinter::class)->set('mode', 'p700')->set('tape', 18)
            ->call('preview')->assertSee('Case label preview')->set('kind', 'box')->assertSet('sample', null)
            ->call('preview')->assertSee('Box label preview')->set('kind', 'fault');
        foreach (array_keys(SensorLabelPrinter::FAULTS) as $icon)
            $page->set('fault', $icon)->call('preview')->assertHasNoErrors()->assertSee('Fault label preview');
        $page->set('fault', 'free text')->call('preview')->assertHasErrors('fault');
        $this->assertSame('off', SensorLabelPrinter::settings()['mode']);
        Queue::assertNothingPushed();
    }

    public function test_legacy_rule_is_preserved_until_explicitly_replaced_and_blocks_queued_auto_print(): void
    {
        Queue::fake();
        $cm = $this->module();
        $project = $cm->project;
        $label = \App\Models\Label::create(['name' => 'Lab template', 'printer_type' => 'command',
            'template' => '$serial', 'file_extension' => 'txt', 'print_command' => 'cat $file']);
        $this->enable('case');
        SensorLabelPrinter::automatic($cm);
        $project->update(['label_id' => $label->id, 'label_moment' => 'postinstall']);
        $printer = $this->mock(SensorLabelPrinter::class);
        $printer->shouldReceive('send')->never();
        Queue::pushed(PrintSensorLabel::class)->sole()->handle($printer);
        $this->assertSame('skipped', SensorPrint::sole()->state);
        $fresh = $cm->fresh();
        $fresh->update(['diagnostics_token' => str_repeat('r', 40)]);
        SensorLabelPrinter::automatic($fresh);
        Queue::assertPushed(PrintSensorLabel::class, 1);
        $page = Livewire::test(SensorPrinter::class)->assertSee('Existing command')
            ->set('mode', 'p700')->call('save')->assertHasNoErrors()
            ->call('saveRule', $project->id, 'pair', 'case')->assertHasErrors('rule');
        $this->assertSame($label->id, $project->fresh()->label_id);
        $page->call('saveRule', $project->id, 'pair', 'legacy-'.$label->id.'-postinstall')->assertHasNoErrors();
        $this->assertNull($project->fresh()->label_id);
        $this->assertTrue($label->fresh()->exists);
        SensorLabelPrinter::automatic($fresh);
        Queue::assertPushed(PrintSensorLabel::class, 2);
        $this->assertSame('pair', SensorPrint::latest('id')->first()->kind);
        $page->call('saveRule', $project->id, 'fault', 'pair')->assertHasErrors('rule');
    }

    public function test_switching_and_forgetting_connections_does_not_redirect_pending_jobs(): void
    {
        Queue::fake();
        $cm = $this->module();
        $this->enable();
        $stale = Livewire::test(SensorPrinter::class);
        SensorLabelPrinter::automatic($cm);
        $key = SensorLabelPrinter::profileId(SensorLabelPrinter::settings());
        $page = Livewire::test(SensorPrinter::class)->call('forgetPrinter', $key)
            ->set('mode', 'e550w-wifi')->set('address', '10.244.33.17')->set('tape', 18)->call('save')->assertHasNoErrors();
        $stale->set('mode', 'off')->call('save')->assertHasErrors('printer');
        $printer = $this->mock(SensorLabelPrinter::class);
        $printer->shouldReceive('send')->never();
        Queue::pushed(PrintSensorLabel::class)->sole()->handle($printer);
        $ticket = SensorPrint::sole();
        $this->assertSame('skipped', $ticket->state);
        $this->assertSame('NIIMBOT B21S · USB · 40 × 20 mm', $ticket->printer);
        $page->call('selectPrinter', $key)->assertSet('mode', 'usb')->call('cancel')->assertSet('mode', 'e550w-wifi')
            ->call('forgetPrinter', $key)->call('saveRule', $cm->project_id, 'off', 'pair');
        $settings = SensorLabelPrinter::settings();
        $this->assertCount(1, $settings['printers']);
        $this->assertSame('e550w-wifi', $settings['mode']);
        $this->assertSame([], $settings['projects']);
    }

    public function test_team_tag_is_optional_previewed_before_saving_and_shared_across_printers(): void
    {
        Queue::fake();
        $this->module();
        $this->enable();
        $this->mock(SensorLabelPrinter::class)->shouldReceive('preview')->once()
            ->withArgs(fn ($page, $settings) => $settings['team_tag'] === 'Lab-team_01.test' && !isset($page['qr']))
            ->andReturn('data:image/png;base64,AAAA');
        $original = SensorLabelPrinter::endpoint(SensorLabelPrinter::settings());
        $form = Livewire::test(SensorPrinter::class)->assertSet('teamTag', '')->assertSee('Team tag')
            ->set('teamTag', 'Lab-team_01.test')->call('preview')->assertHasNoErrors()->assertSee('Save layout');
        $this->assertSame('', SensorLabelPrinter::settings()['team_tag']);
        $form->call('test', 'test')->assertHasErrors('printer')
            ->call('saveLayout')->assertSee('Layout saved.')->set('mode', 'p700')->call('save')->assertHasNoErrors();
        $this->assertSame('Lab-team_01.test', SensorLabelPrinter::settings()['team_tag']);
        $form = Livewire::test(SensorPrinter::class)->assertSet('teamTag', 'Lab-team_01.test');
        $form->set('tape', 18)->set('teamTag', 'invalid tag')->call('preview')->assertHasErrors('teamTag')
            ->call('revertLayout')->assertSet('teamTag', 'Lab-team_01.test')->assertSet('tape', 18)->assertHasNoErrors();
        foreach (['<script>', 'too long', str_repeat('a', 17), '-team'] as $bad)
            $form->set('teamTag', $bad)->call('saveLayout')->assertHasErrors('teamTag');
        $this->assertSame('Lab-team_01.test', SensorLabelPrinter::settings()['team_tag']);
        $form->set('teamTag', '')->call('saveLayout')->assertHasNoErrors()
            ->set('mode', 'usb')->call('save')->assertHasNoErrors();
        $this->assertSame('', SensorLabelPrinter::settings()['team_tag']);
        $this->assertSame($original, SensorLabelPrinter::endpoint(SensorLabelPrinter::settings()));
        Queue::assertNothingPushed();
    }

    public function test_changing_team_invalidates_panel_and_queued_prints_without_changing_the_qr(): void
    {
        Queue::fake();
        $cm = $this->module();
        $this->enable();
        $printer = $this->mock(SensorLabelPrinter::class);
        $printer->shouldReceive('panelPreview')->once()->andReturn('pixels');
        $printer->shouldNotReceive('send');
        $panel = new FpmsLabels;
        $ticket = $panel->handle(['operation' => 'label-preview', 'ref' => FpmsLabels::reference($cm), 'kind' => 'case']);
        $settings = SensorLabelPrinter::settings();
        SensorLabelPrinter::automatic($cm);
        $stale = Livewire::test(SensorPrinter::class);
        Livewire::test(SensorPrinter::class)->set('teamTag', 'lab-sensors')->call('saveLayout')->assertHasNoErrors();
        $stale->set('teamTag', 'other')->call('saveLayout')->assertHasErrors();
        $this->assertSame($settings['netbox'], SensorLabelPrinter::settings()['netbox']);
        $this->assertSame('lab-sensors', SensorLabelPrinter::settings()['team_tag']);
        $this->assertSame('rejected', $panel->handle(['operation' => 'label-print', 'token' => $ticket['token']])['state']);
        Queue::pushed(PrintSensorLabel::class)->sole()->handle($printer);
        $this->assertSame('skipped', SensorPrint::sole()->state);
    }

    public function test_netbox_qr_uses_the_export_serial_and_survives_printer_changes(): void
    {
        Queue::fake();
        $cm = $this->module();
        $printer = $this->mock(SensorLabelPrinter::class);
        $printer->shouldReceive('preview')->times(3)->withArgs(fn ($data, $settings) =>
            $settings['netbox'] === 'netbox.example.org' && $data['id'] === $cm->netBoxSerial()
        )->andReturn('data:image/png;base64,AAAA');
        $url = 'https://netbox.example.org/dcim/devices/?serial=061b3c749f2a';
        $this->assertSame('061b3c749f2a', NetBoxLinks::qrContent($cm->netBoxSerial(), ''));
        Livewire::test(SensorPrinter::class)->assertSee('Set domain in Settings')
            ->set('netboxQr', true)->call('saveLayout')->assertHasErrors('netboxHost');
        Livewire::test(NetboxSettings::class)->set('domain', 'https://NETBOX.example.org/')->call('save')
            ->assertSet('domain', 'netbox.example.org')->assertHasNoErrors();
        $form = Livewire::test(SensorPrinter::class)->assertSet('netboxQr', false)
            ->set('netboxQr', true)
            ->call('preview')->assertSee($url)->assertHasNoErrors();
        $this->assertSame('', SensorLabelPrinter::settings()['netbox']);
        $form->call('saveLayout')->assertHasNoErrors()->assertSet('netboxHost', 'netbox.example.org')
            ->set('mode', 'e550w')->call('save')->set('mode', 'ble')->call('cancel')->assertHasNoErrors();
        Livewire::test(SensorPrinter::class)->assertSet('netboxQr', true)->assertSee($url);
        Livewire::test(Cms::class)->call('previewLabel', $cm->id, SensorLabel::run($cm))->assertSee($url);
        $form->set('netboxQr', false)->call('saveLayout')->assertHasNoErrors();
        $this->assertSame('', SensorLabelPrinter::settings()['netbox']);
        $this->assertSame('netbox.example.org', NetBoxLinks::domain());
        $this->assertStringNotContainsString('example.org', Setting::find(SensorLabelPrinter::SETTINGS)->value);
        $this->assertSame('e550w', SensorLabelPrinter::settings()['mode']);
        Queue::assertNothingPushed();
    }

    public function test_netbox_rejects_non_domains_and_does_not_change_existing_jobs(): void
    {
        Queue::fake();
        $settings = Livewire::test(NetboxSettings::class);
        foreach (['http://example.org', 'user:pass@example.org', 'demo', '127.0.0.1', 'a.example/path',
            'a.example:8080', 'a.example?x=y', 'a.example#fragment', str_repeat('n', 52).'.example.org'] as $bad) {
            $settings->set('domain', $bad)->call('save')->assertHasErrors('domain');
        }
        $settings->set('domain', 'netbox.example.org')->call('save')->assertHasNoErrors();
        $form = Livewire::test(SensorPrinter::class)->set('mode', 'e550w')->call('save');
        $old = Livewire::test(SensorPrinter::class);
        $form->set('netboxQr', true)->call('saveLayout')->call('test', 'test')->assertHasNoErrors();
        $this->assertSame('netbox.example.org', SensorLabelPrinter::settings()['netbox']);
        $settings->set('domain', 'other.example.org')->call('save')->assertHasNoErrors();
        $old->set('netboxQr', true)->call('saveLayout')->assertHasErrors('netboxHost');
        $this->assertSame('', SensorLabelPrinter::settings()['netbox']);
        $printer = $this->mock(SensorLabelPrinter::class);
        $printer->shouldNotReceive('send');
        Queue::pushed(PrintSensorLabel::class)->sole()->handle($printer);
        $this->assertSame('skipped', SensorPrint::sole()->state);
    }

    public function test_tape_detection_only_updates_the_wifi_draft_until_saved(): void
    {
        Queue::fake();
        $printer = $this->mock(SensorLabelPrinter::class);
        $printer->shouldReceive('detectTape')->once()->with('10.244.33.17')->andReturn(24);
        $form = Livewire::test(SensorPrinter::class)->set('mode', 'e550w')
            ->assertDontSee('Detect tape')->call('detectTape')
            ->set('mode', 'e550w-wifi')->assertSee('Detect tape')
            ->set('address', '127.0.0.1')->call('detectTape')->assertHasErrors('address')
            ->set('address', '10.244.33.17')->set('tape', 18)->call('save')->assertHasNoErrors();
        $form->call('detectTape')->assertHasNoErrors()->assertSet('tape', 24)->assertSee('24 mm tape detected');
        $this->assertSame(18, SensorLabelPrinter::settings()['tape']);
        $form->call('save')->assertHasNoErrors();
        $this->assertSame(24, SensorLabelPrinter::settings()['tape']);
        Queue::assertNothingPushed();
    }

    public function test_bluetooth_search_never_activates_or_prints(): void
    {
        Queue::fake();
        $printer = $this->mock(SensorLabelPrinter::class);
        $printer->shouldReceive('discover')->once()->andReturn([['model' => 'B21S', 'address' => '06:00:00:00:00:01']]);
        Livewire::test(SensorPrinter::class)->call('discover')->assertSet('nearby', [])
            ->set('mode', 'ble')->call('discover')->assertSee('06:00:00:00:00:01')
            ->set('mode', 'off')->assertSet('nearby', []);
        $this->assertSame('off', SensorLabelPrinter::settings()['mode']);
        Queue::assertNothingPushed();
    }

    public function test_b1_formats_and_safe_fallbacks(): void
    {
        $cm = $this->module();
        $this->assertSame(['kind' => 'case', 'id' => '061b3c749f2a', 'host' => 'probe-lab-07'], SensorLabel::data($cm, 'case'));
        $this->assertSame(['CM4', '4 GiB RAM', '32 GB eMMC'], SensorLabel::data($cm, 'box')['spec']);
        $cm->hostname = "invalid\ntext";
        $cm->storage_diagnostics = null;
        $this->assertSame('WLAN Pi', SensorLabel::data($cm, 'case')['host']);
        $this->assertSame(['CM4', '4 GiB RAM'], SensorLabel::data($cm, 'box')['spec']);
        $cm->mac = Cm::pseudoMac($cm->serial);
        $this->assertSame([], SensorLabel::kinds($cm));
    }

    public function test_skipped_usb_check_uses_the_wlan_pi_mac_suffix_only_on_the_labels(): void
    {
        Queue::fake();
        $cm = $this->module();
        $cm->update(['hostname' => null, 'os_check' => 'skipped', 'image_filename' => 'wlanpi-os-26.10-Example-full.img.gz']);
        $this->enable();
        CmProvisioningComplete::dispatch($cm);
        $printer = $this->mock(SensorLabelPrinter::class);
        $printer->shouldReceive('send')->once()->withArgs(fn ($pages) =>
            array_column($pages, 'kind') === ['case', 'box']
            && array_column($pages, 'host') === ['wlanpi-f2a', 'wlanpi-f2a']
            && array_column($pages, 'id') === ['061b3c749f2a', '061b3c749f2a']
        )->andReturn(['state' => 'sent', 'completed' => 2]);
        Queue::pushed(PrintSensorLabel::class)->sole()->handle($printer);

        $printer->shouldReceive('panelPreview')->once()->andReturn('pixels');
        $panel = (new FpmsLabels)->handle(['operation' => 'label-preview', 'ref' => FpmsLabels::reference($cm), 'kind' => 'box']);
        $this->assertSame('wlanpi-f2a', $panel['host']);
        $this->assertSame('wlanpi-f2a', SensorLabel::data($cm, 'case')['host']);
        $this->assertNull($cm->hostname);
        $this->assertNull($cm->fresh()->hostname);
        $this->assertSame('skipped', $cm->fresh()->os_check);
    }

    public function test_usb_label_name_respects_actual_names_and_other_images(): void
    {
        $cm = $this->module();
        $cm->os_check = 'skipped';
        $cm->image_filename = 'wlanpi-os.img.gz';
        $this->assertSame('probe-lab-07', SensorLabel::data($cm, 'case')['host']);
        $cm->hostname = null;
        $cm->mac = '06-1B-3C-74-A0-05';
        $this->assertSame('wlanpi-005', SensorLabel::data($cm, 'box')['host']);
        $cm->os_check = 'passed';
        $this->assertSame('WLAN Pi', SensorLabel::data($cm, 'case')['host']);
        $cm->os_check = 'skipped';
        foreach (['raspios.img.gz', 'other-wlanpi-os.img.gz', 'wlanpi-os.img.gz.bak', null] as $filename) {
            $cm->image_filename = $filename;
            $this->assertSame('WLAN Pi', SensorLabel::data($cm, 'case')['host']);
        }
    }

    public function test_no_print_for_disabled_project_or_unfinished_or_eeprom_only(): void
    {
        Queue::fake();
        $cm = $this->module();
        CmProvisioningComplete::dispatch($cm);
        $this->enable('off');
        CmProvisioningComplete::dispatch($cm);
        $this->enable();
        foreach (['write', 'verify', 'firstboot', 'failed', 'done'] as $phase) {
            $cm->phase = $phase;
            if ($phase === 'done') $cm->usb_prep_at = now();
            SensorLabelPrinter::automatic($cm);
        }
        Queue::assertNotPushed(PrintSensorLabel::class);
        $this->assertDatabaseCount('sensor_prints', 0);
    }

    public function test_done_deduplicates_by_run_and_sends_case_then_box_on_one_connection(): void
    {
        Queue::fake();
        $cm = $this->module();
        $this->enable();
        CmProvisioningComplete::dispatch($cm);
        CmProvisioningComplete::dispatch($cm->fresh());
        Queue::assertPushed(PrintSensorLabel::class, 1);
        $printer = $this->mock(SensorLabelPrinter::class);
        $printer->shouldReceive('send')->once()->withArgs(function ($pages, $settings) {
            return $settings['mode'] === 'usb' && array_column($pages, 'kind') === ['case', 'box']
                && array_column($pages, 'id') === ['061b3c749f2a', '061b3c749f2a'];
        })->andReturn(['state' => 'sent', 'completed' => 2]);
        $job = Queue::pushed(PrintSensorLabel::class)->sole();
        $job->handle($printer);
        $job->handle($printer);
        $this->assertSame('sent', SensorPrint::sole()->state);
        $cm->update(['diagnostics_token' => str_repeat('y', 40)]);
        CmProvisioningComplete::dispatch($cm);
        Queue::assertPushed(PrintSensorLabel::class, 2);
    }

    public function test_manual_preview_is_bound_to_attempt_result_and_exact_artwork(): void
    {
        Queue::fake();
        $cm = $this->module();
        $this->enable('off');
        $this->mock(SensorLabelPrinter::class)->shouldReceive('preview')->times(4)->andReturn('data:image/png;base64,AAAA');
        $page = Livewire::test(Cms::class)->assertSee('Print label for probe-lab-07')
            ->call('previewLabel', $cm->id, SensorLabel::run($cm))->assertSet('showLabels', true)->assertSee('Print case')
            ->set('labelKind', 'box')->assertSee('32 GB eMMC');
        $cm->update(['hostname' => 'probe-08']);
        $page->call('printLabel')->assertHasErrors('print');
        $page->call('previewLabel', $cm->id, SensorLabel::run($cm))->set('labelKind', 'fault')
            ->call('printLabel')->assertHasErrors('print');
        $cm->update(['diagnostics_token' => str_repeat('y', 40)]);
        $page->set('labelKind', 'case')->call('printLabel')->assertHasErrors('print');
        Queue::assertNothingPushed();
    }

    public function test_fault_label_is_manual_only_and_carries_curated_diagnosis(): void
    {
        Queue::fake();
        $cm = $this->module();
        $this->enable();
        $cm->update(['phase' => 'failed', 'phase_detail' => 'Error during preinstall. Return code 1.',
            'eeprom_result' => 'failed', 'pre_script_output' => "example sensitive text\nNo EEPROM/flash device found."]);
        SensorLabelPrinter::automatic($cm);
        Queue::assertNothingPushed();
        $printer = $this->mock(SensorLabelPrinter::class);
        $printer->shouldReceive('preview')->once()->withArgs(fn ($data) => $data['icon'] === 'chip'
            && $data['cause'] === 'SPI flash not detected' && $data['code'] === 'exit 1'
            && !str_contains(json_encode($data), 'sensitive'))->andReturn('data:image/png;base64,AAAA');
        Livewire::test(Cms::class)->assertSee('Print fault label for probe-lab-07')
            ->call('previewLabel', $cm->id, SensorLabel::run($cm))->assertSee('Print fault label')
            ->assertDontSee('Print case')->call('printLabel')->assertHasNoErrors()->assertSee('Fault label queued');
        $this->assertSame('fault', SensorPrint::sole()->kind);
        $printer->shouldReceive('send')->never();
        $cm->update(['phase' => 'done']);
        Queue::pushed(PrintSensorLabel::class)->sole()->handle($printer);
        $this->assertSame('skipped', SensorPrint::sole()->state);
    }

    public function test_icons_are_driven_by_module_diagnostics_and_unknown_text_is_private(): void
    {
        $cm = $this->module();
        $cm->phase = 'failed';
        foreach (['Missing eMMC/SD card.' => 'storage', 'Image does not fit in storage' => 'image',
            'OS check failed: package private-name: SHA256 mismatch' => 'verify',
            'The new system did not start' => 'system', 'The USB board stopped reporting' => 'usb',
            'Error during dd. Return code 1. Diagnosis: the module could not reach the server. Codes: curl 7.' => 'network',
            'private-name' => 'warning'] as $detail => $glyph) {
            $cm->phase_detail = $detail;
            $cm->timeline = [['phase' => 'private-name'], ['phase' => 'failed']];
            $data = SensorLabel::data($cm, 'fault');
            $this->assertSame($glyph, $data['icon'], $detail);
            $this->assertStringNotContainsString('private-name', json_encode($data));
        }
    }

    public function test_partial_delivery_not_replayed_box_can_be_printed_separately(): void
    {
        Queue::fake();
        $cm = $this->module();
        $this->enable();
        SensorLabelPrinter::automatic($cm);
        $printer = $this->mock(SensorLabelPrinter::class);
        $printer->shouldReceive('send')->once()->andReturn(['state' => 'unknown', 'completed' => 1]);
        $job = Queue::pushed(PrintSensorLabel::class)->sole();
        $job->handle($printer);
        $job->handle($printer);
        SensorLabelPrinter::automatic($cm);
        $this->assertStringContainsString('Case acknowledged', SensorPrint::sole()->summary());
        $printer->shouldReceive('preview')->twice()->andReturn('data:image/png;base64,AAAA');
        Livewire::test(Cms::class)->call('previewLabel', $cm->id, SensorLabel::run($cm))
            ->set('labelKind', 'box')->call('printLabel')->assertHasNoErrors()->assertSee('Box label queued');
        Queue::assertPushed(PrintSensorLabel::class, 2);
        $this->assertSame('box', SensorPrint::latest('id')->first()->kind);
    }

    public function test_probe_and_test_are_queued_with_validated_endpoint_and_never_redirected(): void
    {
        Queue::fake();
        $page = Livewire::test(SensorPrinter::class)->set('mode', 'ble')->set('address', 'unexpected')
            ->call('save')->assertHasErrors('address')->set('address', '06:00:00:00:00:aa')->call('save')
            ->assertHasNoErrors()->call('test', 'probe')->assertSee('Connection check')->assertSee('Queued');
        $page->call('test', 'test')->assertHasErrors('printer');
        $page->set('mode', 'usb')->call('save');
        $printer = $this->mock(SensorLabelPrinter::class);
        $printer->shouldReceive('send')->never();
        Queue::pushed(PrintSensorLabel::class)->sole()->handle($printer);
        $this->assertSame('skipped', SensorPrint::sole()->state);
        $page->call('test', 'test')->assertHasNoErrors();
        Queue::assertPushed(PrintSensorLabel::class, 2);
    }

    public function test_real_queue_is_transactional_and_expired_job_is_skipped(): void
    {
        $cm = $this->module();
        $this->enable('case');
        DB::beginTransaction();
        SensorLabelPrinter::automatic($cm);
        $this->assertDatabaseCount('jobs', 1);
        DB::rollBack();
        $this->assertDatabaseCount('sensor_prints', 0);
        $this->assertDatabaseCount('jobs', 0);
        SensorLabelPrinter::automatic($cm);
        $this->travel(16)->minutes();
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--queue' => 'default'])->assertSuccessful();
        $this->assertSame('skipped', SensorPrint::sole()->state);
    }

    public function test_legacy_b21s_connection_and_projects_survive_upgrades(): void
    {
        $cm = $this->module();
        Setting::updateOrCreate(['key' => 'sensor_printer_b21s'], ['value' => json_encode([
            'mode' => 'usb', 'address' => '', 'projects' => [$cm->project_id => 'pair'],
        ])]);
        Livewire::test(SensorPrinter::class)->assertSeeHtml('value="pair" selected')->assertSee('NIIMBOT B21S · USB · 40 × 20 mm')
            ->assertDontSee('Laminated TZe tape')->set('mode', 'p700')->assertSee('Editor Lite')
            ->set('tape', 18)->call('save')->assertHasNoErrors();
        Livewire::test(SensorPrinter::class)->assertSet('mode', 'p700')->assertSet('tape', 18)
            ->assertSeeHtml('value="pair" selected')->assertSee('Brother PT-P700 · USB · 40 × 18 mm');
    }

    public function test_wifi_is_e550w_only_with_a_private_ipv4_and_supported_stock(): void
    {
        Queue::fake();
        $page = Livewire::test(SensorPrinter::class)->set('mode', 'p700-wifi')->call('save')->assertHasErrors('mode')
            ->set('mode', 'e550w-wifi')->assertSee('Printer IPv4 address')->assertSee('TCP 9100');
        foreach (['', 'printer.local', 'localhost', '127.0.0.1', '192.0.2.1', '172.32.0.1', '10.244.33.17:80'] as $address)
            $page->set('address', $address)->call('save')->assertHasErrors('address');
        $page->set('address', '10.244.33.17')->set('tape', 20)->call('save')->assertHasErrors('tape')
            ->set('tape', 18)->call('save')->assertHasNoErrors()->call('test', 'probe')->assertHasNoErrors()
            ->set('mode', 'e550w')->assertSet('address', '')->assertDontSee('Printer IPv4 address');
        $printer = $this->mock(SensorLabelPrinter::class);
        $printer->shouldReceive('send')->once()->withArgs(fn ($pages, $s) => !$pages && $s['mode'] === 'e550w-wifi'
            && $s['address'] === '10.244.33.17' && $s['tape'] === 18)
            ->andReturn(['state' => 'sent', 'completed' => 0, 'note' => 'Reachable']);
        Queue::pushed(PrintSensorLabel::class)->sole()->handle($printer);
        $this->assertSame('Reachable', SensorPrint::sole()->summary());
    }

    public function test_changing_stock_invalidates_a_preview_queued_job_and_unsaved_test(): void
    {
        Queue::fake();
        $cm = $this->module();
        $printer = $this->mock(SensorLabelPrinter::class);
        $printer->shouldReceive('preview')->times(3)->withArgs(fn ($data, $s) => $s['mode'] === 'p700' && $s['tape'] === 18)
            ->andReturn('data:image/png;base64,AAAA');
        $printer->shouldReceive('send')->never();
        $settings = Livewire::test(SensorPrinter::class)->set('mode', 'p700')->set('tape', 18)
            ->call('preview')->assertSee('40 × 18 mm')->assertSee('Case label preview')->call('save')->assertHasNoErrors();
        $dialog = Livewire::test(Cms::class)->call('previewLabel', $cm->id, SensorLabel::run($cm))
            ->assertSee('Brother PT-P700 · USB · 40 × 18 mm');
        $settings->call('test', 'test')->assertHasNoErrors()->set('tape', 24)->assertSet('sample', null)
            ->call('test', 'probe')->assertHasErrors('printer')->call('save')->assertHasNoErrors();
        $dialog->call('printLabel')->assertHasErrors('print')->assertSee('Printer, tape or label layout changed');
        Queue::pushed(PrintSensorLabel::class)->sole()->handle($printer);
        $this->assertSame('skipped', SensorPrint::sole()->state);
    }

    public function test_wifi_counter_evidence_is_visible_without_claiming_an_acknowledgement(): void
    {
        Queue::fake();
        $cm = $this->module();
        Livewire::test(SensorPrinter::class)->set('mode', 'e550w-wifi')->set('address', '172.27.49.18')
            ->call('save')->assertHasNoErrors()->call('saveRule', $cm->project_id, 'pair', 'off')->assertHasNoErrors();
        $printer = $this->mock(SensorLabelPrinter::class);
        $printer->shouldReceive('send')->once()->andReturn(['state' => 'observed', 'completed' => 0, 'note' => '+10 cm']);
        CmProvisioningComplete::dispatch($cm);
        Queue::pushed(PrintSensorLabel::class)->sole()->handle($printer);
        CmProvisioningComplete::dispatch($cm);
        Queue::assertPushed(PrintSensorLabel::class, 1);
        foreach ([Cms::class, SensorPrinter::class] as $component) {
            Livewire::test($component)->assertSee('Print cycle observed (+10 cm). Check both labels.')
                ->assertDontSee('Printer acknowledged');
        }
        $this->assertSame(0, SensorPrint::sole()->completed);
    }

    private function batchModules(int $count = 3): array
    {
        $this->actingAs(User::factory()->create());
        $first = $this->module();
        $first->update(['phase_started_at' => now(), 'provisioning_complete_at' => now()]);
        $modules = [$first];
        for ($i = 2; $i <= $count; $i++) {
            $cm = $first->replicate();
            $cm->forceFill(['serial' => sprintf('%016x', $i), 'mac' => sprintf('06:1b:3c:74:9f:%02x', $i),
                'hostname' => 'lab-sensor-'.$i, 'diagnostics_token' => sprintf('%040x', $i)])->save();
            $modules[] = $cm;
        }
        Livewire::test(SensorPrinter::class)->set('mode', 'e550w-wifi')->set('address', '10.244.33.17')->call('save')->assertHasNoErrors();
        return $modules;
    }

    public function test_manual_batch_spans_views_and_uses_one_job_in_selection_order(): void
    {
        Queue::fake();
        [$a, $b, $c] = $this->batchModules();
        $c->update(['phase' => 'failed']);
        $endpoint = SensorLabelPrinter::endpoint(SensorLabelPrinter::settings());
        $printer = $this->mock(SensorLabelPrinter::class);
        $printer->shouldReceive('preview')->twice()->andReturn('preview');
        Livewire::test(SensorPrinter::class)->assertSee('Economy mode')->call('selectLabel', $endpoint)->assertSee('0 / 6');
        Livewire::test(Cms::class)->call('selectLabel', $endpoint, $b->id, SensorLabel::run($b))
            ->call('selectLabel', $endpoint, $b->id, SensorLabel::run($b))->assertSee('1 / 6 selected');
        $old = SensorLabelBatch::current()->revision;
        Livewire::test(ProvisioningStatus::class)->assertSee('Print label for '.$a->displayName())
            ->call('previewLabel', $a->id, SensorLabel::run($a))->set('labelKind', 'box')
            ->call('printLabel', true)->assertSee('2 / 6 selected');
        $page = Livewire::test(Cms::class)->call('selectLabel', $endpoint, $c->id, SensorLabel::run($c))
            ->set('search', 'none')->assertSee('3 / 6 selected')->assertSee('Fault')
            ->call('finishLabelBatch', $old)->assertHasErrors('labelBatch');
        $this->assertDatabaseCount('sensor_prints', 0);
        Queue::assertNothingPushed();
        $revision = SensorLabelBatch::current()->revision;
        $page->call('finishLabelBatch', $revision)->assertHasNoErrors()->assertSee('3 labels queued')
            ->call('finishLabelBatch', $revision)->assertHasErrors('labelBatch');
        $this->assertNull(SensorLabelBatch::current());
        $this->assertDatabaseCount('sensor_prints', 3);
        $printer->shouldReceive('send')->once()->withArgs(fn ($pages, $s) => $s['mode'] === 'e550w-wifi'
            && array_column($pages, 'kind') === ['case', 'box', 'fault']
            && array_column($pages, 'id') === [$b->netBoxSerial(), $a->netBoxSerial(), $c->netBoxSerial()])
            ->andReturn(['state' => 'observed', 'completed' => 0, 'note' => '+14 cm']);
        $job = Queue::pushed(PrintSensorLabel::class)->sole();
        $job->handle($printer);
        $job->handle($printer);
        $this->assertSame(3, SensorPrint::where('state', 'observed')->where('completed', 0)
            ->where('note', '+14 cm total for 3 labels')->count());
    }

    public function test_batch_rejects_stale_modules_settings_and_other_operators_without_partial_queueing(): void
    {
        [$a, $b] = $this->batchModules(2);
        $operator = auth()->user();
        $endpoint = SensorLabelPrinter::endpoint(SensorLabelPrinter::settings());
        SensorLabelBatch::selectLabel($endpoint, $a->id, SensorLabel::run($a));
        SensorLabelBatch::selectLabel($endpoint, $b->id, SensorLabel::run($b));
        $revision = SensorLabelBatch::current()->revision;
        $this->actingAs(User::factory()->create());
        Livewire::test(Cms::class)->assertDontSee('Finish batch')->call('finishLabelBatch', $revision)->assertHasErrors('labelBatch');
        $this->actingAs($operator);
        Livewire::test(SensorPrinter::class)->set('tape', 18)->call('save')->assertHasNoErrors()
            ->call('finishLabelBatch', $revision)->assertHasErrors('labelBatch');
        Livewire::test(SensorPrinter::class)->set('tape', 24)->call('save')->assertHasNoErrors();
        $b->update(['hostname' => 'changed']);
        $page = Livewire::test(Cms::class)->call('finishLabelBatch', $revision)->assertHasErrors('labelBatch');
        $this->assertDatabaseCount('sensor_prints', 0);
        $this->assertDatabaseCount('jobs', 0);
        $page->call('removeLabel', $revision, $b->id)->assertSee('1 / 6 selected')
            ->call('removeLabel', SensorLabelBatch::current()->revision)->assertDontSee('Finish batch');
        $this->assertNull(SensorLabelBatch::current());
    }

    public function test_six_label_limit_and_no_partial_batch_if_a_module_disappears_after_finish(): void
    {
        Queue::fake();
        $modules = $this->batchModules(7);
        $endpoint = SensorLabelPrinter::endpoint(SensorLabelPrinter::settings());
        $page = Livewire::test(Cms::class);
        foreach ($modules as $cm) $page->call('selectLabel', $endpoint, $cm->id, SensorLabel::run($cm));
        $page->assertHasErrors('labelBatch')->assertSee('6 / 6 selected')
            ->call('finishLabelBatch', SensorLabelBatch::current()->revision)->assertHasNoErrors();
        $modules[3]->delete();
        $printer = $this->mock(SensorLabelPrinter::class);
        $printer->shouldNotReceive('send');
        Queue::pushed(PrintSensorLabel::class)->sole()->handle($printer);
        $this->assertSame(5, SensorPrint::where('state', 'skipped')->count());
    }

    public function test_interrupted_batch_only_credits_acknowledged_pages_and_never_replays(): void
    {
        Queue::fake();
        $modules = $this->batchModules();
        $endpoint = SensorLabelPrinter::endpoint(SensorLabelPrinter::settings());
        foreach ($modules as $cm) SensorLabelBatch::selectLabel($endpoint, $cm->id, SensorLabel::run($cm));
        SensorLabelBatch::finish(SensorLabelBatch::current()->revision);
        $printer = $this->mock(SensorLabelPrinter::class);
        $printer->shouldReceive('send')->once()->andReturn(['state' => 'unknown', 'completed' => 1, 'note' => 'Cable disconnected.']);
        $job = Queue::pushed(PrintSensorLabel::class)->sole();
        $job->handle($printer);
        $job->handle($printer);
        $this->assertSame(['sent', 'unknown', 'unknown'], SensorPrint::orderBy('id')->pluck('state')->all());
        $this->assertSame([1, 0, 0], SensorPrint::orderBy('id')->pluck('completed')->all());
    }

    public function test_auto_pair_uses_wifi_once_without_claiming_physical_acknowledgement(): void
    {
        Queue::fake();
        $cm = $this->module();
        Livewire::test(SensorPrinter::class)->set('mode', 'e550w-wifi')->set('address', '172.27.49.18')
            ->call('save')->assertHasNoErrors()->call('saveRule', $cm->project_id, 'pair', 'off')->assertHasNoErrors();
        $printer = $this->mock(SensorLabelPrinter::class);
        $printer->shouldReceive('send')->once()->withArgs(fn ($pages, $s) => $s['mode'] === 'e550w-wifi'
            && $s['tape'] === 24 && array_column($pages, 'kind') === ['case', 'box'])
            ->andReturn(['state' => 'submitted', 'completed' => 0]);
        CmProvisioningComplete::dispatch($cm);
        Queue::pushed(PrintSensorLabel::class)->sole()->handle($printer);
        CmProvisioningComplete::dispatch($cm);
        Queue::assertPushed(PrintSensorLabel::class, 1);
        $this->assertSame('Sent over Wi-Fi. Check the printout.', SensorPrint::sole()->summary());
    }
}
