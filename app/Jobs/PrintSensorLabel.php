<?php

namespace App\Jobs;

use App\Models\SensorPrint;
use App\Services\SensorLabelPrinter;
use App\Support\SensorLabel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;

class PrintSensorLabel implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 1;
    public int $timeout = 70;
    public bool $failOnTimeout = true;

    private array $following = [];

    public function __construct(public int $ticketId, public string $endpoint, public ?string $preview = null, array $following = [])
    {
        $this->following = $following;
        $this->onQueue('default');
    }

    public function handle(SensorLabelPrinter $printer): void
    {
        // On restart the delivery of a job already on the wire is ambiguous. Never replay it.
        $previews = [$this->ticketId => $this->preview] + $this->following;
        $pending = SensorPrint::whereKey(array_keys($previews))->where('state', 'queued');
        if (!(clone $pending)->exists()) return;
        $lock = Cache::lock('sensor-label-printer', 75);
        if (!$lock->get()) {
            $pending->update(['state' => 'failed', 'note' => 'Printer busy. Check the print queue.']);
            return;
        }
        try {
            $claimed = $pending->update(['state' => 'printing']);
            if (!$claimed) return;
            $printing = SensorPrint::whereKey(array_keys($previews))->where('state', 'printing');
            $tickets = (clone $printing)->with('cm')->get()->keyBy('id');
            $settings = SensorLabelPrinter::settings();
            $pages = [];
            foreach ($previews as $id => $hash) {
                $ticket = $tickets->get($id);
                if (!$ticket || $claimed !== count($previews)) {
                    $printing->update(['state' => 'skipped', 'note' => 'Batch changed. No labels sent.']);
                    return;
                }
                if ($ticket->created_at->lt(now()->subMinutes(15))) {
                    $printing->update(['state' => 'skipped', 'note' => 'Job expired. Open a new preview.']);
                    return;
                }
                $labels = SensorLabelPrinter::pages($ticket, $this->endpoint, $settings);
                if ($labels === null || ($hash !== null && $hash !== SensorLabel::fingerprint($labels[0]))) {
                    $printing->update(['state' => 'skipped']);
                    return;
                }
                array_push($pages, ...$labels);
            }
            $result = $printer->send($pages, $settings);
            if (!$this->following) {
                $printing->update($result);
                return;
            }
            // Only page acknowledgements are per ticket. The Wi-Fi length is shared by the batch.
            foreach (array_keys($previews) as $index => $id) {
                $ack = $index < $result['completed'];
                $note = $result['note'] ?? null;
                if ($result['state'] === 'observed') $note .= ' total for '.count($previews).' labels';
                $tickets[$id]->update(['state' => $ack ? 'sent' : $result['state'], 'completed' => (int) $ack, 'note' => $note]);
            }
        } finally {
            $lock->release();
        }
    }

    public function failed(?\Throwable $exception): void
    {
        SensorPrint::whereKey([$this->ticketId, ...array_keys($this->following)])
            ->whereIn('state', SensorPrint::PENDING)->update(['state' => 'unknown']);
    }
}
