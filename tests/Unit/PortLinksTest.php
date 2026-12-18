<?php

namespace Tests\Unit;

use App\Support\PortLinks;
use PHPUnit\Framework\TestCase;

class PortLinksTest extends TestCase
{
    private const MACS = [3 => ['02:00:00:00:00:03'], 9 => ['02:00:00:00:00:09']];

    private function panel(int $pairs): array
    {
        $map = [];
        for ($i = 1; $i <= $pairs; $i++) {
            foreach ([3 => 9, 9 => 3] as $id => $other) {
                $key = "s{$id}p{$i}";
                $map['switches'][$id]['links'][$i] = $other;
                $map['tiles'][$key] = [
                    'switch_id' => $id, 'ifIndex' => $i, 'up' => true, 'link_up' => true, 'key' => $key,
                    'name' => "GE1/0/$i", 'alias' => 'trunk',
                    'neighbors' => [['port' => 'trunk', 'mac' => self::MACS[$other][0]]],
                ];
            }
        }
        return $map;
    }

    public function test_no_line_for_names_only_unanswered_or_conflicting_ports(): void
    {
        $data = $this->panel(1);
        $this->assertSame('SW09', PortLinks::tag(9));
        $this->assertSame('s9p1', PortLinks::peers($data, self::MACS)['s3p1']['key']);
        $this->assertSame([], PortLinks::peers($data, [3 => self::MACS[3]]));
        foreach ([
            ['up' => false], ['link_up' => false], ['neighbors' => []],
            ['neighbors' => [['name' => 'sw3', 'port' => 'trunk']]],
            ['neighbors' => [['mac' => self::MACS[3][0], 'port' => 'GE1/0/2']]],
            ['neighbors' => [['mac' => self::MACS[3][0]], ['mac' => self::MACS[9][0]]]],
        ] as $changes) {
            $map = $data;
            $map['tiles']['s9p1'] = $changes + $map['tiles']['s9p1'];
            $this->assertSame([], PortLinks::peers($map, self::MACS));
        }
    }

    public function test_only_a_rate_reported_by_both_ends_can_label_the_link(): void
    {
        $gigabit = ['speed' => 1000];
        $slow = ['speed' => 100];
        $this->assertSame('1 Gb/s', PortLinks::rate($gigabit, $gigabit));
        $this->assertSame('100 Mb/s', PortLinks::rate($slow, $slow));
        $this->assertNull(PortLinks::rate($gigabit, $slow));
        $this->assertNull(PortLinks::rate(['speed' => null], ['speed' => null]));
    }

    public function test_parallel_cables_need_unambiguous_reciprocal_port_information(): void
    {
        $map = $this->panel(2);
        $this->assertSame([], PortLinks::peers($map, self::MACS));
        foreach ($map['tiles'] as $key => $tile)
            $map['tiles'][$key]['neighbors'][0]['port'] = 'GE1/0/'.(3 - $tile['ifIndex']);
        $pairs = PortLinks::peers($map, self::MACS);
        $this->assertCount(4, $pairs);
        $this->assertSame('s9p2', $pairs['s3p1']['key']);
        $this->assertSame('s3p2', $pairs['s9p1']['key']);
        $map['tiles']['s3p2']['neighbors'][0]['port'] = 'GE1/0/2';
        $this->assertSame([], PortLinks::peers($map, self::MACS));
    }
}
