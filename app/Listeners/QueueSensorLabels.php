<?php

namespace App\Listeners;

use App\Events\CmProvisioningComplete;
use App\Services\SensorLabelPrinter;

class QueueSensorLabels
{
    public function handle(CmProvisioningComplete $event): void
    {
        try {
            SensorLabelPrinter::automatic($event->cm);
        } catch (\Throwable $error) {
            // A broken print queue must never turn a completed flash into an error.
            report($error);
        }
    }
}
