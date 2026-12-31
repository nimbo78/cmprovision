<?php

namespace App\Support;

/** Optional fields from the dedicated USB diagnostic ramdisk. */
final class SensorChecks
{
    public const FIELDS = ['sensor_profile', 'ram_mib', 'read_status', 'read_us', 'throttled_before',
        'wifi_sdio', 'pcie_count', 'pcie_1', 'pcie_2', 'pcie_3', 'pcie_4', 'pcie_5', 'pcie_6', 'pcie_7', 'pcie_8'];

    // Only classify known network controllers. Class 0280 alone does not identify a radio.
    private const RADIOS = [
        '8086:2723' => 'Intel AX200', '8086:2725' => 'Intel AX210', '8086:272b' => 'Intel BE200 family',
        '14c3:7961' => 'MediaTek MT7921', '14c3:7922' => 'MediaTek MT7922', '14c3:0616' => 'MediaTek MT7922',
        '14c3:7925' => 'MediaTek MT7925', '17cb:1107' => 'Qualcomm WCN7850 family',
    ];

    public static function normalize(array &$facts, bool $sensor): void
    {
        $extra = array_intersect_key($facts, array_flip(self::FIELDS));
        $facts = array_diff_key($facts, $extra);
        unset($facts['emmc_read_mib_s']); // Always derive speed from the fixed read length and elapsed time.
        if (!$sensor || ($extra['sensor_profile'] ?? '') !== 'extended') return;

        $facts['sensor_profile'] = 'extended';
        if (in_array($extra['ram_mib'] ?? '', ['8', '16', '32', '64', '128'], true)) {
            $facts['ram_mib'] = $extra['ram_mib'];
        } elseif ($facts['ram_sample'] === 'passed') {
            $facts['ram_sample'] = 'unavailable';
        }
        $status = $extra['read_status'] ?? '';
        $facts['read_status'] = 'unavailable';
        if ($facts['emmc_sample'] === 'passed') {
            if ($status === 'passed' && preg_match('/^[1-9]\d{0,7}$/D', $extra['read_us'] ?? '')
                && $extra['read_us'] <= 30000000 && $extra['read_us'] >= 10000) {
                $facts['read_us'] = $extra['read_us'];
                $facts['emmc_read_mib_s'] = number_format(64_000_000 / (int) $extra['read_us'], 1, '.', '');
                $facts['read_status'] = 'passed';
            } elseif (in_array($status, ['skipped', 'failed'], true)) {
                $facts['read_status'] = $status;
            }
        }
        if (preg_match('/^0x[0-9a-f]{1,8}$/iD', $extra['throttled_before'] ?? ''))
            $facts['throttled_before'] = $extra['throttled_before'];
        if (preg_match('/^[0-9a-f]{4}:[0-9a-f]{4}$/D', $extra['wifi_sdio'] ?? ''))
            $facts['wifi_sdio'] = $extra['wifi_sdio'];
        if (!preg_match('/^[0-8]$/D', $extra['pcie_count'] ?? '')) return;
        $facts['pcie_count'] = $extra['pcie_count'];
        for ($i = 1; $i <= (int) $facts['pcie_count']; ++$i) {
            $line = $extra['pcie_'.$i] ?? '';
            if (preg_match('/^[0-9a-f]{4}:[0-9a-f]{4} [0-9a-f]{6} (?:\d{1,3}(?:\.\d)?|Unknown|) x\d{0,2}$/D', $line))
                $facts['pcie_'.$i] = $line;
        }
    }

    /** @return array{pcie: bool, wifi: bool} Evidence for detection checks, independent of the display text. */
    public static function details(array $facts, array &$values): array
    {
        $values['read'] = ['eMMC · direct read', match ($facts['read_status'] ?? '') {
            'passed' => $facts['emmc_read_mib_s'].' MiB/s · 64 MiB sequential',
            'failed' => 'Read failed', 'skipped' => 'Read skipped', default => 'Speed unavailable',
        }];
        $values['memory'][1] .= match ($facts['ram_sample']) {
            'passed' => ' · '.$facts['ram_mib'].' MiB passed · 4 patterns',
            'failed' => ' · RAM mismatch', 'skipped' => ' · RAM check skipped', default => ' · RAM check unavailable',
        };
        $devices = $radios = [];
        if (isset($facts['wifi_sdio'])) $radios[] = 'SDIO '.$facts['wifi_sdio'];
        $count = (int) ($facts['pcie_count'] ?? -1);
        $linked = $count > 0;
        for ($i = 1; $i <= $count; ++$i) {
            if (!isset($facts['pcie_'.$i])) {
                $linked = false;
                $devices[] = 'Endpoint details unavailable';
                continue;
            }
            [$id, $class, $speed, $width] = explode(' ', $facts['pcie_'.$i]);
            $hasLink = is_numeric($speed) && (float) $speed > 0 && (int) substr($width, 1) > 0;
            $linked = $linked && $hasLink;
            $link = $hasLink ? $speed.' GT/s ×'.substr($width, 1) : 'link not reported';
            $devices[] = $id.' · '.$link;
            if ($class === '028000' && isset(self::RADIOS[$id])) $radios[] = self::RADIOS[$id].' (PCIe)';
        }
        $values['pcie'] = ['PCIe', $devices ? implode(' / ', $devices)
            : ($count === 0 ? 'No endpoint detected' : 'Bus unavailable')];
        if ($facts['wifi_phy'] === 'detected') $radios[] = 'Wi-Fi radio detected';
        elseif ($radios) $radios[] = 'No radio interface exposed';
        $values['wifi'] = ['Wi-Fi detection', $radios ? implode(' · ', $radios).' · RF not tested' : 'No confirmed radio · check driver support'];
        if ($facts['ethernet'] === 'present') {
            if ($facts['eth_carrier'] === '0') $values['network'][1] .= ' · cable optional';
            if ($facts['eth_rx_errors'] !== '' && $facts['eth_tx_errors'] !== '')
                $values['network'][1] .= ' · RX/TX errors '.$facts['eth_rx_errors'].'/'.$facts['eth_tx_errors'];
        }
        $before = $facts['throttled_before'] ?? null;
        $after = $facts['throttled'];
        $power = match (true) {
            $after !== 'unknown' && (hexdec($after) & 1) !== 0 => 'Undervoltage now',
            $before !== null && (hexdec($before) & 0x10001) !== 0 => 'Undervoltage before checks',
            $after === 'unknown' => 'Power flags unavailable',
            (hexdec($after) & 0x10000) !== 0 => $before === null ? 'Undervoltage since boot' : 'Undervoltage during checks',
            default => 'No undervoltage reported',
        };
        $values['power'][1] = $power.' · '.$values['power'][1];
        if ($before !== null) $values['power'][1] .= ' · initial flags '.$before;
        return ['pcie' => $linked, 'wifi' => (bool) $radios];
    }
}
