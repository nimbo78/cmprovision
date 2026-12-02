<?php

namespace App\Services;

/** Whether the project EEPROM lets every supported CM4 / Pi 4 try the stand's TFTP boot. */
class EepromBootOrder
{
    private const MODELS = [0x11 => '4B', 0x14 => 'cm4'];

    public static function allowsEthernet(string $settings): bool
    {
        $filters = [];
        // Without an explicit BOOT_ORDER, Ethernet is absent from the firmware default.
        $withoutEthernet = array_map(fn ($model) => ['model' => $model], self::MODELS);

        foreach (explode("\n", EepromImage::normalizeConfig($settings)) as $line) {
            $line = rtrim($line);
            if (preg_match('/^\[([^\]]+)\]$/D', $line, $section)) {
                $filters = self::applyFilter($filters, $section[1]);
                continue;
            }
            if (!str_starts_with($line, 'BOOT_ORDER=') || isset($filters['none'])) continue;

            $reachable = self::reachesEthernet(substr($line, strlen('BOOT_ORDER=')));
            foreach (self::MODELS as $model) {
                if (isset($filters['model']) && $filters['model'] !== $model) continue;
                $scope = ['model' => $model] + $filters;
                // A later order replaces earlier ones on every board covered by this filter.
                $withoutEthernet = array_filter($withoutEthernet,
                    fn ($earlier) => array_diff_assoc($scope, $earlier) !== []);
                if (!$reachable) $withoutEthernet[] = $scope;
            }
        }

        return $withoutEthernet === [];
    }

    private static function applyFilter(array $filters, string $section): array
    {
        if ($section === 'all') return [];
        if ($section === 'pi4') {
            // Both the Pi 4 and the CM4 read [pi4]. Other filters still apply.
            unset($filters['model']);
            return $filters;
        }
        if (preg_match('/^board-type=(0[xX][[:xdigit:]]+|[0-9]+)$/D', $section, $type)) {
            $filters['model'] = self::MODELS[intval($type[1], 0)] ?? 'other';
            return $filters;
        }

        $type = match (true) {
            in_array($section, ['pi1', 'pi2', 'pi3', 'pi3+', 'pi5', 'pi400', 'pi500', 'pi0', 'pi0w', 'pi02',
                'cm0', 'cm1', 'cm3', 'cm3+', 'cm4', 'cm4s', 'cm5'], true) => 'model',
            str_starts_with($section, 'gpio') => 'gpio',
            str_starts_with($section, '0x') => 'serial',
            preg_match('/^(?:boot_arg1|cust_otp[0-7]|bootvar0|boot_count|boot_partition|partition)[=<>&]/', $section) === 1 => 'expression',
            $section === 'none' => 'none',
            default => 'section:'.$section,
        };
        $filters[$type] = $section;
        return $filters;
    }

    private static function reachesEthernet(string $order): bool
    {
        if (!preg_match('/^0x([0-9a-f]{1,8})$/iD', $order, $digits)) return false;
        foreach (str_split(strrev($digits[1])) as $mode) {
            if ($mode === '2') return true;
            // eMMC, USB storage, NVMe and HTTP can fall through. Card detect, RPIBOOT,
            // STOP and RESTART wait or loop before the next mode.
            if (!str_contains('14567', $mode)) return false;
        }
        return false;
    }
}
