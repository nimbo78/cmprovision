<?php

namespace App\Services;

use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/** Track only the rpiboot instance borrowed by USB Prep on this boot. */
class UsbPrepBootService
{
    const UNIT = 'cmprovision-rpiboot.service';
    private const RELEASED = 'released';

    private function marker(): string
    {
        return config('cmprovision.usb_prep_runtime_dir', '/run/cmprovision-usb-prep').'/rpiboot';
    }

    public function owned(): bool
    {
        $saved = $this->savedState();

        return $saved !== null && $saved !== self::RELEASED;
    }

    /** A board from the temporary USB server may still be booting after the lease ended. */
    public function permitsProjectBoot(bool $enrolled = false): bool
    {
        $saved = $this->savedState();
        if ($saved === null && !$enrolled) return true;
        if ($saved !== null && $saved !== self::RELEASED) return false;

        try {
            $state = $this->state();
            $allowed = $enrolled ? ['active', 'inactive'] : ['active'];
            return $state['LoadState'] === 'loaded' && in_array($state['ActiveState'], $allowed, true);
        } catch (RuntimeException) {
            return false;
        }
    }

    public function ensureRunning(): void
    {
        $state = $this->state();
        if ($state['LoadState'] === 'masked') {
            throw new RuntimeException('USB boot service is masked. Enable USB boot in the primary station role in Settings → Network → Ethernet & VLANs.');
        }
        if ($state['ActiveState'] === 'active') {
            return;
        }
        if (!in_array($state['ActiveState'], ['inactive', 'failed'], true)) {
            throw new RuntimeException('USB boot service is changing state. Try again shortly.');
        }

        if (app(UtilityOs::class)->current(fresh: true) === null) {
            throw new RuntimeException('Verify the selected Utility OS before starting a boot service.');
        }

        // Record ownership before starting the unit, so a killed web request can be reconciled.
        if (!$this->owned()) $this->save($state['UnitFileState']);
        $this->run(['/usr/bin/sudo', '-n', '/bin/systemctl', 'start', self::UNIT], 'start');
        if ($this->state()['ActiveState'] !== 'active') {
            throw new RuntimeException('USB boot service did not stay running. Check Settings → Services & logs.');
        }
    }

    public function restore(): void
    {
        $previous = $this->savedState();
        if ($previous === null || $previous === self::RELEASED) return;

        $state = $this->state();
        // A later explicit change to the boot policy takes precedence over this lease.
        if ($state['UnitFileState'] === $previous) {
            $this->run(['/usr/bin/sudo', '-n', '/bin/systemctl', 'stop', self::UNIT], 'stop');
        }
        $this->save(self::RELEASED);
    }

    private function savedState(): ?string
    {
        if (!is_file($this->marker())) return null;
        $state = @file_get_contents($this->marker());
        if ($state === false) {
            throw new RuntimeException('Could not read USB boot service state.');
        }

        return $state;
    }

    private function save(string $state): void
    {
        if (@file_put_contents($this->marker(), $state) === false) {
            throw new RuntimeException('Could not record USB boot service state.');
        }
    }

    /** A status read must never start, restore or reconcile the boot service. */
    public function status(): string
    {
        try {
            $state = $this->state();
            return $state['LoadState'] === 'masked' ? 'masked' : $state['ActiveState'];
        } catch (RuntimeException) {
            return 'unknown';
        }
    }

    private function state(): array
    {
        $output = $this->run(['/bin/systemctl', 'show', '--property=LoadState,UnitFileState,ActiveState', self::UNIT], 'read');
        $state = parse_ini_string($output, false, INI_SCANNER_RAW);
        if (!is_array($state) || !isset($state['LoadState'], $state['UnitFileState'], $state['ActiveState'])
            || !in_array($state['LoadState'], ['loaded', 'masked'], true)) {
            throw new RuntimeException('USB boot service is unavailable. Check Settings → Services & logs.');
        }

        return $state;
    }

    private function run(array $command, string $action): string
    {
        $message = "Could not $action the USB boot service. Check Settings → Services & logs.";
        try {
            $result = Process::timeout(8)->run($command);
        } catch (ProcessTimedOutException $error) {
            throw new RuntimeException($message, 0, $error);
        }
        if (!$result->successful()) {
            throw new RuntimeException($message);
        }

        return $result->output();
    }
}
