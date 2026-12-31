<?php

namespace Tests\Feature;

use App\Http\Controllers\ScriptExecuteController;
use App\Http\Livewire\CmCard;
use App\Http\Livewire\Cms;
use App\Http\Livewire\ProvisioningStatus;
use App\Models\Cm;
use App\Models\User;
use App\Services\ModuleReport;
use App\Support\EmmcHealth;
use App\Support\FailureAdvice;
use App\Support\ModuleDiagnostics;
use App\Support\ModuleHardware;
use App\Support\ShortCause;
use App\Support\WallboardSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class EmmcHealthTest extends TestCase
{
    use RefreshDatabase;

    private function report(array $changes = []): array
    {
        $facts = $changes + [
            'serial'=>'1000000000abcdef', 'boot_id'=>'11111111-2222-4333-8444-555555555555',
            'target'=>'/dev/mmcblk0', 'emmc'=>'detected', 'emmc_sectors'=>'61071360',
            'block'=>'present', 'card_type'=>'MMC', 'manfid'=>'0x000015', 'card_name'=>'BJTD4R',
            'life_time'=>'0x05 0x09', 'pre_eol_info'=>'0x01', 'throttled'=>'0x0',
        ];
        return ModuleDiagnostics::parse("CMPROVISION_DIAGNOSTICS_V1\ncontext=startup\n".
            implode("\n", array_map(fn ($k, $v) => "$k=$v", array_keys($facts), $facts)));
    }

    public function test_lifetime_uses_worst_known_band_and_reserve_is_independent(): void
    {
        foreach (['0x00 0x01'=>'0-10%', '0x05 0x09'=>'80-90%', '0x0a 0x02'=>'90-100%',
            '0x0b 0x00'=>'>100%', '0x00 0xff'=>null, 'bad 0x09'=>null, '0x0b0 0x01'=>null, ''=>null] as $raw=>$expected) {
            $hw = ModuleHardware::fromFacts($this->report(['life_time'=>$raw])['facts']);
            $this->assertSame($expected, $hw['wear'] ?? null, $raw);
            $this->assertSame('Normal', $hw['reserve']);
        }
        $report = $this->report(['life_time'=>'0x02 0x01', 'pre_eol_info'=>'0x03']);
        $hw = ModuleHardware::fromFacts($report['facts']);
        $this->assertSame('Urgent', $hw['reserve']);
        $this->assertSame('10-20%', $hw['wear']);
        $this->assertSame('emmc_wear', ModuleDiagnostics::summary($report)['issues'][0]['code']);
    }

    public function test_wear_colour_tracks_used_life_and_never_treats_unknown_as_healthy(): void
    {
        foreach ([
            ['0x00 0xff', 'unknown', 'cmp-chip-idle', 'unknown'],
            ['0x05 0x04', 'normal', 'cmp-chip-ok', '40-50%'],
            ['0x06 0x06', 'warning', 'cmp-chip-stale', '50-60%'],
            ['0x01 0x07', 'warning', 'cmp-chip-stale', '60-70%'],
            ['0x08 0x03', 'high', 'cmp-chip-critical', '70-80%'],
            ['0x01 0x09', 'critical', 'cmp-chip-fail', '80-90%'],
            ['0x0a 0x02', 'critical', 'cmp-chip-fail', '90-100%'],
            ['0x00 0x0b', 'critical', 'cmp-chip-fail', '>100%'],
        ] as [$raw, $level, $chip, $used]) {
            $hw = ModuleHardware::fromFacts($this->report(['life_time'=>$raw])['facts']);
            $this->assertSame($level, $hw['wear_level']);
            $this->assertSame(!in_array($level, ['unknown', 'normal'], true), $hw['wear_warning']);
            $view = $this->view('livewire.partials.emmc-health', compact('hw'));
            $view->assertSeeHtml('class="cmp-chip '.$chip.' relative')->assertSee('aria-describedby', false)
                ->assertSeeInOrder(['>eMMC</button>', 'role="tooltip"', 'eMMC life used '.e($used), 'Spare blocks', 'Normal'], false);
            $this->assertSame('eMMC', trim(strip_tags(strstr((string) $view, '</button>', true))));
        }
    }

    public function test_compact_chip_keeps_the_more_severe_spare_block_or_wear_warning(): void
    {
        foreach ([
            ['0x01 0x02', '0x02', 'Warning', 'cmp-chip-stale'],
            ['0x08 0x02', '0x02', 'Warning', 'cmp-chip-critical'],
            ['0x08 0x02', '0x03', 'Urgent', 'cmp-chip-fail'],
            ['0x06 0x06', '0x03', 'Urgent', 'cmp-chip-fail'],
            ['0x00 0x00', '0x03', 'Urgent', 'cmp-chip-fail'],
            ['0x0a 0x02', '0x02', 'Warning', 'cmp-chip-fail'],
        ] as [$raw, $preEol, $reserve, $chip]) {
            $hw = ModuleHardware::fromFacts($this->report(['life_time'=>$raw, 'pre_eol_info'=>$preEol])['facts']);
            $this->view('livewire.partials.emmc-health', compact('hw'))->assertSee($chip)
                ->assertDontSee('cmp-chip-ok')->assertSeeInOrder([
                    $reserve === 'Urgent' ? 'text-neg' : 'text-warn', 'Spare blocks', $reserve, 'MLC (inferred)',
                ]);
        }
    }

    public function test_nand_is_only_inferred_for_a_matched_part(): void
    {
        $facts = $this->report()['facts'];
        $this->assertSame('MLC (inferred)', ModuleHardware::fromFacts($facts)['flash']);
        foreach (['manfid'=>'0x14','card_name'=>'BJTD4X','emmc_sectors'=>'1234','card_type'=>'SD','target'=>'/dev/sda'] as $key=>$value)
            $this->assertNull(ModuleHardware::fromFacts([$key=>$value] + $facts)['flash'] ?? null);
        $this->assertNull(ModuleHardware::fromFacts(['card_type'=>'SD'] + $facts)['wear'] ?? null);
    }

    public function test_only_the_same_boot_can_supply_the_last_wear_for_a_missing_device(): void
    {
        $before = $this->report();
        $failure = $this->report(['block'=>'missing', 'emmc'=>'not_detected', 'card_type'=>'', 'cid'=>'',
            'life_time'=>'', 'pre_eol_info'=>'', 'manfid'=>'', 'card_name'=>'', 'emmc_sectors'=>'']);
        $failure['context'] = 'failure';
        $failure['facts'] += ['model'=>'Compute Module 4', 'revision_code'=>'00c03141', 'board_revision_ext'=>'00000000'];
        $missing = ModuleHardware::forModule(new Cm(['storage_diagnostics'=>$failure]));
        $this->assertSame('unknown', $missing['wear_level']);
        $this->assertArrayNotHasKey('wear', $missing);
        $saved = EmmcHealth::retain($failure, $before);
        $this->assertSame($failure['facts'], $saved['facts']);
        $hw = ModuleHardware::forModule(new Cm(['storage_diagnostics'=>$saved]));
        $this->assertSame('80-90%', $hw['wear']);
        $this->assertTrue($hw['wear_saved']);
        $this->view('livewire.partials.emmc-health', compact('hw'))->assertSee('Last eMMC life used 80-90%');
        $this->assertSame('critical', $hw['wear_level']);
        $legacy = $saved;
        $legacy['prior_emmc']['wear_level'] = 'warning';
        $this->assertSame($hw, ModuleHardware::forModule(new Cm(['storage_diagnostics'=>$legacy])));
        $this->assertSame('Fitted; not detected', $hw['emmc']);
        $this->assertSame($saved, EmmcHealth::retain($failure, $saved));
        foreach (['boot_id'=>'', 'target'=>'/dev/mmcblk1', 'serial'=>'1000000000aaaaaa',
            'card_type'=>'SD', 'cid'=>'different', 'block'=>'present'] as $key=>$value) {
            $changed = $failure;
            $changed['facts'][$key] = $value;
            $this->assertSame($changed, EmmcHealth::retain($changed, $before), $key);
        }
    }

    public function test_slow_write_uses_current_attempt_and_live_reports_only(): void
    {
        $this->freezeTime();
        $cm = new Cm(['phase'=>'write', 'phase_started_at'=>now()->subMinute(), 'progress_updated_at'=>now(),
            'progress_base'=>1024*1048576, 'progress_bytes'=>(1024+180)*1048576]);
        $this->assertTrue($cm->slowWrite());
        foreach (['phase'=>'verify','phase_detail'=>'Discarding old data','phase_started_at'=>now()->subSeconds(59),
            'progress_bytes'=>(1024+480)*1048576, 'progress_updated_at'=>now()->subSeconds(65)] as $key=>$value) {
            $copy = clone $cm;
            $copy->$key = $value;
            $this->assertFalse($copy->slowWrite(), $key);
        }
        $cm->progress_bytes = null;
        $this->assertFalse($cm->slowWrite());
        $cm->phase_started_at = now()->subMinutes(3);
        $cm->progress_updated_at = now()->subSeconds(65);
        $cm->progress_bytes = $cm->progress_base + 200*1048576;
        $this->assertNotNull($cm->bytesPerSecond());
        $this->assertFalse($cm->slowWrite());
    }

    public function test_web_report_and_display_share_the_same_readings(): void
    {
        $this->freezeTime();
        $this->actingAs(User::factory()->create());
        $cm = Cm::create(['serial'=>'1000000000abcdef','mac'=>'02:00:00:00:12:34','phase'=>'write',
            'storage_diagnostics'=>$this->report(), 'storage_diagnostics_at'=>now(), 'polled_at'=>now(),
            'provisioning_started_at'=>now()->subMinutes(3), 'phase_started_at'=>now()->subMinutes(2),
            'progress_bytes'=>360*1048576, 'progress_total'=>2048*1048576, 'progress_updated_at'=>now()]);
        $row = app(WallboardSnapshot::class)->current()['modules'][0];
        $this->assertTrue($row['slow_write']);
        $this->assertSame('80-90%', $row['hardware']['wear']);
        $this->assertSame('critical', $row['hardware']['wear_level']);
        $this->assertSame($row['hardware'], app(ModuleReport::class)->forModule($cm)['hardware']);
        Livewire::test(CmCard::class, ['serial'=>$cm->serial])->assertSee('80-90%')->assertSee('MLC (inferred)')->assertSee('Slow write');
        Livewire::test(Cms::class)->assertSee('80-90%')->assertSee('MLC (inferred)')->assertSee('Slow write');
        Livewire::test(ProvisioningStatus::class)->assertSee('Slow write')->assertSee('3.0 MiB/s')
            ->assertSeeInOrder([$cm->mac, '>eMMC</button>', 'Slow write'], false);
        $cm->forceFill(['hostname' => 'lab-module'])->save();
        Livewire::test(ProvisioningStatus::class)->assertSeeInOrder(['lab-module', '>eMMC</button>'], false);
        Livewire::test(Cms::class)->assertSeeInOrder(['lab-module', '>eMMC</button>', $cm->serial], false);
        $this->get('/cms/'.$cm->mac.'/report/html')->assertOk()->assertSee('eMMC lifetime used')
            ->assertSee('80-90%')->assertSee('MLC (inferred)')->assertSee('eMMC wear & spares')
            ->assertSeeHtml('<span class="cmp-chip cmp-chip-fail">Fail</span>')->assertDontSee('Wear warning');
    }

    public function test_storage_write_errors_take_priority_over_broken_pipe_and_curl(): void
    {
        $log = "dd: /dev/mmcblk0: Input/output error\ncurl exit code 23\n";
        $this->assertStringContainsString('I/O error', ScriptExecuteController::diagnoseWriteFailure($log));
        $this->assertStringContainsString('I/O error', ScriptExecuteController::diagnoseWriteFailure("gzip: unexpected end of file\n".$log));
        $this->assertSame('curl 23', ScriptExecuteController::writeFailureCodes($log));
        $report = $this->report();
        $report['context'] = 'failure';
        $report['sections']['kernel'] = 'I/O error, dev mmcblk0, sector 123 op 0x1:(WRITE)';
        $cm = new Cm(['phase'=>'failed', 'phase_detail'=>'Error during dd. Return code 1. Diagnosis: the decompressor stopped accepting data. Codes: curl 23.',
            'storage_diagnostics'=>$report]);
        $this->assertStringContainsString('I/O error', ShortCause::for($cm)['cause']);
        $this->assertStringNotContainsString('pieces copy', FailureAdvice::for($cm)['advice']);
        $this->assertStringContainsString('I/O error', FailureAdvice::for($cm)['advice']);
        foreach (['I/O error, dev mmcblk1, sector 123 op 0x1:(WRITE)', 'I/O error, dev mmcblk0, sector 123 op 0x0:(READ)', ''] as $kernel) {
            $report['sections']['kernel'] = $kernel;
            $cm->storage_diagnostics = $report;
            $this->assertSame($cm->phase_detail, ModuleDiagnostics::failureDetail($cm));
        }
    }
}
