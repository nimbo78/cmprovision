<?php

namespace App\Jobs;

use App\Models\Cm;
use App\Models\Cmlog;
use App\Services\NetBoxDevices;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class SyncNetBoxDevice implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable;

    private const RETRY_SECONDS = [60, 300, 1800, 7200];
    public int $tries = 5;
    public int $timeout = 25;
    public bool $failOnTimeout = true;
    public int $uniqueFor = 14400;

    public function __construct(public int $cmId, public string $expected)
    {
        $this->onQueue('default');
    }

    public static function fingerprint(array $plan): string
    {
        return hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR));
    }

    public function uniqueId(): string
    {
        return $this->cmId.'-'.$this->expected;
    }

    public function handle(): void
    {
        $cm = Cm::find($this->cmId);
        if (!$cm || !($plan = NetBoxDevices::plan($cm)) || self::fingerprint($plan) !== $this->expected) return;
        try {
            $note = NetBoxDevices::sync($cm, $plan);
        } catch (\Throwable) {
            // A client exception can include credentials or a private response body.
            $note = 'request failed. Check the device before retrying.';
        }
        if ($note === null && isset(self::RETRY_SECONDS[$this->attempts() - 1]) && $this->job) {
            $this->release(self::RETRY_SECONDS[$this->attempts() - 1]);
            return;
        }
        Cmlog::create(['cm' => $cm->mac, 'board' => $cm->provisioning_board, 'loglevel' => 'info',
            'msg' => 'NetBox: '.($note ?? 'lookup unavailable. No changes made.')]);
    }
}
