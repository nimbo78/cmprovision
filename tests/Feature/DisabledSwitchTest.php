<?php

namespace Tests\Feature;

use App\Http\Livewire\Ports;
use App\Http\Livewire\SwitchSettings;
use App\Models\EthernetSwitch;
use App\Models\PoeOutage;
use App\Services\DeviceVault;
use App\Services\Switch\PoeRestart;
use App\Services\Switch\PortLookup;
use App\Services\Switch\Stand;
use App\Support\WallboardSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Tests\Support\PoeStand;
use Tests\TestCase;

class DisabledSwitchTest extends TestCase
{
    use RefreshDatabase, PoeStand;

    public function test_pausing_a_silent_switch_excludes_it_from_polls_and_alerts_but_keeps_its_record(): void
    {
        $first = $this->stand();
        $second = $this->secondSwitch();
        $second->update(['switch_id' => 2]);
        Stand::current();
        $config = EthernetSwitch::find(2)->config();
        $this->fake2->timeout = true;
        $this->travel(70)->seconds();
        Livewire::test(Ports::class)->assertSee('Offline')->assertSee('Batch status is incomplete');
        $this->fake2->walks = [];

        Livewire::test(SwitchSettings::class)->call('setEnabled', 2, false)
            ->assertSee('Disabled')->assertDontSee('not answering')->assertDontSeeHtml('wire:click="testSwitch(2)"');
        $this->travel(90)->seconds();
        Stand::refreshSnapshots(10);
        $stand = Stand::current();
        $this->assertSame([1], array_keys($stand['switches']));
        $this->assertSame([1], array_keys($stand['map']['switches']));
        $this->assertSame(1, $stand['map']['summary']['switches']);
        $this->assertNull(PortLookup::resolve($stand, $first->mac)['warning']);
        Livewire::test(Ports::class)->call('select', 's2p8')->assertSee('Disabled')
            ->assertSee('sw02')->assertDontSeeHtml('wire:key="s2p8"')->assertDontSee('Offline')
            ->assertDontSee('Batch status is incomplete')->assertViewHas('tile', null);
        $this->assertSame(['sw01'], array_column(app(WallboardSnapshot::class)->current(true)['switches'], 'name'));
        $this->assertSame([], PoeRestart::ports(['s2p8'], null)['restarted']);
        $this->assertSame([], $this->fake2->walks);
        $this->assertSame([], $this->fake2->sets);
        $this->assertSame($config, EthernetSwitch::find(2)->config());
        $this->assertSame(2, $second->fresh()->switch_id);

        $this->fake2->timeout = false;
        Livewire::test(SwitchSettings::class)->call('setEnabled', 2, true);
        $this->assertNull(Stand::current(cacheOnly: true)['switches'][2]['error']);
        $this->assertSame(2, Stand::current()['map']['summary']['answering']);
        $this->assertNotEmpty($this->fake2->walks);
    }

    public function test_last_switch_can_be_paused_without_polling_from_a_stale_tab_or_saved_edit(): void
    {
        $cm = $this->stand();
        $editing = Livewire::test(SwitchSettings::class)->call('edit', 1);
        Livewire::test(SwitchSettings::class)->call('setEnabled', 1, false);
        $editing->call('test')->call('checkWrite')->call('save')->assertHasNoErrors();
        $this->assertFalse(EthernetSwitch::sole()->enabled);
        $this->assertNull(Stand::current());
        $this->assertNull(PortLookup::find($cm->serial, $cm->mac, time())['warning']);
        Livewire::test(Ports::class)->assertSee('All switches are disabled')->assertDontSee('Offline')
            ->assertDontSee('No switch is set up')->assertDontSee('unavailable')->assertDontSeeHtml('class="ports-chassis"');
        $this->assertSame([], $this->fake->walks);
        $this->assertSame([], $this->fake->sets);
    }

    public function test_disable_cannot_interrupt_a_power_cycle_or_hide_a_port_left_off(): void
    {
        $this->stand();
        $lock = Cache::lock(PoeRestart::LOCK.':1', 60);
        $this->assertTrue($lock->get());
        try {
            Livewire::test(SwitchSettings::class)->call('setEnabled', 1, false)->assertSet('noticeIsError', true);
            $this->assertTrue(EthernetSwitch::sole()->enabled);
        } finally {
            $lock->release();
        }
        PoeOutage::create(['switch_id' => 1, 'switch_host' => '192.0.2.10', 'if_index' => 8, 'port' => 'GE0/0/3',
            'oid' => '1.2.3', 'on_value' => 1, 'off_at' => now(), 'error' => 'timeout']);
        Livewire::test(SwitchSettings::class)->call('setEnabled', 1, false)->assertSet('noticeIsError', true);
        $this->assertTrue(EthernetSwitch::sole()->enabled);
    }

    public function test_ssh_inventory_updates_the_registry_even_when_no_enabled_targets_remain(): void
    {
        $this->stand();
        $this->secondSwitch();
        $vault = $this->mock(DeviceVault::class);
        $vault->shouldReceive('request')->with(['op' => 'status'])->twice()->andReturn([
            'ok' => true, 'state' => 'unlocked', 'targets' => [['id' => '1'], ['id' => '2']],
        ]);
        $vault->shouldReceive('request')->twice()->andReturnUsing(function ($request) use (&$sent) {
            $this->assertSame('registered', $request['op']);
            $sent[] = (array) $request['switches'];
            return ['ok' => true];
        });
        Livewire::test(SwitchSettings::class)->call('setEnabled', 2, false);
        $this->artisan('switches:queue-ssh-inventory')->assertExitCode(0);
        Livewire::test(SwitchSettings::class)->call('setEnabled', 1, false);
        $this->artisan('switches:queue-ssh-inventory')->assertExitCode(0);
        $this->assertSame([[1 => '192.0.2.10'], []], $sent);
    }
}
