<?php

namespace App\Services;

use App\Models\{Cm, ReprovisionOperation, UsbPrepBoard};
use App\Services\Sensor\ReprovisionStation;
use Illuminate\Support\Facades\{DB, Log, Process};
use RuntimeException;

/** Temporary runtime changes only. The network role owns boot policy and masks. */
class StationServices
{
    /** Log source => [service label, systemd unit, FPMS short name]; the web interface answers this request. */
    const SERVICES = [
        'dnsmasq' => ['dnsmasq (DHCP server)', 'cmprovision-dnsmasq', 'dnsmasq'],
        'rpiboot' => ['rpiboot (USB file server)', 'cmprovision-rpiboot', 'rpiboot'],
        'usb-diagnostics' => ['USB diagnostic fallback receiver', 'cmprovision-usb-diagnostics', 'USB diagnostics'],
        'queue' => ['queue worker (switch ports, notifications)', 'cmprovision-queue', 'queue'],
        'queue-images' => ['queue worker (image checksums)', 'cmprovision-queue-images', 'image queue'],
        'uplink-spare' => ['uplink cold spare (built-in Wi-Fi) · 5-minute timer', 'cmprovision-uplink.timer', 'Wi-Fi spare'],
        'laravel' => ['web interface', null, 'web'],
    ];

    private const MAINTENANCE = 'Station maintenance or a network change is in progress. Try again shortly.';
    private const ROLE = 'Check the primary role and boot services in Settings → Network → Ethernet & VLANs.';
    private const FAILURE = 'Could not confirm the requested state. Check the service log and refresh.';

    public function __construct(private ServiceState $state, private NetworkChangeGate $gate) {}

    /** Evaluate once for the list, then again under the same lock as board admission. */
    public function restrictions(): array
    {
        if (app(StationUpdatesControl::class)->pending() || app(StationBackupsControl::class)->pending()
            || app(StationPowerControl::class)->pending())
            return ['all' => self::MAINTENANCE];

        if (Cm::whereIn('phase', Cm::ACTIVE_PHASES)->exists()
            || UsbPrepBoard::whereIn('state', ['issued', 'running', 'retry'])->exists())
            return ['stop' => 'Provisioning is in progress. Wait for the board to finish.'];

        $blocked = [];
        try {
            $boot = app(UsbPrepBootService::class);
            $prep = app(UsbPrep::class)->active() || $boot->owned() || $boot->diagnostics() !== null;
        } catch (RuntimeException) {
            $prep = true;
        }
        if ($prep)
            foreach (['rpiboot', 'dnsmasq', 'usb-diagnostics'] as $name)
                $blocked[$name] = 'Stop USB Prep first and wait for its services to be restored.';

        // A wiped board still shows its previous phase until the DHCP/TFTP boot reaches us.
        if (ReprovisionOperation::whereIn('state', ReprovisionOperation::PENDING)->where('expires_at', '>', now())->exists())
            $blocked['dnsmasq'] = 'Re-provision is waiting for network boot. Keep DHCP/TFTP running.';

        foreach (['queue' => ['boards', 'notifications'], 'queue-images' => ['boards', 'images', 'default']] as $name => $queues)
            if (DB::table('jobs')->whereIn('queue', $queues)->exists())
                $blocked[$name] = 'Jobs are pending or running. Wait for the queue to drain.';
        return $blocked;
    }

    public function reason(array $restrictions, string $source, string $status): ?string
    {
        if ($status === 'disabled') return self::ROLE;
        if (isset($restrictions['all'])) return $restrictions['all'];
        return $status === 'running' ? ($restrictions['stop'] ?? $restrictions[$source] ?? null) : null;
    }

    private function canStartBootService(string $source): bool
    {
        try {
            $profile = app(ReprovisionStation::class)->current();
        } catch (RuntimeException) {
            return false;
        }
        if ($profile['address'] !== NetworkStatus::SERVER_ADDRESS || $profile['device'] !== $profile['binding']) return false;
        foreach ($source === 'rpiboot' ? ['dhcp', 'usb'] : ['dhcp'] as $key)
            if (($profile[$key]['enabled'] ?? '') !== 'enabled' || ($profile[$key]['boot_enabled'] ?? false) !== true)
                return false;
        return true;
    }

    /** Return a public refusal reason or null after observing the requested state. */
    public function change(string $source, string $action): ?string
    {
        $unit = self::SERVICES[$source][1] ?? null;
        abort_unless($unit && in_array($action, ['start', 'stop'], true), 422);
        $result = $this->gate->start(function () use ($unit, $source, $action) {
            $status = $this->state->status($unit);
            if ($reason = $this->reason($this->restrictions(), $source, $status)) return $reason;
            if (($action === 'stop') !== ($status === 'running'))
                return 'Service state changed. Check its current status before trying again.';
            if ($action === 'start' && in_array($source, ['dnsmasq', 'rpiboot'], true)) {
                if (!$this->canStartBootService($source)) return self::ROLE;
                $os = app(UtilityOs::class);
                if ($os->current(fresh: true) === null)
                    return 'Verify the selected Utility OS before starting a boot service.';
                if ($source === 'dnsmasq' && $os->tftpRootFollowsLink() !== true)
                    return 'Check the TFTP root. It must point to the active Utility OS link (etc/boot).';
            }

            $target = str_ends_with($unit, '.timer') ? $unit : $unit.'.service';
            try {
                $command = Process::timeout(15)->run(['/usr/bin/sudo', '-n', '/bin/systemctl', $action, $target]);
                $ok = $command->successful() && $this->state->status($unit) === ($action === 'start' ? 'running' : 'stopped');
            } catch (RuntimeException) {
                $ok = false;
            }
            Log::info('Station service action', ['user_id' => auth()->id(), 'unit' => $target, 'action' => $action, 'confirmed' => $ok]);
            return $ok ? null : self::FAILURE;
        });
        return $result === null || is_string($result) ? $result : self::MAINTENANCE;
    }
}
