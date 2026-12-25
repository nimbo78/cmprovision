<?php

namespace App\Services;

use App\Models\Cm;
use App\Models\SensorPrint;
use App\Support\SensorLabel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Single labels from the physical panel. Web drafts and automatic rules belong to other workflows. */
final class FpmsLabels
{
    private const TTL = 90;

    public static function reference(Cm $cm): ?string
    {
        return !$cm->usb_prep_at && SensorLabel::kinds($cm) ? $cm->id.':'.SensorLabel::run($cm) : null;
    }

    public function handle(array $request): array
    {
        try {
            $op = $request['operation'] ?? null;
            if ($op === 'label-preview') {
                if (count($request) !== 3 || !is_string($request['ref'] ?? null)
                    || !preg_match('/\A[1-9][0-9]{0,17}:[0-9a-f]{64}\z/', $request['ref'])
                    || !in_array($request['kind'] ?? null, ['case', 'box', 'fault'], true))
                    throw new \InvalidArgumentException('Invalid label request.');
                return $this->preview($request['ref'], $request['kind']);
            }
            $token = $request['token'] ?? null;
            if (count($request) !== 2 || !is_string($token) || !preg_match('/\A[0-9a-f]{64}\z/', $token))
                throw new \InvalidArgumentException('Invalid label ticket.');
            return match ($op) {
                'label-print' => $this->submit($token),
                'label-status' => $this->status($token),
                default => throw new \InvalidArgumentException('Invalid label operation.'),
            };
        } catch (\DomainException $error) {
            return ['state' => 'rejected', 'message' => $error->getMessage()];
        }
    }

    private function module(string $ref): Cm
    {
        $cm = Cm::find((int) explode(':', $ref, 2)[0]);
        if (!$cm || self::reference($cm) !== $ref)
            throw new \DomainException('The device or run changed. Open the device again.');
        return $cm;
    }

    private function preview(string $ref, string $kind): array
    {
        $cm = $this->module($ref);
        $settings = SensorLabelPrinter::settings();
        if ($settings['mode'] === 'off') throw new \DomainException('Select a printer in Labels first.');
        $data = SensorLabel::data($cm, $kind);
        $raster = app(SensorLabelPrinter::class)->panelPreview($data, $settings);
        $token = bin2hex(random_bytes(32));
        $ticket = ['ref' => $ref, 'kind' => $kind, 'hash' => SensorLabel::fingerprint($data),
            'endpoint' => SensorLabelPrinter::endpoint($settings)];
        if (!Cache::put('fpms-label:'.$token, $ticket, self::TTL))
            throw new \RuntimeException('Cannot save label preview.');
        return ['state' => 'preview', 'token' => $token, 'ttl' => self::TTL,
            'raster' => $raster, 'printer' => SensorLabelPrinter::description($settings),
            'host' => $data['host'], 'mac' => $data['id'], 'netbox' => !empty($settings['netbox'])];
    }

    private function submit(string $token): array
    {
        $key = 'fpms-label:'.$token;
        $ticket = Cache::lock($key.':lock', 5)->block(1, fn () => Cache::pull($key));
        if (!$ticket) throw new \DomainException('Preview expired or already used. Check the printer before retrying.');
        $job = DB::transaction(function () use ($ticket) {
            $cm = $this->module($ticket['ref']);
            if (SensorLabel::fingerprint(SensorLabel::data($cm, $ticket['kind'])) !== $ticket['hash'])
                throw new \DomainException('Label contents changed. Open a new preview.');
            return SensorLabelPrinter::manual($cm, $ticket['kind'], $ticket['endpoint']);
        });
        if (!Cache::put('fpms-print:'.$token, $job->id, 300))
            return ['state' => 'unknown'];
        return ['state' => $job->state];
    }

    private function status(string $token): array
    {
        $id = Cache::get('fpms-print:'.$token);
        // Do not export arbitrary job notes or allow the panel to enumerate the queue.
        return ['state' => $id ? (SensorPrint::whereKey($id)->value('state') ?? 'unknown') : 'unknown'];
    }
}
