<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

/*
|--------------------------------------------------------------------------
| Console Routes
|--------------------------------------------------------------------------
|
| This file is where you may define all of your Closure based console
| commands. Each Closure is bound to a command instance allowing a
| simple approach to interacting with each command's IO methods.
|
*/

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('switches:queue-ssh-inventory', function (\App\Services\DeviceVault $vault) {
    $status = $vault->request(['op' => 'status']);
    if (!($status['ok'] ?? false)) return 1;
    if (($status['state'] ?? '') !== 'unlocked' || !$status['targets']) return 0;
    $ids = array_column($status['targets'], 'id');
    $switches = \App\Models\EthernetSwitch::enabled()->whereKey($ids)->pluck('host', 'id')->all();
    return $vault->request(['op' => 'registered', 'switches' => (object) $switches])['ok'] ? 0 : 1;
})->purpose('Queue due SSH inventory for explicitly enrolled switches');

Artisan::command('usb-prep:reconcile', function (\App\Services\UsbPrep $prep) {
    $prep->reconcileRpiboot();
})->purpose('Reconcile the USB Prep deadline with the temporary USB boot service');
