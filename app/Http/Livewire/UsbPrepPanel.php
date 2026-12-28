<?php

namespace App\Http\Livewire;

use App\Models\UsbDiagnosticReport;
use App\Services\UsbPrepBootService;
use App\Support\ModuleDiagnostics;
use App\Models\Project;
use App\Services\UsbPrep;
use App\Support\ShortCause;
use App\Support\UsbBoardDiscovery;
use Livewire\Attributes\Locked;
use Livewire\Component;

class UsbPrepPanel extends Component
{
    /** Show recent bootloader-only preparations for this many minutes. */
    const MINUTES = 120;

    public $error;
    public bool $choosing = false;
    public bool $diagnosing = false;
    public bool $compareStorage = false;
    public ?int $projectId = null;
    #[Locked]
    public ?array $review = null;

    private function activeUsbProject(): ?Project
    {
        $project = Project::getActive();
        return $project?->device === 'cm4' && $project->storage === '/dev/mmcblk0' && $project->image_id
            && $project->getRawOriginal('station_setup') === null ? $project : null;
    }

    public function chooseProject(): void
    {
        $this->reset('diagnosing', 'compareStorage');
        $this->choosing = true;
        $this->projectId = $this->activeUsbProject()?->id;
        $this->review = null;
        $this->error = null;
        if ($this->projectId !== null) {
            $this->reviewProject();
        }
    }

    public function reviewProject(): void
    {
        abort_unless(auth()->check(), 403);
        $this->review = null;
        try {
            $this->review = app(UsbPrep::class)->reviewProject((int) $this->projectId);
            $this->error = null;
        } catch (\RuntimeException $error) {
            $this->error = $error->getMessage();
        }
    }

    public function editProject(): void
    {
        $this->reset('review', 'error');
    }

    public function cancelProject(): void
    {
        $this->reset('choosing', 'projectId', 'review', 'error', 'diagnosing', 'compareStorage');
    }

    public function chooseDiagnostics(): void
    {
        $this->cancelProject();
        $this->diagnosing = true;
    }

    public function startDiagnostics(): void
    {
        abort_unless(auth()->check(), 403);
        try {
            app(UsbPrep::class)->startDiagnostics($this->compareStorage);
            $this->cancelProject();
        } catch (\RuntimeException $error) {
            $this->error = $error->getMessage();
        }
    }

    public function stopDiagnostics(string $id): void
    {
        abort_unless(auth()->check(), 403);
        try {
            app(UsbPrep::class)->stopDiagnostics($id);
            $this->cancelProject();
        } catch (\RuntimeException $error) {
            $this->error = $error->getMessage();
        }
    }

    public function startProject(): void
    {
        abort_unless(auth()->check(), 403);
        if (!$this->review || $this->review['project_id'] !== $this->projectId) {
            $this->error = 'Review the project and image first.';
            return;
        }
        try {
            app(UsbPrep::class)->start($this->review);
            $this->cancelProject();
        } catch (\RuntimeException $error) {
            $this->review = null;
            $this->error = $error->getMessage();
        }
    }

    public function flashAgain(string $batchId, string $serial, int $attempt): void
    {
        abort_unless(auth()->check(), 403);
        try {
            $allowed = app(UsbPrep::class)->allowRetry($batchId, $serial, $attempt);
            $this->error = $allowed ? null : 'The board or USB batch has changed. Check the current status.';
        } catch (\RuntimeException $error) {
            $this->error = $error->getMessage();
        }
    }

    public function markInterrupted(string $batchId, string $serial, int $attempt, int $lastReport): void
    {
        abort_unless(auth()->check(), 403);
        $prep = app(UsbPrep::class);
        if (!$prep->markInterrupted($batchId, $serial, $attempt, $lastReport)) {
            $this->error = 'The board or USB batch has changed. Check the current status.';
            return;
        }
        $this->error = null;
        if (($prep->batch()['id'] ?? null) !== $batchId) {
            session()->flash('usbInterrupted', 'Previous write closed. Reconnect the board with power off after selecting the USB mode.');
        }
    }

    public function start()
    {
        try {
            app(UsbPrep::class)->start();
            $this->error = null;
        } catch (\RuntimeException $e) {
            $this->error = $e->getMessage();
        }
    }

    public function stop(?string $batchId = null): void
    {
        abort_unless(auth()->check(), 403);
        try {
            app(UsbPrep::class)->stop($batchId);
            $this->cancelProject();
        } catch (\RuntimeException $e) {
            $this->error = $e->getMessage();
        }
    }

    public function render()
    {
        $prep = app(UsbPrep::class);
        $boot = app(UsbPrepBootService::class);
        $diag = $boot->diagnostics();
        $report = $diag ? UsbDiagnosticReport::where('id', '>', $diag['after'])->where('report->context', 'sensor')
            ->where('report->source', 'usb')->latest('id')->first() : null;
        $batch = $prep->batch();
        $until = $prep->until();
        $minutes = $batch ? 0 : max(0, (int) ceil((($until ?? 0) - now()->timestamp) / 60));
        $active = $batch !== null || $minutes > 0;
        $writes = $prep->runningWrites();
        $batchBoards = $batch ? $prep->boards($batch['id']) : [];
        $batchFailures = [];
        if ($batch) {
            foreach ($batchBoards->where('state', 'failed')->load('module') as $board) {
                if ($board->matchesAttempt() && $board->module->phase === 'failed' && $board->error === $board->module->phase_detail)
                    $batchFailures[$board->serial] = ShortCause::webFailure($board->module);
            }
        }

        return view('livewire.usb-prep-panel', [
            'pending' => app(UsbBoardDiscovery::class)->pending($batch, $until, $diag),
            'diag' => $diag,
            'diagStatus' => $diag ? $boot->diagnosticStatus() : null,
            'diagReport' => $report,
            'comparison' => $report ? ModuleDiagnostics::comparison($report->report) : null,
            'batch' => $batch,
            'activeProject' => !$active && !$this->choosing ? $this->activeUsbProject() : null,
            'batchBoards' => $batchBoards,
            'batchFailures' => $batchFailures,
            'silentWrites' => $prep->silentWrites($writes),
            'verifying' => $writes->filter(fn ($board) => $board->module->phase === 'verify'),
            'projects' => $this->choosing && !$this->review ? Project::where('device', 'cm4')->whereNull('station_setup')
                ->where('storage', '/dev/mmcblk0')->whereNotNull('image_id')->orderBy('name')->get(['id', 'name']) : [],
            'active' => $active,
            'minutes' => $minutes,
            'problem' => !$diag && !$active && !$this->choosing && !$this->diagnosing ? $prep->problem() : null,
            'boards' => $active && !$batch ? $prep->recent(20)->filter(fn ($cm) => $cm->usb_prep_at->gt(now()->subMinutes(self::MINUTES)))
                ->sort(fn ($a, $b) => [$b->usb_prep_at->getTimestamp(), $b->id] <=> [$a->usb_prep_at->getTimestamp(), $a->id])->values() : collect(),
        ]);
    }
}
