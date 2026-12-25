<?php

namespace App\Services\Automation;

use App\Models\{Cm, UsbPrepBoard};
use App\Services\{UsbPrep, UsbPrepBootService};
use InvalidArgumentException;
use RuntimeException;

/** USB writes use the Dashboard's locks, project snapshot and attempt checks. */
final class StandUsb
{
    public function __construct(private UsbPrep $prep, private UsbPrepBootService $boot) {}

    public function run(Action $action, array $args): array
    {
        if ($action === Action::UsbStatus) return $this->status($args);

        try {
            $result = match ($action) {
                Action::StartPrep => $this->prep->start(null, function () {
                    // Replaying Start must not silently renew an existing timer.
                    if ($this->prep->active()) throw new RuntimeException('USB already active.');
                }),
                Action::StartEth => $this->prep->start($this->prep->reviewProject((int) $args['project_id'])),
                Action::StopUsb => $this->prep->stop($args['batch_id'] ?? null, function () use ($args) {
                    if (isset($args['until']) && ((int) $args['until'] !== $this->prep->until()
                        || (int) $args['until'] <= now()->timestamp)) throw new RuntimeException('USB timer changed.');
                }),
                Action::FlashAgain => $this->prep->allowRetry($args['batch_id'], $args['serial'], (int) $args['attempt']),
                Action::MarkInterrupted => $this->prep->markInterrupted($args['batch_id'], $args['serial'],
                    (int) $args['attempt'], (int) $args['last_report']),
            };
        } catch (RuntimeException|InvalidArgumentException) {
            // Firmware and project exceptions can contain local paths or details of the source.
            abort(409, match ($action) {
                Action::StopUsb => 'Check the current batch or timer and rpiboot status before stopping again.',
                Action::FlashAgain => 'Check the USB batch and its project, image and EEPROM before retrying.',
                Action::MarkInterrupted => 'Check the current write and last report before marking it interrupted.',
                default => 'Check USB mode, project, EEPROM, maintenance and rpiboot readiness on the station.',
            });
        }
        abort_if($result === false, 409, 'Board, attempt or last report changed, or this action is unavailable. Read USB status again.');

        return $this->status([]);
    }

    private function status(array $args): array
    {
        $rpiboot = $this->boot->status();
        $batch = $this->prep->batch();
        $id = $batch['id'] ?? null;
        $until = $this->prep->until();
        $mode = $batch ? 'usb_eth' : ($until > now()->timestamp ? 'usb_prep' : 'off');

        // Include outstanding writes from a stopped batch. Never expose report tokens, raw errors or script URLs.
        $limit = (int) ($args['limit'] ?? Action::PAGE_SIZE);
        $rows = UsbPrepBoard::where(function ($query) use ($id) {
            $query->where('state', 'running');
            if ($id !== null) $query->orWhere('batch_id', $id);
        })->where('serial', '>', $args['after_serial'] ?? '')->orderBy('serial')->limit($limit + 1)
            ->with('module:serial,mac,cid,project_id,phase,progress_updated_at,report_token')->get();
        $page = $rows->take($limit);
        $boards = [];
        $ready = null;
        foreach ($page as $board) {
            $running = $board->state === 'running' && $board->matchesAttempt();
            if ($board->batch_id !== $id && !$running) continue;
            $retry = $board->batch_id === $id && $board->canRetry();
            if ($retry) $ready ??= $this->prep->batchProblem($batch) === null;
            $boards[] = $board->only(['batch_id', 'serial', 'mac', 'project_id', 'attempt', 'state']) + [
                'phase' => $running ? $board->module->phase : null,
                'last_report' => $running ? $board->module->progress_updated_at?->timestamp : null,
                'can_mark_interrupted' => $running && $board->module->silentFor() !== null,
                'can_flash_again' => $retry && $ready,
            ];
        }

        return [
            'mode' => $mode, 'rpiboot' => $rpiboot, 'until' => $mode === 'usb_prep' ? $until : null,
            'batch_id' => $id, 'project_id' => $batch['project_id'] ?? null, 'project' => $batch['project'] ?? null,
            'image' => $batch['image'] ?? null, 'image_sha256' => $batch['image_sha'] ?? null,
            'boards' => $boards, 'next_after_serial' => $rows->count() > $limit ? $page->last()->serial : null,
            'recent_prep' => $mode !== 'usb_prep' ? [] : $this->prep->recent(20)
                ->filter(fn (Cm $cm) => $cm->usb_prep_at->gt(now()->subMinutes(UsbPrep::IDLE_MINUTES)))
                ->map(fn (Cm $cm) => ['serial' => $cm->serial, 'mac' => $cm->mac, 'phase' => $cm->phase, 'started_at' => $cm->usb_prep_at->timestamp])
                ->values()->all(),
        ];
    }
}
