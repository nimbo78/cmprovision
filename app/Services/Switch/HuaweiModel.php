<?php

namespace App\Services\Switch;

/** Connector names and sensor indexes on the supported standalone Huawei chassis. */
final class HuaweiModel
{
    public const S5735I_S8U4XN_V2 = 'S5735I-S8U4XN-V2';
    public const S5731_S48P4X = 'S5731-S48P4X';
    public const S5735_S48P4XE_V2 = 'S5735-S48P4XE-V2';

    /** Each pair lists the upper socket first. Read the arrows independently for each medium. */
    public const RACK_PANELS = [
        self::S5731_S48P4X => [
            'offsets' => [0, 12, 24, 36],
            'copper' => [2, 1, 4, 3, 6, 5, 8, 7, 10, 9, 12, 11],
            'sfp' => [2, 1, 4, 3],
            'management' => 'MEth0/0/1',
        ],
        self::S5735_S48P4XE_V2 => [
            'offsets' => [0, 12, 24, 36],
            'copper' => [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12],
            'sfp' => [1, 2, 3, 4],
            'stack' => [5, 6],
            // IF-MIB reports ifConnectorPresent=true, but this chassis has only a serial console.
            'logical' => 'MEth0/0/0',
        ],
    ];

    public static function supported(?string $model): bool
    {
        return self::supplies($model) !== [];
    }

    /** Keep the raw SNMP interface for diagnostics, outside the physical port map. */
    public static function panelPorts(?string $model, array $ports): array
    {
        $logical = self::RACK_PANELS[strtoupper(trim((string) $model))]['logical'] ?? null;
        if ($logical === null)
            return $ports;
        return array_filter($ports, static fn ($port) => strcasecmp($port['name'], $logical) !== 0);
    }

    /** Physical power input label => hwEntityPwrState index within the slot. */
    public static function supplies(?string $model): array
    {
        return match ($model) {
            self::S5735I_S8U4XN_V2 => ['PWR1' => 1, 'PWR2' => 2],
            self::S5731_S48P4X => ['PWR1' => 5, 'PWR2' => 6],
            self::S5735_S48P4XE_V2 => ['PWR1' => 1, 'PWR2' => 2, 'PWR3' => 3],
            default => [],
        };
    }

    /** Both GE and SFP+ start at 1. Never infer a connector from link speed or PoE. */
    public static function socket(string $model, string $name): ?array
    {
        $management = self::RACK_PANELS[$model]['management'] ?? null;
        if ($management !== null && strcasecmp($name, $management) === 0)
            return ['management', 1];

        $pattern = match ($model) {
            self::S5731_S48P4X => '~^(X?GigabitEthernet|X?GE)0/0/([1-9][0-9]?)$~iD',
            self::S5735_S48P4XE_V2, self::S5735I_S8U4XN_V2 => '~^(10GE|GE)1/0/([1-9][0-9]?)$~iD',
            default => null,
        };
        if (!$pattern || !preg_match($pattern, $name, $match))
            return null;

        $n = (int) $match[2];
        if (strtoupper($match[1]) === '10GE' && in_array($n, self::RACK_PANELS[$model]['stack'] ?? [], true))
            return ['stack', $n];
        return match (strtoupper($match[1])) {
            'GE', 'GIGABITETHERNET' => $n <= ($model === self::S5735I_S8U4XN_V2 ? 8 : 48) ? ['copper', $n] : null,
            default => $n <= 4 ? ['sfp', $n] : null,
        };
    }
}
