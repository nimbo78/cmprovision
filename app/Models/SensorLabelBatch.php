<?php

namespace App\Models;

use App\Services\SensorLabelPrinter;
use App\Support\SensorLabel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Unsent manual labels, shared by one operator's tabs. No printer connection until Finish. */
class SensorLabelBatch extends Model
{
    // Keep a full tape job within the 55 s driver deadline, including cuts and status polling.
    public const LIMIT = 6;

    protected $primaryKey = 'user_id';
    public $incrementing = false;
    public $timestamps = false;
    protected $casts = ['items' => 'array'];

    public static function current(): ?self
    {
        return auth()->check() ? self::find(auth()->id()) : null;
    }

    /** A checkbox selects the default case or fault label. A preview can also select Box. */
    public static function selectLabel(string $endpoint, ?int $id = null, ?string $run = null,
        ?string $kind = null, ?string $preview = null): void
    {
        abort_unless(auth()->check(), 403);
        DB::transaction(function () use ($endpoint, $id, $run, $kind, $preview) {
            $batch = self::current() ?? new self;
            $settings = SensorLabelPrinter::settings();
            if ($settings['mode'] === 'off' || $endpoint !== SensorLabelPrinter::endpoint($settings)
                || ($batch->exists && $batch->endpoint !== $endpoint))
                throw new \DomainException('Printer, tape or label layout changed. Review the batch before continuing.');
            $items = $batch->items ?? [];
            if ($id !== null) {
                $cm = Cm::find($id);
                if (!$cm || $run !== SensorLabel::run($cm) || !($kinds = SensorLabel::kinds($cm)))
                    throw new \DomainException('The module changed. Open the latest result.');
                $kind ??= $kinds[0];
                $data = SensorLabel::data($cm, $kind);
                $hash = SensorLabel::fingerprint($data);
                if ($preview !== null && $preview !== $hash)
                    throw new \DomainException('The module changed. Open a new preview.');
                $items[$id] = ['run' => $run, 'hash' => $hash, 'kind' => $kind, 'host' => $data['host'],
                    'serial' => $data['id'], 'cause' => $data['cause'] ?? null];
                if (count($items) > self::LIMIT)
                    throw new \DomainException('Batch full. Finish this batch or remove a label.');
            }
            $batch->user_id = auth()->id();
            $batch->endpoint = $endpoint;
            $batch->storeItems($items);
        });
    }

    private function storeItems(array $items): void
    {
        $this->items = $items;
        $this->revision = (string) Str::uuid();
        $this->save();
    }

    private static function checked(string $revision): self
    {
        $batch = self::current();
        if (!$batch || $batch->revision !== $revision)
            throw new \DomainException('The batch changed. Check the current selection.');
        return $batch;
    }

    public static function removeLabel(string $revision, ?int $id): void
    {
        DB::transaction(function () use ($revision, $id) {
            $batch = self::checked($revision);
            if ($id === null) {
                $batch->delete();
                return;
            }
            $items = $batch->items;
            unset($items[$id]);
            $batch->storeItems($items);
        });
    }

    public static function finish(string $revision): int
    {
        return DB::transaction(function () use ($revision) {
            $batch = self::checked($revision);
            $settings = SensorLabelPrinter::settings();
            if (!$batch->items || $batch->endpoint !== SensorLabelPrinter::endpoint($settings) || $settings['mode'] === 'off')
                throw new \DomainException('Check your selection, printer, tape and label layout.');
            SensorLabelPrinter::enqueueBatch($batch->items, $settings);
            $batch->delete();
            return count($batch->items);
        });
    }
}
