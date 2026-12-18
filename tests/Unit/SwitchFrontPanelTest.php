<?php

namespace Tests\Unit;

use App\Support\SwitchFrontPanel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SwitchFrontPanelTest extends TestCase
{
    protected function ports(string $prefix, int $count): array
    {
        $ports = [];
        for ($i = 1; $i <= $count; $i++)
            $ports[] = ['key' => 'port-'.$prefix.$i, 'name' => $prefix.$i, 'number' => $i];
        return $ports;
    }

    public function test_compact_cisco_has_two_paired_banks_then_bottom_aligned_copper_and_fiber(): void
    {
        $ports = array_reverse($this->ports('Gi0/', 12));
        $panel = SwitchFrontPanel::resolve('WS-C2960CX-8PC-L', $ports);
        $this->assertSame([2, 2, 1, 1], array_column($panel['blocks'], 'rows'));
        $this->assertSame([false, false, true, true], array_column($panel['blocks'], 'uplinks'));
        $this->assertSame(['Gi0/1', 'Gi0/2', 'Gi0/3', 'Gi0/4'], array_column($panel['blocks'][0]['tiles'], 'name'));
        $this->assertSame(['Gi0/5', 'Gi0/6', 'Gi0/7', 'Gi0/8'], array_column($panel['blocks'][1]['tiles'], 'name'));
        $this->assertSame(['Gi0/9', 'Gi0/10'], array_column($panel['blocks'][2]['tiles'], 'name'));
        $fiber = $panel['blocks'][3]['tiles'];
        $this->assertSame(['SFP', 'SFP'], array_column($fiber, 'connector'));
        $this->assertSame([1, 2], array_column($fiber, 'panel_number'), 'labels printed on the SFP slots');
        $this->assertSame([11, 12], array_column($fiber, 'number'), 'logical interface numbers are retained');
        $this->assertSame(['port-Gi0/11', 'port-Gi0/12'], array_column($fiber, 'key'), 'select/PoE actions keep their original keys');
    }

    public static function huaweiRackModels(): array
    {
        return [
            ['S5731-S48P4X', 'GigabitEthernet0/0/', 'XGigabitEthernet0/0/', 'MEth0/0/1'],
            ['S5731-S48P4X', 'GE0/0/', 'XGE0/0/', null],
            ['S5735-S48P4XE-V2', 'GE1/0/', '10GE1/0/', null],
        ];
    }

    #[DataProvider('huaweiRackModels')]
    public function test_huawei_rack_keeps_only_the_connectors_on_the_exact_model(
        string $model, string $ge, string $xge, ?string $management
    ): void {
        $ports = [...$this->ports($ge, 48), ...$this->ports($xge, 4)];
        if ($management)
            $ports[] = ['name' => $management, 'key' => 'management', 'number' => 1];
        $panel = SwitchFrontPanel::resolve($model, array_reverse($ports));
        $this->assertNotNull($panel);
        $this->assertNull(SwitchFrontPanel::resolve($model.'-UNKNOWN', $ports));
        $this->assertNull(SwitchFrontPanel::resolve('CloudEngine S5735-S-V2', $ports));
        $blocks = $panel['blocks'];
        $this->assertCount($management ? 6 : 5, $blocks);
        $bottomFirst = $model === 'S5731-S48P4X';
        $columns = $bottomFirst ? [2, 1, 4, 3, 6, 5, 8, 7, 10, 9, 12, 11] : range(1, 12);
        foreach (array_slice($blocks, 0, 4) as $i => $block) {
            $this->assertSame('RJ45', $block['label']);
            $this->assertSame(2, $block['rows']);
            foreach ($columns as $j => $offset) {
                $number = 12 * $i + $offset;
                $this->assertSame($number, $block['tiles'][$j]['panel_number']);
                $this->assertSame('port-'.$ge.$number, $block['tiles'][$j]['key']);
            }
        }
        $this->assertSame('SFP+', $blocks[4]['label']);
        $this->assertSame(2, $blocks[4]['rows']);
        $cages = $bottomFirst ? [2, 1, 4, 3] : [1, 2, 3, 4];
        foreach ($cages as $j => $number) {
            $this->assertSame($number, $blocks[4]['tiles'][$j]['panel_number']);
            $this->assertSame('port-'.$xge.$number, $blocks[4]['tiles'][$j]['key']);
        }
        if ($management) {
            $this->assertSame('MGMT', $blocks[5]['label']);
            $this->assertSame('management', $blocks[5]['tiles'][0]['key']);
        }
        $otherManagement = $model === 'S5731-S48P4X' ? 'MEth0/0/0' : 'MEth0/0/1';
        foreach ([array_slice($ports, 1), [...$ports, $ports[0]], [...$ports, ['name' => $xge.'5']],
                  [...$ports, ['name' => $otherManagement]],
                  [...$ports, ['name' => 'GE2/0/1']], [...$ports, ['name' => 'MEth0/0/2']]] as $bad)
            $this->assertNull(SwitchFrontPanel::resolve($model, $bad));
    }

    public function test_s5735_stack_pair_follows_the_four_sfp_uplinks_and_retains_keys(): void
    {
        $ports = [...$this->ports('GE1/0/', 48), ...$this->ports('10GE1/0/', 6)];
        $model = 'S5735-S48P4XE-V2';
        $blocks = SwitchFrontPanel::resolve($model, array_reverse($ports))['blocks'];
        $this->assertSame(['RJ45', 'RJ45', 'RJ45', 'RJ45', 'SFP+', 'STACK'], array_column($blocks, 'label'));
        $this->assertSame(2, $blocks[5]['rows']);
        $this->assertSame([5, 6], array_column($blocks[5]['tiles'], 'panel_number'));
        $this->assertSame(['SFP+', 'SFP+'], array_column($blocks[5]['tiles'], 'connector'));
        $this->assertSame(['port-10GE1/0/5', 'port-10GE1/0/6'], array_column($blocks[5]['tiles'], 'key'));
        $this->assertCount(54, array_unique(array_column(array_merge(...array_column($blocks, 'tiles')), 'key')));
        $this->assertNull(SwitchFrontPanel::resolve('S5735-S48P4XEZ-V2', $ports));
        $this->assertNull(SwitchFrontPanel::resolve($model, [...$ports, $ports[53]]));
        unset($ports[52]);
        $this->assertNull(SwitchFrontPanel::resolve($model, $ports));
    }

    public static function fixedCiscoModels(): array
    {
        return [
            ['C9200L-24P-4G', 24, 'Gi', 'SFP'], ['C9200L-24T-4X', 24, 'Te', 'SFP+'],
            ['C9200L-48P-4X', 48, 'Te', 'SFP+'], ['C9200L-48T-4G-E', 48, 'Gi', 'SFP'],
        ];
    }

    #[DataProvider('fixedCiscoModels')]
    public function test_fixed_cisco_keeps_downlinks_in_paired_banks_and_four_uplinks_on_one_row(string $model, int $count, string $type, string $label): void
    {
        $ports = array_merge($this->ports('Gi2/0/', $count), $this->ports($type.'2/1/', 4));
        $panel = SwitchFrontPanel::resolve($model, array_reverse($ports));
        $this->assertNotNull($panel);
        $this->assertCount(intdiv($count, 12) + 1, $panel['blocks']);
        foreach (array_slice($panel['blocks'], 0, -1) as $bank)
        {
            $this->assertSame(2, $bank['rows']);
            $this->assertCount(12, $bank['tiles']);
        }
        $uplink = $panel['blocks'][count($panel['blocks']) - 1];
        $this->assertSame(array_fill(0, 4, $label), array_column($uplink['tiles'], 'connector'));
        $this->assertSame([1, $label, [1, 2, 3, 4]], [$uplink['rows'], $uplink['label'], array_column($uplink['tiles'], 'panel_number')]);
        $this->assertSame(array_column($ports, 'key'), array_merge(...array_map(fn ($b) => array_column($b['tiles'], 'key'), $panel['blocks'])));
    }

    public function test_unknown_incomplete_extra_and_ambiguous_ports_do_not_get_a_verified_panel(): void
    {
        $ports = $this->ports('Gi0/', 12);
        foreach ([null, 'S5731', 'WS-C2960C-8PC-L', 'WS-C2960CX-8PD-L', 'WS-C3560CX-8PC-S'] as $model)
            $this->assertNull(SwitchFrontPanel::resolve($model, $ports), (string) $model);
        $this->assertNull(SwitchFrontPanel::resolve('WS-C2960CX-8PC-L', array_slice($ports, 0, 11)));
        $this->assertNull(SwitchFrontPanel::resolve('WS-C2960CX-8PC-L', [...$ports, ...$this->ports('Gi0/', 1)]));
        $this->assertNull(SwitchFrontPanel::resolve('WS-C2960CX-8PC-L', [...$ports, ['name' => 'Gi0/0']]));
        $this->assertNull(SwitchFrontPanel::resolve('C9200L-24P-4G', array_merge($this->ports('Gi1/0/', 8), $this->ports('Te1/1/', 2))), 'reduced simulator fixture is not real hardware');
        $this->assertNull(SwitchFrontPanel::resolve('C9200L-24P-4G', array_merge($this->ports('Gi1/0/', 24), $this->ports('Gi2/1/', 4))), 'ports from different stack members');
        $this->assertNull(SwitchFrontPanel::resolve('C9200L-24P-4G', array_merge($this->ports('Gi1/0/', 24), $this->ports('Te1/1/', 4))), '10G uplinks contradict a 4G profile');
    }

    public function test_full_interface_names_and_non_poe_compact_variant_are_recognised(): void
    {
        $panel = SwitchFrontPanel::resolve('ws-c2960cx-8tc-l', $this->ports('GigabitEthernet0/', 12));
        $this->assertNotNull($panel);
        $this->assertSame('GigabitEthernet0/12', $panel['blocks'][3]['tiles'][1]['name']);
    }

    public function test_industrial_huawei_has_two_staggered_columns_and_keeps_each_interface_key(): void
    {
        $copper = $this->ports('GE1/0/', 8);
        $fiber = $this->ports('10GE1/0/', 4);
        $panel = SwitchFrontPanel::resolve('S5735I-S8U4XN-V2', array_reverse([...$copper, ...$fiber]));
        $this->assertNotNull($panel);
        $this->assertSame('industrial-columns', $panel['layout']);
        $this->assertSame([8, 4], array_column($panel['blocks'], 'rows'));
        $this->assertSame(['RJ45', 'SFP+'], array_column($panel['blocks'], 'label'));
        $this->assertSame([false, true], array_column($panel['blocks'], 'uplinks'));
        [$left, $right] = array_column($panel['blocks'], 'tiles');
        $this->assertSame([0, 2, 4, 6, 9, 11, 13, 15], array_column($left, 'panel_y'));
        $this->assertSame([4, 8, 12, 15], array_column($right, 'panel_y'));
        $this->assertSame(range(1, 8), array_column($left, 'panel_number'));
        $this->assertSame(range(1, 4), array_column($right, 'panel_number'));
        $this->assertSame(array_column($copper, 'key'), array_column($left, 'key'));
        $this->assertSame(array_column($fiber, 'key'), array_column($right, 'key'));

        $this->assertNull(SwitchFrontPanel::resolve('S5735I-S8T4XN-V2', [...$copper, ...$fiber]));
        $this->assertNull(SwitchFrontPanel::resolve('S5735I-S8U4XN-V2', [...$copper, ...array_slice($fiber, 1)]));
        $this->assertNull(SwitchFrontPanel::resolve('S5735I-S8U4XN-V2', [...$copper, ...$fiber, $fiber[0]]));
        $this->assertNull(SwitchFrontPanel::resolve('S5735I-S8U4XN-V2', [...$copper, ...$this->ports('10GE2/0/', 4)]));
    }

    public function test_mikrotik_has_eight_sfp_ports_then_ethernet_in_a_single_row(): void
    {
        $ports = array_merge($this->ports('ether', 1), array_reverse($this->ports('sfp-sfpplus', 8)));
        foreach (['CRS309-1G-8S+IN', 'RouterOS CRS309-1G-8S+', 'RouterOS CRS309'] as $model)
        {
            $panel = SwitchFrontPanel::resolve($model, $ports);
            $this->assertSame([1, 1], array_column($panel['blocks'], 'rows'));
            $this->assertSame(range(1, 8), array_column($panel['blocks'][0]['tiles'], 'panel_number'));
            $this->assertSame('sfp-sfpplus1', $panel['blocks'][0]['tiles'][0]['name']);
            $this->assertSame('ether1', $panel['blocks'][1]['tiles'][0]['name']);
            $this->assertSame([false, false], array_column($panel['blocks'], 'uplinks'), 'all nine are switched interfaces');
        }
        $this->assertNull(SwitchFrontPanel::resolve('RouterOS CRS309', array_merge($this->ports('ether', 8), $this->ports('sfp-sfpplus', 1))), 'synthetic fixture is not the physical CRS309');
        $this->assertNull(SwitchFrontPanel::resolve('CRS305-1G-4S+IN', $ports));
        $this->assertNull(SwitchFrontPanel::resolve('CRS309-1G-8S+IN', array_slice($ports, 0, 8)));
    }
}
