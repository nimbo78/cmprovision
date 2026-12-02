@props(['resumable', 'firmware', 'settings'])
@if ($resumable && $firmware && !\App\Services\EepromBootOrder::allowsEthernet((string) $settings))
    <p class="mt-1 text-sm text-warn">After an interrupted write, the module may need USB recovery. For eMMC first with Ethernet fallback, use <code>BOOT_ORDER=0xf21</code> and a finite <code>SD_BOOT_MAX_RETRIES</code> (default <code>0</code>).</p>
@endif
