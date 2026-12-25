<?php

namespace Tests\Feature;

use App\Events\CmProvisioningComplete;
use App\Jobs\SyncNetBoxDevice;
use App\Http\Livewire\NetboxSettings;
use App\Models\Cm;
use App\Models\Cmlog;
use App\Models\Project;
use App\Models\Setting;
use App\Models\User;
use App\Services\NetBoxDevices;
use App\Services\NetBoxExport;
use App\Support\NetBoxLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class NetBoxSyncTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://inventory.example.org/api/dcim/devices/';
    private const TOKEN = 'nbt_example.test-only';
    private const SERIAL = '06aabbccddff';
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        config(['services.netbox' => ['mode' => 'write', 'host' => 'inventory.example.org', 'token' => self::TOKEN]]);
        Setting::create(['key' => NetBoxLinks::DOMAIN, 'value' => 'inventory.example.org']);
        NetBoxExport::save(['site' => 'Lab', 'role' => 'Probe', 'manufacturer' => 'Example', 'device_type' => 'Board', 'status' => 'active']);
        $this->project = Project::create(['name' => 'Lab project', 'device' => 'cm4', 'storage' => '/dev/mmcblk0',
            'label_moment' => 'never', 'verify' => true]);
        Setting::create(['key' => NetBoxDevices::RULES, 'value' => json_encode([$this->project->id => 'planned'])]);
    }

    private function module(array $other = []): Cm
    {
        return Cm::create($other + [
            'serial' => '0000000000000001', 'mac' => '06-AA-BB-CC-DD-FF', 'model' => 'CM4',
            'hostname' => 'probe-123', 'os_check' => 'passed', 'phase' => 'done', 'project_id' => $this->project->id,
            'provisioning_started_at' => now()->subMinutes(6), 'provisioning_complete_at' => now(),
        ]);
    }

    private function completed(Cm $cm): SyncNetBoxDevice
    {
        CmProvisioningComplete::dispatch($cm);
        Queue::assertPushed(SyncNetBoxDevice::class, 1);
        $job = Queue::pushed(SyncNetBoxDevice::class)->first();
        $this->assertStringNotContainsString(self::TOKEN, serialize($job));
        $this->assertTrue($job->afterCommit);
        Http::assertNothingSent();
        return $job;
    }

    private function found(array $rows): array
    {
        return ['count' => count($rows), 'next' => null, 'results' => $rows];
    }

    public function test_a_repeated_first_boot_report_enqueues_once_and_uses_the_fresh_name(): void
    {
        $cm = $this->module(['phase' => 'firstboot', 'os_check' => 'waiting', 'hostname' => 'previous',
            'provisioning_complete_at' => null, 'report_token' => str_repeat('r', 40)]);
        $url = '/scriptexecute?serial='.$cm->serial.'&firstboot=1&retcode=0';
        foreach (['new-probe', 'late-report'] as $name)
            $this->post($url, ['hostname' => $name, 'state' => 'running'], ['X-Cmprovision-Run' => $cm->report_token])->assertOk();
        $this->assertSame('done', $cm->refresh()->phase);
        $this->assertSame('new-probe', $cm->hostname);
        Queue::assertPushed(SyncNetBoxDevice::class, 1);
        Http::assertNothingSent();
        $device = ['id' => 17, 'serial' => self::SERIAL, 'status' => ['value' => 'planned']];
        Http::fakeSequence()->push($this->found([$device + ['name' => 'previous']]))->push($device + ['name' => 'new-probe']);
        Queue::pushed(SyncNetBoxDevice::class)->sole()->handle();
        Http::assertSentCount(2);
        $this->assertSame(['name' => 'new-probe'], Http::recorded()[1][0]->data());
    }

    public function test_duplicate_hostname_does_not_override_an_inventory_name(): void
    {
        $cm = $this->module();
        $job = $this->completed($cm);
        $this->module(['serial' => '0000000000000002', 'mac' => '06:00:00:00:00:02', 'hostname' => 'PROBE-123']);
        $row = ['id' => 17, 'serial' => self::SERIAL, 'name' => 'existing', 'status' => 'active'];
        Http::fakeSequence()->push($this->found([$row]))->push(array_merge($row, ['status' => 'planned']));
        $job->handle();
        Http::assertSentCount(2);
        $this->assertSame(['status' => 'planned'], Http::recorded()[1][0]->data());
        $cm->mac_unreported = true;
        $this->assertNull(NetBoxDevices::plan($cm));
    }

    public function test_create_after_done_uses_the_compact_ethernet_mac_and_saved_csv_defaults(): void
    {
        Http::fakeSequence()->push($this->found([]))->push(['id' => 17, 'serial' => self::SERIAL,
            'name' => 'probe-123', 'status' => ['value' => 'planned']], 201);
        $this->completed($this->module())->handle();
        Http::assertSentCount(2);
        [$lookup, $create] = Http::recorded()->pluck(0);
        $this->assertSame('GET', $lookup->method());
        $this->assertSame(self::URL.'?serial='.self::SERIAL.'&limit=2', $lookup->url());
        $this->assertTrue($lookup->hasHeader('Authorization', 'Bearer '.self::TOKEN));
        $this->assertSame('POST', $create->method());
        $this->assertSame(self::URL, $create->url());
        $this->assertStringContainsString('created device', Cmlog::pluck('msg')->implode(' '));
        $this->assertEquals([
            'serial' => self::SERIAL, 'name' => 'probe-123', 'status' => 'planned',
            'site' => ['name' => 'Lab'], 'role' => ['name' => 'Probe'],
            'device_type' => ['model' => 'Board', 'manufacturer' => ['name' => 'Example']],
        ], $create->data());
    }

    public function test_manual_preview_uses_an_existing_done_module_even_in_write_mode_without_writing(): void
    {
        $this->module();
        Http::fakeSequence()->push($this->found([]))->push($this->found([[
            'id' => 17, 'serial' => self::SERIAL, 'status' => 'active', 'name' => 'old',
        ]]))->pushStatus(403);
        $this->artisan('netbox:preview', ['mac' => self::SERIAL])->expectsOutputToContain('would create device')->assertSuccessful();
        $this->artisan('netbox:preview', ['mac' => '06-AA-BB-CC-DD-FF'])->expectsOutputToContain('would update name, status')->assertSuccessful();
        $this->artisan('netbox:preview', ['mac' => self::SERIAL])->expectsOutputToContain('HTTP 403')->assertFailed();
        $this->artisan('netbox:preview', ['mac' => 'not-a-mac'])->assertFailed();
        Http::assertSentCount(3);
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
        Queue::assertNotPushed(SyncNetBoxDevice::class);
        $this->assertSame(0, Cmlog::count());
    }

    public function test_new_run_while_lookup_is_in_flight_cancels_the_write(): void
    {
        $cm = $this->module();
        Http::fake(function () use ($cm) {
            $cm->update(['phase' => 'write', 'provisioning_complete_at' => null]);
            return Http::response($this->found([]));
        });
        $this->completed($cm)->handle();
        Http::assertSentCount(1);
        $this->assertStringContainsString('No changes made', Cmlog::pluck('msg')->implode(' '));
    }

    public function test_patch_only_the_reported_name_and_project_status(): void
    {
        config(['services.netbox.token' => 'legacy-example']);
        $current = ['id' => 17, 'serial' => self::SERIAL, 'name' => 'old', 'status' => 'active', 'tags' => ['kept']];
        Http::fakeSequence()->push($this->found([$current]))->push(array_merge($current, ['name' => 'probe-123', 'status' => 'planned']));
        $this->completed($this->module())->handle();
        Http::assertSentCount(2);
        $update = Http::recorded()->last()[0];
        $this->assertSame('PATCH', $update->method());
        $this->assertSame(self::URL.'17/', $update->url());
        $this->assertTrue($update->hasHeader('Authorization', 'Token legacy-example'));
        $this->assertEquals(['name' => 'probe-123', 'status' => 'planned'], $update->data());
        $this->assertStringContainsString('updated name, status', Cmlog::pluck('msg')->implode(' '));
    }

    public function test_preview_does_not_write_and_repeating_a_finished_sync_makes_no_change(): void
    {
        config(['services.netbox.mode' => 'preview']);
        Http::fakeSequence()->push($this->found([]))
            ->push($this->found([['id' => 12, 'serial' => self::SERIAL, 'name' => 'old', 'status' => ['value' => 'planned']]]))
            ->push($this->found([['id' => 12, 'serial' => self::SERIAL, 'name' => 'probe-123', 'status' => ['value' => 'planned']]]));
        $cm = $this->module();
        $job = $this->completed($cm);
        $job->handle();
        $job->handle();
        config(['services.netbox.mode' => 'write']);
        $job->handle(); // preview jobs cannot turn into writes
        Queue::fake();
        CmProvisioningComplete::dispatch($cm);
        Queue::pushed(SyncNetBoxDevice::class)->sole()->handle();
        Http::assertSentCount(3);
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
        $this->assertStringContainsString('would create', Cmlog::pluck('msg')->implode(' '));
        $this->assertStringContainsString('would update', Cmlog::pluck('msg')->implode(' '));
    }

    public function test_usb_flash_without_os_report_can_create_but_never_rename(): void
    {
        Http::fakeSequence()->push($this->found([]))->push(['id' => 15, 'serial' => self::SERIAL,
                'name' => 'cm-'.self::SERIAL, 'status' => 'planned'], 201)
            ->push($this->found([['id' => 15, 'serial' => self::SERIAL, 'name' => 'custom', 'status' => ['value' => 'active']]]))
            ->push(['id' => 15, 'serial' => self::SERIAL, 'status' => ['value' => 'planned']]);
        $job = $this->completed($this->module(['os_check' => 'skipped', 'hostname' => null, 'usb_fallback' => true]));
        $job->handle();
        $job->handle();
        Http::assertSentCount(4);
        $this->assertSame('cm-'.self::SERIAL, Http::recorded()[1][0]['name']);
        $this->assertSame(['status' => 'planned'], Http::recorded()[3][0]->data());
    }

    public function test_off_bootloader_only_failed_and_synthetic_addresses_are_not_queued(): void
    {
        $cm = $this->module();
        config(['services.netbox.mode' => 'off']);
        CmProvisioningComplete::dispatch($cm);
        config(['services.netbox.mode' => 'write']);
        foreach ([['project_id' => null], ['phase' => 'failed'], ['phase' => 'firstboot'], ['usb_prep_at' => now()], ['mac' => null],
            ['mac' => Cm::pseudoMac($cm->serial)], ['mac' => '00:00:00:00:00:00'], ['mac' => 'ff:ff:ff:ff:ff:ff']] as $fields) {
            CmProvisioningComplete::dispatch((clone $cm)->fill($fields));
        }
        Queue::assertNotPushed(SyncNetBoxDevice::class);
        Http::assertNothingSent();
    }

    public function test_unavailable_vpn_releases_a_lookup_but_a_write_timeout_is_not_replayed(): void
    {
        Http::fakeSequence()->pushFailedConnection()->pushStatus(503)->pushStatus(429)
            ->push($this->found([]))->pushFailedConnection();
        $job = $this->completed($this->module());
        foreach ([60, 300, 1800] as $i => $seconds) {
            $job->withFakeQueueInteractions();
            $job->job->attempts = $i + 1;
            $job->handle();
            $job->assertReleased($seconds);
        }
        $job->withFakeQueueInteractions();
        $job->handle();
        $job->assertNotReleased();
        $this->assertStringContainsString('write outcome unknown', Cmlog::pluck('msg')->implode(' '));
    }

    public function test_incomplete_lookups_and_unconfirmed_writes_do_not_report_success(): void
    {
        $row = ['id' => 33, 'serial' => self::SERIAL];
        Http::fakeSequence()
            ->push($this->found([$row]))
            ->push($this->found([$row + ['name' => 'old', 'status' => ['value' => 'active']]]))
            ->push($row + ['name' => 'old', 'status' => ['value' => 'active']])
            ->push($this->found([]))->push($row + ['name' => 'probe-123', 'status' => 'active'], 201);
        $job = $this->completed($this->module());
        $job->handle();
        Http::assertSentCount(1);
        $job->handle();
        $job->handle();
        Http::assertSentCount(5);
        $this->assertSame(2, Cmlog::where('msg', 'like', '%unexpected write response%')->count());
    }

    public function test_settings_reject_stale_rules_and_unknown_projects(): void
    {
        $this->actingAs(User::factory()->create());
        $id = $this->project->id;
        $form = Livewire::test(NetboxSettings::class);
        Setting::whereKey(NetBoxDevices::RULES)->update(['value' => json_encode([$id => 'staged'])]);
        $form->set("projectStatus.$id", 'active')->call('save')->assertHasErrors('projectStatus');
        Livewire::test(NetboxSettings::class)->set('projectStatus.99999', 'active')->call('save')->assertHasErrors('projectStatus');
        $this->assertSame([$id => 'staged'], NetBoxDevices::rules());
    }

    public function test_settings_bind_status_to_one_project_without_exposing_credentials(): void
    {
        $this->actingAs(User::factory()->create());
        $id = $this->project->id;
        Livewire::test(NetboxSettings::class)
            ->assertSet("projectStatus.$id", 'planned')
            ->assertSee('Lab project')->assertDontSee(self::TOKEN)
            ->set("projectStatus.$id", 'staged')->call('save')->assertHasNoErrors();
        $this->assertSame([$id => 'staged'], NetBoxDevices::rules());
        Livewire::test(NetboxSettings::class)
            ->set("projectStatus.$id", 'bogus')->call('save')->assertHasErrors("projectStatus.$id");
        Livewire::test(NetboxSettings::class)
            ->set("projectStatus.$id", 'off')->call('save')->assertHasNoErrors();
        CmProvisioningComplete::dispatch($this->module());
        Queue::assertNotPushed(SyncNetBoxDevice::class);
        Http::assertNothingSent();
    }

    public function test_moved_target_missing_credentials_and_new_attempt_cannot_use_an_old_job(): void
    {
        $cm = $this->module();
        $job = $this->completed($cm);
        Setting::whereKey(NetBoxLinks::DOMAIN)->update(['value' => 'other.example.org']);
        $job->handle();
        Setting::whereKey(NetBoxLinks::DOMAIN)->update(['value' => 'inventory.example.org']);
        config(['services.netbox.token' => '']);
        $job->handle();
        config(['services.netbox.token' => self::TOKEN]);
        $cm->update(['provisioning_started_at' => now()]);
        $job->handle();
        Http::assertNothingSent();
    }

    public function test_ambiguous_mismatched_redirected_or_failed_lookups_never_create_a_device(): void
    {
        $result = ['id' => 33, 'serial' => self::SERIAL, 'name' => 'old'];
        Http::fakeSequence()
            ->push($this->found([$result, $result]))
            ->push($this->found([['id' => 55, 'serial' => '06aabbccddee', 'name' => 'other']]))
            ->push(['count' => 2, 'next' => 'https://other.example.org/', 'results' => [$result]])
            ->push(['count' => 0])->push('{"count":0,"next":null,"results":{}}')->push('<html>login required</html>')
            ->push('', 302, ['Location' => 'https://other.example.org/'])
            ->push(['detail' => 'PRIVATE RESPONSE'], 403);
        $cm = $this->module();
        $job = $this->completed($cm);
        for ($i = 0; $i < 8; $i++) $job->handle();
        Http::assertSentCount(8);
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET' || !str_starts_with($r->url(), self::URL));
        $log = Cmlog::pluck('msg')->implode(' ');
        $this->assertStringContainsString('NetBox', $log);
        $this->assertStringNotContainsString('PRIVATE RESPONSE', $log);
        $this->assertStringNotContainsString(self::TOKEN, $log);
        $this->assertSame('done', $cm->refresh()->phase);
    }
}
