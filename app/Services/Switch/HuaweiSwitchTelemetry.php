<?php

namespace App\Services\Switch;

use App\Services\Snmp\SnmpClient;
use App\Services\Snmp\SnmpError;

/** Optional readings for fixed Huawei chassis. CPU, RAM and temperature belong to the main board. */
final class HuaweiSwitchTelemetry
{
    private const SOFTWARE = '.1.3.6.1.2.1.47.1.1.1.1.10';          // entPhysicalSoftwareRev
    private const PATCH = '.1.3.6.1.4.1.2011.5.25.19.1.8.1.11.0';  // hwCurPatchVersion
    private const POE = '.1.3.6.1.4.1.2011.5.25.195.2.1';           // hwPoeSlotEntry, mW
    private const ENTITY = '.1.3.6.1.4.1.2011.5.25.31.1.1.1.1';      // hwEntityStateEntry
    private const POWER = '.1.3.6.1.4.1.2011.5.25.31.1.1.18.1.6';    // hwEntityPwrState.<slot>.<supply>

    public function __construct(private readonly SnmpClient $snmp)
    {
    }

    /** @return array<string, string> labels and values shared by Ports and the local displays */
    public function software(?int $board): array
    {
        $facts = [];
        try {
            $software = $board === null ? '' : $this->value(self::SOFTWARE.'.'.$board);
            if (preg_match('/\bV\d{3}R\d{3}C\d{2}(?:SPC\d{3})?\b/', $software, $match)
                || preg_match('/\bV\d{3}R\d{3}C\d{2}(?:SPC\d{3})?\b/', $this->value(SwitchSnapshot::OID_SYSDESCR.'.0'), $match)) {
                $facts['Software'] = $match[0];
            }
            if (preg_match('/^(?:V\d{3}R\d{3})?(SPH\d{3,5})$/D', $this->value(self::PATCH), $match)) {
                $facts['Patch'] = $match[1];
            }
        } catch (SnmpError) {
            // Software identity is optional.
        }
        return $facts;
    }

    /** @return array<string, string> Current readings, independent of software identity. */
    public function read(?int $board, string $model): array
    {
        $facts = [];
        try {
            $slot = $model === HuaweiModel::S5731_S48P4X ? 0 : 1;
            $budget = $this->integer(self::POE.'.3.'.$slot, 0, 7200000);
            if ($budget !== null) {
                $draw = $this->integer(self::POE.'.5.'.$slot, 0, 7200000);
                // VRP on the S5731 reports the remaining power in column 3, not the supply rating.
                $remaining = $model === HuaweiModel::S5731_S48P4X;
                if ($draw === null)
                    $facts['PoE'] = sprintf($remaining ? '%g W available' : '%g W budget', $budget / 1000);
                else
                    $facts['PoE'] = sprintf('%g / %g W', $draw / 1000, ($remaining ? $budget + $draw : $budget) / 1000);
            }

            if ($board !== null) {
                foreach (['Temp' => [11, -60, 150, ' °C'], 'CPU' => [5, 0, 100, '%'], 'RAM' => [7, 0, 100, '%']]
                    as $label => [$column, $min, $max, $unit]) {
                    $value = $this->integer(self::ENTITY.'.'.$column.'.'.$board, $min, $max);
                    if ($value !== null) {
                        $facts[$label] = $value.$unit;
                    }
                }
            }
            $states = ['1' => 'On', '2' => 'No input', '3' => 'Sleep', '4' => 'Unknown'];
            foreach (HuaweiModel::supplies($model) as $label => $supply) {
                $state = $states[$this->value(self::POWER.'.'.$slot.'.'.$supply)] ?? null;
                if ($state !== null) {
                    $facts[$label] = $state;
                }
            }
        } catch (SnmpError) {
            // A timeout on optional diagnostics must leave the already-read ports usable.
        }
        return $facts;
    }

    private function value(string $oid): string
    {
        try {
            return trim((string) $this->snmp->get($oid));
        } catch (SnmpError $error) {
            if ($error->timeout) {
                throw $error;
            }
            return '';
        }
    }

    private function integer(string $oid, int $min, int $max): ?int
    {
        $value = filter_var($this->value($oid), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => $min, 'max_range' => $max],
        ]);
        return $value === false ? null : $value;
    }
}
