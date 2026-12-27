<?php

namespace App\Services;

use App\Models\UsbDiagnosticReport;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;

/** Track only the rpiboot instance borrowed by USB Prep on this boot. */
class UsbPrepBootService
{
    const UNIT = 'cmprovision-rpiboot.service';
    private const RELEASED = 'released';

    // Unlike a timed prep lease, an unplugged station must resume in read-only
    // mode. The systemd launcher only sees the existence of these two names.
    private function diagnosticMarker(bool $full): string
    {
        return config('cmprovision.usb_diag_dir', storage_path('framework')).($full ? '/usb-diag-full.json' : '/usb-diag.json');
    }

    public function diagnostics(): ?array
    {
        $mode = null;
        foreach ([false, true] as $full) {
            $path = $this->diagnosticMarker($full);
            clearstatcache(true, $path);
            if (!file_exists($path) && !is_link($path)) continue;
            $saved = is_file($path) && !is_link($path) ? json_decode((string) @file_get_contents($path), true) : null;
            if ($mode || !is_array($saved) || !Str::isUuid($saved['id'] ?? '') || !is_bool($saved['restart'] ?? null)
                || !is_string($saved['policy'] ?? null) || !is_int($saved['after'] ?? null)) {
                throw new RuntimeException('USB Diag state is unreadable. Keep boards disconnected and check the station.');
            }
            $mode = ['full' => $full] + $saved;
        }
        return $mode;
    }

    public function diagnosticStatus(): string
    {
        try {
            $output = $this->run(['/bin/systemctl', 'show', '--property=ActiveState,MainPID', self::UNIT], 'read');
            $info = parse_ini_string($output, false, INI_SCANNER_RAW);
            if (!in_array($info['ActiveState'] ?? '', ['activating', 'active'], true)) return 'stopped';
            $pid = (int) ($info['MainPID'] ?? 0);
            $args = $pid > 1 ? @file_get_contents("/proc/$pid/cmdline") : false;
            if ($args === "/usr/bin/rpiboot\0-l\0-d\0/run/cmprovision-usb-diag/boot\0") {
                $this->checkReceiver();
                return 'ready';
            }
            return 'preparing';
        } catch (RuntimeException) {
            return 'stopped';
        }
    }

    private function checkReceiver(): void
    {
        $this->run(['/bin/systemctl', 'is-active', 'cmprovision-usb-diagnostics.service'], 'check the receiver for');
    }

    private function requireDisconnected(): void
    {
        $root = config('cmprovision.usb_diag_sys', '/sys/bus/usb/devices');
        $entries = glob($root.'/*/idVendor', GLOB_ERR);
        if ($entries === false || !is_readable($root)) throw new RuntimeException('Cannot check connected USB boards.');
        $checked = [];
        foreach ($entries as $entry) {
            $vendor = @file_get_contents($entry);
            $product = @file_get_contents(dirname($entry).'/idProduct');
            if ($vendor === false || $product === false ||
                in_array(strtolower(trim($vendor).':'.trim($product)), ['0a5c:2711', '0a5c:2763', '0a5c:2764', '1d6b:0104'], true)) {
                throw new RuntimeException('Disconnect the module from USB before changing USB Diag mode.');
            }
            $checked[basename(dirname($entry))] = true;
        }
        // Between ROM and gadget enumeration a powered port may have no child with a VID/PID.
        $ports = glob($root.'/*:*/*-port[0-9]*', GLOB_ERR | GLOB_ONLYDIR);
        if ($ports === false) throw new RuntimeException('Cannot check USB port states.');
        foreach ($ports as $port) {
            $state = trim((string) @file_get_contents($port.'/state'));
            if ($state === 'not attached') continue;
            if (in_array($state, ['configured', 'suspended'], true)
                && preg_match('/^(usb)?([0-9.-]+)-port([0-9]+)$/D', basename($port), $match)) {
                // Root ports use usb1-port2 → 1-2, downstream ports use 1-2-port3 → 1-2.3.
                $child = $match[2].($match[1] ? '-' : '.').$match[3];
                if (isset($checked[$child])) continue;
            }
            throw new RuntimeException('Disconnect the module and wait for USB device detection to finish before changing USB Diag mode.');
        }
    }

    public function startDiagnostics(bool $full): void
    {
        if ($this->diagnostics() || $this->owned()) throw new RuntimeException('Stop the current USB mode first.');
        $state = $this->state();
        if ($state['LoadState'] !== 'loaded' || !in_array($state['ActiveState'], ['active', 'inactive', 'failed'], true)) {
            throw new RuntimeException('USB boot is masked or changing state. Check Settings → Services & logs.');
        }
        $this->checkReceiver();
        $this->requireDisconnected();
        $restart = $state['ActiveState'] === 'active';
        $marker = ['id' => (string) Str::uuid(), 'restart' => $restart, 'policy' => $state['UnitFileState'],
            'after' => (int) UsbDiagnosticReport::max('id')];
        File::replace($this->diagnosticMarker($full), json_encode($marker, JSON_THROW_ON_ERROR), 0600);
        if (($this->diagnostics()['id'] ?? null) !== $marker['id']) throw new RuntimeException('Could not select USB Diag.');
        // Keep the marker even on start failure. Never retry with the project image.
        if ($restart) $this->run(['/usr/bin/sudo', '-n', '/bin/systemctl', 'stop', self::UNIT], 'stop');
        $this->run(['/usr/bin/sudo', '-n', '/bin/systemctl', 'start', self::UNIT], 'start');
    }

    public function stopDiagnostics(string $id): void
    {
        $saved = $this->diagnostics();
        if (!$saved || $id !== $saved['id']) throw new RuntimeException('USB Diag changed. Refresh the Dashboard.');
        $this->requireDisconnected();
        $this->run(['/usr/bin/sudo', '-n', '/bin/systemctl', 'stop', self::UNIT], 'stop');
        $state = $this->state();
        if (!in_array($state['ActiveState'], ['inactive', 'failed'], true)) throw new RuntimeException('USB boot is still running.');
        $this->requireDisconnected();
        if (!@unlink($this->diagnosticMarker($saved['full']))) throw new RuntimeException('Could not release USB Diag.');
        if ($saved['restart'] && $state['UnitFileState'] === $saved['policy'] && $state['LoadState'] === 'loaded') {
            $this->run(['/usr/bin/sudo', '-n', '/bin/systemctl', 'start', self::UNIT], 'start');
        }
    }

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
        if ($this->diagnostics()) return false;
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
        if ($this->diagnostics()) throw new RuntimeException('Stop USB Diag first.');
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
        if ($this->diagnostics()) return;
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
