<?php

namespace App\Http\Livewire\Concerns;

use App\Models\SensorLabelBatch;
use Livewire\Attributes\Computed;

trait ManagesLabelBatch
{
    #[Computed]
    public function labelBatch(): ?SensorLabelBatch
    {
        return SensorLabelBatch::current();
    }

    public function selectLabel(string $endpoint, ?int $id = null, ?string $run = null): void
    {
        $this->editLabelBatch(fn () => SensorLabelBatch::selectLabel($endpoint, $id, $run));
    }

    public function removeLabel(string $revision, ?int $id = null): void
    {
        $this->editLabelBatch(fn () => SensorLabelBatch::removeLabel($revision, $id));
    }

    public function finishLabelBatch(string $revision): void
    {
        $this->editLabelBatch(function () use ($revision) {
            $count = SensorLabelBatch::finish($revision);
            session()->flash('message', $count === 1 ? '1 label queued.' : $count.' labels queued.');
            $this->dispatch('label-queued');
        });
    }

    private function editLabelBatch(\Closure $edit): void
    {
        $this->resetErrorBag('labelBatch');
        try {
            $edit();
        } catch (\DomainException $error) {
            $this->addError('labelBatch', $error->getMessage());
        }
        unset($this->labelBatch);
    }
}
