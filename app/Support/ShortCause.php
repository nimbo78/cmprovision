<?php

namespace App\Support;

use App\Models\Cm;
use Illuminate\Support\Str;

/* What went wrong with a module in two short lines at most, for the front panel's lists ("Download cut (curl 18)"), with
   the full reason and the exit codes for its card. Made only from what the server keeps (the failure reason, the timeline,
   the module diagnostics and script logs). Only known messages and numeric codes go into new labels. */
class ShortCause
{
    /* keeps a code with its word when the panel wraps the line */
    const NBSP = "\u{00A0}";

    /* The diagnoses of a failed image write (ScriptExecuteController::WRITE_FAILURE_HINTS), by their first words */
    const WRITES = [
        'the storage was written after' => 'Storage overwritten',
        'the image file on the server is shorter' => 'Image file truncated',
        'the first MiB of the pieces copy' => 'Pieces copy damaged',
        'the provisioning server sent nothing' => 'No data from server 10 min',
        'the server answered with an error' => 'Image gone from server',
        'the server would not send the rest' => 'Server refused resume',
        'the connection to the provisioning server was closed' => 'Download cut',
        'the module could not reach' => 'Server unreachable',
        'the decompressor stopped' => 'Decompressor stopped',
        'the provisioning server name' => 'Server name unknown',
        'the downloaded data is not a valid' => 'Not a valid image',
        'the compressed image is truncated' => 'Image data corrupted',
        'the storage device could not be written' => 'Storage not writable',
        'the storage device reported an I/O error' => 'Storage I/O error',
        'the image writer (dd) cannot run' => 'dd: bad executable format',
    ];

    /* What the server answers when it refuses a module at the start (FailureAdvice::REFUSALS) */
    const REFUSALS = [
        'no active project' => 'No active project',
        'uncompressed SHA256 not computed yet' => 'Image checksum not ready',
        'not dividable by sector size' => 'Not a disk image',
        'Missing eMMC/SD card' => 'eMMC/SD not detected',
        'Image does not fit in storage' => 'Image larger than eMMC',
    ];

    /* A failed EEPROM flash by the output of flashrom and the flash script (ModuleDiagnostics::eepromFailure) */
    const EEPROM = [
        'no-spi' => 'EEPROM not detected',
        'mismatch' => 'EEPROM image mismatch',
        'download' => 'EEPROM download failed',
        'flash' => 'EEPROM flash failed',
    ];

    const LATE = [
        'The new system did not start' => 'New OS did not boot',
        Cm::OS_NO_REPORT => 'No OS report in 15 min',
        'Interrupted: the module was booted over USB' => 'OS check interrupted by USB boot',
        'Operator marked the USB batch write as interrupted' => 'USB write closed by operator',
        'USB Prep stopped before this board began writing' => 'USB stopped before write',
        'The USB board stopped reporting' => 'USB board stopped reporting',
        'OS check failed' => 'OS check failed',
        'Provisioning server error' => 'Server error',
    ];

    const PATTERNS = [
        '/^OS check failed: package .+: SHA256 mismatch$/D' => 'Package checksum mismatch',
        '/^OS check failed: package .+: download failed$/D' => 'Package download failed',
        "/^OS check failed: first boot script '.+' timed out after \d+ s$/D" => 'First boot script timed out',
        "/^OS check failed: first boot script '.+' exited \d+$/D" => 'First boot script failed',
        '/^Provisioning server error: View \[scriptexecute\.[\w.-]+] not found\./' => 'Server template missing',
    ];

    /** Keep informative messages intact. Replace generic step errors in lists, retaining the detail for hover. */
    public static function webFailure(Cm $cm): array
    {
        $detail = ModuleDiagnostics::failureDetail($cm);
        $eeprom = ModuleDiagnostics::eepromFailure($cm);
        if ($eeprom === 'no-spi')
            return ['label' => 'SPI flash not detected (flashrom)', 'detail' => FailureAdvice::NO_SPI_FLASH.'. '.$detail];

        $diagnosis = self::diagnose($cm, $detail, $eeprom);
        return ['label' => $diagnosis['cause'] ?? $detail, 'detail' => $detail];
    }

    /* ['cause' => short text, 'reason' => the full reason or null, 'code' => "curl 18, exit 1" or null] for a failed or
       silent module, null for one that works normally or finished */
    public static function for(Cm $cm): ?array
    {
        if ($cm->phase !== 'failed')
        {
            $silent = $cm->silentFor();
            return $silent === null ? null : ['cause' => 'No report for '.intdiv($silent, 60).' min', 'reason' => null, 'code' => null];
        }

        $detail = ModuleDiagnostics::failureDetail($cm);
        $diagnosis = self::diagnose($cm, $detail, ModuleDiagnostics::eepromFailure($cm));
        $diagnosis['cause'] ??= self::known($detail) ?? self::stepFailed($cm) ?? 'Failed';
        return $diagnosis;
    }

    /** A null cause leaves the original message in the web UI and a bounded fallback on the panels. */
    private static function diagnose(Cm $cm, string $detail, ?string $eeprom): array
    {
        $exit = preg_match('/Return code (\d+)/', $detail, $m) ? (int) $m[1] : null;
        $cause = $reason = $codes = null;

        if (Str::startsWith($detail, 'Error during dd'))
        {
            $cause = self::stepFailed($cm) ?? 'Writing image failed';
            if (preg_match('/Diagnosis: (.*?)\.?(?: Codes: ([^.]*)\.)?$/s', $detail, $m))
            {
                $reason = Str::ucfirst($m[1]).'.';
                foreach (self::WRITES as $start => $short)
                    if (Str::startsWith($m[1], $start))
                    {
                        $cause = $short;
                        break;
                    }
            }
            if ($cause === 'Storage I/O error') {
                $facts = ModuleDiagnostics::failureReport($cm)['facts'] ?? [];
                if (preg_match('#^/dev/mmcblk[0-9]+$#D', $facts['target'] ?? ''))
                    $cause = match ($facts['card_type'] ?? '') {
                        'MMC' => 'eMMC I/O error',
                        'SD' => 'SD I/O error',
                        default => 'eMMC/SD I/O error',
                    };
            }
            $codes = preg_match('/ Codes: ([^.]*)\.$/', $detail, $m) ? $m[1] : null;
            if ($codes)
                $cause .= ' ('.str_replace(' ', self::NBSP, $codes).')';
        }
        elseif (Str::startsWith($detail, 'Error during preinstall'))
            $cause = self::EEPROM[$eeprom] ?? 'Pre-install script failed (code '.($exit ?? '?').')';
        elseif ($status = ModuleDiagnostics::postinstallHttpStatus($cm))
            $cause = "Post-install: HTTP $status";
        elseif (Str::startsWith($detail, 'Error during postinstall'))
        {
            $step = self::lastStep($cm);
            $cause = ($step['phase'] ?? null) === 'verify' ? 'SHA256 mismatch after write'
                : (($step['detail'] ?? null) === 'Installing the OS check' ? 'OS check install failed'
                    : 'Post-install script failed (code '.($exit ?? '?').')');
        }
        elseif (Str::startsWith($detail, ['Missing eMMC/SD card', 'Error during storage']))
        {
            $report = ModuleDiagnostics::failureReport($cm);
            $missing = ($report['facts']['block'] ?? '') === 'missing';
            if ($missing && ModuleDiagnostics::busyLine($report) !== null)
                $cause = 'MMC busy at startup';
            elseif (Str::startsWith($detail, 'Error during storage'))
                $cause = $missing ? 'Storage not detected' : 'Storage check failed';
        }
        elseif (preg_match('/^OS check failed: package install failed: apt-get exited (\d{1,3})$/D', $detail, $m))
        {
            $codes = 'apt '.$m[1];
            $cause = preg_match('/^E: .*Pathname to install is not absolute\b/m', (string) $cm->os_check_output)
                ? 'APT: invalid package path' : "Package install failed ($codes)";
        }
        $code = implode(', ', array_filter([$codes, $exit !== null ? "exit $exit" : null]));
        return ['cause' => $cause, 'reason' => $reason, 'code' => $code !== '' ? $code : null];
    }

    /* The step to show by the percent: where a failed module stopped ("Writing image"), the current step of the others */
    public static function step(Cm $cm): string
    {
        if ($cm->phase !== 'failed')
            return $cm->phaseLabel();
        $step = self::lastStep($cm);
        return $step ? (Cm::PHASE_LABELS[$step['phase']] ?? $step['phase']) : 'Failed';
    }

    /* Every short text the panel may show, for the test that they fit its lines */
    public static function catalogue(): array
    {
        return [...array_values(self::WRITES), ...array_values(self::REFUSALS), ...array_values(self::EEPROM),
            ...array_values(self::LATE), 'Pre-install script failed (code 255)',
            'Post-install script failed (code 255)', 'SHA256 mismatch after write', 'OS check install failed',
            'eMMC I/O error', 'SD I/O error', 'eMMC/SD I/O error',
            'Storage check failed', 'MMC busy at startup', 'Storage not detected', 'Post-install: HTTP 403',
            'APT: invalid package path', 'Package install failed (apt 100)', ...array_values(self::PATTERNS),
            'No report for 999 min', 'Writing image failed', 'Checking the OS failed', 'Failed'];
    }

    protected static function known(string $detail): ?string
    {
        foreach (self::PATTERNS as $pattern => $short)
            if (preg_match($pattern, $detail))
                return $short;
        foreach (self::REFUSALS + self::LATE as $text => $short)
            if (Str::contains($detail, $text))
                return $short;
        return null;
    }

    /* The timeline entry the module was in when it failed (the one before the final 'failed') */
    protected static function lastStep(Cm $cm): ?array
    {
        $entries = array_values($cm->timeline ?: []);
        $count = count($entries);
        return $count >= 2 && $entries[$count - 1]['phase'] === 'failed' ? $entries[$count - 2] : null;
    }

    protected static function stepFailed(Cm $cm): ?string
    {
        $step = self::lastStep($cm);
        return $step ? (Cm::PHASE_LABELS[$step['phase']] ?? $step['phase']).' failed' : null;
    }
}
