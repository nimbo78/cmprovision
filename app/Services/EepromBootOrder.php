<?php

namespace App\Services;

/** Whether the project EEPROM lets every supported CM4 / Pi 4 try the stand's TFTP boot. */
class EepromBootOrder
{
    private const MODELS = [0x11 => '4B', 0x14 => 'cm4'];

    public static function allowsEthernet(string $settings): bool
    {
        $settings = EepromImage::normalizeConfig($settings);
        if (strlen($settings) > EepromImage::MAX_BOOTCONF_SIZE) return false;
        $filters = [];
        $settingsByName = [
            'BOOT_ORDER' => [['when' => [], 'value' => '0xf41']],
            'SD_BOOT_MAX_RETRIES' => [['when' => [], 'value' => '0']],
        ];

        foreach (explode("\n", $settings) as $line) {
            $line = rtrim($line);
            if (preg_match('/^\[([^\]]+)\]$/D', $line, $section)) {
                $filters = self::applyFilter($filters, $section[1]);
                continue;
            }
            if (isset($filters['none']) || !preg_match('/^(BOOT_ORDER|SD_BOOT_MAX_RETRIES)=(.*)$/D', $line, $setting)) continue;
            $when = $filters;
            if (preg_match('/^gpio(\d+)=([01])$/D', $when['gpio'] ?? '', $pin)) {
                unset($when['gpio']);
                $when['pin:'.(int) $pin[1]] = $pin[2];
            }
            if (isset($when['expression'])) {
                $expression = $when['expression'];
                if (preg_match('/^([a-z_0-9]+)=(0[xX][[:xdigit:]]+|[0-9]+)$/D', $expression, $equals)) {
                    $when['register:'.$equals[1]] = intval($equals[2], str_starts_with(strtolower($equals[2]), '0x') ? 16 : 10);
                } else {
                    $when['expr:'.$expression] = true;
                }
                unset($when['expression']);
            }
            $settingsByName[$setting[1]][] = ['when' => $when, 'value' => $setting[2]];
        }

        $orders = $settingsByName['BOOT_ORDER'];
        $retries = $settingsByName['SD_BOOT_MAX_RETRIES'];
        foreach ($orders as $i => $order) {
            foreach ($retries as $j => $retry) {
                if (self::reachesEthernet($order['value'], trim($retry['value']) === '-1')) continue;
                $when = $order['when'] + $retry['when'];
                if (array_diff_assoc($retry['when'], $when)) continue; // the settings require conflicting values

                // Only the last matching assignment to each property takes effect on a given board.
                $later = array_merge(array_slice($orders, $i + 1), array_slice($retries, $j + 1));
                foreach (self::MODELS as $model) {
                    if (isset($when['model']) && $when['model'] !== $model) continue;
                    if (self::canStillApply($when + ['model' => $model], $later)) return false;
                }
            }
        }
        return true;
    }

    private static function canStillApply(array $board, array $later): bool
    {
        $overriddenLevels = [];
        foreach ($later as $assignment) {
            $remaining = array_diff_assoc($assignment['when'], $board);
            if (!$remaining) return false; // every board in this scope takes the later value
            if (count($remaining) !== 1) continue;
            $pin = array_key_first($remaining);
            if (!str_starts_with($pin, 'pin:') || isset($board[$pin])) continue;
            // Each section can filter on one GPIO. Two later assignments can cover both levels.
            if (isset($overriddenLevels[$pin]) && $overriddenLevels[$pin] !== $remaining[$pin]) return false;
            $overriddenLevels[$pin] = $remaining[$pin];
        }
        return true;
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

    private static function reachesEthernet(string $order, bool $retrySdForever): bool
    {
        if (!preg_match('/^0x([0-9a-f]{1,8})$/iD', $order, $digits)) return false;
        foreach (str_split(strrev($digits[1])) as $mode) {
            if ($mode === '2') return true;
            if ($mode === '1' && $retrySdForever) return false;
            // eMMC, USB storage, NVMe and HTTP can fall through. Card detect, RPIBOOT,
            // STOP and RESTART wait or loop before the next mode.
            if (!str_contains('14567', $mode)) return false;
        }
        return false;
    }
}
