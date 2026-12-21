<?php

namespace App\Http\Livewire;

use Livewire\Attributes\Title;
use Livewire\Attributes\Locked;
use Laravel\Jetstream\ConfirmsPasswords;
use App\Services\StationServices;
use Livewire\Attributes\Url;
use Livewire\Component;
use App\Models\Host;
use App\Models\Setting;
use App\Services\ServiceLogs;
use App\Services\ServiceState;
use Illuminate\Support\Facades\Validator;

#[Title('Settings')]
class Settings extends Component
{
    /** Stable URL keys, also the allowlist for the included view. */
    const GROUPS = [
        'Station' => [
            'status' => 'Services & logs',
            'system' => 'Access & console',
            'time' => 'Time & NTP',
            'displays' => 'Displays',
            'storage' => 'Storage & power',
        ],
        'Network' => [
            'network' => 'Wi-Fi',
            'ethernet' => 'Ethernet & VLANs',
            'switches' => 'Switches',
            'dhcp' => 'DHCP reservations',
        ],
        'Provisioning' => [
            'provisioning' => 'Utility OS',
            'usb-prep' => 'USB Prep',
            'reprovision' => 'Re-provision',
        ],
        'Maintenance' => [
            'updates' => 'Updates',
            'backup' => 'Backups & transfer',
        ],
        'Integrations' => [
            'notifications' => 'Notifications',
            'netbox' => 'NetBox',
        ],
    ];

    use ConfirmsPasswords;

    const SERVICES = StationServices::SERVICES;

    private const SERVICE_TITLES = [
        'dnsmasq' => ['DHCP & TFTP', 'dnsmasq'],
        'rpiboot' => ['USB boot', 'rpiboot'],
        'usb-diagnostics' => ['USB diagnostics', 'Fallback receiver'],
        'queue' => ['Provisioning queue', 'Boards, switch ports and notifications'],
        'queue-images' => ['Image queue', 'Image checksums'],
        'uplink-spare' => ['Wi-Fi failover', 'Built-in adapter · 5-minute timer'],
        'laravel' => ['Web interface', 'Application log'],
    ];

    #[Locked] public ?string $serviceNotice = null;
    #[Locked] public ?string $serviceError = null;
    #[Locked] public int $bootCheck = 0;

    public function changeService(string $source, string $action): void
    {
        abort_unless(auth()->check(), 403);
        $this->ensurePasswordIsConfirmed();
        $this->serviceNotice = null;
        $this->serviceError = app(StationServices::class)->change($source, $action);
        if ($action === 'start' && in_array($source, ['dnsmasq', 'rpiboot'], true)) ++$this->bootCheck;
        if (!$this->serviceError) $this->serviceNotice = $action === 'start' ? 'Service started.' : 'Service stopped.';
    }

    #[Url(as: 'tab')]
    public $tab = 'status';

    public $logTitle, $logSource;
    public $ip, $mac, $detectedMacs;
    public $logModalOpen = false, $staticModalOpen = false;

    public function render()
    {
        // the property comes from the address and from the browser: ?tab[]=x makes it an array
        $tabs = array_merge(...array_values(self::GROUPS));
        $this->tab = is_string($this->tab) && isset($tabs[$this->tab]) ? $this->tab : 'status';

        $data = ['groups' => self::GROUPS];
        if ($this->tab === 'status') {
            $state = app(ServiceState::class);
            $controls = app(StationServices::class);
            $restrictions = $controls->restrictions();
            $data['services'] = [];
            $data['serviceBlocks'] = [];
            foreach (self::SERVICES as $source => [$label, $unit]) {
                $status = $unit === null ? 'running' : $state->status($unit);
                $reason = $unit === null ? null : $controls->reason($restrictions, $source, $status);
                if ($reason) $data['serviceBlocks'][$reason][] = self::SERVICES[$source][2];
                $data['services'][$source] = [
                    'label' => $label,
                    'title' => self::SERVICE_TITLES[$source][0],
                    'description' => self::SERVICE_TITLES[$source][1],
                    'action' => $unit === null ? null : ($status === 'running' ? 'stop' : 'start'),
                    'reason' => $reason,
                    'status' => $status,
                    'chip' => ['running' => 'cmp-chip-ok', 'disabled' => 'cmp-chip-idle', 'stopped' => 'cmp-chip-fail'][$status],
                    'method' => 'viewLog'.str_replace(' ', '', ucwords(str_replace('-', ' ', $source))),
                ];
            }
        }
        if ($this->tab === 'dhcp') {
            $data['hosts'] = Host::orderBy('ip')->get();
        }

        return view('livewire.settings', $data);
    }

    /* the journal since boot of a unit (-u) or of a syslog tag (-t) */
    protected function getLog($name, $option = '-u')
    {
        $output = $retcode = '';
        exec("/bin/journalctl --boot ".$option." ".escapeshellarg($name), $output, $retcode);
        return implode("\n", $output);
    }

    protected function restartDnsmasq()
    {
        $output = $retcode = '';
        exec(config('cmprovision.dnsmasq_restart'), $output, $retcode);
        return ($retcode == 0);
    }

    /* a log window follows its log by itself (the ServiceLog component inside it) */
    protected function openLog(string $source)
    {
        $this->logSource = $source;
        $this->logTitle = ServiceLogs::title($source);
        $this->logModalOpen = true;
    }

    public function viewLogDnsmasq()
    {
        $this->openLog('dnsmasq');
    }

    public function viewLogRpiboot()
    {
        $this->openLog('rpiboot');
    }

    public function viewLogUsbDiagnostics()
    {
        $this->openLog('usb-diagnostics');
    }

    public function viewLogQueue()
    {
        $this->openLog('queue');
    }

    public function viewLogQueueImages()
    {
        $this->openLog('queue-images');
    }

    public function viewLogUplinkSpare()
    {
        $this->openLog('uplink-spare');
    }

    public function viewLogLaravel()
    {
        $this->openLog('laravel');
    }

    public function closeModal()
    {
        $this->logModalOpen = $this->staticModalOpen = false;
    }

    protected function regenDnsmasqConfAndRestart(?callable $mutation = null): bool
    {
        try {
            $restarted = app(\App\Services\DhcpReservations::class)->change($mutation ?? fn () => null);
            session()->flash('message', $restarted ? 'Restarted dnsmasq.' : 'Reservations saved. DHCP stays disabled by the station role.');
            return true;
        }
        catch (\RuntimeException $error) {
            session()->flash('message', $error->getMessage());
            return false;
        }
    }

    public function deleteStaticIP($id)
    {
        $this->regenDnsmasqConfAndRestart(fn () => Host::destroy($id));
    }

    public function addStaticIP()
    {
        $this->resetErrorBag();
        $this->resetValidation();
        $this->ip = Host::firstAvailableIP();
        $this->mac = '';
        $this->detectedMacs = [];
        $this->staticModalOpen = true;
        
        $dnsmasqlog = explode("\n", $this->getLog('cmprovision-dnsmasq'));
        foreach ($dnsmasqlog as $l)
        {
            if (preg_match("/ ([0-9A-Fa-f:]{17}) no address available/", $l, $regs))
            {
                if (!in_array($regs[1], $this->detectedMacs))
                {
                    $this->detectedMacs[] = $regs[1];
                }
            }
        }

        /* Prefill MAC address field if a host attempted to get DHCP lease recently
           and it is not already in our database */
        if (count($this->detectedMacs))
        {
            $lastmac = end($this->detectedMacs);
            if (!Host::firstWhere('mac', $lastmac))
            {
                $this->mac = $lastmac;
            }
        }
    }

    public function storeStaticIP()
    {
        $this->mac = strtolower($this->mac);

        $this->validate([
            'ip' => 'required|ipv4|unique:hosts,ip',
            'mac' => 'required|regex:/^([0-9A-Fa-f]{2}[:]){5}([0-9A-Fa-f]{2})$/|unique:hosts,mac'
        ]);

        if ($this->regenDnsmasqConfAndRestart(fn () => Host::create([
            'ip' => $this->ip,
            'mac' => $this->mac
        ]))) $this->closeModal();
    }
}
