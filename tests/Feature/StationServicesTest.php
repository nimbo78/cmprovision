<?php

namespace Tests\Feature;

use App\Http\Livewire\Settings;
use App\Models\{Cm, Setting, UsbPrepBoard, User};
use App\Services\{NetworkChangeGate, NetworkStatus, ServiceState, StationPowerControl, StationUpdatesControl};
use App\Services\Sensor\ReprovisionStation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Process};
use Livewire\Livewire;
use Tests\Support\{FakeServiceState, FakeStationPowerControl, UtilityOsTree};
use Tests\TestCase;

class StationServicesTest extends TestCase
{
    use RefreshDatabase, UtilityOsTree;

    private FakeServiceState $state;
    private FakeStationPowerControl $power;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
        session(['auth.password_confirmed_at' => time()]);
        $this->app->instance(ServiceState::class, $this->state = new FakeServiceState(['cmprovision-queue-images']));
        $this->app->instance(StationPowerControl::class, $this->power = new FakeStationPowerControl);
        $this->app->instance(NetworkChangeGate::class, new NetworkChangeGate(false));
        Process::fake();
    }

    public function test_sudo_rules_grant_exactly_the_runtime_commands_shown_by_the_page(): void
    {
        $allowed = [];
        foreach (Settings::SERVICES as [, $unit]) {
            if (!$unit) continue;
            $target = str_ends_with($unit, '.timer') ? $unit : $unit.'.service';
            foreach (['start', 'stop'] as $action)
                $allowed[] = "/bin/systemctl $action $target";
        }
        $actual = [];
        foreach (['025_cmprovision-usb-prep', '027_cmprovision-services'] as $file) {
            foreach (file(base_path('debian/'.$file), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $rule) {
                if (str_starts_with($rule, '#')) continue;
                $prefix = 'www-data ALL=(root) NOPASSWD: ';
                $this->assertStringStartsWith($prefix, $rule);
                array_push($actual, ...explode(', ', substr($rule, strlen($prefix))));
            }
        }
        $this->assertEqualsCanonicalizing($allowed, $actual);
    }

    public function test_starts_and_stops_the_selected_unit_only_and_refreshes_its_state(): void
    {
        $state = $this->state;
        Process::fake(function ($process) use ($state) {
            $state->active = $process->command[3] === 'start' ? ['cmprovision-queue-images'] : [];
            return Process::result();
        });
        Livewire::test(Settings::class)
            ->assertSee('Stop')->assertSee('View log')
            ->call('changeService', 'queue-images', 'stop')->assertSee('Service stopped.')
            ->call('changeService', 'queue-images', 'start')->assertSee('Service started.');
        foreach (['stop', 'start'] as $verb)
            Process::assertRan(fn ($p) => $p->command === ['/usr/bin/sudo', '-n', '/bin/systemctl', $verb, 'cmprovision-queue-images.service']);
    }

    public function test_unconfirmed_access_and_unlisted_actions_are_rejected(): void
    {
        foreach ([['laravel', 'stop'], ['sshd', 'stop'], ['queue', 'disable'], ['queue', 'stop; id']] as $pair)
            Livewire::test(Settings::class)->call('changeService', ...$pair)->assertStatus(422);
        session()->forget('auth.password_confirmed_at');
        Livewire::test(Settings::class)->call('changeService', 'queue-images', 'stop')->assertForbidden();
        Process::assertNothingRan();
    }

    public function test_action_is_rechecked_when_a_board_or_job_starts_after_render(): void
    {
        $page = Livewire::test(Settings::class);
        Cm::create(['serial' => '1000000000000001', 'mac' => '02:00:00:00:00:01',
            'phase' => 'write', 'provisioning_started_at' => now()]);
        $page->call('changeService', 'queue-images', 'stop')->assertSee('Provisioning is in progress');
        Cm::query()->update(['phase' => 'done']);
        DB::table('jobs')->insert(['queue' => 'images', 'payload' => '{}', 'attempts' => 0,
            'created_at' => time(), 'available_at' => time()]);
        $page->call('changeService', 'queue-images', 'stop')->assertSee('Jobs are pending');
        Process::assertNothingRan();
    }

    public function test_flash_again_protects_queues_before_the_new_boot_is_reported(): void
    {
        $page = Livewire::test(Settings::class);
        $board = UsbPrepBoard::create([
            'serial' => '1000000000000001', 'mac' => '02:00:00:00:00:01', 'cid' => str_repeat('a', 32),
            'batch_id' => (string) \Illuminate\Support\Str::uuid(), 'project_id' => 1,
            'image_sha' => hash('sha256', 'fixture image'), 'run' => hash('sha256', 'fixture run'),
            'origin' => 'https://provisioner.example.test', 'state' => 'retry', 'attempt' => 1,
        ]);
        foreach (['retry', 'issued', 'running'] as $state) {
            $board->update(['state' => $state]);
            $page->call('changeService', 'queue-images', 'stop')->assertSee('Provisioning is in progress');
        }
        Process::assertNothingRan();

        $board->update(['state' => 'done']);
        $page->call('changeService', 'queue-images', 'stop')->assertDontSee('Provisioning is in progress');
        Process::assertRan(fn ($p) => $p->command[4] === 'cmprovision-queue-images.service');
    }

    public function test_usb_prep_protects_the_boot_services_and_masked_units_cannot_start(): void
    {
        $this->state->active = ['cmprovision-rpiboot', 'cmprovision-dnsmasq'];
        Setting::updateOrCreate(['key' => 'usb_prep_until'], ['value' => (string) now()->addHour()->timestamp]);
        $page = Livewire::test(Settings::class)->assertSee('Stop USB Prep first');
        foreach (['dnsmasq', 'rpiboot'] as $source)
            $page->call('changeService', $source, 'stop')->assertSee('Stop USB Prep first');
        $this->state->active = [];
        $this->state->disabled = ['cmprovision-rpiboot'];
        $page->call('changeService', 'rpiboot', 'start')->assertSee('Settings → Network');
        Process::assertNothingRan();
    }

    public function test_boot_start_requires_the_enabled_primary_role_and_matching_binding(): void
    {
        $this->makeTree();
        $enabled = ['enabled' => 'enabled', 'boot_enabled' => true];
        $role = ['address' => NetworkStatus::SERVER_ADDRESS, 'device' => 'eth0', 'binding' => 'eth0',
            'dhcp' => $enabled, 'usb' => $enabled];
        $profile = $this->mock(ReprovisionStation::class);
        foreach ([['address' => '192.0.2.2'], ['binding' => 'eth1'], ['dhcp' => []], ['usb' => []]] as $override) {
            $profile->shouldReceive('current')->once()->andReturn($override + $role);
            Livewire::test(Settings::class)->call('changeService', 'rpiboot', 'start')->assertSee('Settings → Network');
        }
        Process::assertNothingRan();
        $profile->shouldReceive('current')->once()->andReturn($role);
        Livewire::test(Settings::class)->call('changeService', 'dnsmasq', 'start');
        Process::assertRan(fn ($p) => $p->command[4] === 'cmprovision-dnsmasq.service');
    }

    public function test_boot_start_rechecks_the_active_files_and_tftp_root_without_switching_os(): void
    {
        $this->makeTree();
        $enabled = ['enabled' => 'enabled', 'boot_enabled' => true];
        $this->mock(ReprovisionStation::class)->shouldReceive('current')->andReturn([
            'address' => NetworkStatus::SERVER_ADDRESS, 'device' => 'eth0', 'binding' => 'eth0',
            'dhcp' => $enabled, 'usb' => $enabled,
        ]);
        $page = Livewire::test(Settings::class);
        $config = $this->tree.'/etc/dnsmasq.conf';
        $original = file_get_contents($config);
        file_put_contents($config, "tftp-root={$this->tree}/scriptexecute\n");
        $page->call('changeService', 'dnsmasq', 'start')->assertSee('TFTP root');
        file_put_contents($config, $original);

        // Keep the size, mtime and inode identical to the inventory cached by the page.
        $kernel = $this->tree.'/scriptexecute64/kernel8.img';
        $mtime = filemtime($kernel);
        file_put_contents($kernel, str_repeat('x', filesize($kernel)));
        touch($kernel, $mtime);
        $page->assertSet('bootCheck', 1);
        foreach (['rpiboot', 'dnsmasq'] as $index => $source)
            $page->call('changeService', $source, 'start')->assertSee('Verify the selected Utility OS')
                ->assertSet('bootCheck', $index + 2);
        $this->assertNull(app(\App\Services\UtilityOs::class)->current(), 'Discard the cached success after a failed fresh check.');
        $this->assertSame('../scriptexecute64', readlink($this->tree.'/etc/boot'));
        Process::assertNothingRan();
    }

    public function test_transition_stale_state_maintenance_and_exclusive_gate_prevent_changes(): void
    {
        $page = Livewire::test(Settings::class);
        $page->call('changeService', 'queue-images', 'start')->assertSee('Service state changed');
        $this->power->scheduled = ['action' => 'reboot'];
        $page->call('changeService', 'queue-images', 'stop')->assertSee('Station maintenance');
        $this->power->scheduled = null;
        $this->app->instance(NetworkChangeGate::class, new NetworkChangeGate(true, '/nonexistent'));
        $page->call('changeService', 'queue-images', 'stop')->assertSee('Station maintenance');
        $this->mock(StationUpdatesControl::class)->shouldReceive('pending')->andReturn(true);
        $page->call('changeService', 'queue-images', 'stop')->assertSee('Station maintenance');
        Process::assertNothingRan();
    }

    public function test_failure_does_not_expose_command_output_or_report_success(): void
    {
        Process::fake(fn () => Process::result(errorOutput: 'sensitive details', exitCode: 1));
        Livewire::test(Settings::class)->call('changeService', 'uplink-spare', 'start')
            ->assertSee('Check the service log')->assertDontSee('sensitive details')->assertDontSee('Service started.');
        Process::assertRan(fn ($p) => $p->command[4] === 'cmprovision-uplink.timer');
    }
}
