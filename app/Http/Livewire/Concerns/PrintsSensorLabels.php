<?php

namespace App\Http\Livewire\Concerns;

use App\Models\Cm;
use App\Models\SensorLabelBatch;
use App\Services\SensorLabelPrinter;
use App\Support\NetBoxLinks;
use App\Support\SensorLabel;
use Livewire\Attributes\Locked;

trait PrintsSensorLabels
{
    use ManagesLabelBatch;

    public bool $showLabels = false;
    public string $labelKind = 'case';
    #[Locked]
    public ?array $printTarget = null;
    #[Locked]
    public array $artwork = [];

    public function previewLabel(int $id, string $run): void
    {
        $this->resetErrorBag('print');
        $this->reset('showLabels', 'artwork', 'printTarget');
        $cm = Cm::find($id);
        if (!$cm || SensorLabel::run($cm) !== $run || !($kinds = SensorLabel::kinds($cm))) {
            session()->flash('message', 'The module changed. Open the latest result.');
            return;
        }
        $settings = SensorLabelPrinter::settings();
        $target = ['batch' => SensorLabelBatch::current() !== null, 'id' => $id, 'mac' => $cm->mac, 'run' => $run,
            'qr' => NetBoxLinks::qrContent($cm->netBoxSerial(), $settings['netbox']),
            'printer' => SensorLabelPrinter::description($settings), 'endpoint' => SensorLabelPrinter::endpoint($settings)];
        try {
            foreach ($kinds as $kind) {
                $data = SensorLabel::data($cm, $kind);
                $target['descriptions'][$kind] = implode(' · ', [SensorLabelPrinter::NAMES[$kind], $data['host'],
                    $data['id'], ...($data['spec'] ?? []), ...($kind === 'fault' ? [$data['cause']] : [])]);
                $target['hash'][$kind] = SensorLabel::fingerprint($data);
                $this->artwork[$kind] = app(SensorLabelPrinter::class)->preview($data, $settings);
            }
        } catch (\Throwable $error) {
            report($error);
            session()->flash('message', 'Label preview unavailable. Check the station printer software.');
            return;
        }
        $this->printTarget = $target;
        $this->labelKind = $kinds[0];
        $this->showLabels = true;
    }

    public function printLabel(bool $add = false): void
    {
        $target = $this->printTarget;
        $kind = $this->labelKind;
        $cm = $target ? Cm::find($target['id']) : null;
        if (!$cm || $target['run'] !== SensorLabel::run($cm)
            || !isset($target['hash'][$kind]) || !in_array($kind, SensorLabel::kinds($cm), true)
            || $target['hash'][$kind] !== SensorLabel::fingerprint(SensorLabel::data($cm, $kind))) {
            $this->addError('print', 'The module changed. Open a new preview.');
            return;
        }
        try {
            if ($add) {
                SensorLabelBatch::selectLabel($target['endpoint'], $cm->id, $target['run'], $kind, $target['hash'][$kind]);
                unset($this->labelBatch);
            } else {
                if ($target['batch'] || SensorLabelBatch::current())
                    throw new \DomainException('A batch is open. Reopen this preview to add the label.');
                SensorLabelPrinter::manual($cm, $kind, $target['endpoint']);
            }
        } catch (\DomainException $error) {
            $this->addError('print', $error->getMessage());
            return;
        }
        $this->reset('showLabels', 'artwork', 'printTarget');
        session()->flash('message', SensorLabelPrinter::NAMES[$kind].($add ? ' label added to batch for ' : ' label queued for ').$cm->mac.'.');
    }
}
