<?php

namespace Tests\Feature;

use App\Http\Livewire\UsbPrepPanel;
use App\Models\Cm;
use App\Models\Setting;
use App\Models\User;
use App\Services\UsbPrep;
use App\Services\UsbDiagnostics;
use App\Services\UsbPrepBootService;
use App\Support\ModuleDiagnostics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Livewire\Livewire;
use Tests\TestCase;

class UsbDiagModeTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;
    private string $state = 'active';
    private array $actions = [];
    private bool $failStart = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/cmp-diag-'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
        config(['cmprovision.usb_diag_dir' => $this->dir,
            'cmprovision.usb_diag_sys' => $this->dir, 'cmprovision.usb_prep_runtime_dir' => $this->dir]);
        $this->actingAs(User::factory()->create());
        Process::fake(function (PendingProcess $p) {
            $cmd = $p->command;
            if ($cmd[1] === 'show') {
                return Process::result("LoadState=loaded\nActiveState=$this->state\nUnitFileState=enabled\nMainPID=0\n");
            }
            if ($cmd[1] === 'is-active') return Process::result("active\n");
            $action = $cmd[3];
            $this->assertContains($action, ['start', 'stop']);
            $this->assertSame(['/usr/bin/sudo', '-n', '/bin/systemctl', $action, UsbPrepBootService::UNIT], $cmd);
            $this->actions[] = [$action, app(UsbPrepBootService::class)->diagnostics() !== null];
            if ($this->failStart && $action === 'start') return Process::result(exitCode: 1);
            $this->state = $action === 'start' ? 'active' : 'inactive';
            return Process::result();
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_dashboard_isolates_the_profile_until_explicit_stop_then_restores_normal_usb(): void
    {
        $page = Livewire::test(UsbPrepPanel::class)->assertSee('USB Diag')->call('chooseDiagnostics')
            ->assertSee('Read-only')->set('compareStorage', true)->call('startDiagnostics')
            ->assertSet('error', null)->assertSee('Stop USB Diag')->assertDontSee('Start batch and erase eMMC');
        $diag = app(UsbPrepBootService::class)->diagnostics();
        $this->assertTrue($diag['full']);
        $this->assertFalse(app(UsbPrep::class)->active());
        $this->get('/scriptexecute?serial=0000000000000001&model=CM4&bootmode=3&mac=06:00:00:00:00:02')->assertForbidden();
        $this->assertSame(0, Cm::count());
        $page->call('start')->assertSee('Stop USB Diag');
        $page->call('stopDiagnostics', 'stale')->assertSee('Stop USB Diag');
        $this->assertSame([['stop', true], ['start', true]], $this->actions);
        $page->call('stopDiagnostics', $diag['id'])->assertSet('error', null)->assertSee('Bootloader only');
        $this->assertNull(app(UsbPrepBootService::class)->diagnostics());
        $this->assertSame([['stop', true], ['start', true], ['stop', true], ['start', false]], $this->actions);
    }

    public function test_diag_discovery_waits_for_a_fresh_report_and_never_promises_a_flash(): void
    {
        app(UsbPrep::class)->startDiagnostics(true);
        $path = $this->dir.'/1-1.2';
        mkdir($path);
        foreach (['idVendor' => '1d6b', 'idProduct' => '0104', 'devnum' => '3', 'manufacturer' => 'cmprovision',
            'product' => 'cmprovision diagnostics', 'serial' => '0000000000000003'] as $name => $value)
            file_put_contents("$path/$name", $value);
        touch($path, now()->timestamp - 180);
        $panel = Livewire::test(UsbPrepPanel::class)->assertSee('USB 1-1.2')->assertSee('Waiting for a read-only report')
            ->assertDontSee('USB fallback')->assertDontSee('No provisioning request');
        \App\Models\UsbDiagnosticReport::create(['serial' => '0000000000000003', 'boot_id' => 'test',
            'event_id' => 'report', 'mac' => null, 'usb_path' => '1-1.2', 'received_at' => now(),
            'report' => ['context' => 'sensor', 'source' => 'usb', 'facts' => []]]);
        $panel->call('$refresh')->assertSee('Latest report')->assertDontSee('Waiting for a read-only report');
        $this->assertSame(0, Cm::count());
    }

    public function test_stopped_service_is_borrowed_and_attached_board_prevents_unsafe_stop(): void
    {
        $this->state = 'inactive';
        $prep = app(UsbPrep::class);
        $prep->startDiagnostics(false);
        $mode = app(UsbPrepBootService::class)->diagnostics();
        mkdir($this->dir.'/1-1');
        file_put_contents($this->dir.'/1-1/idVendor', '0a5c');
        file_put_contents($this->dir.'/1-1/idProduct', '2711');
        Livewire::test(UsbPrepPanel::class)->call('stopDiagnostics', $mode['id'])->assertSee('Disconnect');
        unlink($this->dir.'/1-1/idVendor');
        $prep->stopDiagnostics($mode['id']);
        $this->assertSame([['start', true], ['stop', true]], $this->actions);
    }

    public function test_diag_stays_selected_while_a_usb_port_is_enumerating_without_a_child(): void
    {
        $port = $this->dir.'/2-7:1.0/2-7-port4';
        mkdir($port, 0700, true);
        file_put_contents($port.'/state', "not attached\n");
        $prep = app(UsbPrep::class);
        $prep->startDiagnostics(true);
        $service = app(UsbPrepBootService::class);
        $mode = $service->diagnostics();
        foreach (['default', 'addressed', 'powered', ''] as $state) {
            file_put_contents($port.'/state', $state."\n");
            Livewire::test(UsbPrepPanel::class)->call('stopDiagnostics', $mode['id'])->assertSee('Disconnect');
            $this->assertSame($mode, $service->diagnostics());
            $this->assertSame([['stop', true], ['start', true]], $this->actions);
        }
        file_put_contents($port.'/state', "not attached\n");
        $prep->stopDiagnostics($mode['id']);
        $this->assertNull($service->diagnostics());
        $this->assertSame(['start', false], end($this->actions));
    }

    public function test_diag_allows_a_known_hub_and_console_but_not_an_unidentified_occupied_port(): void
    {
        foreach (['usb2' => ['1d6b', '0002'], '2-7' => ['1a40', '0801'], '2-7.1' => ['0403', '6001']] as $name => [$vendor, $product]) {
            mkdir($this->dir.'/'.$name);
            file_put_contents($this->dir.'/'.$name.'/idVendor', $vendor);
            file_put_contents($this->dir.'/'.$name.'/idProduct', $product);
        }
        foreach (['2-0:1.0/usb2-port7' => 'configured', '2-7:1.0/2-7-port1' => 'suspended'] as $port => $state) {
            mkdir($this->dir.'/'.$port, 0700, true);
            file_put_contents($this->dir.'/'.$port.'/state', $state);
        }
        $prep = app(UsbPrep::class);
        $prep->startDiagnostics(false);
        $id = app(UsbPrepBootService::class)->diagnostics()['id'];
        unlink($this->dir.'/2-7.1/idVendor');
        Livewire::test(UsbPrepPanel::class)->call('stopDiagnostics', $id)->assertSee('Disconnect');
        $this->assertSame($id, app(UsbPrepBootService::class)->diagnostics()['id']);
        file_put_contents($this->dir.'/2-7:1.0/2-7-port1/state', 'not attached');
        $prep->stopDiagnostics($id);
        $this->assertNull(app(UsbPrepBootService::class)->diagnostics());
    }

    public function test_prep_and_a_running_module_each_block_the_switch(): void
    {
        Setting::updateOrCreate(['key' => 'usb_prep_until'], ['value' => (string) now()->addHour()->timestamp]);
        Livewire::test(UsbPrepPanel::class)->call('startDiagnostics')->assertSee('Stop USB Prep');
        Setting::whereKey('usb_prep_until')->delete();
        Cm::create(['serial' => '0000000000000001', 'mac' => '06:00:00:00:00:02', 'phase' => 'write', 'provisioning_started_at' => now()]);
        Livewire::test(UsbPrepPanel::class)->call('startDiagnostics')->assertSee('provisioning');
        $this->assertSame([], $this->actions);
    }

    public function test_failed_start_leaves_the_guard_in_place_and_never_advertises_ready(): void
    {
        $this->failStart = true;
        Livewire::test(UsbPrepPanel::class)->call('startDiagnostics')->assertSee('Could not start')
            ->assertDontSee('Ready for USB')->assertSee('Stop USB Diag');
        $this->assertNotNull(app(UsbPrepBootService::class)->diagnostics());
        $this->assertSame('inactive', $this->state);
    }

    public function test_comparison_requires_two_valid_digests_for_each_region_and_a_usb_sensor_report(): void
    {
        $header = "CMPROVISION_DIAGNOSTICS_V1\nserial=0000000000000001\ntarget=/dev/mmcblk0\n"
            ."context=sensor\nnetwork_stage=diagnostics\ncompare=sha256\n";
        $bytes = $header;
        foreach (['emmc', 'boot0', 'boot1', 'eeprom'] as $name) {
            $digest = hash('sha256', $name);
            $bytes .= $name."_before=$digest\n".$name."_after=$digest\n";
        }
        $parse = fn ($content) => ['source' => 'usb'] + ModuleDiagnostics::parse($content);
        $this->assertSame('matched', ModuleDiagnostics::comparison($parse($bytes)));
        $this->assertNull(ModuleDiagnostics::comparison(ModuleDiagnostics::parse($bytes)));
        $this->assertSame('incomplete', ModuleDiagnostics::comparison($parse($header)));
        $this->assertSame('incomplete', ModuleDiagnostics::comparison($parse(str_replace('boot1_after=', 'boot1_after=?', $bytes))));
        $mismatch = $parse(str_replace("eeprom_after=$digest", 'eeprom_after='.str_repeat('0', 64), $bytes));
        $this->assertSame('mismatch', ModuleDiagnostics::comparison($mismatch));
        $this->assertContains('storage_changed', array_column(ModuleDiagnostics::summary($mismatch)['issues'], 'code'));
    }

    public function test_dashboard_only_links_fresh_sensor_reports_and_does_not_create_a_flash_run(): void
    {
        $store = function (string $id) {
            $serial = '0000000000000001';
            $m = ['context' => 'sensor', 'age' => 0, 'collected' => 0, 'boot_id' => $id, 'event_id' => $id,
                'token' => '-', 'descriptor_serial' => $serial, 'serial' => $serial];
            $bytes = "CMPROVISION_DIAGNOSTICS_V1\nserial=$serial\nboot_id=$id\nevent_id=$id\nmac=06:00:00:00:00:02\n"
                ."target=/dev/mmcblk0\ncontext=sensor\nnetwork_stage=diagnostics\ncompare=sha256\n";
            foreach (ModuleDiagnostics::STORAGE_PARTS as $region => $label) {
                foreach (['before', 'after'] as $pass) $bytes .= $region.'_'.$pass.'='.hash('sha256', $region)."\n";
            }
            return app(UsbDiagnostics::class)->accept(['operation' => 'accept', 'status' => $m,
                'report' => base64_encode($bytes), 'token' => '-', 'usb_path' => '1-1.2'])['id'];
        };
        $store('10000000-0000-4000-8000-000000000001');
        $page = Livewire::test(UsbPrepPanel::class)->call('chooseDiagnostics')->set('compareStorage', true)
            ->call('startDiagnostics')->assertDontSee('SHA-256 matched')->assertDontSee('Latest report');
        $id = $store('10000000-0000-4000-8000-000000000002');
        $page->call('$refresh')->assertSee('eMMC and EEPROM SHA-256 matched')->assertSee('06:00:00:00:00:02')
            ->assertSee(route('diagnostics', $id))->assertSee('Partial');
        $this->get(route('diagnostics', $id))->assertOk()->assertSee('Before and after')->assertSee(hash('sha256', 'eeprom'));
        $this->assertSame(0, Cm::count());
    }
}
