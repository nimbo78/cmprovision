<?php

namespace App\Support;

/** Decode the selected MMC's EXT_CSD. Never attribute an SD or USB target's facts to onboard storage. */
final class EmmcHealth
{
    public static function inventory(array $facts): array
    {
        if (($facts['card_type'] ?? '') !== 'MMC'
            || !preg_match('#^/dev/mmcblk[0-9]+$#D', $facts['target'] ?? ''))
            return [];

        $bucket = 0;
        if (preg_match('/^0x([0-9a-f]{2})\s+0x([0-9a-f]{2})$/iD', $facts['life_time'] ?? '', $m)) {
            foreach ([hexdec($m[1]), hexdec($m[2])] as $value)
                if ($value <= 11) $bucket = max($bucket, $value);
        }
        $reserve = match ($facts['pre_eol_info'] ?? '') {
            '0x01' => 'Normal', '0x02' => 'Warning', '0x03' => 'Urgent', default => null,
        };
        $level = match ($bucket) {
            0 => 'unknown', 9 => 'warning', 10, 11 => 'critical', default => 'normal',
        };
        $info = ['reserve' => $reserve, 'wear_level' => $level,
            'wear_warning' => in_array($level, ['warning', 'critical'], true) || in_array($reserve, ['Warning', 'Urgent'], true)];
        if ($bucket)
            $info['wear'] = $bucket === 11 ? '>100%' : sprintf('%d-%d%%', ($bucket - 1) * 10, $bucket * 10);

        // A part-family match is an inference. Neither lifetime counter encodes the cell technology.
        if (preg_match('/^0x0{0,6}15$/iD', $facts['manfid'] ?? '') && ($facts['card_name'] ?? '') === 'BJTD4R'
            && ($facts['emmc_sectors'] ?? '') === '61071360' && ($facts['emmc'] ?? '') === 'detected') {
            $info['emmc_chip'] = 'Samsung BJTD4R';
            $info['flash'] = 'MLC (inferred)';
        }
        return $info;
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
