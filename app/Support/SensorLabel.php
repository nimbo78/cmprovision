<?php

namespace App\Support;

use App\Models\Cm;

/** Only bounded inventory facts and short, curated causes leave the application. */
final class SensorLabel
{
    public static function kinds(Cm $cm): array
    {
        if ($cm->netBoxSerial() === '') return [];
        if ($cm->phase === 'failed') return ['fault'];
        return $cm->phase === 'done' && !$cm->usb_prep_at ? ['case', 'box'] : [];
    }

    public static function run(Cm $cm): string
    {
        return hash('sha256', implode('|', [$cm->getKey(), $cm->serial, $cm->mac, $cm->project_id,
            $cm->stationSetupGeneration(), $cm->provisioning_started_at?->getTimestamp()]));
    }

    public static function fingerprint(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }

    public static function data(Cm $cm, string $kind): array
    {
        if (!in_array($kind, self::kinds($cm), true))
            throw new \DomainException('This result cannot be printed. Refresh the module list.');

        $id = $cm->netBoxSerial();
        $hostname = trim((string) $cm->hostname);
        // USB boot skips the first OS report. Predict the stock WLAN Pi name for the
        // label only, using the image recorded for this run, never the active project.
        if ($kind !== 'fault' && $hostname === '' && $cm->os_check === 'skipped'
            && preg_match('/\Awlanpi-os(?:-\d[a-z0-9._-]*)?\.img(?:\.(?:gz|xz|bz2))?\z/i', (string) $cm->image_filename)) {
            $hostname = 'wlanpi-'.substr($id, -3);
        }
        $data = ['kind' => $kind, 'id' => $id,
            'host' => preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,63}\z/', $hostname) ? $hostname : 'WLAN Pi'];
        if ($kind === 'fault') return $data + self::fault($cm);
        if ($kind !== 'box') return $data;

        $hw = ModuleHardware::forModule($cm);
        $spec = [];
        if (preg_match('/^(?:Raspberry Pi )?(?:Compute Module |CM)([45](?: Lite)?)$/iD', $hw['model'], $match))
            $spec[] = 'CM'.$match[1];
        if (preg_match('/^[0-9.]+ GiB$/D', $hw['ram'])) $spec[] = $hw['ram'].' RAM';
        if (preg_match('/^([0-9]+(?:\.[0-9]+)? GB) \(detected\)$/D', $hw['emmc'], $match))
            $spec[] = $match[1].' eMMC';
        elseif ($hw['emmc'] === 'Not fitted (Lite)') $spec[] = 'No eMMC';

        return $data + ['spec' => $spec];
    }

    private static function fault(Cm $cm): array
    {
        // Do not put script output, package paths, IPs or arbitrary report text on a physical asset.
        $short = ShortCause::for($cm);
        $cause = str_replace("\u{00a0}", ' ', $short['cause']);
        $cause = preg_replace('/ \(.*$/', '', $cause);
        $allowed = array_map(fn ($entry) => preg_replace('/ \(.*$/', '', $entry), ShortCause::catalogue());
        foreach (Cm::PHASE_LABELS as $phase) $allowed[] = $phase.' failed';
        if (!in_array($cause, $allowed, true) && !preg_match('/^Post-install: HTTP [0-9]{3}$/D', $cause))
            $cause = 'Failed';
        if (ModuleDiagnostics::eepromFailure($cm) === 'no-spi') $cause = 'SPI flash not detected';
        $icon = match (true) {
            (bool) preg_match('/^(SPI flash|EEPROM)/', $cause) => 'chip',
            (bool) preg_match('/^(Image larger|Image file|Image data|Image checksum|Not a (disk|valid)|Pieces copy|Decompressor|dd:)/', $cause) => 'image',
            (bool) preg_match('/^(Storage|MMC |eMMC|SD )/', $cause) => 'storage',
            (bool) preg_match('/(checksum mismatch|SHA256|Verifying)/', $cause) => 'verify',
            (bool) preg_match('/(USB|interrupted)/i', $cause) => 'usb',
            (bool) preg_match('/(server|download|HTTP|No data from)/i', $cause) => 'network',
            (bool) preg_match('/(boot|OS |APT:|Package |install|script)/i', $cause) => 'system',
            default => 'warning',
        };
        $code = preg_match('/\b(curl|exit|apt) (\d{1,3})\b/', $short['code'] ?? '', $match) ? $match[0] : '';
        return ['icon' => $icon, 'cause' => $cause === 'Failed' ? 'Check module log' : $cause, 'code' => $code];
    }
}
