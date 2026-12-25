<?php

namespace App\Listeners;

use App\Events\CmProvisioningComplete;
use App\Jobs\SyncNetBoxDevice;
use App\Services\NetBoxDevices;

class QueueNetBoxSync
{
    public function handle(CmProvisioningComplete $event): void
    {
        try {
            if ($plan = NetBoxDevices::plan($event->cm))
                SyncNetBoxDevice::dispatch($event->cm->id, SyncNetBoxDevice::fingerprint($plan))->afterCommit();
        } catch (\Throwable $error) {
            // A queue failure must not change the result of the flash.
            report($error);
        }
    }
}
