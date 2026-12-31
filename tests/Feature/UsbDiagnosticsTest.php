<?php

namespace Tests\Feature;

use App\Http\Livewire\UsbDiagnostics as Page;
use App\Models\Cm;
use App\Models\UsbDiagnosticReport;
use App\Models\User;
use App\Services\UsbDiagnostics;
use App\Support\ModuleDiagnostics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

class UsbDiagnosticsTest extends TestCase
{
    use RefreshDatabase;
    const SERIAL = '100000002b205d97';
    const BOOT = '11111111-2222-3333-4444-555555555555';
    const EVENT = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';

    protected function metadata(array $over = []): array
    {
        return array_merge(['serial' => self::SERIAL, 'descriptor_serial' => self::SERIAL, 'boot_id' => self::BOOT,
            'event_id' => self::EVENT, 'context' => 'discovery', 'age' => 90, 'collected' => 0, 'token' => '-'], $over);
    }

    protected function bytes(array $m): string
    {
        return "CMPROVISION_DIAGNOSTICS_V1\nserial=".self::SERIAL."\nboot_id=".$m['boot_id']."\nevent_id=".$m['event_id']
            ."\ncontext=".$m['context']."\ntarget=/dev/mmcblk0\nblock=present\ncontroller=present\nhost=mmc0\nthrottled=0x0\n"
            ."mac=e4:5f:01:62:9f:d3\nnetwork_stage=waiting_link\nethernet=present\neth_carrier=0\nuptime_seconds=120\n[kernel]\n";
    }

    protected function input(array $m, ?string $bytes = null): array
    {
        return ['operation' => 'accept', 'status' => $m, 'report' => base64_encode($bytes ?? $this->bytes($m)),
            'token' => $m['token'], 'usb_path' => '1-1.2'];
    }

    protected function cm(): Cm
    {
        return Cm::create(['serial' => self::SERIAL, 'mac' => 'e4:5f:01:62:9f:d3', 'phase' => 'failed',
            'provisioning_storage' => '/dev/mmcblk0', 'timeline' => [], 'progress_bytes' => 512,
            'diagnostics_token' => str_repeat('a', 40), 'polled_at' => now()]);
    }

    public function test_sensor_check_is_read_only_and_shows_measured_ranges_without_a_false_link_alarm(): void
    {
        $before = $this->cm()->fresh();
        $m = $this->metadata(['context' => 'sensor', 'age' => 7, 'event_id' => self::BOOT]);
        $report = str_replace('network_stage=waiting_link',
            "network_stage=diagnostics\nram_sample=passed\nemmc_sample=passed\ncard_type=MMC\nwifi_phy=detected", $this->bytes($m));
        $response = app(UsbDiagnostics::class)->accept($this->input($m, $report));
        $this->assertSame('stored', $response['action']);
        $this->assertSame('skip', app(UsbDiagnostics::class)->status($m)['action']);
        $this->assertSame($before->getRawOriginal(), $before->fresh()->getRawOriginal());
        $this->actingAs(User::factory()->create())->get('/diagnostics/'.$response['id'])->assertOk()
            ->assertSee('Sensor check')->assertSee('3 × 64 KiB read')->assertSee('8 MiB passed')
            ->assertSee('Wi-Fi radio detected')->assertSee('Link down')->assertDontSee('Ethernet link was down at collection');
    }

    public function test_sensor_check_reports_failed_and_missing_samples_and_rejects_a_provisioning_binding(): void
    {
        $cm = $this->cm();
        $m = $this->metadata(['context' => 'sensor', 'event_id' => self::BOOT]);
        $bytes = str_replace('network_stage=waiting_link',
            "network_stage=diagnostics\nram_sample=fake\nemmc_sample=failed\ncard_type=MMC", $this->bytes($m));
        $receiver = app(UsbDiagnostics::class);
        $id = $receiver->accept($this->input($m, $bytes))['id'];
        $this->actingAs(User::factory()->create())->get('/diagnostics/'.$id)->assertOk()
            ->assertSee('eMMC sample read failed')->assertSee('RAM check unavailable')->assertDontSee('8 MiB passed')
            ->assertSee('Radio detection unavailable');
        $m['token'] = $cm->diagnostics_token;
        $this->expectException(\InvalidArgumentException::class);
        $receiver->status($m);
    }

    private function extendedReport(string $details): int
    {
        $m = $this->metadata(['context' => 'sensor', 'event_id' => self::BOOT]);
        $bytes = str_replace("network_stage=waiting_link\nethernet=present\neth_carrier=0",
            "network_stage=diagnostics\nsensor_profile=extended\ncard_type=MMC\nethernet=present\n".$details, $this->bytes($m));
        return app(UsbDiagnostics::class)->accept($this->input($m, $bytes))['id'];
    }

    public function test_extended_sensor_measurements_reach_the_page_and_export_without_a_production_attempt(): void
    {
        $id = $this->extendedReport("ram_sample=passed\nram_mib=128\nemmc_sample=passed\nread_status=passed\nread_us=800000\n"
            ."pcie_count=2\npcie_1=8086:2723 028000 5.0 x1\npcie_2=abcd:1234 010802 Unknown x0\nwifi_sdio=02d0:a9bf\n"
            ."eth_carrier=1\neth_speed_mbps=1000\neth_duplex=full\neth_rx_errors=0\neth_tx_errors=0\nthrottled_before=0x0");
        $this->actingAs(User::factory()->create())->get('/diagnostics/'.$id)->assertOk()
            ->assertSee('128 MiB passed')->assertSee('4 patterns')->assertSee('80.0 MiB/s')
            ->assertSee('5.0 GT/s ×1')->assertSee('abcd:1234')->assertSee('Intel AX200')
            ->assertSee('SDIO 02d0:a9bf')->assertSee('1000 Mbps')->assertSee('full duplex')
            ->assertSee('No undervoltage reported')->assertSee('No radio interface exposed')->assertDontSee('Wi-Fi radio detected');
        $this->get('/diagnostics/'.$id.'/report/json')->assertOk()
            ->assertJsonPath('diagnostics.0.facts.emmc_read_mib_s', '80.0')
            ->assertJsonPath('diagnostics.0.facts.ram_mib', '128')
            ->assertJsonPath('diagnostics.0.facts.pcie_count', '2');
        $this->assertSame(0, Cm::count());
    }

    public function test_unavailable_or_malformed_samples_do_not_claim_health_or_speed(): void
    {
        $id = $this->extendedReport("ram_sample=passed\nram_mib=9000\nemmc_sample=passed\nread_status=passed\nread_us=0\n"
            ."pcie_count=1\npcie_1=8086:2723 010802 5.0 x1\npcie_2=8086:2725 028000 5.0 x1\nwifi_sdio=broken\n"
            ."eth_carrier=0\nthrottled=unknown\nthrottled_before=unknown\nemmc_read_mib_s=999");
        $this->actingAs(User::factory()->create())->get('/diagnostics/'.$id)->assertOk()
            ->assertSee('RAM check unavailable')->assertSee('Speed unavailable')
            ->assertSee('Link down')->assertDontSee('Ethernet link was down at collection')
            ->assertDontSee('Intel AX')->assertDontSee('MiB/s')->assertDontSee('No undervoltage reported');
        $facts = UsbDiagnosticReport::findOrFail($id)->report['facts'];
        $this->assertArrayNotHasKey('emmc_read_mib_s', $facts);
        $this->assertArrayNotHasKey('pcie_2', $facts);
    }

    public function test_read_failure_and_power_and_ethernet_warnings_are_independent(): void
    {
        $id = $this->extendedReport("ram_sample=skipped\nemmc_sample=passed\nread_status=failed\nread_us=200000\n"
            ."pcie_count=0\neth_carrier=1\neth_rx_errors=2\nthrottled_before=0x0\nthrottled=0x50000");
        $report = UsbDiagnosticReport::findOrFail($id)->report;
        $summary = ModuleDiagnostics::summary($report);
        $this->assertSame('error', $summary['severity']);
        $this->assertSame('eMMC direct read failed', $summary['title']);
        $this->assertSame('fail', $summary['status']);
        $this->assertSame('fail', array_column($summary['checks'], 'status', 'group')['read']);
        $this->actingAs(User::factory()->create())->get('/diagnostics/'.$id)
            ->assertOk()->assertSee('2 warnings')->assertSee('1 failed')->assertSee('cmp-chip-fail');
        $this->assertContains('ethernet_errors', array_column($summary['issues'], 'code'));
        $this->assertContains('undervoltage', array_column($summary['issues'], 'code'));
        $this->assertArrayNotHasKey('emmc_read_mib_s', $report['facts']);
        $this->assertStringContainsString('No endpoint detected', collect($summary['checks'])->keyBy('group')['pcie']['value']);
    }

    public function test_power_history_is_not_confused_with_a_new_or_current_voltage_drop(): void
    {
        $id = $this->extendedReport("throttled_before=0x50000\nthrottled=0x50000\neth_carrier=0\nwifi_phy=detected");
        $report = UsbDiagnosticReport::findOrFail($id)->report;
        $checks = static fn ($report) => collect(ModuleDiagnostics::summary($report)['checks'])->keyBy('group');
        $this->assertStringContainsString('Undervoltage before checks', $checks($report)['power']['value']);
        $this->assertStringContainsString('Wi-Fi radio detected', $checks($report)['wifi']['value']);
        $report['facts']['throttled_before'] = '0x0';
        $this->assertStringContainsString('Undervoltage during checks', $checks($report)['power']['value']);
        $report['facts']['throttled'] = '0x50005';
        $this->assertStringContainsString('Undervoltage now', $checks($report)['power']['value']);
        unset($report['facts']['throttled_before']);
        $report['facts']['throttled'] = '0x50000';
        $this->assertStringContainsString('Undervoltage since boot', $checks($report)['power']['value']);
    }

    public function test_only_completed_sensor_checks_pass_and_downloads_use_the_same_results(): void
    {
        $id = $this->extendedReport("ram_sample=passed\nram_mib=64\nemmc_sample=passed\nread_status=passed\nread_us=800000\n"
            ."life_time=0x01 0x00\npre_eol_info=0x01\n"
            ."pcie_count=1\npcie_1=8086:2723 028000 5.0 x1\neth_carrier=1\neth_speed_mbps=1000\neth_duplex=full\n"
            ."eth_rx_errors=0\neth_tx_errors=0\nthrottled_before=0x0\ntemperature_mc=42000");
        $row = UsbDiagnosticReport::findOrFail($id);
        $result = ModuleDiagnostics::summary($row->report);
        $this->assertSame('pass', $result['status']);
        $checks = array_column($result['checks'], 'status', 'group');
        foreach (['storage', 'memory', 'power', 'read', 'pcie', 'network', 'wifi'] as $group)
            $this->assertSame('pass', $checks[$group], $group);
        $this->assertSame('info', $checks['boot']);
        $this->actingAs(User::factory()->create())->get('/diagnostics/'.$id)
            ->assertOk()->assertSee('Pass')->assertSee('7 passed')->assertSee('Wi-Fi detection')->assertSee('RF not tested');
        $this->get('/diagnostics/'.$id.'/report/html')->assertOk()->assertSee('Pass')->assertSee('Wi-Fi detection');
        $this->get('/diagnostics/'.$id.'/report/json')->assertOk()
            ->assertJsonPath('diagnostics.0.status', 'pass')->assertJsonPath('diagnostics.0.checks.0.status', 'pass');
        $this->assertStringContainsString('[Pass] Memory', ModuleDiagnostics::format($row->report, self::SERIAL, null));
    }

    public function test_an_extended_storage_pass_requires_known_wear_even_when_reads_succeed(): void
    {
        $id = $this->extendedReport("emmc_sample=passed\nread_status=passed\nread_us=800000\npre_eol_info=0x01");
        $report = UsbDiagnosticReport::findOrFail($id)->report;
        foreach ([null, '0x00 0x00'] as $wear) {
            $report['facts']['life_time'] = $wear;
            $result = ModuleDiagnostics::summary($report);
            $checks = array_column($result['checks'], null, 'group');
            $this->assertSame('not_tested', $checks['storage']['status']);
            $this->assertStringContainsString('3 × 64 KiB read', $checks['storage']['value']);
            $this->assertSame('pass', $checks['read']['status']);
        }
        unset($report['facts']['sensor_profile']);
        $this->assertSame('pass', array_column(ModuleDiagnostics::summary($report)['checks'], 'status', 'group')['storage']);
    }

    public function test_only_confirmed_lite_without_media_can_skip_missing_storage_in_usb_diagnostics(): void
    {
        $id = $this->extendedReport("revision_code=d03140\nboard_revision_ext=80000000\nemmc=not_detected\nemmc_sample=skipped");
        $report = UsbDiagnosticReport::findOrFail($id)->report;
        unset($report['facts']['card_type']);
        $report['facts']['block'] = 'missing';
        $result = ModuleDiagnostics::summary($report);
        $this->assertSame('not_tested', array_column($result['checks'], 'status', 'group')['storage']);
        $this->assertSame('partial', $result['status']);
        $this->assertNotContains('storage_missing', array_column($result['issues'], 'code'));
        $report['facts']['emmc_sample'] = 'failed';
        $this->assertSame('fail', ModuleDiagnostics::summary($report)['status']);
        $report['facts']['emmc_sample'] = 'skipped';
        $report['facts']['board_revision_ext'] = '00000000';
        $this->assertSame('fail', ModuleDiagnostics::summary($report)['status']);
        $report['facts']['board_revision_ext'] = '80000000';
        $report['context'] = 'discovery';
        $this->assertContains('storage_missing', array_column(ModuleDiagnostics::summary($report)['issues'], 'code'));
    }

    public function test_usb_wear_limits_apply_even_to_a_successful_read_and_keep_the_worst_result(): void
    {
        $id = $this->extendedReport("emmc_sample=passed\nlife_time=0x08 0x04\npre_eol_info=0x02\n"
            ."read_status=passed\nread_us=800000\nthrottled=0x10000");
        $report = UsbDiagnosticReport::findOrFail($id)->report;
        $this->actingAs(User::factory()->create())->get('/diagnostics/'.$id)
            ->assertOk()->assertSee('Critical')->assertSee('1 critical')->assertSee('cmp-chip-critical')
            ->assertSee('eMMC life used 70-80%')->assertSee('80.0 MiB/s');
        $this->get('/diagnostics/'.$id.'/report/html')->assertOk()
            ->assertSeeHtml('<span class="cmp-chip cmp-chip-critical">Critical</span>')->assertSee('eMMC life used 70-80%');
        $this->get('/diagnostics/'.$id.'/report/json')->assertOk()
            ->assertJsonPath('diagnostics.0.status', 'critical')->assertJsonPath('diagnostics.0.checks.0.status', 'critical');
        $this->assertStringContainsString('[Critical] Storage', ModuleDiagnostics::format($report, self::SERIAL, null));
        $this->assertSame('emmc_wear', ModuleDiagnostics::summary($report)['issues'][0]['code']);

        foreach ([
            ['0x05', '0x01', 'pass'], ['0x06', '0x01', 'warning'], ['0x07', '0x01', 'warning'],
            ['0x08', '0x02', 'critical'], ['0x08', '0x03', 'fail'], ['0x09', '0x01', 'fail'],
            ['0x0a', '0x01', 'fail'], ['0x0b', '0x01', 'fail'],
        ] as [$band, $spares, $expected]) {
            $report['facts']['life_time'] = '0x01 '.$band;
            $report['facts']['pre_eol_info'] = $spares;
            $result = ModuleDiagnostics::summary($report);
            $checks = array_column($result['checks'], 'status', 'group');
            $this->assertSame($expected, $checks['storage'], $band);
            $this->assertSame('pass', $checks['read']);
            $this->assertSame($expected === 'pass' ? 'warning' : $expected, $result['status']);
        }
        $report['facts']['life_time'] = '0x08 0x00';
        $report['facts']['emmc_sample'] = 'failed';
        $result = ModuleDiagnostics::summary($report);
        $this->assertSame('fail', $result['status']);
        $this->assertSame('emmc_sample', $result['issues'][0]['code']);
        $this->assertSame(0, Cm::count());
    }

    public function test_disconnected_or_unavailable_checks_are_neutral_and_never_appear_as_passed(): void
    {
        $id = $this->extendedReport("eth_carrier=0\nram_sample=skipped\nemmc_sample=passed\nread_status=unavailable\n"
            ."life_time=0x01 0x00\npre_eol_info=0x01\n"
            ."pcie_count=1\npcie_1=abcd:1234 028000 Unknown x0\nthrottled=unknown");
        $result = ModuleDiagnostics::summary(UsbDiagnosticReport::findOrFail($id)->report);
        $this->assertSame('partial', $result['status']);
        $checks = array_column($result['checks'], 'status', 'group');
        foreach (['read', 'network', 'memory', 'pcie', 'power', 'wifi'] as $group)
            $this->assertSame('not_tested', $checks[$group], $group);
        $this->assertSame('pass', $checks['storage']);
        $this->actingAs(User::factory()->create())->get('/diagnostics/'.$id)
            ->assertOk()->assertSee('Partial')->assertSee('Not tested')->assertSee('6 not tested');
    }

    public function test_worst_check_wins_and_storage_comparison_is_counted_even_if_the_sample_passed(): void
    {
        $id = $this->extendedReport("ram_sample=passed\nram_mib=16\nemmc_sample=passed\neth_carrier=0\nthrottled=0x50000\ncompare=sha256");
        $row = UsbDiagnosticReport::findOrFail($id);
        $report = $row->report;
        $this->assertSame('warning', ModuleDiagnostics::summary($report)['status']);
        $this->actingAs(User::factory()->create())->get('/diagnostics/'.$id)->assertOk()->assertSee('Warning');
        foreach (ModuleDiagnostics::STORAGE_PARTS as $part => $name)
            $report['facts'][$part.'_before'] = $report['facts'][$part.'_after'] = str_repeat('a', 64);
        $report['facts']['boot1_after'] = str_repeat('b', 64);
        $result = ModuleDiagnostics::summary($report);
        $this->assertSame('fail', $result['status']);
        $checks = array_column($result['checks'], 'status', 'group');
        $this->assertSame('fail', $checks['storage']);
        $this->assertSame('warning', $checks['power']);
        $this->assertSame('pass', $checks['memory']);
        $this->assertSame('not_tested', $checks['network']);
        $this->assertStringContainsString('[Fail] Storage', ModuleDiagnostics::format($report, self::SERIAL, null));
    }

    public function test_export_includes_only_verified_format_digests_and_no_raw_issue_evidence(): void
    {
        $fields = "compare=sha256\neth_carrier=0\nemmc_sample=passed\n";
        $expected = [];
        foreach (ModuleDiagnostics::STORAGE_PARTS as $region => $label) {
            foreach (['before', 'after'] as $pass) {
                $key = $region.'_'.$pass;
                $expected[$key] = hash('sha256', $region);
                $fields .= $key.'='.$expected[$key]."\n";
            }
        }
        $id = $this->extendedReport($fields);
        $this->actingAs(User::factory()->create());
        $url = '/diagnostics/'.$id.'/report/';
        $json = $this->get($url.'json')->assertOk()->json('diagnostics.0');
        $this->assertSame('matched', $json['comparison']);
        foreach ($expected as $key => $hash) $this->assertSame($hash, $json['facts'][$key]);
        $this->get($url.'html')->assertOk()->assertSee($expected['boot0_after']);
        $row = UsbDiagnosticReport::findOrFail($id);
        $report = $row->report;
        $report['facts']['emmc_before'] = 'private-sentinel';
        $report['facts']['other_before'] = 'private-sentinel';
        $report['sections']['kernel'] = 'eth0 tx timeout private-sentinel';
        $row->update(['report' => $report]);
        $this->get($url.'json')->assertOk()->assertDontSee('private-sentinel')
            ->assertJsonPath('diagnostics.0.comparison', 'incomplete')
            ->assertJsonPath('diagnostics.0.status', 'warning');
    }

    public function test_extended_fields_are_ignored_on_regular_reports(): void
    {
        $report = ModuleDiagnostics::parse(str_replace('[kernel]', "sensor_profile=extended\nread_us=1250000\n"
            ."ram_mib=128\npcie_count=1\npcie_1=8086:2725 028000 5.0 x1\n[kernel]", $this->bytes($this->metadata())));
        $this->assertArrayNotHasKey('status', ModuleDiagnostics::summary($report));
        foreach (['sensor_profile', 'read_us', 'ram_mib', 'pcie_count', 'pcie_1'] as $name)
            $this->assertArrayNotHasKey($name, $report['facts']);
    }

    public function test_usb_waits_for_ethernet_and_does_not_duplicate_a_delivered_report()
    {
        $receiver = app(UsbDiagnostics::class);
        $this->assertSame('wait', $receiver->status($this->metadata(['age' => 89]))['action']);
        $this->assertSame('collect', $receiver->status($this->metadata())['action']);
        $cm = $this->cm();
        $m = $this->metadata(['token' => $cm->diagnostics_token, 'context' => 'startup']);
        $cm->update(['storage_diagnostics' => ModuleDiagnostics::parse($this->bytes($m), $cm) + ['source' => 'ethernet'], 'storage_diagnostics_at' => now()]);
        $this->assertSame('skip', $receiver->status($m)['action']);
        $this->assertSame('skip', $receiver->status($this->metadata(['token' => $cm->diagnostics_token, 'context' => 'idle', 'event_id' => '-']))['action']);
    }

    public function test_a_new_board_gets_a_report_without_becoming_a_provisioning_run()
    {
        $receiver = app(UsbDiagnostics::class);
        $m = $this->metadata();
        $result = $receiver->accept($this->input($m));
        $this->assertSame('stored', $result['action']);
        $this->assertSame(0, Cm::count());
        $row = UsbDiagnosticReport::sole();
        $this->assertSame(['usb', 'discovery'], [$row->report['source'], $row->report['context']]);
        $this->assertSame('ignored', $receiver->accept($this->input($m))['action']);
        $this->assertSame(1, UsbDiagnosticReport::count());
    }

    public function test_an_old_run_token_cannot_replace_the_current_run()
    {
        $cm = $this->cm();
        $m = $this->metadata(['token' => str_repeat('b', 40), 'context' => 'failure']);
        $this->assertSame('ignored', app(UsbDiagnostics::class)->accept($this->input($m))['action']);
        $this->assertNull($cm->fresh()->storage_diagnostics);
        $this->assertSame(0, UsbDiagnosticReport::count());
    }

    public function test_late_usb_diagnostics_refine_only_the_current_failed_attempt(): void
    {
        $cm = $this->cm();
        $cm->update(['provisioning_started_at' => now(), 'phase_detail' => 'Missing eMMC/SD card.']);
        $cm->production_attempt_id = \App\Models\ProductionAttempt::begin($cm, null);
        $cm->saveQuietly();
        $this->assertDatabaseHas('production_attempts', ['cause' => 'eMMC/SD not detected']);
        $m = $this->metadata(['token' => $cm->diagnostics_token, 'context' => 'failure']);
        $bytes = str_replace('block=present', 'block=missing', $this->bytes($m))."mmc0: Card stuck being busy! __mmc_poll_for_busy\n";
        $this->assertSame('stored', app(UsbDiagnostics::class)->accept($this->input($m, $bytes))['action']);
        $this->assertDatabaseHas('production_attempts', ['id' => $cm->production_attempt_id, 'outcome' => 'failed',
            'cause' => 'MMC busy at startup', 'confirmed_at' => null]);
    }

    public function test_current_run_fallback_changes_only_diagnostics_not_flash_progress_or_result()
    {
        $cm = $this->cm();
        $m = $this->metadata(['token' => $cm->diagnostics_token, 'context' => 'failure']);
        app(UsbDiagnostics::class)->accept($this->input($m));
        $after = $cm->fresh();
        $this->assertSame([$cm->phase, $cm->progress_bytes, $cm->timeline], [$after->phase, $after->progress_bytes, $after->timeline]);
        $this->assertSame('usb', $after->storage_diagnostics['source']);
        $this->assertStringNotContainsString($cm->diagnostics_token, json_encode(UsbDiagnosticReport::sole()->toArray()));
    }

    public function test_ethernet_arriving_during_the_usb_transfer_wins()
    {
        $cm = $this->cm();
        $m = $this->metadata(['token' => $cm->diagnostics_token, 'context' => 'startup']);
        $receiver = app(UsbDiagnostics::class);
        $this->assertSame('collect', $receiver->status($m)['action']);
        $cm->update(['storage_diagnostics' => ModuleDiagnostics::parse($this->bytes($m), $cm) + ['source' => 'ethernet'], 'storage_diagnostics_at' => now()]);
        $this->assertSame('ignored', $receiver->accept($this->input($m))['action']);
        $this->assertSame('ethernet', $cm->fresh()->storage_diagnostics['source']);
        $this->assertSame(0, UsbDiagnosticReport::count());
    }

    public function test_a_pre_registration_report_does_not_overwrite_a_previous_boots_cm_record()
    {
        $cm = $this->cm();
        app(UsbDiagnostics::class)->accept($this->input($this->metadata()));
        $this->assertSame(1, UsbDiagnosticReport::count());
        $this->assertNull($cm->fresh()->storage_diagnostics);
        $this->assertSame('failed', $cm->fresh()->phase);
    }

    public function test_usb_can_complete_a_timed_out_manual_request_after_network_heartbeats_stop()
    {
        $cm = $this->cm();
        $cm->update(['diagnostics_requested_at' => now()->subSeconds(95), 'polled_at' => now()->subMinutes(5)]);
        $m = $this->metadata(['token' => $cm->diagnostics_token, 'context' => 'idle', 'event_id' => '-']);
        $receiver = app(UsbDiagnostics::class);
        $decision = $receiver->status($m);
        $this->assertSame(['collect', 'manual'], [$decision['action'], $decision['context']]);
        $fresh = array_merge($m, ['event_id' => $decision['event_id'], 'context' => 'manual']);
        $receiver->accept($this->input($m, $this->bytes($fresh)));
        $this->assertNull($cm->fresh()->diagnostics_requested_at);
        $this->assertSame('manual', $cm->fresh()->storage_diagnostics['context']);
    }

    public function test_an_unanswered_manual_request_expires_for_usb_and_for_the_card()
    {
        $cm = $this->cm();
        $cm->update(['diagnostics_requested_at' => now()->subSeconds(ModuleDiagnostics::REQUEST_EXPIRES_SECONDS + 60), 'storage_diagnostics_at' => now()->subHour(),
            'storage_diagnostics' => ModuleDiagnostics::parse($this->bytes($this->metadata()), $cm) + ['source' => 'ethernet']]);
        $m = $this->metadata(['token' => $cm->diagnostics_token, 'context' => 'idle', 'event_id' => '-']);
        $this->assertSame('skip', app(UsbDiagnostics::class)->status($m)['action']);
        $this->actingAs(User::factory()->create());
        $this->get(route('cm', $cm->serial))->assertOk()->assertDontSee('No Ethernet snapshot arrived');
        $cm->update(['diagnostics_requested_at' => now()->subSeconds(ModuleDiagnostics::REQUEST_SECONDS + 30)]);
        $this->get(route('cm', $cm->serial))->assertOk()->assertSee('No Ethernet snapshot arrived');
    }

    public function test_mismatched_descriptors_boots_events_or_contexts_are_rejected()
    {
        $receiver = app(UsbDiagnostics::class);
        $m = $this->metadata();
        $bad = [
            $this->input($this->metadata(['descriptor_serial' => '1000000000000001'])),
            $this->input($m, str_replace(self::BOOT, self::EVENT, $this->bytes($m))),
            $this->input($m, str_replace(self::EVENT, self::BOOT, $this->bytes($m))),
            $this->input($m, str_replace('context=discovery', 'context=failure', $this->bytes($m))),
            $this->input($m, str_repeat('x', ModuleDiagnostics::MAX_BYTES + 1)),
        ];
        foreach ($bad as $input) {
            try { $receiver->accept($input); $this->fail('Untrusted identity accepted'); }
            catch (InvalidArgumentException $expected) {}
        }
        $this->assertSame(0, UsbDiagnosticReport::count());
        $this->assertSame(0, Cm::count());
    }

    public function test_usb_reports_require_login_and_can_be_viewed_and_exported_without_a_cm()
    {
        app(UsbDiagnostics::class)->accept($this->input($this->metadata()));
        $row = UsbDiagnosticReport::sole();
        $this->get('/diagnostics')->assertRedirect('/login');
        $this->actingAs(User::factory()->create())->get('/diagnostics/'.$row->id)->assertOk()
            ->assertSee(self::SERIAL)->assertSee('via USB')->assertSee('No provisioning record yet.');
        Livewire::test(Page::class)->call('download', $row->id)->assertFileDownloaded('usb-diagnostics-'.$row->id.'.txt');
        $this->assertSame(0, Cm::count());
    }

    public function test_observing_usb_does_not_contend_with_the_operation_lock_or_change_flash_state()
    {
        $cm = $this->cm();
        $m = $this->metadata(['token' => $cm->diagnostics_token, 'context' => 'failure']);
        $reply = \App\Services\ModuleOperationLock::run([$cm->serial], fn () => app(UsbDiagnostics::class)->accept($this->input($m)));
        $this->assertSame('stored', $reply['action']);
        $this->assertSame('failed', $cm->fresh()->phase);
    }

    public function test_a_late_usb_event_cannot_replace_a_newer_usb_snapshot_in_the_same_boot()
    {
        $cm = $this->cm();
        $m = $this->metadata(['token' => $cm->diagnostics_token, 'context' => 'failure', 'collected' => 100]);
        $new = $m; $new['event_id'] = self::BOOT;
        $report = ModuleDiagnostics::parse(str_replace('uptime_seconds=120', 'uptime_seconds=150', $this->bytes($new)), $cm);
        $cm->update(['storage_diagnostics' => $report + ['source' => 'usb'], 'storage_diagnostics_at' => now()]);
        $this->assertSame('skip', app(UsbDiagnostics::class)->status($m)['action']);
        $this->assertSame('ignored', app(UsbDiagnostics::class)->accept($this->input($m))['action']);
        $this->assertSame(self::BOOT, $cm->fresh()->storage_diagnostics['facts']['event_id']);
    }

}
