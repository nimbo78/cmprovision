<?php

namespace App\Support;

/** Decode the selected MMC's EXT_CSD. Never attribute an SD or USB target's facts to onboard storage. */
final class EmmcHealth
{
    // EXT_CSD reports ranges of life consumed, starting with 0x01 for 0-10%.
    private const BANDS = [1 => '0-10%', '10-20%', '20-30%', '30-40%', '40-50%',
        '50-60%', '60-70%', '70-80%', '80-90%', '90-100%', '>100%'];

    public static function inventory(array $facts): array
    {
        if (($facts['card_type'] ?? '') !== 'MMC'
            || !preg_match('#^/dev/mmcblk[0-9]+$#D', $facts['target'] ?? ''))
            return [];

        $bucket = 0;
        if (preg_match('/^0x([0-9a-f]{2})\s+0x([0-9a-f]{2})$/iD', $facts['life_time'] ?? '', $m)) {
            foreach ([hexdec($m[1]), hexdec($m[2])] as $value)
                if (isset(self::BANDS[$value])) $bucket = max($bucket, $value);
        }
        $reserve = match ($facts['pre_eol_info'] ?? '') {
            '0x01' => 'Normal', '0x02' => 'Warning', '0x03' => 'Urgent', default => null,
        };
        $info = ['reserve' => $reserve];
        if ($bucket)
            $info['wear'] = self::BANDS[$bucket];

        // A part-family match is an inference. Neither lifetime counter encodes the cell technology.
        if (preg_match('/^0x0{0,6}15$/iD', $facts['manfid'] ?? '') && ($facts['card_name'] ?? '') === 'BJTD4R'
            && ($facts['emmc_sectors'] ?? '') === '61071360' && ($facts['emmc'] ?? '') === 'detected') {
            $info['emmc_chip'] = 'Samsung BJTD4R';
            $info['flash'] = 'MLC (inferred)';
        }
        return self::grade($info);
    }

    /** Re-evaluate saved readings too. The snapshot can predate today's thresholds. */
    public static function grade(array $info): array
    {
        $band = array_search($info['wear'] ?? null, self::BANDS, true);
        $info['wear_level'] = match ($band) {
            false => 'unknown',
            6, 7 => 'warning',
            8 => 'high',
            9, 10, 11 => 'critical',
            default => 'normal',
        };
        $info['wear_warning'] = in_array(self::status($info), ['warning', 'critical', 'fail'], true);
        return $info;
    }

    /** Keep the existing red hardware level for API/display clients. Spares can escalate the result. */
    public static function status(array $hardware): string
    {
        $level = $hardware['wear_level'] ?? 'unknown';
        $reserve = $hardware['reserve'] ?? null;
        return match (true) {
            $level === 'critical' || $reserve === 'Urgent' => 'fail',
            $level === 'high' => 'critical',
            $level === 'warning' || $reserve === 'Warning' => 'warning',
            $level === 'normal' => 'pass',
            default => 'not_tested',
        };
    }

    /** A disappearing card can no longer supply EXT_CSD. Keep the earlier estimate separate from the raw failure. */
    public static function retain(array $report, ?array $previous): array
    {
        $now = $report['facts'];
        $old = $previous['facts'] ?? [];
        if ($report['context'] !== 'failure' || empty($now['boot_id']) || ($now['block'] ?? '') !== 'missing'
            || ($old['boot_id'] ?? '') !== $now['boot_id'] || ($old['serial'] ?? '') !== $now['serial']
            || ($old['target'] ?? '') !== $now['target']
            || !empty($now['card_type']) || !empty($now['cid']))
            return $report;

        $prior = $previous['prior_emmc'] ?? self::inventory($old);
        if (isset($prior['wear']) || isset($prior['reserve']))
            $report['prior_emmc'] = $prior;
        return $report;
    }
}
