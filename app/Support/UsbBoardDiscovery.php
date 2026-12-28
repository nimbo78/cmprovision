<?php

namespace App\Support;

use App\Models\Cm;
use App\Models\UsbDiagnosticReport;
use App\Models\UsbPrepBoard;

/** Read-only USB observations before a board has requested a script. Never used for admission or retry. */
class UsbBoardDiscovery
{
    private const PORT = '[0-9]{1,3}-[0-9]{1,3}(?:\.[0-9]{1,3}){0,6}';
    private const FALLBACK_SECONDS = 60;

    /** @param array<string,true> $pendingSerials Local index for deduplication, never sent to the displays. */
    public function pending(?array $batch, ?int $until, ?array $diag, array &$pendingSerials = []): array
    {
        $pendingSerials = [];
        $now = now()->timestamp;
        if (!$batch && !$diag && $until <= $now) return [];

        $sys = config('cmprovision.usb_diag_sys', '/sys/bus/usb/devices');
        $run = config('cmprovision.usb_status_run', '/run');
        $pending = $gadgets = $occupied = [];
        clearstatcache();
        foreach (glob("$sys/*-*") ?: [] as $path) {
            $port = basename($path);
            if (!preg_match('/\A'.self::PORT.'\z/', $port)) continue;
            $occupied[$port] = true;
            $id = $this->read("$path/idVendor").':'.$this->read("$path/idProduct");
            if ($id === '0a5c:2711') {
                // A short ROM serial is insufficient to identify a previously provisioned module.
                $pending[] = ['port' => $port, 'mac' => null, 'stage' => 'boot'];
                continue;
            }
            if ($id !== '1d6b:0104' || $this->read("$path/manufacturer") !== 'cmprovision'
                || $this->read("$path/product") !== 'cmprovision diagnostics') continue;
            $serial = $this->read("$path/serial");
            if (!preg_match('/\A[0-9a-f]{16}\z/', $serial) || $serial === str_repeat('0', 16)) continue;
            $attached = @lstat($path)['mtime'] ?? $now;
            $gadgets[$port] = [$serial, $this->read("$path/devnum"), min($now, $attached)];
        }

        // The ROM vanishes briefly between stages. The per-port service directory
        // bridges that gap, but cannot keep a removed board on screen indefinitely.
        foreach (glob("$run/cmprovision-usb-boot-*", GLOB_ONLYDIR) ?: [] as $path) {
            $port = substr(basename($path), strlen('cmprovision-usb-boot-'));
            if (isset($occupied[$port]) || !preg_match('/\A'.self::PORT.'\z/', $port)) continue;
            $age = $now - (int) @filemtime($path);
            // Some hubs keep a device at the default address until the 90 s rescan.
            if ($age >= 0 && ($age < 22 || ($age < 115 && $this->enumerating($sys, $port))))
                $pending[] = ['port' => $port, 'mac' => null, 'stage' => 'starting'];
        }
        if (!$gadgets) return $pending;

        $serials = array_column($gadgets, 0);
        $cms = Cm::whereIn('serial', $serials)->get(['serial', 'mac', 'usb_prep_at'])->keyBy('serial');
        $boards = $batch ? UsbPrepBoard::where('batch_id', $batch['id'])->whereIn('serial', $serials)
            ->get(['serial', 'state', 'cid', 'updated_at'])->keyBy('serial') : [];
        $latest = UsbDiagnosticReport::whereIn('serial', $serials)
            ->where('received_at', '>=', now()->setTimestamp(min(array_column($gadgets, 2))))
            ->where('report->source', 'usb')
            ->when($diag, fn ($q) => $q->where('id', '>', $diag['after'])->where('report->context', 'sensor'))
            ->selectRaw('max(id)')->groupBy('serial');
        $reports = UsbDiagnosticReport::whereIn('id', $latest)->get(['serial', 'mac', 'received_at'])->keyBy('serial');
        $stalled = [];
        foreach (glob("$run/cmprovision-usb-link-*/status") ?: [] as $path) {
            if (preg_match('/\A('.self::PORT.') ([0-9]{1,3}) stalled\z/', $this->read($path), $match))
                $stalled[$match[1]] = $match[2];
        }
        foreach ($gadgets as $port => [$serial, $device, $attached]) {
            $cm = $cms[$serial] ?? null;
            $board = $boards[$serial] ?? null;
            $report = $reports[$serial] ?? null;
            if ($report && $report->received_at->timestamp < $attached) $report = null;
            if ($diag && $report) continue;
            if (!$diag && !$batch && $cm?->usb_prep_at?->timestamp >= $attached) continue;
            if ($board && (in_array($board->state, ['issued', 'running'], true)
                || $board->updated_at?->timestamp >= $attached)) continue;
            $age = $now - $attached;
            $stage = match (true) {
                $diag !== null => 'diagnosing',
                ($stalled[$port] ?? null) === $device => 'stalled',
                $board?->state === 'done' => 'repeat',
                $board?->canRetry() && in_array($board->state, ['failed', 'blocked'], true) => 'retry',
                $age >= 120 => 'timeout',
                $age >= self::FALLBACK_SECONDS => 'fallback',
                default => 'utility',
            };
            $mac = strtolower($report?->mac ?: ($cm?->mac ?? ''));
            if (!preg_match('/\A(?:[0-9a-f]{2}:){5}[0-9a-f]{2}\z/', $mac)) $mac = null;
            $pendingSerials[$serial] = true;
            $pending[] = compact('port', 'mac', 'stage');
        }
        return $pending;
    }

    private function enumerating(string $sys, string $port): bool
    {
        if (!preg_match('/^(.+)\.(\d+)$/', $port, $m)) return false;
        $state = $this->read("$sys/$m[1]:1.0/$m[1]-port$m[2]/state");
        return in_array($state, ['attached', 'powered', 'default', 'addressed'], true);
    }

    private function read(string $path): string
    {
        return trim((string) @file_get_contents($path, false, null, 0, 96));
    }
}
