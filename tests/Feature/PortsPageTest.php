<?php

namespace Tests\Feature;

use App\Http\Livewire\Ports;
use App\Models\Cm;
use App\Models\EthernetSwitch;
use App\Models\Setting;
use App\Models\User;
use App\Services\NetworkStatus;
use App\Services\Snmp\SnmpClient;
use App\Services\Switch\MacTable;
use App\Services\Switch\Poe;
use App\Services\Switch\SwitchSnapshot;
use App\Support\WallboardSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\Support\FakeSnmp;
use Tests\Support\FakeSwitches;
use Tests\Support\SwitchRow;
use Tests\TestCase;

/**
 * The Ports page: each switch's front panel with the module in each port, the summary and one port's details.
 */
class PortsPageTest extends TestCase
{
    use RefreshDatabase, FakeSwitches;

    const MODULE_MAC = 'e4:5f:01:62:9f:d3';
    const MODULE_OID = '228.95.1.98.159.211';

    protected $fake;

    protected function setUp(): void
    {
        parent::setUp();
        // the provisioner's MAC on the modules' network; the top bar's indicator reads nothing here
        $this->mock(NetworkStatus::class, function (MockInterface $m) {
            $m->shouldReceive('serverMac')->andReturn('2c:cf:67:30:7d:a2');
            $m->shouldReceive('current')->andReturn(null);
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /* A Huawei with three PoE ports, the module on GE0/0/3 and the provisioner behind XGE0/0/1 */
    protected function switchWithModule()
    {
        SwitchRow::put(['ip' => '192.0.2.10', 'snmp_community' => 'public']);
        $t = [SwitchSnapshot::OID_SYSDESCR.'.0' => 'S5731-S24P4X'];
        foreach ([6 => ['GE0/0/1', 2], 7 => ['GE0/0/2', 2], 8 => ['GE0/0/3', 1], 30 => ['XGE0/0/1', 1]] as $i => [$name, $oper])
            $t += [
                SwitchSnapshot::OID_IFNAME.'.'.$i => $name, SwitchSnapshot::OID_IFTYPE.'.'.$i => 6,
                SwitchSnapshot::OID_IFCONNECTOR.'.'.$i => 1, SwitchSnapshot::OID_IFOPERSTATUS.'.'.$i => $oper,
                SwitchSnapshot::OID_IFHIGHSPEED.'.'.$i => $i === 30 ? 10000 : 1000,
            ];
        $t += [
            MacTable::OID_HUAWEI_FDB_PORT.'.'.self::MODULE_OID.'.10.0' => 8,
            MacTable::OID_HUAWEI_FDB_PORT.'.44.207.103.48.125.162.1.0' => 30,   // 2c:cf:67:30:7d:a2, the provisioner
            Poe::OID_HW_CONSUMING.'.8' => 6900, Poe::OID_HW_POWER_STATUS.'.8' => 'Powered',
            Poe::OID_HW_CONSUMING.'.6' => 0, Poe::OID_HW_POWER_STATUS.'.6' => 'Detecting',
            Poe::OID_HW_CONSUMING.'.7' => 0, Poe::OID_HW_POWER_STATUS.'.7' => 'Detecting',
        ];
        $this->fake = new FakeSnmp(['' => $t]);
        $fake = $this->fake;
        $this->app->bind(SnmpClient::class, function () use ($fake) { return $fake; });
        return Cm::create(['serial' => '10000000e611110c', 'mac' => self::MODULE_MAC, 'phase' => 'done', 'timeline' => [],
            'provisioning_started_at' => now()->subMinutes(6), 'provisioning_complete_at' => now()->subMinute(),
            'phase_started_at' => now()->subMinute(), 'polled_at' => now()]);
    }

    public function test_a_pending_os_check_without_a_learned_mac_prevents_an_early_all_done_verdict(): void
    {
        $this->switchWithModule();
        $cm = Cm::create(['serial' => '1000000000000002', 'mac' => '02:00:00:00:00:02', 'phase' => 'firstboot',
            'os_check' => 'waiting', 'phase_started_at' => now(), 'provisioning_started_at' => now()->subMinutes(4)]);
        $page = Livewire::test(Ports::class)->assertDontSee('All done')->assertSee('1 still in progress')
            ->assertSee('Waiting for OS check')->assertViewHas('map', fn ($map) => !isset($map['owners'][$cm->mac]));
        $this->fake->tables[''][MacTable::OID_HUAWEI_FDB_PORT.'.2.0.0.0.0.2.10.0'] = 7;
        $this->fake->tables[''][SwitchSnapshot::OID_IFOPERSTATUS.'.7'] = 1;
        $this->travel(70)->seconds();
        $page->call('$refresh')->assertSee('1 still in progress')->assertDontSee('Waiting for OS check');
        $cm->update(['os_check' => 'passed', 'phase' => 'done', 'os_checked_at' => now(), 'provisioning_complete_at' => now()]);
        $page->call('$refresh')->assertSee('All done');
    }

    public function test_a_recent_unmapped_os_failure_or_timeout_is_reported_without_offering_a_power_cycle(): void
    {
        $this->switchWithModule();
        $cm = Cm::create(['serial' => '1000000000000003', 'mac' => '02:00:00:00:00:03', 'phase' => 'firstboot',
            'os_check' => 'waiting', 'phase_started_at' => now(), 'provisioning_started_at' => now()->subMinutes(4)]);
        $page = Livewire::test(Ports::class)->assertSee('Waiting for OS check');
        $cm->os_check = 'failed';
        $cm->markFailed(Cm::OS_NO_REPORT)->save();
        $page->call('$refresh')->assertDontSee('All done')->assertSee('1 failed')->assertSee('OS check failed')->assertDontSee('Restart failed (')
            ->assertViewHas('map', fn ($map) => $map['summary']['counts']['fail'] === 0);
        $cm->update(['os_checked_at' => now(), 'phase_detail' => 'A service failed']);
        $page->call('$refresh')->assertDontSee('All done')->assertSee('OS check failed');
        $this->travel(Cm::ON_BENCH_SECONDS + 1)->seconds();
        $page->call('$refresh')->assertSee('All done')->assertDontSee('OS check failed');
    }

    public function test_the_verified_panel_keeps_sfp_selection_on_its_logical_interface()
    {
        $switch = SwitchRow::put(['ip' => '192.0.2.10', 'snmp_community' => 'public']);
        $table = [SwitchSnapshot::OID_SYSDESCR.'.0' => 'WS-C2960CX-8PC-L', SwitchSnapshot::OID_SYSNAME.'.0' => 'sw-cx'];
        for ($i = 1; $i <= 12; $i++)
        {
            $index = 10100 + $i;
            $table += [SwitchSnapshot::OID_IFNAME.'.'.$index => 'Gi0/'.$i, SwitchSnapshot::OID_IFTYPE.'.'.$index => 6,
                       SwitchSnapshot::OID_IFCONNECTOR.'.'.$index => 1, SwitchSnapshot::OID_IFOPERSTATUS.'.'.$index => 2,
                       SwitchSnapshot::OID_IFHIGHSPEED.'.'.$index => 1000];
        }
        $fake = new FakeSnmp(['' => $table]);
        $this->app->bind(SnmpClient::class, fn () => $fake);
        $this->actingAs(User::factory()->create());
        Livewire::test(Ports::class)
            ->assertSee('Front panel · view from the front')
            ->assertSeeHtml('aria-label="sw-cx front panel"')
            ->assertSeeHtml('ports-bank one-row uplinks')
            ->call('select', 's'.$switch->id.'p10111')
            ->assertViewHas('tile', fn ($tile) => $tile['name'] === 'Gi0/11' && $tile['ifIndex'] === 10111 && $tile['panel_number'] === 1);
    }

    public function test_the_page_is_in_the_top_bar_and_behind_the_login()
    {
        $this->get('/ports')->assertRedirect('/login');
        $this->actingAs(User::factory()->create());
        $this->get('/dashboard')->assertSee('href="'.route('ports').'"', false);
        $this->get('/ports')->assertOk()->assertSeeLivewire('ports')->assertSee('No switch is set up');
    }

    public function test_huawei_rack_selection_uses_the_switch_and_interface_index_across_media_and_displays(): void
    {
        $agents = [];
        foreach (['S5731-S48P4X', 'S5735-S48P4XE-V2'] as $i => $model) {
            $ip = '192.0.2.'.(40 + $i);
            $switch = EthernetSwitch::create(['host' => $ip, 'community' => 'fixture']);
            $table = [
                SwitchSnapshot::OID_SYSNAME.'.0' => 'bench-rack-'.$i,
                SwitchSnapshot::OID_ENT_CLASS.'.1' => 3,
                SwitchSnapshot::OID_ENT_MODEL.'.1' => $model,
                SwitchSnapshot::OID_ENT_SERIAL.'.1' => 'fixture-'.$i,
            ];
            $names = [4 => $i ? 'MEth0/0/0' : 'MEth0/0/1'];
            for ($n = 1; $n <= 48; $n++)
                $names[100 + $n] = ($i ? 'GE1/0/' : 'GigabitEthernet0/0/').$n;
            for ($n = 1; $n <= 4; $n++)
                $names[200 + $n] = ($i ? '10GE1/0/' : 'XGigabitEthernet0/0/').$n;
            foreach ($names as $index => $name)
                $table += [SwitchSnapshot::OID_IFNAME.'.'.$index => $name, SwitchSnapshot::OID_IFTYPE.'.'.$index => 6,
                           SwitchSnapshot::OID_IFCONNECTOR.'.'.$index => 1, SwitchSnapshot::OID_IFOPERSTATUS.'.'.$index => 2];
            if ($i) {
                foreach ([307 => '10GE1/0/6', 410 => '10GE1/0/5', 500 => 'Stack-Port1/2'] as $index => $name)
                    $table += [SwitchSnapshot::OID_IFNAME.'.'.$index => $name, SwitchSnapshot::OID_IFTYPE.'.'.$index => 1,
                               SwitchSnapshot::OID_IFCONNECTOR.'.'.$index => $index === 500 ? 2 : 1,
                               SwitchSnapshot::OID_IFOPERSTATUS.'.'.$index => $index === 410 ? 1 : 2];
            }
            // Stale telemetry attached to a management port, optical uplink or stack cage.
            foreach ([4, 201, 410] as $idx)
                $table[Poe::OID_HW_CONSUMING.'.'.$idx] = 6900;
            $agents[$ip] = new FakeSnmp(['' => $table]);
            $ids[$i] = $switch->id;
        }
        $this->bindSwitches($agents);
        $page = Livewire::test(Ports::class)->assertSee('S5731-S48P4X')->assertSee('S5735-S48P4XE-V2')
            ->assertSee('MGMT')->assertSeeHtml('aria-label="PWR3: Unknown"')
            ->call('select', 's'.$ids[0].'p4')->assertViewHas('tile', fn ($t) => $t['name'] === 'MEth0/0/1' && $t['aside'] && !$t['poe'])
            ->assertDontSee('MEth0/0/0')
            ->assertDontSeeHtml('wire:key="s'.$ids[1].'p4"')
            ->call('select', 's'.$ids[0].'p101')->assertViewHas('tile', fn ($t) => $t['name'] === 'GigabitEthernet0/0/1' && !$t['sfp'])
            ->call('select', 's'.$ids[1].'p101')->assertSee('no reading')
            ->call('select', 's'.$ids[1].'p201')->assertViewHas('tile', fn ($t) => $t['name'] === '10GE1/0/1' && $t['sfp'] && !$t['poe'])
            ->assertDontSee('no reading');
        $page->assertSee('STACK')->assertDontSee('Stack-Port1/2')
            ->call('select', 's'.$ids[1].'p410')->assertViewHas('tile', fn ($t) => $t['name'] === '10GE1/0/5'
                && $t['state'] === 'uplink' && !$t['poe'] && $t['aside'] && $t['sfp'])
            ->call('select', 's'.$ids[1].'p307')->assertViewHas('tile', fn ($t) => $t['name'] === '10GE1/0/6' && !$t['link_up']);
        $this->assertSame(10, substr_count($page->html(), 'data-connector="SFP+"'));
        $this->assertSame(2, substr_count($page->html(), '--tile: 46px'));
        foreach (app(WallboardSnapshot::class)->current()['switches'] as $i => $display) {
            $this->assertTrue($display['verified_layout']);
            if ($display['model'] === 'S5731-S48P4X') {
                $this->assertCount(6, $display['blocks']);
                $this->assertSame('MGMT', $display['blocks'][5]['label']);
                $this->assertSame('M', $display['blocks'][5]['ports'][0]['number']);
            } else {
                $this->assertSame(['RJ45', 'RJ45', 'RJ45', 'RJ45', 'SFP+', 'STACK'], array_column($display['blocks'], 'label'));
                $this->assertCount(54, array_merge(...array_column($display['blocks'], 'ports')));
                $this->assertSame(['s'.$ids[1].'p410', 's'.$ids[1].'p307'], array_column($display['blocks'][5]['ports'], 'port_id'));
                $this->assertSame([5, 6], array_column($display['blocks'][5]['ports'], 'number'));
                $this->assertSame('SFP+', $display['blocks'][5]['ports'][0]['info']['connector']);
            }
            $this->assertSame(2, $display['blocks'][4]['rows']);
            $first = $display['model'] === 'S5731-S48P4X' ? 1 : 0;
            $this->assertSame('s'.$ids[$i].'p101', $display['blocks'][0]['ports'][$first]['port_id']);
            $this->assertSame('s'.$ids[$i].'p201', $display['blocks'][4]['ports'][$first]['port_id']);
            $this->assertSame('SFP+', $display['blocks'][4]['ports'][0]['info']['connector']);
        }
    }

    public function test_industrial_huawei_ports_keep_their_physical_positions_and_selection_on_web_and_displays()
    {
        $switch = SwitchRow::put(['ip' => '192.0.2.10', 'snmp_community' => 'public']);
        $table = [SwitchSnapshot::OID_SYSNAME.'.0' => 'sw-din',
            SwitchSnapshot::OID_ENT_CLASS.'.1' => 3, SwitchSnapshot::OID_ENT_MODEL.'.1' => 'S5735I-S8U4XN-V2',
            SwitchSnapshot::OID_ENT_SERIAL.'.1' => 'SW-DIN-123',
            SwitchSnapshot::OID_ENT_HW_REV.'.1' => 'ES5D2V12S036 VER A',
            SwitchSnapshot::OID_BRIDGE_ADDRESS.'.0' => hex2bin('001122334455'),
            '.1.3.6.1.4.1.2011.5.25.31.1.1.18.1.6.1.1' => 2,
            '.1.3.6.1.4.1.2011.5.25.31.1.1.18.1.6.1.2' => 1,
            SwitchSnapshot::OID_SYSDESCR.'.0' => "Huawei YunShan OS\nVersion 1.25.0.1 (S5700 V600R025C00SPC500)",
            '.1.3.6.1.4.1.2011.5.25.19.1.8.1.11.0' => 'V600R025SPH180',
            '.1.3.6.1.4.1.2011.5.25.195.2.1.3.1' => 320000,
            '.1.3.6.1.4.1.2011.5.25.195.2.1.5.1' => 4300];
        foreach (['GE' => [8, 5], '10GE' => [4, 16]] as $type => [$count, $base])
            for ($n = 1; $n <= $count; $n++) {
                $index = $base + $n;
                $table += [SwitchSnapshot::OID_IFNAME.'.'.$index => $type.'1/0/'.$n,
                    SwitchSnapshot::OID_IFTYPE.'.'.$index => 6,
                    SwitchSnapshot::OID_IFCONNECTOR.'.'.$index => 1,
                    SwitchSnapshot::OID_IFOPERSTATUS.'.'.$index => $index === 20 ? 1 : 2,
                    SwitchSnapshot::OID_IFHIGHSPEED.'.'.$index => $index === 20 ? 10000 : 0];
            }
        $this->bindSwitches(['192.0.2.10' => new FakeSnmp(['' => $table])]);
        $portKey = 's'.$switch->id.'p20';
        $page = Livewire::test(Ports::class)
            ->assertDontSee('Front panel · 90° counterclockwise')
            ->assertDontSeeHtml('class="ports-media-label"')
            ->assertSeeHtml('aria-label="sw-din front panel"')
            ->assertSeeHtml('<h3>sw-din</h3>')
            ->assertSeeInOrder(['S5735I-S8U4XN-V2', 'IP 192.0.2.10', 'S/N SW-DIN-123', 'MAC 00:11:22:33:44:55',
                'Software', 'V600R025C00SPC500', 'Patch', 'SPH180', 'PoE', '4.3 / 320 W'])
            ->assertDontSee('ES5D2V12S036 VER A')
            ->assertSeeHtml('data-state="ok"')
            ->assertSeeHtml('aria-label="PWR1: No input"')
            ->assertSeeHtml('aria-label="PWR2: On"')
            ->assertSeeHtml('aria-label="Switch telemetry"')
            ->assertSee('V600R025C00SPC500')
            ->assertSee('SPH180')
            ->assertSee('4.3 / 320 W')
            ->assertDontSee('4 × 10GE SFP+')
            ->assertSeeInOrder(['aria-label="10G SFP+"', 'grid-column: 13 / span 6', 'grid-column: 24 / span 6',
                'grid-column: 35 / span 6', 'grid-column: 46 / span 6', 'aria-label="1G RJ45"',
                'grid-column: 1 / span 6', 'grid-column: 7 / span 6', 'grid-column: 13 / span 6',
                'grid-column: 19 / span 6', 'grid-column: 28 / span 6', 'grid-column: 34 / span 6',
                'grid-column: 40 / span 6', 'grid-column: 46 / span 6'], false)
            ->call('select', 's'.$switch->id.'p6')
            ->assertViewHas('tile', fn ($t) => $t['name'] === 'GE1/0/1' && !$t['sfp'])
            ->call('select', 's'.$switch->id.'p17')
            ->assertViewHas('tile', fn ($t) => $t['name'] === '10GE1/0/1' && $t['sfp'])
            ->assertSeeHtml('<dd>SFP+ cage</dd>')
            ->call('select', $portKey)
            ->assertViewHas('tile', fn ($t) => $t['name'] === '10GE1/0/4' && $t['ifIndex'] === 20
                && $t['sfp'] && $t['up'] && $t['panel_number'] === 4)
            ->assertSee('10 Gbit/s');
        $this->assertSame(12, substr_count($page->html(), 'class="ports-tile '));
        $this->assertSame(4, substr_count($page->html(), 'data-connector="SFP+"'));
        $this->assertSame(8, substr_count($page->html(), 'data-connector="RJ45"'));
        $this->assertSame(4, substr_count($page->html(), 'aria-description="SFP+"'));
        $this->assertStringNotContainsString('<span class="mark">SFP</span>', $page->html());

        $display = app(WallboardSnapshot::class)->current()['switches'][0];
        $this->assertTrue($display['verified_layout']);
        $this->assertSame('industrial-columns', $display['layout']);
        $this->assertSame(['Software' => 'V600R025C00SPC500', 'Patch' => 'SPH180', 'PoE' => '4.3 / 320 W',
            'PWR1' => 'No input', 'PWR2' => 'On'], $display['facts']);
        $this->assertSame(['PWR1' => 'No input', 'PWR2' => 'On'], $display['power_inputs']);
        $this->assertSame('00:11:22:33:44:55', $display['mac']);
        [$left, $right] = array_column($display['blocks'], 'ports');
        $this->assertSame(['RJ45'], array_values(array_unique(array_column(array_column($left, 'info'), 'connector'))));
        $this->assertSame(['SFP+'], array_values(array_unique(array_column(array_column($right, 'info'), 'connector'))));
        $this->assertSame([0, 2, 4, 6, 9, 11, 13, 15], array_column($left, 'panel_y'));
        $this->assertSame([4, 8, 12, 15], array_column($right, 'panel_y'));
        $this->assertSame([12, 23, 34, 45], array_column($right, 'panel_x'));
        $this->assertSame([$left[2]['panel_x'], $left[7]['panel_x']], [$right[0]['panel_x'], $right[3]['panel_x']]);
        $this->assertSame([true, true, true, false], array_column($right, 'idle'));
        $this->assertSame([4, '10GE1/0/4', $portKey, true, 10000],
            [$right[3]['number'], $right[3]['name'], $right[3]['port_id'], $right[3]['link_up'], $right[3]['speed']]);
    }

    public function test_without_a_switch_it_says_where_to_set_one_up()
    {
        Livewire::test(Ports::class)
            ->assertSee('No switch is set up')
            ->assertSee(route('settings'), false)
            ->assertSee('Settings → Ethernet switch')
            ->assertDontSee('Other settings')          // the menu item is "Settings" since 2.2.0
            ->assertDontSeeHtml('class="py-8"');       // cmp-page gives the page its margins
    }

    public function test_the_module_tile_and_the_summary()
    {
        $this->switchWithModule();
        Livewire::test(Ports::class)
            ->assertSee('S5731-S24P4X')
            ->assertDontSee('3 × 1G PoE · 1 × SFP')
            ->assertSee('9FD3')
            ->assertSee('1 module on the stand')
            ->assertSee('2 of 3 ports free')
            ->assertSeeHtml('<span class="label">1 done</span>')   // the chip text has a box of its own to trim (app.css)
            ->assertSee('All done: the batch can be replaced')
            ->assertDontSeeHtml('<span class="short">UP</span>')   // the uplink is the provisioner: its mark stands there
            ->assertSeeHtml('class="ports-logo"');
    }

    public function test_the_provisioners_port_shows_the_mark_of_the_top_bar_and_says_so()
    {
        $this->switchWithModule();
        $page = Livewire::test(Ports::class)
            ->assertSeeHtml('title="192.0.2.10 XGE0/0/1 · the provisioner"')
            ->assertSeeHtml('aria-label="192.0.2.10 XGE0/0/1: the provisioner"')
            ->assertSeeHtml('id="cmp-ports-s1p30"')   // a gradient id of its own: the top bar has one too
            ->call('select', 's1p30')
            ->assertSee('The provisioner (this server) is on this port.')
            ->assertDontSee('Uplink:');
        $this->assertMatchesRegularExpression('/<button\b(?=[^>]*class="ports-tile ports-uplink [^"]*\bserver\b)(?=[^>]*aria-label="192\.0\.2\.10 XGE0\/0\/1: the provisioner")/', $page->html());
        $this->assertSame(1, substr_count($page->html(), 'id="cmp-ports-s1p30"'));
    }

    public function test_the_switch_header_groups_identity_and_keeps_the_measured_poe_total()
    {
        Carbon::setTestNow('2026-10-14 10:00:00');
        $this->switchWithModule();
        $this->fake->tables[''] += [
            SwitchSnapshot::OID_SYSNAME.'.0' => 'stand-sw.corp.example',
            SwitchSnapshot::OID_ENT_CLASS.'.1' => 3, SwitchSnapshot::OID_ENT_MODEL.'.1' => 'S5731-S24P4X',
            SwitchSnapshot::OID_ENT_HW_REV.'.1' => 'VER.B', SwitchSnapshot::OID_ENT_SERIAL.'.1' => '2102351931P0K1000123',
            SwitchSnapshot::OID_BRIDGE_ADDRESS.'.0' => hex2bin('f4dee0123456'),
        ];
        Livewire::test(Ports::class)
            ->assertSeeHtml('<h3>stand-sw</h3>')
            ->assertSeeInOrder(['S5731-S24P4X', 'IP 192.0.2.10', 'S/N 2102351931P0K1000123', 'MAC f4:de:e0:12:34:56', 'PoE', '6.9 W'])
            ->assertDontSee('VER.B')->assertDontSee('polled 0 s ago')
            ->assertDontSeeHtml('aria-label="Power inputs"');
    }

    public function test_cages_and_combo_ports_are_drawn_as_the_switch_lists_them()
    {
        $this->switchWithModule();
        $this->cagesAndCombo();

        Livewire::test(Ports::class)
            ->assertSeeHtml('<span class="combo-cage" aria-hidden="true"></span>')
            ->assertSee('a dashed corner: a combo port, RJ45 or SFP, filled when an SFP is in');
    }

    public function test_the_details_name_a_cage_or_combo_port_and_whether_a_module_is_in()
    {
        $this->switchWithModule();
        // an SFP in XGE0/0/1's cage
        $this->cagesAndCombo([1042 => [10, 'XGE0/0/1', 30, 1041]]);

        Livewire::test(Ports::class)
            ->call('select', 's1p7')
            ->assertSeeHtml('<dt class="text-fg-muted">Connector</dt>')
            ->assertSee('combo: RJ45 or SFP, no SFP')
            ->call('select', 's1p30')
            ->assertSee('SFP cage, module in')
            ->call('select', 's1p8')
            ->assertDontSeeHtml('<dt class="text-fg-muted">Connector</dt>');
    }

    /* ENTITY-MIB the way Cisco lists it: GE0/0/2's RJ45 beside a cage (a combo port), XGE0/0/1 a cage; more entities
       [entity => [class, name, ifIndex, parent]] go in beside them */
    protected function cagesAndCombo(array $more = []): void
    {
        $t = [SwitchSnapshot::OID_ENT_CLASS.'.1' => 3];
        foreach ([1006 => [10, 'GE0/0/1', 6], 1007 => [10, 'GE0/0/2', 7], 1008 => [10, 'GE0/0/3', 8],
                  1040 => [5, 'GE0/0/2 Container', null], 1041 => [5, 'XGE0/0/1 Container', null]] + $more as $entity => $row)
        {
            [$class, $name, $ifIndex] = $row;
            $t[SwitchSnapshot::OID_ENT_CLASS.'.'.$entity] = $class;
            $t[SwitchSnapshot::OID_ENT_NAME.'.'.$entity] = $name;
            $t[SwitchSnapshot::OID_ENT_CONTAINED_IN.'.'.$entity] = $row[3] ?? 1;
            if ($ifIndex)
                $t[Poe::OID_ENT_ALIAS.'.'.$entity.'.0'] = '.1.3.6.1.2.1.2.2.1.1.'.$ifIndex;
        }
        $this->fake->tables[''] += $t;
    }

    public function test_a_name_that_is_already_the_model_is_not_repeated()
    {
        $this->switchWithModule();
        $this->fake->tables[''][SwitchSnapshot::OID_SYSDESCR.'.0'] = '';
        $this->fake->tables[''][SwitchSnapshot::OID_SYSNAME.'.0'] = 'stand-sw';
        Livewire::test(Ports::class)
            ->assertSeeHtml('<h3>stand-sw</h3>')->assertSee('IP 192.0.2.10')
            ->assertViewHas('switches', fn ($switches) => $switches[0]['model'] === '');
    }

    public function test_a_snapshot_kept_by_the_previous_version_still_draws()
    {
        $this->switchWithModule();
        Livewire::test(Ports::class);   // takes the snapshot all pages share
        // as 2.3.0 kept it in the cache: without the identity, and as 2.3.1 did: without the ports' connectors
        $state = Cache::get('switch-snapshot:192.0.2.10');
        unset($state['snapshot']['identity']);
        foreach (array_keys($state['snapshot']['ports']) as $ifIndex)
            unset($state['snapshot']['ports'][$ifIndex]['media'], $state['snapshot']['ports'][$ifIndex]['transceiver']);
        Cache::put('switch-snapshot:192.0.2.10', $state, 3600);
        Livewire::test(Ports::class)
            ->assertSeeHtml('<h3>192.0.2.10</h3>')->assertSee('S5731-S24P4X')
            ->assertSee('1 module on the stand')
            ->call('select', 's1p30')
            ->assertSeeHtml('<dd>SFP cage</dd>');
    }

    public function test_a_port_shows_its_details_with_the_module_card_and_identify()
    {
        $cm = $this->switchWithModule();
        Livewire::test(Ports::class)
            ->call('select', 's1p8')
            ->assertSee('GE0/0/3')
            ->assertSee(route('cm', $cm->mac), false)
            ->assertSee('delivering 6.9 W')
            ->call('identify', $cm->id);

        $this->assertTrue($cm->fresh()->isIdentifying());
    }

    public function test_actions_for_one_port_share_a_group_in_keyboard_order()
    {
        $cm = $this->switchWithModule();
        $this->writeAccess();
        $page = Livewire::test(Ports::class)->call('select', 's1p8');
        $dom = new \DOMDocument;
        $dom->loadHTML($page->html(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($dom);
        $actions = $xpath->query('//aside//*[@role="group"]/*[self::a or self::button]');

        $this->assertCount(5, $actions);
        $this->assertSame($actions[0]->parentNode, $actions[4]->parentNode);
        $this->assertSame(route('cm', $cm->mac), $actions[0]->getAttribute('href'));
        $this->assertSame("previewLabel({$cm->id}, '".\App\Support\SensorLabel::run($cm)."')", $actions[1]->getAttribute('wire:click'));
        $this->assertSame('identify('.$cm->id.')', $actions[2]->getAttribute('wire:click'));
        $this->assertSame(route('reprovision', ['mac' => $cm->mac]), $actions[3]->getAttribute('href'));
        $this->assertSame("restart('s1p8')", $actions[4]->getAttribute('wire:click'));
        $this->assertStringContainsString('PoE', $actions[4]->textContent);
        $this->assertNotNull($dom->getElementById($actions[4]->getAttribute('aria-describedby')));
        $this->mock(\App\Services\SensorLabelPrinter::class)->shouldReceive('preview')->twice()->andReturn('preview');
        $page->call('previewLabel', $cm->id, \App\Support\SensorLabel::run($cm))->assertSet('showLabels', true)
            ->assertSet('selected', 's1p8')->assertSee('Set up a printer');
    }

    public function test_the_switch_is_asked_once_per_freshness_window()
    {
        Carbon::setTestNow('2026-10-12 10:00:00');
        $this->switchWithModule();
        $page = Livewire::test(Ports::class);
        $walks = count($this->fake->walks);
        Carbon::setTestNow('2026-10-12 10:00:03');
        $page->call('$refresh');
        $this->assertSame($walks, count($this->fake->walks));
    }

    public function test_a_switch_that_stops_answering_hides_its_ports_and_recovers_on_refresh()
    {
        Carbon::setTestNow('2026-10-12 10:00:00');
        $this->switchWithModule();
        $page = Livewire::test(Ports::class)->call('select', 's1p8')->assertSee('9FD3');
        $this->fake->timeout = true;
        Carbon::setTestNow('2026-10-12 10:00:30');
        $page->call('$refresh')
            ->assertSee('192.0.2.10 · S5731-S24P4X')
            ->assertSee('Offline')
            ->assertDontSeeHtml('wire:key="s1p8"')
            ->assertDontSee('9FD3')
            ->assertViewHas('tile', fn ($tile) => $tile === null);
        $this->assertCount(4, Cache::get('switch-snapshot:192.0.2.10')['snapshot']['ports']);

        $this->fake->timeout = false;
        Carbon::setTestNow('2026-10-12 10:01:01');
        $page->call('$refresh')->assertSeeHtml('wire:key="s1p8"')->assertDontSee('Offline')->assertSee('9FD3');
    }

    public function test_a_switch_that_never_answered_says_so()
    {
        $this->switchWithModule();
        $this->fake->timeout = true;
        Livewire::test(Ports::class)->assertSee('192.0.2.10')->assertSee('Offline')
            ->assertDontSee('S/N')->assertDontSeeHtml('class="ports-chassis"');
    }

    public function test_a_switch_name_that_does_not_resolve_says_so_instead_of_breaking_the_page()
    {
        SwitchRow::put(['ip' => 'switch.invalid']);
        $this->app->bind(SnmpClient::class, function () {
            throw new \ErrorException('SNMP::__construct(): Unknown host switch.invalid');
        });

        Livewire::test(Ports::class)->assertSee('switch.invalid')->assertSee('Offline')
            ->assertSee('Unknown host switch.invalid');
    }

    public function test_four_modules_behind_one_port_are_all_on_the_map()
    {
        $this->switchWithModule();
        foreach ([2, 3, 4] as $n) {
            $this->fake->tables[''][MacTable::OID_HUAWEI_FDB_PORT.'.228.95.1.98.159.'.(211 + $n).'.10.0'] = 8;
            // finished and still on the stand: it asks the server whether to blink
            Cm::create(['serial' => '10000000e61111'.sprintf('%02d', $n), 'mac' => sprintf('e4:5f:01:62:9f:%02x', 211 + $n),
                'phase' => 'done', 'timeline' => [], 'provisioning_complete_at' => now(), 'polled_at' => now()]);
        }

        $page = Livewire::test(Ports::class)
            ->assertSee('4 modules on the stand')
            ->assertSee('×4')
            ->call('select', 's1p8');
        $this->assertSame(4, substr_count($page->html(), 'aria-label="Actions for e4:5f:01:62:9f:'));
        $this->assertSame(4, substr_count($page->html(), '>Module card</a>'));
    }

    public function test_an_offline_stand_shows_neither_live_counts_nor_a_batch_verdict()
    {
        Carbon::setTestNow('2026-10-12 10:00:00');
        $this->switchWithModule();
        $page = Livewire::test(Ports::class);
        $this->fake->timeout = true;
        Carbon::setTestNow('2026-10-12 10:00:30');
        $page->call('$refresh')->assertSee('Live port counts and batch status are unavailable.')
            ->assertDontSee('ports free')->assertDontSee('on the stand')->assertDontSee('the batch can be replaced')
            ->assertDontSeeHtml('aria-label="Show only"');
    }

    public function test_while_another_page_asks_the_switch_it_says_so_and_names_the_switch_once()
    {
        SwitchRow::put(['ip' => '192.0.2.10']);
        // real time here: the page waits for the lock by the clock
        $lock = \Illuminate\Support\Facades\Cache::lock('switch-snapshot-lock:192.0.2.10', 60);
        $this->assertTrue($lock->get());
        try {
            Livewire::test(Ports::class)
                ->assertSee('Asking the switch')
                ->assertDontSee('192.0.2.10 · 192.0.2.10');
        } finally {
            $lock->release();
        }
    }

    /* A second Huawei at 192.0.2.11 called sw02, with a device on GE0/0/3; the first one is called sw01 */
    protected function secondFakeSwitch(bool $silent = false): FakeSnmp
    {
        $this->fake->tables[''][SwitchSnapshot::OID_SYSNAME.'.0'] = 'sw01';
        $second = new FakeSnmp(['' => [
            SwitchSnapshot::OID_SYSDESCR.'.0' => 'S5735-S24P4X', SwitchSnapshot::OID_SYSNAME.'.0' => 'sw02',
            SwitchSnapshot::OID_IFNAME.'.8' => 'GE0/0/3', SwitchSnapshot::OID_IFTYPE.'.8' => 6,
            SwitchSnapshot::OID_IFCONNECTOR.'.8' => 1, SwitchSnapshot::OID_IFOPERSTATUS.'.8' => 1,
            SwitchSnapshot::OID_IFHIGHSPEED.'.8' => 1000,
        ]], '192.0.2.11');
        $second->timeout = $silent;
        EthernetSwitch::create(['host' => '192.0.2.11', 'community' => 'public']);
        $this->bindSwitches(['192.0.2.10' => $this->fake, '192.0.2.11' => $second]);
        return $second;
    }

    public function test_changing_display_order_keeps_switch_identity_and_rejects_stale_moves(): void
    {
        $this->actingAs(\App\Models\User::factory()->create());
        $this->switchWithModule();
        $this->secondFakeSwitch();
        Livewire::test(Ports::class)->assertSeeInOrder(['<h3>sw01</h3>', '<h3>sw02</h3>'], false);
        [$first, $second] = EthernetSwitch::orderBy('id')->pluck('id')->all();
        $settings = Livewire::test(\App\Http\Livewire\SwitchSettings::class)
            ->assertSee('Move sw02 up')->call('moveSwitch', $second, $first, -1)
            ->assertSee('Display order saved');
        $settings->call('moveSwitch', $second, $first, -1)->assertSee('The switch list changed');
        Livewire::test(Ports::class)->assertSeeInOrder(['<h3>sw02</h3>', '<h3>sw01</h3>'], false);
        $display = app(\App\Support\WallboardSnapshot::class)->current(cacheOnly: true);
        $this->assertSame(['sw02', 'sw01'], array_column($display['switches'], 'name'));
        $this->assertSame([$first, $second], EthernetSwitch::orderBy('id')->pluck('id')->all());
        $this->assertSame(2, EthernetSwitch::enabled()->count());
    }

    public function test_each_switch_has_its_block_with_its_line_inside()
    {
        $this->switchWithModule();
        $this->secondFakeSwitch();
        Livewire::test(Ports::class)
            ->assertSeeInOrder(['<h3>sw01</h3>', 'S5731-S24P4X', 'IP 192.0.2.10',
                '<h3>sw02</h3>', 'S5735-S24P4X', 'IP 192.0.2.11'], false)
            ->assertSeeHtml('wire:key="s2p8"');
    }

    public function test_the_preferred_switch_returns_to_its_position_after_an_outage(): void
    {
        Carbon::setTestNow('2026-10-14 10:00:00');
        $this->actingAs(\App\Models\User::factory()->create());
        $this->switchWithModule();
        $second = $this->secondFakeSwitch();
        $page = Livewire::test(Ports::class);
        [$a, $b] = EthernetSwitch::orderBy('id')->pluck('id')->all();
        Livewire::test(\App\Http\Livewire\SwitchSettings::class)
            ->call('moveSwitch', $b, $a, -1)->assertSee('Display order saved');
        $screens = app(\App\Support\WallboardSnapshot::class);

        $second->timeout = true;
        Carbon::setTestNow('2026-10-14 10:00:40');
        $page->call('$refresh')
            ->assertViewHas('switches', fn ($list) => array_column($list, 'name') === ['sw01', 'sw02'])
            ->assertSee('Offline')
            ->assertDontSeeHtml('wire:key="s2p8"');
        $live = array_filter($screens->current(cacheOnly: true)['switches'], fn ($s) => $s['answering']);
        $this->assertSame(['sw01'], array_column($live, 'name'));

        $second->timeout = false;
        Carbon::setTestNow('2026-10-14 10:01:20');
        $page->call('$refresh')
            ->assertViewHas('switches', fn ($list) => array_column($list, 'name') === ['sw02', 'sw01'])
            ->assertSeeHtml('wire:key="s2p8"');
        $this->assertSame(['sw02', 'sw01'], array_column($screens->current(cacheOnly: true)['switches'], 'name'));
    }

    public function test_only_the_silent_switch_collapses_to_its_name_model_serial_and_offline_state()
    {
        Carbon::setTestNow('2026-10-14 10:00:00');
        $this->switchWithModule();
        $second = $this->secondFakeSwitch();
        $second->tables[''] += [SwitchSnapshot::OID_ENT_CLASS.'.1' => 3, SwitchSnapshot::OID_ENT_SERIAL.'.1' => 'SW02-5678',
            SwitchSnapshot::OID_IFNAME.'.7' => 'GE0/0/2', SwitchSnapshot::OID_IFTYPE.'.7' => 6,
            SwitchSnapshot::OID_IFOPERSTATUS.'.7' => 2, SwitchSnapshot::OID_IFCONNECTOR.'.7' => 1,
            MacTable::OID_HUAWEI_FDB_PORT.'.228.95.1.98.159.212.10.0' => 8];
        Cm::create(['serial' => '10000000e611110d', 'mac' => 'e4:5f:01:62:9f:d4', 'phase' => 'failed', 'timeline' => []]);
        $page = Livewire::test(Ports::class)->assertSee('2 modules on the stand')->assertSee('3 of 5 ports free')
            ->assertSeeHtml('<span class="label">1 failed</span>');
        $second->timeout = true;
        Carbon::setTestNow('2026-10-14 10:00:40');
        $page->call('$refresh')
            ->assertSee('1 module on reporting switches')->assertSee('2 of 3 ports free')
            ->assertSee('1 of 2 switches reporting')->assertDontSee('the batch can be replaced')
            ->assertSeeHtml('<span class="label">0 failed</span>')
            ->assertSeeHtml('wire:key="s1p8"')
            ->assertDontSeeHtml('wire:key="s2p8"');
        $doc = new \DOMDocument;
        @$doc->loadHTML('<?xml encoding="UTF-8">'.$page->html());
        $summary = (new \DOMXPath($doc))->query('//section[@aria-label="sw02"]')->item(0);
        $this->assertSame('sw02 · S5735-S24P4X · S/N SW02-5678 · Offline', trim(preg_replace('/\s+/u', ' ', $summary->textContent)));

        $second->timeout = false;
        Carbon::setTestNow('2026-10-14 10:01:11');
        $page->call('$refresh')->assertSee('2 modules on the stand')->assertSee('3 of 5 ports free')
            ->assertSeeHtml('<span class="label">1 failed</span>')->assertDontSee('switches reporting');
    }

    public function test_a_switch_that_never_answered_shows_a_placeholder()
    {
        $this->switchWithModule();
        $this->secondFakeSwitch(true);
        Livewire::test(Ports::class)
            ->assertSee('192.0.2.11')->assertSee('Offline')
            ->assertDontSeeHtml('wire:key="s2p8"')
            ->assertSeeHtml('wire:key="s1p8"');
    }

    public function test_two_switches_with_one_name_are_warned_about()
    {
        $this->switchWithModule();
        $second = $this->secondFakeSwitch();
        $this->fake->tables[''][SwitchSnapshot::OID_SYSNAME.'.0'] = 'Switch';
        $second->tables[''][SwitchSnapshot::OID_SYSNAME.'.0'] = 'Switch';
        Livewire::test(Ports::class)
            ->assertSee('Two switches are called Switch: their boards look the same. Rename one on the switch.');
    }

    public function test_one_switch_under_two_addresses_is_shown_once_with_what_to_do()
    {
        $this->switchWithModule();
        $second = $this->secondFakeSwitch();
        foreach ([$this->fake, $second] as $fake) {
            $fake->tables[''][SwitchSnapshot::OID_BRIDGE_ADDRESS.'.0'] = hex2bin('0057d297a180');
            $fake->tables[''][SwitchSnapshot::OID_SYSNAME.'.0'] = 'sw01';
        }
        Livewire::test(Ports::class)
            ->assertSee('Same switch as sw01 (192.0.2.10): delete one of them under Settings → Ethernet switches.')
            ->assertDontSee('Two switches are called')
            ->assertDontSeeHtml('wire:key="s2p8"')
            ->assertSee('1 module on the stand');
    }

    public function test_a_port_of_the_second_switch_opens_its_details()
    {
        $this->switchWithModule();
        $this->secondFakeSwitch();
        Livewire::test(Ports::class)
            ->call('select', 's2p8')->assertSet('selected', 's2p8')->assertSee('sw02 GE0/0/3')
            ->call('select', 'p8')->assertSet('selected', null);
    }

    public function test_trace_uses_reciprocal_chassis_evidence_and_preserves_the_selected_interface()
    {
        $this->switchWithModule();
        $second = $this->secondFakeSwitch();
        $a = '0200000000a1';
        $b = '0200000000b2';
        $this->fake->tables[''][SwitchSnapshot::OID_IFOPERSTATUS.'.6'] = 1;
        foreach ([[$this->fake, 6, $a, $b], [$second, 8, $b, $a]] as [$fake, $index, $local, $peer]) {
            $fake->tables[''][SwitchSnapshot::OID_BRIDGE_ADDRESS.'.0'] = hex2bin($local);
            $fake->tables[''][SwitchSnapshot::OID_IFALIAS.'.'.$index] = 'shared description';
            foreach ([4 => 4, 5 => hex2bin($peer), 8 => 'shared description'] as $col => $value)
                $fake->tables[''][\App\Services\Switch\Neighbors::OID_LLDP_REM.'.'.$col.'.0.'.$index.'.1'] = $value;
        }
        $page = Livewire::test(Ports::class)
            ->assertViewHas('cables', fn ($list) => count($list) === 1)
            ->assertSeeHtml('data-peer="sw02" data-interface="SW02 · GE0/0/3"')
            ->assertSeeHtml('data-peer="sw01" data-interface="SW01 · GE0/0/1"')
            ->assertSeeHtml('aria-controls="switch-details-1"')
            ->call('select', 's1p6')
            ->assertViewHas('tile', fn ($t) => $t['ifIndex'] === 6 && $t['switch_id'] === 1)
            ->assertViewHas('trace', fn ($trace) => array_column($trace, 'key') === ['s1p6', 's2p8'])
            ->assertSeeHtml('class="ports-trace"')
            ->call('select', 's2p8')
            ->assertViewHas('tile', fn ($t) => $t['ifIndex'] === 8 && $t['switch_id'] === 2)
            ->assertDontSeeHtml('wire:click="restart(\'s2p8\')"')
            ->call('select', null)->assertDontSeeHtml('class="ports-trace"')
            ->call('select', 's1p6');
        $settings = Livewire::test(\App\Http\Livewire\SwitchSettings::class)->call('setEnabled', 2, false);
        $page->call('$refresh')->assertSee('Disabled')->assertDontSee('Offline')
            ->assertViewHas('trace', null)->assertDontSeeHtml('data-peer="sw02"')
            ->assertViewHas('tile', fn ($t) => $t['state'] === 'uplink' && !$t['link']);
        $settings->call('setEnabled', 2, true);
        $page->call('$refresh')->assertSeeHtml('class="ports-trace"');
        $second->timeout = true;
        Carbon::setTestNow(now()->addMinute());
        $page->call('$refresh')->assertSee('Offline')->assertDontSeeHtml('class="ports-trace"')
            ->assertDontSeeHtml('data-peer="sw02"');
    }

    public function test_a_link_between_the_switches_is_drawn_as_one()
    {
        $this->switchWithModule();
        $second = $this->secondFakeSwitch();
        $second->tables[''][SwitchSnapshot::OID_BRIDGE_ADDRESS.'.0'] = hex2bin('0057d297a180');
        $this->fake->tables[''][SwitchSnapshot::OID_IFOPERSTATUS.'.6'] = 1;
        $this->fake->tables[''][MacTable::OID_HUAWEI_FDB_PORT.'.0.87.210.151.161.128.1.0'] = 6;   // sw02's base MAC on GE0/0/1
        Livewire::test(Ports::class)
            ->assertSeeHtml('title="sw01 GE0/0/1 · link to sw02"')
            ->assertSeeHtml('<span class="short">→</span>')
            ->assertSeeHtml('<span class="mark">sw02</span>');
    }

    public function test_the_selected_port_is_set_by_the_page_only()
    {
        $this->expectException(\Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException::class);
        Livewire::test(Ports::class)->set('selected', 's1p8');
    }

    public function test_a_switch_without_a_mac_table_says_modules_cannot_be_matched_to_ports()
    {
        $this->switchWithModule();
        foreach (array_keys($this->fake->tables['']) as $oid)
            if (strpos($oid, MacTable::OID_HUAWEI_FDB_PORT) === 0)
                unset($this->fake->tables[''][$oid]);

        Livewire::test(Ports::class)->assertSee('The switch gave no MAC address table')->assertSee('Settings → Ethernet switch')
            ->assertDontSee('Other settings');
    }

    public function test_a_quiet_port_says_how_long_its_link_has_been_up()
    {
        $this->switchWithModule();
        $this->fake->tables[''][SwitchSnapshot::OID_IFOPERSTATUS.'.6'] = 1;      // GE0/0/1: a link, no MAC
        $this->fake->tables[''][SwitchSnapshot::OID_SYSUPTIME.'.0'] = 100000000;
        $this->fake->tables[''][SwitchSnapshot::OID_IFLASTCHANGE.'.6'] = 1000;    // up for 11 days

        Livewire::test(Ports::class)
            ->assertSeeHtml('<span class="short">LNK</span>')
            ->call('select', 's1p6')
            ->assertSee('Link up for 1 week');
    }

    public function test_a_raspberry_pi_the_server_has_not_heard_from_yet_is_booting()
    {
        $this->switchWithModule();
        $this->fake->tables[''][SwitchSnapshot::OID_IFOPERSTATUS.'.6'] = 1;          // GE0/0/1 came up 20 s ago
        $this->fake->tables[''][SwitchSnapshot::OID_SYSUPTIME.'.0'] = 100000000;
        $this->fake->tables[''][SwitchSnapshot::OID_IFLASTCHANGE.'.6'] = 99998000;
        $this->fake->tables[''][MacTable::OID_HUAWEI_FDB_PORT.'.228.95.1.98.159.212.10.0'] = 6;   // e4:5f:01:62:9f:d4

        Livewire::test(Ports::class)
            ->assertSee('1 booting')
            ->call('select', 's1p6')
            ->assertSeeHtml('A Raspberry Pi is on this port and has not asked the server yet: <span class="ports-serial">e4:5f:01:62:9f:d4</span>');
    }

    public function test_verifying_has_its_own_colour_and_stays_in_the_running_filter(): void
    {
        $cm = $this->switchWithModule();
        $cm->update(['phase' => 'verify', 'provisioning_complete_at' => null, 'progress_updated_at' => now()]);
        Livewire::test(Ports::class)->assertSee('1 running')->assertSeeHtml('ports-verify')->assertSee('Verifying');
        $cm->update(['phase' => 'write']);
        Livewire::test(Ports::class)->assertSeeHtml('ports-run')->assertDontSeeHtml('ports-verify');
    }

    public function test_booting_and_silent_ports_count_as_in_progress_not_as_running()
    {
        $cm = $this->switchWithModule();
        $cm->update(['phase' => 'write', 'provisioning_complete_at' => null, 'progress_updated_at' => now()]);
        $this->fake->tables[''][SwitchSnapshot::OID_IFOPERSTATUS.'.6'] = 1;   // GE0/0/1: a link, nothing heard yet
        Livewire::test(Ports::class)
            ->assertSee('1 running')
            ->assertSee('1 booting')
            ->assertSee('2 still in progress, 0 failed: keep the batch on the stand')
            ->assertSeeHtml('bg-info-bg text-info')      // the verdict's text in the info colour, as its box
            ->assertDontSeeHtml('bg-info-bg text-link');
    }

    public function test_a_chip_whose_count_drops_to_zero_stays_while_it_is_selected()
    {
        $this->switchWithModule();
        // nothing runs now: the "running" chip is hidden unless the operator's filter holds it
        Livewire::test(Ports::class)
            ->assertSeeHtml('x-show="filter.includes(\'run\')" style="display: none"')
            ->assertSee('1 done');
    }

    protected function writeAccess()
    {
        SwitchRow::put(['snmp_write_community' => 'private']);
        $this->fake->tables[''][Poe::OID_HW_ENABLE.'.8'] = 1;
    }

    public function test_a_port_with_our_module_can_be_restarted_from_its_details()
    {
        Sleep::fake();
        $this->switchWithModule();
        $this->writeAccess();
        Livewire::test(Ports::class)->call('select', 's1p8')
            ->assertSeeHtml('wire:confirm="Restart e4:5f:01:62:9f:d3 on 192.0.2.10 GE0/0/3? PoE goes off for 5 s; the module boots the system it was flashed with."')
            ->call('restart', 's1p8')
            ->assertSee('Restarted 192.0.2.10 GE0/0/3 (e4:5f:01:62:9f:d3): PoE was off for 5 s.')
            ->assertDispatched('poe-outages-changed');
        $this->assertSame([[Poe::OID_HW_ENABLE.'.8', 'i', 2], [Poe::OID_HW_ENABLE.'.8', 'i', 1]], $this->fake->sets);
    }

    public function test_without_write_access_there_is_no_restart()
    {
        $this->switchWithModule();
        Livewire::test(Ports::class)->call('select', 's1p8')
            ->assertDontSeeHtml('wire:click="restart(')
            ->assertDontSee('No PoE restart');
    }

    public function test_a_port_that_may_not_be_restarted_says_why()
    {
        $this->switchWithModule();
        $this->writeAccess();
        Livewire::test(Ports::class)->call('select', 's1p30')->assertSee('No PoE restart: no PoE on 192.0.2.10 XGE0/0/1');
    }

    public function test_failed_modules_on_the_stand_have_one_button()
    {
        Sleep::fake();
        $cm = $this->switchWithModule();
        $cm->update(['phase' => 'failed', 'phase_detail' => 'Missing eMMC/SD card.', 'provisioning_complete_at' => null]);
        $this->writeAccess();
        $page = Livewire::test(Ports::class)
            ->assertSee('Restart failed (1)')
            ->assertSeeHtml('wire:confirm="Restart 1 module (failed or without a report)? PoE goes off for 5 s on each port."');
        $this->fake->timeout = true;
        $this->travel(31)->seconds();
        $page->call('$refresh')->assertDontSee('Restart failed (1)')->call('restartFailed')->assertSee('Nothing to restart.');
        $this->assertEmpty($this->fake->sets);
        $this->fake->timeout = false;
        $this->travel(31)->seconds();
        $page->call('$refresh')->assertSee('Restart failed (1)')->call('restartFailed')
            ->assertSee('Restarted 192.0.2.10 GE0/0/3 (e4:5f:01:62:9f:d3): PoE was off for 5 s.');
    }

    public function test_a_device_that_says_what_it_is_is_described_on_its_port_and_its_maker_is_named()
    {
        $this->switchWithModule();
        // GE0/0/1 (ifIndex 6) comes up with a device nobody knows that talks LLDP; the MAC table lists it
        $t =& $this->fake->tables[''];
        $t[SwitchSnapshot::OID_IFOPERSTATUS.'.6'] = 1;
        $t[MacTable::OID_HUAWEI_FDB_PORT.'.0.10.149.221.238.255.10.0'] = 6;   // 00:0a:95:dd:ee:ff
        foreach ([4 => 4, 5 => hex2bin('000a95ddeeff'), 8 => 'eth0', 9 => 'ap-<script>alert(1)</script>', 10 => 'Access point firmware 1.2',
                  12 => hex2bin('10')] as $column => $value)
            $t[\App\Services\Switch\Neighbors::OID_LLDP_REM.'.'.$column.'.0.6.1'] = $value;
        $dir = sys_get_temp_dir().'/cmprov-oui-'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir.'/oui.txt', "000A95     (base 16)\t\tExample Networks Ltd\n");
        config(['cmprovision.ieee_data_dir' => $dir]);

        try
        {
            Livewire::test(Ports::class)
                ->assertDontSee('1 neighbor via LLDP/CDP')
                ->call('select', 's1p6')
                ->assertSee('Unrecognized device')
                ->assertSee('Says about itself')
                ->assertSee('Access point firmware 1.2')
                ->assertSee('wlan-ap')
                ->assertSeeHtml('ap-&lt;script&gt;alert(1)&lt;/script&gt;')
                ->assertDontSeeHtml('<script>alert(1)')
                ->assertSee('Made by, from the MAC address')
                ->assertSee('Example Networks Ltd');
        }
        finally
        {
            @unlink($dir.'/oui.txt');
            @rmdir($dir);
        }
    }

    public function test_another_cmprovision_station_is_named_on_its_port()
    {
        $this->switchWithModule();
        $t =& $this->fake->tables[''];
        $t[SwitchSnapshot::OID_IFOPERSTATUS.'.6'] = 1;
        $t[MacTable::OID_HUAWEI_FDB_PORT.'.0.10.149.221.238.255.10.0'] = 6;
        foreach ([4 => 4, 5 => hex2bin('000a95ddeeff'), 8 => 'eth0', 9 => 'wlanpi-d62', 10 => 'cmprovision 2.23.0 station; Debian GNU/Linux 13 (trixie)',
                  12 => hex2bin('10')] as $column => $value)
            $t[\App\Services\Switch\Neighbors::OID_LLDP_REM.'.'.$column.'.0.6.1'] = $value;
        $t[\App\Services\Switch\Neighbors::OID_LLDP_MAN.'.0.6.1.1.4.172.20.0.2'] = 2;

        $page = Livewire::test(Ports::class)
            ->assertSeeHtml('title="192.0.2.10 GE0/0/1 · another cmprovision station"')
            ->assertSeeHtml('aria-label="192.0.2.10 GE0/0/1: another cmprovision station"')
            ->assertSeeHtml('id="cmp-ports-s1p6"');   // the mark of the top bar, not "UP"
        // The other station stays on the grey uplink tile, without this station's warm class.
        $this->assertMatchesRegularExpression('/<button\b(?=[^>]*class="ports-tile ports-uplink (?![^"]*\bserver\b)[^"]*\bstation\b)(?=[^>]*aria-label="192\.0\.2\.10 GE0\/0\/1: another cmprovision station")/', $page->html());
        $this->assertStringNotContainsString('<span class="short">UP</span>', $page->html());
        $page->call('select', 's1p6')
            ->assertSee('Another cmprovision station is on this port: wlanpi-d62 (172.20.0.2), cmprovision 2.23.0.')
            ->assertDontSee('Unrecognized device');
    }

    public function test_the_provisioner_of_the_stand_seen_from_a_second_station_carries_the_mark_too()
    {
        $this->switchWithModule();
        $t =& $this->fake->tables[''];
        $t[SwitchSnapshot::OID_IFOPERSTATUS.'.6'] = 1;
        $t[MacTable::OID_HUAWEI_FDB_PORT.'.0.10.149.221.238.255.10.0'] = 6;
        foreach ([4 => 4, 5 => hex2bin('000a95ddeeff'), 8 => 'eth0', 9 => 'wlanpi-da2', 10 => 'cmprovision 2.23.0 station; Debian GNU/Linux 13 (trixie)',
                  12 => hex2bin('10')] as $column => $value)
            $t[\App\Services\Switch\Neighbors::OID_LLDP_REM.'.'.$column.'.0.6.1'] = $value;
        $t[\App\Services\Switch\Neighbors::OID_LLDP_MAN.'.0.6.1.1.4.172.20.0.1'] = 2;

        $page = Livewire::test(Ports::class)
            ->assertSeeHtml('title="192.0.2.10 GE0/0/1 · the provisioner of the stand"')
            ->assertSeeHtml('aria-label="192.0.2.10 GE0/0/1: the provisioner of the stand"')
            ->assertSeeHtml('id="cmp-ports-s1p6"')
            // this server's own port gets the warm tile with the mark
            ->assertSeeHtml('title="192.0.2.10 XGE0/0/1 · the provisioner"');
        $this->assertMatchesRegularExpression('/class="ports-tile ports-uplink [^"]*\bstation\b/', $page->html());
        $this->assertSame(1, preg_match_all('/class="ports-tile [^"]*\bstation\b/', $page->html()));
    }

    public function test_a_module_marked_by_a_station_with_the_same_key_is_named_flashed_by_cmprovision()
    {
        $this->switchWithModule();
        $key = str_repeat('5a', 32);
        app(\App\Services\Sensor\ModuleMark::class)->set($key);
        $code = \App\Services\Sensor\ModuleMark::code(hash_hmac('sha256', '00:0a:95:dd:ee:ff', hex2bin($key)), 'wlanpi-da2', 3, 20);
        $t =& $this->fake->tables[''];
        $t[SwitchSnapshot::OID_IFOPERSTATUS.'.6'] = 1;
        $t[MacTable::OID_HUAWEI_FDB_PORT.'.0.10.149.221.238.255.10.0'] = 6;
        foreach ([4 => 4, 5 => hex2bin('000a95ddeeff'), 6 => 3, 7 => hex2bin('000a95ddeeff'), 8 => "cmprovision mark wlanpi-da2 3/20 $code",
                  9 => 'wlanpi-fd3', 10 => 'Debian GNU/Linux 13 (trixie)', 12 => hex2bin('10')] as $column => $value)
            $t[\App\Services\Switch\Neighbors::OID_LLDP_REM.'.'.$column.'.0.6.1'] = $value;

        Livewire::test(Ports::class)->call('select', 's1p6')
            ->assertSee('1 our sensor')
            ->assertSeeHtml('class="short">OURS</span>')
            ->assertSee('Our sensor')
            ->assertDontSee('Unrecognized device')
            ->assertSee('Flashed by cmprovision on wlanpi-da2')
            ->assertSee('boot 3 of the 20 it marks itself for')
            ->assertSee('The mark is genuine: it matches the mark key of this provisioner.')
            ->assertSee(route('reprovision',['mac'=>'00:0a:95:dd:ee:ff']),false);

        app(\App\Services\Sensor\ModuleMark::class)->set(str_repeat('00', 32));
        Livewire::test(Ports::class)->call('select', 's1p6')
            ->assertSee('Unrecognized device')
            ->assertSeeHtml('class="short">UNR</span>')
            ->assertSee('Flashed by cmprovision on wlanpi-da2')
            ->assertSee('The mark does not match the mark key of this provisioner');
    }

    public function test_a_station_address_alone_is_a_stranger()
    {
        // .2-.10 are kept for fixed hosts, but not every fixed host is a cmprovision station
        $this->switchWithModule();
        $t =& $this->fake->tables[''];
        $t[SwitchSnapshot::OID_IFOPERSTATUS.'.6'] = 1;
        $t[MacTable::OID_HUAWEI_FDB_PORT.'.0.10.149.221.238.255.10.0'] = 6;
        foreach ([4 => 4, 5 => hex2bin('000a95ddeeff'), 8 => 'eth0', 9 => 'printer-2f', 10 => 'Debian GNU/Linux 13', 12 => hex2bin('10')] as $column => $value)
            $t[\App\Services\Switch\Neighbors::OID_LLDP_REM.'.'.$column.'.0.6.1'] = $value;
        $t[\App\Services\Switch\Neighbors::OID_LLDP_MAN.'.0.6.1.1.4.172.20.0.2'] = 2;

        Livewire::test(Ports::class)->call('select', 's1p6')
            ->assertDontSee('cmprovision station is on this port')
            ->assertSee('Unrecognized device');
    }

    public function test_a_device_that_says_it_is_the_utility_os_of_the_stand_is_told_apart_from_a_stranger()
    {
        $this->switchWithModule();
        $t =& $this->fake->tables[''];
        $t[SwitchSnapshot::OID_IFOPERSTATUS.'.6'] = 1;
        $t[MacTable::OID_HUAWEI_FDB_PORT.'.0.10.149.221.238.255.10.0'] = 6;
        foreach ([4 => 4, 5 => hex2bin('000a95ddeeff'), 8 => 'eth0', 9 => 'cm-000a95ddeeff',
                  10 => 'cmprovision utility OS 2026.10.2 (Linux 6.18.50-cmprovision aarch64)', 12 => hex2bin('10')] as $column => $value)
            $t[\App\Services\Switch\Neighbors::OID_LLDP_REM.'.'.$column.'.0.6.1'] = $value;

        Livewire::test(Ports::class)->call('select', 's1p6')
            ->assertSee('Unrecognized device')
            ->assertSee('The utility OS of this stand (2026.10.2) runs on it, and it has not asked the server for its script.')
            ->assertDontSee('may have booted its installed OS')
            ->assertSee('cm-000a95ddeeff');
    }

    public function test_neighbour_discovery_totals_stay_out_of_the_switch_header()
    {
        $this->switchWithModule();
        Livewire::test(Ports::class)->assertDontSee('no LLDP/CDP data')->assertDontSee('Says about itself');
    }
    public function test_an_unrecognized_single_device_has_the_shared_reprovision_entry(): void
    {
        $cm=$this->switchWithModule();$cm->delete();
        $id=EthernetSwitch::first()->id;
        Livewire::test(Ports::class)->call('select','s'.$id.'p8')
            ->assertSee(route('reprovision',['mac'=>self::MODULE_MAC]),false);
        Livewire::test(Ports::class)->call('select','s'.$id.'p30')
            ->assertDontSee(route('reprovision',['mac'=>'2c:cf:67:30:7d:a2']),false);
    }

}
