<?php

namespace Tests\Feature;

use App\Http\Controllers\ScriptExecuteController;
use App\Models\Cm;
use App\Support\FailureAdvice;
use App\Support\ModuleDiagnostics;
use App\Support\ShortCause;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** What the front panel says went wrong, in two short lines at most: made from what the server already keeps */
class ShortCauseTest extends TestCase
{
    use RefreshDatabase;

    const NBSP = "\u{00A0}";

    protected function failed(string $detail, array $more = []): Cm
    {
        return Cm::create(array_merge(['serial' => '10000000aaaa0001', 'mac' => 'e4:5f:01:aa:00:01', 'phase' => 'failed',
            'phase_detail' => $detail], $more));
    }

    protected function steps(string ...$phases): array
    {
        return array_map(fn ($p) => ['phase' => $p, 'detail' => $p === 'postinstall' ? 'set hostname' : null,
            'at' => now()->toIso8601String()], [...$phases, 'failed']);
    }

    public function test_a_cut_download_names_its_curl_code()
    {
        $cm = $this->failed('Error during dd. Return code 1. Diagnosis: the connection to the provisioning server was closed '
            .'before the download finished (server timeout, network problem or server restart). Codes: curl 18.');

        $short = ShortCause::for($cm);

        $this->assertSame('Download cut (curl'.self::NBSP.'18)', $short['cause']);
        $this->assertSame('curl 18, exit 1', $short['code']);
        $this->assertStringStartsWith('The connection to the provisioning server was closed', $short['reason']);
        $this->assertStringNotContainsString('Codes', $short['reason']);
    }

    public function test_every_write_hint_has_a_short_cause()
    {
        foreach (ScriptExecuteController::WRITE_FAILURE_HINTS as $hint)
        {
            $cause = ShortCause::for($this->failed("Error during dd. Return code 1. Diagnosis: $hint."))['cause'];
            $this->assertNotSame('Writing image failed', $cause, $hint);
            $this->assertNotSame('Failed', $cause, $hint);
            Cm::query()->delete();
        }
    }

    public function test_short_causes_fit_two_panel_lines()
    {
        // only a failed image write carries a curl code
        $texts = [...ShortCause::catalogue(), ...array_map(fn ($c) => $c.' (curl'.self::NBSP.'56)', ShortCause::WRITES)];
        foreach ($texts as $text)
        {
            $this->assertLessThanOrEqual(40, mb_strlen($text), $text);
            $this->assertStringNotContainsString('...', $text);
        }
    }

    public function test_eeprom_failures()
    {
        $cases = ["flashrom v1.3\nNo EEPROM/flash device found.\n" => 'EEPROM not detected',
            "pieeprom.bin: FAILED\n" => 'EEPROM image mismatch',
            "curl: (7) Failed to connect\n" => 'EEPROM download failed',
            "Erasing and writing flash chip... FAILED!\n" => 'EEPROM flash failed'];
        foreach ($cases as $log => $cause)
        {
            $cm = $this->failed('Error during preinstall. Return code 1.', ['eeprom_result' => 'failed', 'pre_script_output' => $log]);
            $this->assertSame($cause, ShortCause::for($cm)['cause']);
            Cm::query()->delete();
        }
    }

    public function test_web_failure_only_uses_diagnostics_for_the_failed_step(): void
    {
        $cm = $this->failed('Error during preinstall. Return code 1.', [
            'eeprom_result' => 'written', 'pre_script_output' => "No EEPROM/flash device found.\n",
        ]);
        $this->assertSame('Pre-install script failed (code 1)', ShortCause::webFailure($cm)['label']);
        $cm->eeprom_result = 'failed';
        $cm->pre_script_output = 'pieeprom.bin: FAILED';
        $this->assertSame('EEPROM image mismatch', ShortCause::webFailure($cm)['label']);
        $cm->phase_detail = 'Error during postinstall. Return code 22.';
        $cm->post_script_output = "curl: (22) The requested URL returned error: 403\n";
        $this->assertSame('Post-install: HTTP 403', ShortCause::webFailure($cm)['label']);
        $cm->timeline = $this->steps('write', 'verify');
        $cm->phase_detail = 'Error during postinstall. Return code 1.';
        $this->assertSame('SHA256 mismatch after write', ShortCause::webFailure($cm)['label']);
        $cm->phase_detail = 'Custom failure in the project';
        $this->assertSame($cm->phase_detail, ShortCause::webFailure($cm)['label']);
        $this->assertSame('Verifying failed', ShortCause::for($cm)['cause']);
    }

    public function test_refusals_and_late_failures()
    {
        $cases = [
            ['Refused: no active project', [], 'No active project'],
            ['Refused: uncompressed SHA256 not computed yet', [], 'Image checksum not ready'],
            ['Refused: image size not dividable by sector size', [], 'Not a disk image'],
            ['Missing eMMC/SD card', [], 'eMMC/SD not detected'],
            ['Image does not fit in storage', [], 'Image larger than eMMC'],
            ['The new system did not start: the module came back to network boot', [], 'New OS did not boot'],
            [Cm::OS_NO_REPORT, [], 'No OS report in 15 min'],
            ['Interrupted: the module was booted over USB.', [], 'OS check interrupted by USB boot'],
            ['Operator marked the USB batch write as interrupted after the board stopped reporting.', ['timeline' => $this->steps('write')], 'USB write closed by operator'],
            ['USB Prep stopped before this board began writing.', [], 'USB stopped before write'],
            ['The USB board stopped reporting. Check its power and USB connection before retrying.', [], 'USB board stopped reporting'],
            ['Provisioning server error: View [scriptexecute.example] not found. (View: /private)', [], 'Server template missing'],
            ['OS check failed: 2 units failed', [], 'OS check failed'],
            ['Provisioning server error: exception', [], 'Server error'],
            ['Error during postinstall. Return code 1.', ['timeline' => $this->steps('write', 'verify')], 'SHA256 mismatch after write'],
            ['Error during postinstall. Return code 3.', ['timeline' => $this->steps('write', 'postinstall')], 'Post-install script failed (code 3)'],
            ['Error during preinstall. Return code 2.', [], 'Pre-install script failed (code 2)'],
            ['Something nobody expected', ['timeline' => $this->steps('write')], 'Writing image failed'],
            ['Something nobody expected', [], 'Failed'],
        ];
        foreach ($cases as [$detail, $more, $cause])
        {
            $this->assertSame($cause, ShortCause::for($this->failed($detail, $more))['cause'], $detail);
            Cm::query()->delete();
        }
    }

    public function test_only_missing_storage_with_matching_failure_evidence_is_called_busy(): void
    {
        $report = ModuleDiagnostics::parse("CMPROVISION_DIAGNOSTICS_V1\ncontext=failure\nserial=10000000aaaa0001\n"
            ."target=/dev/mmcblk0\nhost=mmc0\nblock=missing\n[kernel]\n[3.4] mmc0: Card stuck being busy!\n");
        $cm = $this->failed('Missing eMMC/SD card.', ['storage_diagnostics' => $report]);
        $this->assertSame('MMC busy at startup', ShortCause::for($cm)['cause']);
        $this->assertSame('MMC busy at startup', ShortCause::webFailure($cm)['label']);
        foreach ([['context' => 'manual'], ['context' => 'startup'], ['facts' => ['block' => 'present']],
            ['facts' => ['host' => 'mmc1']], ['facts' => ['target' => '/dev/mmcblk1']]] as $change) {
            $cm->storage_diagnostics = array_replace_recursive($report, $change);
            $this->assertSame('eMMC/SD not detected', ShortCause::for($cm)['cause']);
            $this->assertSame('Missing eMMC/SD card.', ShortCause::webFailure($cm)['label']);
        }
        $cm->storage_diagnostics = $report;
        $cm->phase_detail = 'Error during storage. Return code 1.';
        $this->assertSame('MMC busy at startup', ShortCause::for($cm)['cause']);
        $cm->phase_detail = 'Error during preinstall. Return code 1.';
        $cm->eeprom_result = 'failed';
        $cm->pre_script_output = 'No EEPROM/flash device found.';
        $this->assertSame('EEPROM not detected', ShortCause::for($cm)['cause']);
    }

    public function test_a_write_error_only_names_a_card_type_reported_for_the_failed_target(): void
    {
        $cm = $this->failed('Error during dd. Return code 1. Diagnosis: the storage device reported an I/O error.');
        $this->assertSame('Storage I/O error', ShortCause::for($cm)['cause']);
        foreach (['MMC' => 'eMMC I/O error', 'SD' => 'SD I/O error', '' => 'eMMC/SD I/O error'] as $type => $cause) {
            $cm->storage_diagnostics = ['context' => 'failure', 'facts' => ['target' => '/dev/mmcblk0', 'card_type' => $type]];
            $this->assertSame($cause, ShortCause::for($cm)['cause']);
        }
        $cm->storage_diagnostics = ['context' => 'failure', 'facts' => ['target' => '/dev/mmcblk1', 'card_type' => 'MMC']];
        $this->assertSame('Storage I/O error', ShortCause::for($cm)['cause']);
    }

    public function test_a_resumed_download_does_not_inherit_the_last_attempts_io_failure(): void
    {
        $cm = $this->failed('Error during dd. Return code 1. Diagnosis: the decompressor stopped accepting data. Codes: curl 23.', [
            'timeline' => [['phase' => 'write', 'at' => now()->timestamp, 'from' => 1048576], ['phase' => 'failed']],
            'storage_diagnostics_at' => now()->subMinute(),
            'storage_diagnostics' => ['context' => 'failure', 'facts' => ['target' => '/dev/mmcblk0', 'card_type' => 'MMC'],
                'sections' => ['kernel' => 'I/O error, dev mmcblk0, sector 5 op 0x1:(WRITE)']],
        ]);
        $this->assertSame("Decompressor stopped (curl\u{00a0}23)", ShortCause::for($cm)['cause']);
        $cm->storage_diagnostics_at = now()->addSecond();
        $this->assertSame("eMMC I/O error (curl\u{00a0}23)", ShortCause::for($cm)['cause']);
    }

    public function test_first_boot_failure_names_the_package_error_without_printing_the_log(): void
    {
        $cm = $this->failed('OS check failed: package install failed: apt-get exited 100', [
            'os_check_output' => "E: Internal Error, Pathname to install is not absolute 'private-name.deb'\n",
        ]);
        $this->assertSame('APT: invalid package path', ShortCause::for($cm)['cause']);
        $this->assertSame('apt 100', ShortCause::for($cm)['code']);
        $cm->os_check_output = null;
        $this->assertSame('Package install failed (apt 100)', ShortCause::for($cm)['cause']);
        $cm->phase_detail = 'OS check failed: package internal-name: SHA256 mismatch';
        $this->assertSame('Package checksum mismatch', ShortCause::for($cm)['cause']);
        $cm->phase_detail = 'OS check failed: package internal-name: download failed';
        $this->assertSame('Package download failed', ShortCause::for($cm)['cause']);
        $cm->phase_detail = "OS check failed: first boot script 'private' exited 1";
        $this->assertSame('First boot script failed', ShortCause::for($cm)['cause']);
        $cm->phase_detail = "OS check failed: first boot script 'private' timed out after 120 s";
        $this->assertSame('First boot script timed out', ShortCause::for($cm)['cause']);
    }

    public function test_postinstall_uses_the_terminal_http_error_not_a_previous_failed_attempt(): void
    {
        $cm = $this->failed('Error during postinstall. Return code 22.', [
            'timeline' => $this->steps('write', 'verify', 'postinstall'),
            'post_script_output' => "Verification successful!\ncurl: (22) The requested URL returned error: 403\n",
        ]);
        $this->assertSame('Post-install: HTTP 403', ShortCause::for($cm)['cause']);
        $this->assertStringContainsString('HTTP 403', FailureAdvice::for($cm)['advice']);
        $cm->post_script_output .= "Retry succeeded\nOther error\n";
        $this->assertSame('Post-install script failed (code 22)', ShortCause::for($cm)['cause']);
        $cm->phase_detail = 'Error during postinstall. Return code 2.';
        $cm->timeline = $this->steps('write', 'verify');
        $this->assertSame('SHA256 mismatch after write', ShortCause::for($cm)['cause']);
    }

    public function test_a_silent_module()
    {
        $cm = Cm::create(['serial' => '10000000aaaa0002', 'mac' => 'e4:5f:01:aa:00:02', 'phase' => 'write',
            'provisioning_started_at' => now()->subMinutes(10), 'progress_updated_at' => now()->subSeconds(360)]);

        $this->assertSame(['cause' => 'No report for 6 min', 'reason' => null, 'code' => null], ShortCause::for($cm));
    }

    public function test_a_running_or_finished_module_has_none()
    {
        $running = Cm::create(['serial' => '10000000aaaa0003', 'mac' => 'e4:5f:01:aa:00:03', 'phase' => 'write',
            'provisioning_started_at' => now()->subMinutes(1), 'progress_updated_at' => now()]);
        $done = Cm::create(['serial' => '10000000aaaa0004', 'mac' => 'e4:5f:01:aa:00:04', 'phase' => 'done']);

        $this->assertNull(ShortCause::for($running));
        $this->assertNull(ShortCause::for($done));
    }
}
