<?php

namespace App\Console\Commands;

use App\Models\Cm;
use App\Services\NetBoxDevices;
use Illuminate\Console\Command;

class NetBoxPreview extends Command
{
    protected $signature = 'netbox:preview {mac : Ethernet MAC of a finished module}';
    protected $description = 'Check a single completed run in NetBox without writing to either inventory';

    public function handle(): int
    {
        $mac = Cm::normalizeMac($this->argument('mac'));
        if (preg_match('/\A[0-9a-f]{12}\z/', $mac)) $mac = implode(':', str_split($mac, 2));
        $cm = Cm::isMac($mac) ? Cm::where('mac', $mac)->first() : null;
        if (!$cm || !($plan = NetBoxDevices::plan($cm))) {
            $this->error('Check the Ethernet MAC, Done status, project rule and NetBox API settings.');
            return self::FAILURE;
        }
        try {
            $note = NetBoxDevices::sync($cm, $plan, previewOnly: true);
        } catch (\Throwable) {
            $note = null;
        }
        $this->line('NetBox preview: '.($note ?? 'lookup unavailable.'));
        return $note === 'already current.' || str_starts_with((string) $note, 'would ') ? self::SUCCESS : self::FAILURE;
    }
}
