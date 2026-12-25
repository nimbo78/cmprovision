<?php

namespace App\Services;

use App\Models\Cm;
use App\Models\Project;
use App\Models\SensorPrint;
use App\Models\Setting;
use App\Jobs\PrintSensorLabel;
use App\Support\SensorLabel;
use App\Support\NetBoxLinks;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

class SensorLabelPrinter
{
    public const SETTINGS = 'sensor_printer_b21s'; // Keep existing station and project preferences.
    public const MODES = [
        'off' => 'Off', 'usb' => 'NIIMBOT B21S · USB', 'ble' => 'NIIMBOT B21S · Bluetooth LE',
        'p700' => 'Brother PT-P700 · USB', 'e550w' => 'Brother PT-E550W · USB',
        'e550w-wifi' => 'Brother PT-E550W · Wi-Fi',
    ];
    public const NAMES = ['case' => 'Case', 'box' => 'Box', 'fault' => 'Fault', 'pair' => 'Case + box',
        'probe' => 'Connection check', 'test' => 'Test label'];
    public const OUTPUTS = ['off' => 'Manual only', 'case' => 'Case', 'pair' => 'Case + box · 2 labels'];
    public const FAULTS = [
        'chip' => ['SPI flash', 'SPI flash not detected', 'exit 1'],
        'storage' => ['Storage', 'Missing eMMC/SD card', ''],
        'network' => ['Network', 'Download failed', 'curl 7'],
        'verify' => ['Verification', 'Checksum mismatch', ''],
        'usb' => ['USB', 'USB interrupted', ''],
        'image' => ['Image', 'Image larger than storage', ''],
        'system' => ['System', 'OS did not start', ''],
        'warning' => ['Other', 'Check module log', ''],
    ];

    public static function settings(): array
    {
        $values = Setting::whereIn('key', [self::SETTINGS, NetBoxLinks::DOMAIN, NetBoxLinks::LABELS])->pluck('value', 'key');
        $value = $values[self::SETTINGS] ?? '';
        $settings = (json_decode((string) $value, true) ?: [])
            + ['mode' => 'off', 'address' => '', 'tape' => 24, 'team_tag' => '', 'projects' => [], 'printers' => []];
        $settings['netbox'] = ($values[NetBoxLinks::LABELS] ?? '') === '1' ? ($values[NetBoxLinks::DOMAIN] ?? '') : '';
        if ($settings['mode'] !== 'off') {
            $settings['printers'][self::profileId($settings)] = array_intersect_key($settings, array_flip(['mode', 'address', 'tape']));
        }
        return $settings;
    }

    // Stock belongs to a saved printer, but changes invalidate jobs already in the queue.
    public static function profileId(array $settings): string
    {
        return hash('sha256', $settings['mode'].'|'.$settings['address']);
    }

    public static function brother(string $mode): bool
    {
        return in_array($mode, ['p700', 'e550w', 'e550w-wifi'], true);
    }

    public static function endpoint(array $settings): string
    {
        $stock = self::brother($settings['mode']) ? '|'.$settings['tape'] : '';
        $qr = empty($settings['netbox']) ? '' : '|netbox:'.$settings['netbox'];
        $tag = $settings['team_tag'] ?? '';
        return hash('sha256', $settings['mode'].'|'.$settings['address'].$stock.$qr.($tag === '' ? '' : '|team:'.$tag));
    }

    public static function description(array $settings): string
    {
        $mode = $settings['mode'];
        if ($mode === 'off') return 'Off';
        return self::MODES[$mode].' · 40 × '.(self::brother($mode) ? $settings['tape'] : 20).' mm';
    }

    // An existing project integration owns automatic printing until explicitly replaced.
    public static function rule(Project $project, array $settings): string
    {
        if ($project->label_id && $project->label_moment !== 'never' && $project->label)
            return 'legacy-'.$project->label_id.'-'.$project->label_moment;
        return $settings['projects'][$project->id] ?? 'off';
    }

    public static function automatic(Cm $cm): void
    {
        if (!in_array('case', SensorLabel::kinds($cm), true)) return;
        $settings = self::settings();
        if ($settings['mode'] === 'off' || !$cm->project_id) return;
        $project = $cm->project()->first();
        $kind = $project ? self::rule($project, $settings) : 'off';
        if (in_array($kind, ['case', 'pair'], true))
            self::enqueue($cm, $kind, $settings, true);
    }

    public static function manual(?Cm $cm, string $kind, string $endpoint): SensorPrint
    {
        if (!in_array($kind, $cm ? SensorLabel::kinds($cm) : ['probe', 'test'], true))
            throw new \DomainException('This result cannot be printed.');
        $settings = self::settings();
        if ($settings['mode'] === 'off') throw new \DomainException('Configure a printer in Labels first.');
        if ($endpoint !== self::endpoint($settings))
            throw new \DomainException('Printer, tape or label layout changed. Refresh before printing.');
        return self::enqueue($cm, $kind, $settings, false);
    }

    // Called inside the same transaction that consumes the operator's draft.
    public static function enqueueBatch(array $items, array $settings): void
    {
        $previews = [];
        foreach ($items as $id => $item) {
            $cm = Cm::find($id);
            $kind = $item['kind'];
            if (!$cm || SensorLabel::run($cm) !== $item['run'] || !in_array($kind, SensorLabel::kinds($cm), true)
                || SensorLabel::fingerprint(SensorLabel::data($cm, $kind)) !== $item['hash'])
                throw new \DomainException('Module '.$item['serial'].' changed. Remove it and review the new result.');
            if (!self::brother($settings['mode'])) {
                self::enqueue($cm, $kind, $settings, false);
                continue;
            }
            $ticket = self::ticket($cm, $kind, $settings, false);
            $previews[$ticket->id] = $item['hash'];
        }
        if ($previews) {
            $first = array_key_first($previews);
            $preview = $previews[$first];
            unset($previews[$first]);
            PrintSensorLabel::dispatch($first, self::endpoint($settings), $preview, $previews)
                ->onConnection('database')->beforeCommit();
        }
    }

    private static function ticket(?Cm $cm, string $kind, array $settings, bool $automatic): SensorPrint
    {
        $run = $cm ? SensorLabel::run($cm) : 'sample';
        if (!$automatic && SensorPrint::where('cm_id', $cm?->id)->where('run', $run)->whereIn('state', SensorPrint::PENDING)->exists())
            throw new \DomainException('A job is already pending. Check the print queue first.');
        return SensorPrint::create(['cm_id' => $cm?->id, 'run' => $run, 'kind' => $kind,
            'automatic' => $automatic ? $run : null, 'state' => 'queued', 'printer' => self::description($settings)]);
    }

    private static function enqueue(?Cm $cm, string $kind, array $settings, bool $automatic): SensorPrint
    {
        return DB::transaction(function () use ($cm, $kind, $settings, $automatic) {
            if ($automatic) {
                $run = SensorLabel::run($cm);
                if ($existing = SensorPrint::where('cm_id', $cm->id)->where('automatic', $run)->first()) return $existing;
            }
            $ticket = self::ticket($cm, $kind, $settings, $automatic);
            // Ticket and database job commit together. No USB I/O in a module request.
            $preview = $cm && !$automatic ? SensorLabel::fingerprint(SensorLabel::data($cm, $kind)) : null;
            PrintSensorLabel::dispatch($ticket->id, self::endpoint($settings), $preview)->onConnection('database')->beforeCommit();
            return $ticket;
        });
    }

    public static function sample(string $kind = 'case', string $fault = 'chip'): array
    {
        $data = ['host' => 'probe-lab-07', 'kind' => $kind, 'id' => '061b3c749f2a'];
        if ($kind === 'box') $data['spec'] = ['CM4', '4 GiB RAM', '32 GB eMMC'];
        if ($kind === 'fault') {
            [, $cause, $code] = self::FAULTS[$fault];
            $data = ['id' => '061b3c748a04', 'icon' => $fault, 'cause' => $cause, 'code' => $code] + $data;
        }
        return $data;
    }

    public static function pages(SensorPrint $ticket, string $endpoint, array $settings): ?array
    {
        if ($settings['mode'] === 'off' || $endpoint !== self::endpoint($settings)) return null;
        if ($ticket->kind === 'probe') return [];
        if ($ticket->kind === 'test') return [self::sample()];
        $cm = $ticket->cm;
        if (!$cm || $ticket->run !== SensorLabel::run($cm)) return null;
        if ($ticket->automatic && (!$cm->project || self::rule($cm->project, $settings) !== $ticket->kind)) return null;
        $kinds = $ticket->kind === 'pair' ? ['case', 'box'] : [$ticket->kind];
        if (array_diff($kinds, SensorLabel::kinds($cm))) return null;
        return array_map(fn ($kind) => SensorLabel::data($cm, $kind), $kinds);
    }

    public function discover(): array
    {
        $reply = json_decode($this->invoke('discover', [], ['mode' => 'ble'], 12), true, flags: JSON_THROW_ON_ERROR);
        if (isset($reply['error'])) {
            throw new \DomainException($reply['error'] === 'missing'
                ? 'Install python3-bleak and BlueZ on this station to use Bluetooth.'
                : 'Cannot scan. Check that the station Bluetooth radio is on and BlueZ is running.');
        }
        return $reply['devices'];
    }

    public function detectTape(string $address): int
    {
        $reply = json_decode($this->invoke('tape', ['address' => $address], ['mode' => 'e550w-wifi'], 7),
            true, flags: JSON_THROW_ON_ERROR);
        if (!in_array($reply['width'] ?? null, [18, 24], true))
            throw new \DomainException($reply['error'] ?? 'Cannot read the tape width. Check the printer IP and its web status page.');
        return $reply['width'];
    }

    public function preview(array $data, array $settings): string
    {
        $png = $this->invoke('preview', $data, $settings, 6);
        if (!str_starts_with($png, "\x89PNG\r\n\x1a\n")) throw new \RuntimeException('Preview unavailable.');
        return 'data:image/png;base64,'.base64_encode($png);
    }

    // The local display only accepts fixed-size monochrome pixels, never a file or a URL.
    public function panelPreview(array $data, array $settings): string
    {
        return base64_encode($this->invoke('preview', ['raster' => true] + $data, $settings, 6));
    }

    public function send(array $pages, array $settings): array
    {
        $response = $this->invoke('send', ['pages' => $pages, 'mode' => $settings['mode'], 'address' => $settings['address']], $settings, 55);
        $result = json_decode($response, true, flags: JSON_THROW_ON_ERROR);
        if (!in_array($result['state'] ?? '', ['sent', 'observed', 'submitted', 'failed', 'unknown'], true)
            || !is_int($result['completed'] ?? null) || $result['completed'] < 0 || $result['completed'] > count($pages)
            || ($result['state'] === 'sent' && $result['completed'] !== count($pages))
            || (in_array($result['state'], ['observed', 'submitted'], true)
                && ($settings['mode'] !== 'e550w-wifi' || !$pages || $result['completed'] !== 0))
            || ($result['state'] === 'observed' && !preg_match('/^\+[1-9][0-9]{0,9} cm\z/', $result['note'] ?? '')))
            throw new \RuntimeException('Unexpected printer reply.');
        return ['state' => $result['state'], 'note' => $result['note'], 'completed' => $result['completed']];
    }

    private static function artwork(array $page, array $settings): array
    {
        if (!empty($settings['netbox'])) $page['qr'] = NetBoxLinks::qrContent($page['id'], $settings['netbox']);
        $page['team_tag'] = $settings['team_tag'] ?? '';
        return $page;
    }

    private function invoke(string $action, array $data, array $settings, int $timeout): string
    {
        if ($action === 'preview') $data = self::artwork($data, $settings);
        if ($action === 'send') $data['pages'] = array_map(fn ($page) => self::artwork($page, $settings), $data['pages']);
        $brother = self::brother($settings['mode']);
        if ($brother && $action !== 'tape') $data['tape'] = $settings['tape'];
        $script = $brother ? 'brother.py' : 'b21s.py';
        $file = base_path('tools/'.$script);
        $command = new Process(['/usr/bin/python3', '-IB', is_file($file) ? $file : '/usr/lib/cmprovision/'.$script, $action]);
        $command->setInput(json_encode($data, JSON_THROW_ON_ERROR));
        $command->setTimeout($timeout);
        $command->mustRun();
        return $command->getOutput();
    }
}
