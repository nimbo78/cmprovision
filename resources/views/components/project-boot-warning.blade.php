@props(['resumable', 'firmware', 'settings'])
@if ($resumable && $firmware && !\App\Services\EepromBootOrder::allowsEthernet((string) $settings))
    <p class="mt-1 text-sm text-warn">After an interrupted write, the module may need USB recovery. In EEPROM settings, <code>BOOT_ORDER=0xf21</code> tries eMMC first, then Ethernet.</p>
@endif
