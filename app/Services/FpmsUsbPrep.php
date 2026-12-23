<?php

namespace App\Services;

use App\Models\Project;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use RuntimeException;

/** A physical panel can confirm only the USB choices it reviewed, never supply a project or a path. */
final class FpmsUsbPrep
{
    public function __construct(private UsbPrep $prep) {}

    public function handle(array $request): array
    {
        $operation = $request['operation'] ?? null;
        if ($operation === 'usb-menu' && count($request) === 1) return $this->menu();

        $token = $request['token'] ?? null;
        if (!is_string($token) || !preg_match('/\A[0-9a-f]{64}\z/', $token))
            throw new InvalidArgumentException('Invalid USB confirmation.');
        $key = 'fpms-usb:'.$token;
        if ($operation === 'usb-cancel' && count($request) === 2) {
            Cache::forget($key);
            return ['stage' => 'cancelled'];
        }
        $action = $request['action'] ?? null;
        if ($operation !== 'usb-apply' || count($request) !== 3 || !in_array($action, ['prep', 'batch', 'stop'], true))
            throw new InvalidArgumentException('Invalid USB action.');

        $ticket = Cache::lock($key.':lock', 5)->block(1, fn () => Cache::pull($key));
        if (!$ticket || !in_array($action, $ticket['actions'], true))
            throw new RuntimeException('Open the USB menu again.');

        $check = function () use ($ticket, $action) {
            if (now()->timestamp >= $ticket['expires'] || $this->mode() !== $ticket['mode']
                || ($ticket['mode'] === 'prep' && $this->prep->until() !== $ticket['until'])
                || ($action === 'batch' && Project::getActiveId() !== $ticket['review']['project_id'])
                || ($action === 'prep' && $this->firmwareHash() !== $ticket['firmware'])) {
                throw new RuntimeException('USB settings changed. Open the USB menu again.');
            }
        };
        if ($action === 'stop') {
            $this->prep->stop($ticket['batch_id'], $check);
        } else {
            $this->prep->start($action === 'batch' ? $ticket['review'] : null, $check);
        }
        return ['stage' => 'usb-applied', 'action' => $action, 'mode' => $this->mode()];
    }

    private function mode(): string
    {
        if ($this->prep->batch() !== null) return 'batch';
        return ($this->prep->until() ?? 0) > now()->timestamp ? 'prep' : 'off';
    }

    private function firmwareHash(): string
    {
        return hash('sha256', EepromImage::forFirmware((string) $this->prep->firmware(), $this->prep->settings()));
    }

    private function menu(): array
    {
        $batch = $this->prep->batch();
        $until = $this->prep->until();
        $mode = $batch ? 'batch' : ($until > now()->timestamp ? 'prep' : 'off');
        $actions = [];
        $review = $firmware = null;
        if ($mode === 'off') {
            try {
                if (!$this->prep->problem()) {
                    $firmware = $this->firmwareHash();
                    $actions[] = 'prep';
                }
            } catch (RuntimeException|InvalidArgumentException) {
                // A project may have its own valid EEPROM even if the default is unusable.
            }
            if ($id = Project::getActiveId()) {
                try {
                    $review = $this->prep->reviewProject($id);
                    $actions[] = 'batch';
                } catch (RuntimeException|InvalidArgumentException) {
                    // Keep the bootloader-only action available without exposing file paths.
                }
            }
        } else {
            $actions[] = 'stop';
        }
        $token = bin2hex(random_bytes(32));
        $ticket = compact('mode', 'actions', 'review', 'firmware', 'until') + [
            'batch_id' => $batch['id'] ?? null, 'expires' => now()->timestamp + StationPower::TTL,
        ];
        if (!Cache::put('fpms-usb:'.$token, $ticket, StationPower::TTL))
            throw new RuntimeException('USB review unavailable.');
        $project = $batch ?? $review;
        return ['stage' => 'usb', 'mode' => $mode, 'actions' => $actions, 'token' => $token,
            'project' => $project['project'] ?? null, 'image' => $project['image'] ?? null,
            'minutes' => $mode === 'prep' ? (int) ceil(($until - now()->timestamp) / 60) : 0];
    }
}
