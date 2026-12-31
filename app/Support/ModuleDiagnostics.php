<?php

namespace App\Support;

use App\Models\Cm;
use InvalidArgumentException;

/* A bounded snapshot of the utility OS, never a verdict that a physical component is dead.
   The format contains only whitelisted facts and selected kernel output, not project scripts or credentials. */
class ModuleDiagnostics
{
    const MAX_BYTES = 32768;
    const REQUEST_SECONDS = 90;
    /* A request nobody answered stops counting: the card stops warning about it and USB no longer collects for it. */
    const REQUEST_EXPIRES_SECONDS = 900;
    const FACTS = ['serial', 'kernel', 'model', 'revision_code', 'board_revision_ext', 'emmc', 'emmc_sectors', 'target', 'block', 'controller', 'host', 'card_type',
        'card_name', 'cid', 'csd', 'manfid', 'oemid', 'fwrev', 'life_time', 'pre_eol_info', 'sectors', 'readonly', 'throttled',
        'boot_id', 'event_id', 'mac', 'network_stage', 'last_http_code', 'last_curl_exit',
        'architecture', 'utility_os', 'boot_mode', 'bootloader_version', 'temperature_mc', 'thermal_sensor', 'thermal_trip_mc',
        'mem_total_kb', 'mem_available_kb', 'uptime_seconds', 'ethernet', 'eth_carrier', 'eth_operstate', 'eth_speed_mbps',
        'eth_duplex', 'eth_rx_errors', 'eth_tx_errors', 'eth_rx_dropped', 'eth_tx_dropped',
        'ram_sample', 'emmc_sample', 'wifi_phy', 'compare', 'emmc_read_mib_s', ...SensorChecks::FIELDS];
    const STORAGE_PARTS = ['emmc' => 'eMMC', 'boot0' => 'boot0', 'boot1' => 'boot1', 'eeprom' => 'EEPROM'];
    const CONTEXTS = ['discovery', 'startup', 'failure', 'complete', 'manual', 'sensor'];

    public static function parse(string $text, ?Cm $cm = null): array
    {
        if (strlen($text) > self::MAX_BYTES)
            throw new InvalidArgumentException('Diagnostics exceed the size limit.');
        $text = str_replace("\r", '', mb_scrub($text, 'UTF-8'));
        $text = preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', '', $text);
        $lines = explode("\n", $text);
        if (array_shift($lines) !== 'CMPROVISION_DIAGNOSTICS_V1')
            throw new InvalidArgumentException('Unknown diagnostics format.');
        $facts = [];
        $context = '';
        $section = '';
        $sections = ['kernel' => '', 'partitions' => '', 'mmc_ios' => '', 'network' => ''];
        foreach ($lines as $line)
        {
            if (preg_match('/^\[([^]]+)\]$/', $line, $match))
            {
                $section = $match[1];
                continue;
            }
            if ($section !== '')
            {
                if (array_key_exists($section, $sections))
                    $sections[$section] .= mb_substr($line, 0, 240)."\n";
                continue;
            }
            if (!str_contains($line, '='))
                continue;
            [$key, $value] = explode('=', $line, 2);
            if ($key === 'context')
                $context = trim($value);
            elseif (in_array($key, self::FACTS, true) || preg_match('/^(emmc|boot0|boot1|eeprom)_(before|after)$/D', $key))
                $facts[$key] = mb_substr(trim($value), 0, 160);
        }
        if (!preg_match('/^[0-9a-f]{16}$/D', $facts['serial'] ?? '')
            || ($facts['serial'] ?? '') === str_repeat('0', 16)
            || ($cm && (($facts['serial'] ?? '') !== $cm->serial
                || ($facts['target'] ?? '') !== ($cm->provisioning_storage ?: '/dev/mmcblk0')))
            || (!$cm && !preg_match('#^/dev/(?:mmcblk[0-9]+|sd[a-z]+|nvme[0-9]+n[0-9]+)$#D', $facts['target'] ?? ''))
            || !in_array($context, self::CONTEXTS, true))
            throw new InvalidArgumentException('Diagnostics do not describe this run.');
        foreach (['boot_id', 'event_id'] as $key)
            if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $facts[$key] ?? ''))
                $facts[$key] = '';
        if (!preg_match('/^(?:[a-f0-9]{2}:){5}[a-f0-9]{2}$/Di', $facts['mac'] ?? ''))
            $facts['mac'] = '';
        else
            $facts['mac'] = strtolower($facts['mac']);
        if (!in_array($facts['network_stage'] ?? '', ['waiting_interface', 'waiting_link', 'dhcp', 'script_download', 'script_running', 'script_ended',
            'target_refused', 'storage_refused', 'transport_refused', 'diagnostics'], true))
            $facts['network_stage'] = '';
        if ($facts['network_stage'] === 'diagnostics' || $context === 'sensor') {
            if ($cm || $context !== 'sensor' || $facts['network_stage'] !== 'diagnostics' || $facts['target'] !== '/dev/mmcblk0')
                throw new InvalidArgumentException('A sensor check cannot belong to a provisioning run.');
            foreach (['ram_sample', 'emmc_sample'] as $field)
                if (!in_array($facts[$field] ?? '', ['passed', 'failed', 'skipped'], true)) $facts[$field] = 'unavailable';
            if ($facts['emmc_sample'] === 'passed' && (($facts['block'] ?? '') !== 'present' || ($facts['card_type'] ?? '') !== 'MMC'))
                $facts['emmc_sample'] = 'unavailable';
            if (($facts['wifi_phy'] ?? '') !== 'detected') $facts['wifi_phy'] = 'unknown';
        } else {
            unset($facts['ram_sample'], $facts['emmc_sample'], $facts['wifi_phy']);
        }
        SensorChecks::normalize($facts, $context === 'sensor');
        if ($context !== 'sensor' || ($facts['compare'] ?? '') !== 'sha256') unset($facts['compare']);
        foreach (self::STORAGE_PARTS as $part => $label) {
            foreach (['before', 'after'] as $stage) {
                $key = $part.'_'.$stage;
                if (!isset($facts['compare']) || !preg_match('/^[0-9a-f]{64}$/D', $facts[$key] ?? '')) unset($facts[$key]);
            }
        }
        foreach (['block', 'controller', 'ethernet'] as $key)
            if (!in_array($facts[$key] ?? '', ['present', 'missing', 'unknown'], true))
                $facts[$key] = 'unknown';
        if (!preg_match('/^0x[0-9a-f]{1,8}$/i', $facts['throttled'] ?? ''))
            $facts['throttled'] = 'unknown';
        // Missing, malformed and unsupported readings stay unknown, never zero/healthy.
        foreach (['last_http_code' => [0, 599], 'last_curl_exit' => [0, 255], 'temperature_mc' => [-40000, 200000], 'thermal_trip_mc' => [1, 200000],
            'mem_total_kb' => [1, 1000000000000], 'mem_available_kb' => [0, 1000000000000],
            'uptime_seconds' => [0, 10000000000], 'eth_speed_mbps' => [1, 1000000],
            'eth_rx_errors' => [0, PHP_INT_MAX], 'eth_tx_errors' => [0, PHP_INT_MAX],
            'eth_rx_dropped' => [0, PHP_INT_MAX], 'eth_tx_dropped' => [0, PHP_INT_MAX]] as $key => [$min, $max])
        {
            $value = $facts[$key] ?? '';
            $facts[$key] = preg_match('/^-?[0-9]{1,19}$/D', $value) && (float) $value >= $min && (float) $value <= $max ? $value : '';
        }
        if (!in_array($facts['eth_carrier'] ?? '', ['0', '1'], true))
            $facts['eth_carrier'] = '';
        foreach (['kernel' => 24576, 'partitions' => 2048, 'mmc_ios' => 2048, 'network' => 2048] as $key => $limit)
            $sections[$key] = mb_strcut(rtrim($sections[$key]), 0, $limit, 'UTF-8');
        return ['version' => 1, 'context' => $context, 'facts' => $facts, 'sections' => $sections];
    }

    /** Only the failure snapshot for this target can refine a provisioning error. */
    public static function failureReport(Cm $cm): ?array
    {
        $report = $cm->storage_diagnostics;
        if (($report['context'] ?? '') !== 'failure'
            || ($report['facts']['target'] ?? '') !== ($cm->provisioning_storage ?: '/dev/mmcblk0'))
            return null;

        // A resumed write keeps its previous snapshot until the new executor reports.
        foreach ($cm->timeline ?? [] as $step)
            if (isset($step['from'], $step['at']) && $step['at'] > ($cm->storage_diagnostics_at?->getTimestamp() ?? 0))
                return null;
        return $report;
    }

    /** Only interpret flashrom output when the EEPROM step itself failed. */
    public static function eepromFailure(Cm $cm): ?string
    {
        if ($cm->eeprom_result !== 'failed' || !str_starts_with((string) $cm->phase_detail, 'Error during preinstall'))
            return null;

        $log = (string) $cm->pre_script_output;
        return match (true) {
            str_contains($log, 'No EEPROM/flash device found') => 'no-spi',
            (bool) preg_match('/pieeprom\.bin: FAILED|did NOT match/', $log) => 'mismatch',
            (bool) preg_match('/curl: \(\d+\)/', $log) => 'download',
            default => 'flash',
        };
    }

    /** Ignore earlier requests that may have succeeded on retry and commands echoed by sh -v. */
    public static function postinstallHttpStatus(Cm $cm): ?string
    {
        if ($cm->phase_detail !== 'Error during postinstall. Return code 22.')
            return null;
        return preg_match('/^curl: \(22\) The requested URL returned error: ([45]\d\d)\s*\z/m', (string) $cm->post_script_output, $m)
            ? $m[1] : null;
    }

    // Older runs diagnosed a broken pipe before seeing dd's write error. Preserve the log and exit codes.
    public static function failureDetail(Cm $cm): string
    {
        $detail = (string) $cm->phase_detail;
        if (!str_starts_with($detail, 'Error during dd.') || !str_contains($detail, 'the decompressor stopped accepting data'))
            return $detail;
        $report = self::failureReport($cm);
        if (!$report)
            return $detail;
        $device = preg_quote(basename($report['facts']['target']), '/');
        if (!preg_match('/I\/O error(?: on|,) dev '.$device.'\b.*(?:\(WRITE\)|lost async page write)/mi', $report['sections']['kernel'] ?? ''))
            return $detail;
        return preg_replace('/the decompressor stopped accepting data[^.]*/', 'the storage device reported an I/O error during write', $detail);
    }

    /** Ignore messages from other controllers, including a separate SDIO Wi-Fi host. */
    public static function busyLine(array $report): ?string
    {
        $host = $report['facts']['host'] ?? '';
        if (!preg_match('/^mmc[0-9]+$/D', $host))
            return null;
        return preg_match('/^.*\b'.$host.': Card stuck being busy!.*$/m', $report['sections']['kernel'] ?? '', $match)
            ? trim($match[0]) : null;
    }

    public static function sensorCheck(array $report): bool
    {
        return ($report['source'] ?? '') === 'usb' && ($report['context'] ?? '') === 'sensor'
            && ($report['facts']['network_stage'] ?? '') === 'diagnostics';
    }

    public static function comparison(array $report): ?string
    {
        $facts = $report['facts'];
        if (!self::sensorCheck($report) || ($facts['compare'] ?? '') !== 'sha256') return null;
        $result = 'matched';
        foreach (self::STORAGE_PARTS as $part => $label) {
            $a = $facts[$part.'_before'] ?? '';
            $b = $facts[$part.'_after'] ?? '';
            if (!preg_match('/^[0-9a-f]{64}$/D', $a) || !preg_match('/^[0-9a-f]{64}$/D', $b)) {
                $result = 'incomplete';
            } elseif ($a !== $b) {
                return 'mismatch';
            }
        }
        return $result;
    }

    public static function summary(?array $report, ?string $onlyGroup = null): ?array
    {
        if (!$report)
            return null;
        $facts = $report['facts'];
        $kernel = $report['sections']['kernel'];
        $missing = $facts['block'] === 'missing';
        $sensor = self::sensorCheck($report);
        $liteWithoutMedia = $sensor && $missing && $facts['target'] === '/dev/mmcblk0'
            && ModuleHardware::fromFacts($facts)['emmc'] === ModuleHardware::EMMC_NOT_FITTED;
        $issues = [];
        $add = function ($code, $severity, $title, $advice, $evidence = '', $group = 'storage') use (&$issues) {
            $issues[] = compact('code', 'severity', 'title', 'advice', 'evidence', 'group');
        };
        $host = preg_match('/^mmc[0-9]+$/', $facts['host'] ?? '') ? $facts['host'] : null;
        if (($busy = self::busyLine($report)) !== null)
            $add('mmc_busy', $missing ? 'error' : 'warning', $missing ? 'MMC storage did not initialize' : 'MMC initialization errors were reported',
                'The MMC controller reports that the card stays busy. Fully power off the module, check its seating and power supply, '
                .'then compare with a known working module or card. This alone does not prove that the eMMC is faulty.', $busy);
        elseif ($missing && !$liteWithoutMedia)
            $add('storage_missing', 'error', 'Configured storage was not detected',
                'Check the storage path in the project. A CM4 Lite needs a microSD card; a CM4 with eMMC uses its on-module storage. '
                .'Fully power off before checking the card or module seating, then test with a stable power supply.', $facts['target']);
        preg_match_all('/^.*(?:I\/O error|recovery failed|mmc\d+:.*(?:error -\d+|timed out|timeout)).*$/mi', $kernel, $ioLines);
        $device = preg_quote(basename($facts['target']), '/');
        $devicePattern = '/\b(?:'.$device.'(?:p?[0-9]+)?'.($host ? '|'.preg_quote($host, '/') : '').')\b/';
        foreach ($ioLines[0] as $line)
        {
            if (preg_match($devicePattern, $line))
            {
                $add('storage_io', 'warning', 'Storage I/O errors were reported',
                    'Inspect the kernel output below. Check power and connections and compare with another module or card before attributing the error to a component.', trim($line));
                break;
            }
        }
        if (($facts['readonly'] ?? '') === '1')
            $add('read_only', 'error', 'Storage reports read-only',
                'The kernel reports this block device as read-only. Check card write protection and the device state before retrying a write.');
        $initialFlags = self::sensorCheck($report) ? hexdec($facts['throttled_before'] ?? '0') : 0;
        if ($facts['throttled'] !== 'unknown' || $initialFlags)
        {
            $flags = $facts['throttled'] === 'unknown' ? 0 : hexdec($facts['throttled']);
            $flags |= ($initialFlags & 0xf0000) | (($initialFlags & 0xf) << 16);
            if ($flags & 0x10001)
                $add('undervoltage', 'warning', ($flags & 1) ? 'Undervoltage is reported now' : 'Undervoltage was reported since boot',
                    'Check the power supply, cable and powered USB hub. These firmware flags do not measure the eMMC supply directly.', $facts['throttled'], 'power');
        }
        $temperature = self::reading($facts, 'temperature_mc');
        $trip = self::reading($facts, 'thermal_trip_mc');
        if ($temperature !== null && $trip !== null && $temperature >= $trip)
            $add('thermal_trip', 'warning', 'Temperature reached a reported thermal limit',
                'Check cooling, airflow and the workload. This compares the sensor with the lowest passive, hot or critical trip point reported by this kernel.',
                self::temperature($temperature).' / '.self::temperature($trip), 'power');
        if (($flags ?? 0) & 0x80008)
            $add('soft_temperature_limit', 'warning', ($flags & 8) ? 'Soft temperature limit is active' : 'Soft temperature limit occurred since boot',
                'The firmware reported a soft temperature limit. Check cooling and airflow; a historical flag does not mean the module is hot now.', $facts['throttled'], 'power');
        if (($flags ?? 0) & 0x60006)
            $add('throttling', 'warning', ($flags & 6) ? 'CPU performance is limited now' : 'CPU performance was limited since boot',
                'The firmware reported frequency capping or throttling. Check power and cooling together; these flags alone do not identify the cause.', $facts['throttled'], 'power');
        $total = self::reading($facts, 'mem_total_kb');
        $available = self::reading($facts, 'mem_available_kb');
        if ($total !== null && $available !== null && $available <= $total && $available / $total < 0.05)
            $add('memory_pressure', 'warning', 'Less than 5% of RAM is available',
                'This is a snapshot of memory pressure, not a physical RAM test. Inspect running scripts and their memory use before retrying.',
                self::memory($available).' available / '.self::memory($total).' total', 'memory');
        if (preg_match('/^.*(?:Out of memory: Killed process|oom-kill:|invoked oom-killer).*$/mi', $kernel, $match))
            $add('oom', 'warning', 'The kernel reported an out-of-memory event',
                'A process exhausted available memory during this boot. Inspect the workload; this message does not prove a defective RAM chip.', trim($match[0]), 'memory');
        $comparison = self::comparison($report);
        if ($comparison === 'mismatch')
            $add('storage_changed', 'error', 'Storage SHA-256 mismatch', 'Compare both reads in the USB report before using the board.');
        if ($comparison === 'incomplete')
            $add('storage_incomplete', 'warning', 'Incomplete storage comparison', 'At least one eMMC or EEPROM digest is missing. Check the USB report.');
        if ($sensor && ($facts['emmc_sample'] ?? '') === 'failed')
            $add('emmc_sample', 'error', 'eMMC sample read failed',
                'Check power and repeat the read with the module seated securely. A failed read does not identify the faulty component.');
        if ($sensor && ($facts['read_status'] ?? '') === 'failed')
            $add('emmc_read', 'error', 'eMMC direct read failed',
                'The sequential read did not complete. Check power and the kernel log before repeating the test.', '', 'read');
        if ($sensor && (self::reading($facts, 'eth_rx_errors') > 0 || self::reading($facts, 'eth_tx_errors') > 0))
            $add('ethernet_errors', 'warning', 'Ethernet errors reported',
                'Check the cable and switch port. Counters cover the current boot.', '', 'network');
        if ($sensor && ($facts['ram_sample'] ?? '') === 'failed')
            $add('ram_sample', 'error', 'RAM sample mismatch',
                'Repeat the memory check with stable power before setting the module aside.', '', 'memory');
        if (($facts['ethernet'] ?? '') === 'missing' || (!$sensor && ($facts['eth_carrier'] ?? '') === '0'))
            $add('ethernet_link', 'warning', ($facts['ethernet'] ?? '') === 'missing' ? 'eth0 was not detected' : 'Ethernet link was down at collection',
                ($facts['ethernet'] ?? '') === 'missing'
                    ? 'This utility OS did not expose eth0. Check interface naming and whether the image includes the Ethernet driver. This alone does not diagnose a faulty Ethernet controller.'
                    : 'Check the Ethernet cable and switch port. The uploaded snapshot can describe a link that has since recovered.', '', 'network');
        if (($facts['eth_duplex'] ?? '') === 'half')
            $add('ethernet_duplex', 'warning', 'Ethernet negotiated half duplex',
                'Check link negotiation and switch port settings. This is not a throughput test.', ($facts['eth_speed_mbps'] ?? '').' Mbps', 'network');
        if (preg_match('/^.*(?:NETDEV WATCHDOG:.*\beth0\b|\beth0\b.*(?:timed out|tx timeout)).*$/mi', $kernel, $match))
            $add('ethernet_timeout', 'warning', 'The kernel reported a network transmit timeout',
                'Inspect the interface, driver, power and switch port. Retain the report for comparison with another module.', trim($match[0]), 'network');
        if ($report['context'] === 'discovery' && in_array($facts['network_stage'] ?? '', ['dhcp', 'script_download'], true))
            $add('network_boot_wait', 'warning', $facts['network_stage'] === 'dhcp' ? 'DHCP has not completed' : 'The provisioning script has not been obtained',
                'Check DHCP/TFTP and HTTP service logs on the provisioner. This is the last boot stage recorded by the utility OS, not a hardware-failure verdict.',
                'stage='.$facts['network_stage'].'; HTTP='.($facts['last_http_code'] ?? 'not reported').'; curl='.($facts['last_curl_exit'] ?? 'not reported'), 'network');
        $health = EmmcHealth::inventory($facts);
        $wearStatus = EmmcHealth::status($health);
        if ($health['wear_warning'] ?? false) {
            $add('emmc_wear', $wearStatus === 'fail' ? 'error' : 'warning',
                'eMMC life used '.($health['wear'] ?? 'unknown').' · spare blocks '.($health['reserve'] ?? 'unknown'),
                match ($wearStatus) {
                    'fail' => 'Check the module before reuse. Estimated wear reached 80% or the spare-block reserve is urgent.',
                    'critical' => 'Estimated wear reached 70%. Plan a replacement before the 80% limit.',
                    default => 'Monitor wear and spare blocks. The warning starts at 50% used or a low spare-block reserve.',
                },
                'life_time='.($facts['life_time'] ?? 'not reported').'; pre_eol_info='.($facts['pre_eol_info'] ?? 'not reported'));
        }
        if ($onlyGroup !== null)
            $issues = array_values(array_filter($issues, fn ($issue) => $issue['group'] === $onlyGroup));
        $severity = collect($issues)->contains('severity', 'error') ? 'error' : ($issues ? 'warning' : 'info');
        if ($sensor)
            $issues = collect($issues)->sortBy(fn ($issue) => match (true) {
                $issue['severity'] === 'error' => 0,
                $issue['code'] === 'emmc_wear' && $wearStatus === 'critical' => 1,
                default => 2,
            })->values()->all();
        $summary = ['title' => $issues[0]['title'] ?? ($onlyGroup === 'storage' ? ($facts['block'] === 'present' ? 'Storage detected' : 'Storage status not reported') : 'No recognized warnings'),
            'severity' => $severity, 'issues' => $issues, 'checks' => self::checks($facts, $issues, $sensor, $comparison, $health, $liteWithoutMedia)];
        if ($sensor && $onlyGroup === null) {
            $counts = array_count_values(array_column($summary['checks'], 'status'));
            $summary['status'] = match (true) {
                isset($counts['fail']) => 'fail',
                isset($counts['critical']) => 'critical',
                isset($counts['warning']) => 'warning',
                isset($counts['not_tested']) => 'partial',
                default => 'pass',
            };
            $parts = [];
            foreach (['pass' => 'passed', 'warning' => 'warning', 'critical' => 'critical', 'fail' => 'failed', 'not_tested' => 'not tested'] as $status => $label) {
                if (!isset($counts[$status])) continue;
                if ($status === 'warning' && $counts[$status] > 1) $label .= 's';
                $parts[] = $counts[$status].' '.$label;
            }
            $summary['breakdown'] = implode(' · ', $parts);
        }
        return $summary;
    }

    protected static function reading(array $facts, string $key): ?float
    {
        return isset($facts[$key]) && $facts[$key] !== '' && is_numeric($facts[$key]) ? (float) $facts[$key] : null;
    }

    public static function temperature(float $millidegrees): string
    {
        return number_format($millidegrees / 1000, 1).' °C';
    }

    protected static function memory(float $kb): string
    {
        return $kb >= 1048576 ? number_format($kb / 1048576, 2).' GiB' : number_format($kb / 1024, 0).' MiB';
    }

    public static function bootMode(?string $value): string
    {
        return ['00000001' => 'SD / eMMC', '00000002' => 'Network (PXE)', '00000003' => 'USB device (rpiboot)',
            '00000004' => 'USB mass storage', '00000006' => 'NVMe'][$value ?? ''] ?? 'not reported';
    }

    protected static function checks(array $facts, array $issues, bool $sensor, ?string $comparison, array $health, bool $liteWithoutMedia): array
    {
        $temperature = self::reading($facts, 'temperature_mc');
        $total = self::reading($facts, 'mem_total_kb');
        $available = self::reading($facts, 'mem_available_kb');
        $power = ($temperature !== null ? self::temperature($temperature) : 'temperature not reported').' · '
            .(($facts['throttled'] ?? 'unknown') === 'unknown' ? 'power flags not reported' : 'flags '.$facts['throttled']);
        $memory = $total !== null ? self::memory($total).' total · available RAM not reported' : 'not reported';
        if ($available !== null && $total !== null && $available <= $total)
            $memory = self::memory($available).' available / '.self::memory($total).' total';
        $ethernet = ($facts['ethernet'] ?? '') === 'missing' ? 'eth0 not detected' : 'link not reported';
        if (($facts['eth_carrier'] ?? '') === '1')
            $ethernet = 'Link up'.(self::reading($facts, 'eth_speed_mbps') !== null ? ' · '.$facts['eth_speed_mbps'].' Mbps' : '')
                .(in_array($facts['eth_duplex'] ?? '', ['full', 'half'], true) ? ' · '.$facts['eth_duplex'].' duplex' : '');
        elseif (($facts['eth_carrier'] ?? '') === '0')
            $ethernet = 'Link down';
        $values = [
            'storage' => ['Storage', $facts['block'] === 'present' ? 'Block device detected' : ($facts['block'] === 'missing' ? 'Block device missing' : 'not reported')],
            'power' => ['Power & temperature', $power],
            'memory' => ['Memory', $memory],
            'network' => ['Ethernet · eth0', $ethernet],
            'boot' => ['Boot & system', self::bootMode($facts['boot_mode'] ?? null).' · kernel '.($facts['kernel'] ?? 'not reported')],
        ];
        if ($sensor) {
            if ($liteWithoutMedia)
                $values['storage'][1] = 'CM4 Lite · no onboard eMMC or card detected';
            // A quiet log alone cannot prove that a test ran.
            $tested = [
                'storage' => !$liteWithoutMedia && ($facts['emmc_sample'] ?? '') === 'passed',
                'memory' => ($facts['ram_sample'] ?? '') === 'passed',
                'power' => ($facts['throttled'] ?? 'unknown') !== 'unknown' && $temperature !== null,
                'network' => ($facts['ethernet'] ?? '') === 'present' && ($facts['eth_carrier'] ?? '') === '1',
                'read' => ($facts['read_status'] ?? '') === 'passed' && isset($facts['emmc_read_mib_s']),
            ];
            $values['storage'][1] .= match ($comparison) {
                'matched' => ' · eMMC and EEPROM SHA-256 matched',
                'mismatch' => ' · Storage SHA-256 mismatch',
                'incomplete' => ' · Incomplete storage comparison',
                default => '',
            };
            $values['storage'][1] .= ' · '.match ($facts['emmc_sample'] ?? '') {
                'passed' => '3 × 64 KiB read', 'failed' => 'Read failed', 'skipped' => 'eMMC check skipped',
                default => 'eMMC check unavailable',
            };
            if ($health)
                $values['storage'][1] .= ' · eMMC life used '.($health['wear'] ?? 'unknown').' · spare blocks '.($health['reserve'] ?? 'unknown');
            if (($facts['sensor_profile'] ?? '') === 'extended') {
                if (EmmcHealth::status($health) === 'not_tested') {
                    if ($tested['storage'] && !$health)
                        $values['storage'][1] .= ' · eMMC life used unknown';
                    $tested['storage'] = false;
                }
                $tested += SensorChecks::details($facts, $values);
            } else {
                $values['memory'][1] .= ' · '.match ($facts['ram_sample'] ?? '') {
                    'passed' => '8 MiB passed', 'failed' => '8 MiB mismatch', 'skipped' => 'RAM check skipped',
                    default => 'RAM check unavailable',
                };
                $tested['wifi'] = ($facts['wifi_phy'] ?? '') === 'detected';
                $values['wifi'] = ['Wi-Fi detection', $tested['wifi']
                    ? 'Wi-Fi radio detected · scan not tested' : 'Radio detection unavailable'];
            }
        }
        $checks = [];
        foreach ($values as $group => [$label, $value])
        {
            $warnings = array_values(array_filter($issues, fn ($issue) => $issue['group'] === $group));
            $severity = collect($warnings)->contains('severity', 'error') ? 'error' : ($warnings ? 'warning' : 'info');
            $check = compact('group', 'label', 'value', 'severity');
            if ($sensor) {
                $check['status'] = match (true) {
                    $severity === 'error' => 'fail',
                    $group === 'storage' && EmmcHealth::status($health) === 'critical' => 'critical',
                    $severity === 'warning' => 'warning',
                    default => $group === 'boot' ? 'info' : (!empty($tested[$group]) ? 'pass' : 'not_tested'),
                };
            }
            $checks[] = $check;
        }
        return $checks;
    }

    public static function text(Cm $cm): string
    {
        return self::format($cm->storage_diagnostics, $cm->serial, $cm->storage_diagnostics_at?->toIso8601String(),
            $cm->eepromVersionBefore(), $cm->eepromVersionAfter());
    }

    public static function format(array $report, string $serial, ?string $received, ?string $before = null, ?string $after = null): string
    {
        $text = "cmprovision module diagnostics\nSerial: ".$serial."\nReceived: ".$received."\n";
        $text .= 'Source: '.($report['source'] ?? 'ethernet')."\nContext: ".$report['context']."\n";
        if (isset($report['collected_at'])) $text .= 'Collected (approx.): '.$report['collected_at']."\n";
        if (self::sensorCheck($report)) {
            $summary = self::summary($report);
            $text .= 'USB Diag: '.ucfirst($summary['status'])."\n";
            foreach ($summary['checks'] as $check)
                $text .= '['.ucfirst(str_replace('_', ' ', $check['status'])).'] '.$check['label'].' · '.$check['value']."\n";
        }
        $text .= 'EEPROM before: '.($before ?? 'not reported')."\nEEPROM after: ".($after ?? 'not reported')."\n";
        foreach ($report['facts'] as $key => $value)
            $text .= $key.'='.$value."\n";
        foreach ($report['sections'] as $key => $value)
            $text .= "\n[".$key."]\n".$value."\n";
        return $text;
    }
}
