<?php

namespace App\Services;

use App\Models\Cm;
use App\Models\Cmlog;
use App\Models\Firmware;
use App\Models\Project;
use App\Models\Setting;
use App\Models\UsbPrepBoard;
use App\Services\Sensor\ReprovisionIntent;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The bootloader-only mode expires after an idle hour. A confirmed project batch serves new USB boards until Stop.
 */
class UsbPrep
{
    const IDLE_MINUTES = 60;
    const IMAGE = 'uploads/pieeprom-usbprep.bin';

    public function __construct(private UsbPrepBootService $boot) {}

    /* the fleet's headless settings, with the network first: a board with somebody's system on its eMMC goes to the stand
       too (0xf12: the network, then the eMMC, then again) */
    const DEFAULT_SETTINGS = "[all]\nBOOT_UART=0\nWAKE_ON_GPIO=1\nPOWER_OFF_ON_HALT=1\nBOOT_ORDER=0xf12\nENABLE_SELF_UPDATE=1\nNET_INSTALL_AT_POWER_ON=0\n";

    protected function get(string $key): ?string
    {
        return Setting::find($key)?->value;
    }

    protected function put(string $key, string $value): void
    {
        Setting::updateOrCreate(['key' => $key], ['value' => $value]);
    }

    public function until(): ?int
    {
        $until = $this->get('usb_prep_until');

        return $until !== null && ctype_digit($until) ? (int) $until : null;
    }

    public function active(): bool
    {
        return ($this->until() ?? 0) > now()->getTimestamp() || $this->batch() !== null;
    }

    public function batch(): ?array
    {
        $json = $this->get('usb_prep_batch');
        return $json === null ? null : json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    public function start(?array $review = null): void
    {
        $this->change(function () use ($review) {
            DB::transaction(function () use ($review) {
                if ($this->batch() !== null || ($review !== null && ($this->until() ?? 0) > now()->timestamp)) {
                    throw new RuntimeException('Stop the current USB preparation before starting a project batch.');
                }
                if ($review === null) {
                    if ($problem = $this->problem()) throw new RuntimeException($problem);
                    $this->build();
                    $this->extend();
                    return;
                }
                $current = $this->projectReview((int) ($review['project_id'] ?? 0), $bytes);
                if ($current !== $review) throw new RuntimeException('The project, image or EEPROM changed. Review it again.');
                $this->pruneSnapshots();
                $id = (string) Str::uuid();
                $path = self::projectImage($id);
                File::replace(public_path($path), $bytes, 0644);
                $this->put('usb_prep_batch', json_encode($current + ['id' => $id, 'eeprom_path' => $path], JSON_THROW_ON_ERROR));
                $this->put('usb_prep_until', '0');
            });
            // A board may already be waiting in USB boot when rpiboot starts.
            $this->ensureBoot();
        });
    }

    public function stop(?string $expectedBatch = null): void
    {
        $this->change(function () use ($expectedBatch) {
            DB::transaction(function () use ($expectedBatch) {
                if (($this->batch()['id'] ?? null) !== $expectedBatch) {
                    throw new RuntimeException('USB Prep changed. Refresh the Dashboard before stopping it.');
                }
                $this->endMode();
            });
            $this->boot->restore();
        });
    }

    /** Called inside the same transaction as Stop or replacement of USB settings. */
    public function endMode(): void
    {
        $this->put('usb_prep_until', '0');
        $batch = $this->batch();
        if (!$batch) return;
        Setting::whereKey('usb_prep_batch')->delete();
        foreach (UsbPrepBoard::where('batch_id', $batch['id'])->whereIn('state', ['issued', 'retry'])->get() as $board) {
            $this->cancelBoard($board, 'USB Prep stopped before this board began writing.', 'cancelled');
        }
        $this->cleanupEeprom($batch['id']);
    }

    /** The restored database represents a different instant on the stand; no saved USB writer can still report. */
    public function cancelRestoredWrites(string $reason): void
    {
        if ($this->batch() !== null) $this->endMode();
        $writes = UsbPrepBoard::whereIn('state', ['issued', 'running', 'retry'])->get();
        foreach ($writes as $board) $this->cancelBoard($board, $reason);
        foreach ($writes->pluck('batch_id')->unique() as $id) $this->cleanupEeprom($id);
    }

    public static function projectImage(string $batchId): string
    {
        return 'uploads/pieeprom-usb-batch-'.$batchId.'.bin';
    }

    /** A committed terminal report can release this batch's immutable EEPROM once the last writer has finished. */
    public function cleanupEeprom(string $batchId): void
    {
        DB::afterCommit(function () use ($batchId) {
            if (!Str::isUuid($batchId) || ($this->batch()['id'] ?? null) === $batchId
                || UsbPrepBoard::where('batch_id', $batchId)->whereIn('state', ['issued', 'running'])->exists()) return;
            if ($batchId === UsbPrepBoard::LEGACY_BATCH) {
                $projectId = UsbPrepBoard::where('batch_id', $batchId)->value('project_id');
                if ($projectId) File::delete(public_path('uploads/pieeprom-usb-project-'.$projectId.'.bin'));
            } else {
                File::delete(public_path(self::projectImage($batchId)));
            }
        });
    }

    /** Recover snapshots left by a process interrupted between the filesystem write and the SQLite commit. */
    private function pruneSnapshots(): void
    {
        // start() holds the write transaction and has checked that no batch is accepting boards.
        $keep = [];
        foreach (UsbPrepBoard::whereIn('state', ['issued', 'running'])->get(['batch_id', 'project_id']) as $board) {
            $name = $board->batch_id === UsbPrepBoard::LEGACY_BATCH ? 'pieeprom-usb-project-'.$board->project_id.'.bin' : basename(self::projectImage($board->batch_id));
            $keep[$name] = true;
        }
        foreach (glob(public_path('uploads/pieeprom-usb-*.bin')) ?: [] as $file) {
            $name = basename($file);
            if (!isset($keep[$name]) && preg_match('/\Apieeprom-usb-(?:batch-[a-f0-9-]{36}|project-[0-9]+)\.bin\z/', $name)) File::delete($file);
        }
    }

    public function failedProject(Cm $cm): void
    {
        if (!$cm->report_token) return;
        $query = UsbPrepBoard::whereKey($cm->serial)->where('run', hash('sha256', $cm->report_token))->whereIn('state', ['issued', 'running']);
        $batchId = (clone $query)->value('batch_id');
        if ($batchId && $query->update(['state' => 'failed', 'error' => $cm->phase_detail])) {
            Cache::forget('usb-project-script:'.hash('sha256', $cm->report_token));
            $this->cleanupEeprom($batchId);
        }
    }

    private function cancelBoard(UsbPrepBoard $board, string $reason, string $state = 'failed'): void
    {
        $cm = Cm::where('serial', $board->serial)->first();
        if ($cm?->report_token && hash_equals($board->run, hash('sha256', $cm->report_token))) {
            if ($cm->isActive()) $cm->markFailed($reason);
            $cm->report_token = Str::random(40);
            $cm->diagnostics_token = null;
            $cm->diagnostics_requested_at = null;
            $cm->save();
        }
        $board->update(['state' => $state, 'error' => $reason]);
        Cache::forget('usb-project-script:'.$board->run);
    }

    /** A stopped batch can still hold a board. Identify polls do not prove that the writer is alive. */
    public function silentWrites(?Collection $writes = null): Collection
    {
        return ($writes ?? $this->runningWrites())->filter(fn (UsbPrepBoard $board) => $board->module->silentFor());
    }

    /** Only report a phase from the current, matching USB attempt. */
    public function runningWrites(): Collection
    {
        return UsbPrepBoard::where('state', 'running')
            ->with('module:serial,mac,cid,project_id,phase,progress_updated_at,report_token,provisioning_board')
            ->get()->filter(function (UsbPrepBoard $board) {
                $cm = $board->module;
                return $cm?->report_token && $board->run && hash_equals($board->run, hash('sha256', $cm->report_token))
                    && $cm->mac === $board->mac && $cm->cid && strcasecmp($board->cid, $cm->cid) === 0
                    && $cm->project_id === $board->project_id;
            })->keyBy('serial');
    }

    /** Recheck the displayed attempt and last progress under the same lock as module reports. */
    public function markInterrupted(string $batchId, string $serial, int $attempt, int $lastReport): bool
    {
        return DB::transaction(function () use ($batchId, $serial, $attempt, $lastReport) {
            $board = $this->silentWrites()->get($serial);
            if (!$board || $board->batch_id !== $batchId || $board->attempt !== $attempt
                || $board->module->progress_updated_at->timestamp !== $lastReport) return false;

            $reason = 'Operator marked the USB batch write as interrupted after the board stopped reporting.';
            $this->cancelBoard($board, $reason);
            Cmlog::create(['cm' => $board->mac, 'board' => $board->module->provisioning_board,
                'loglevel' => 'warning', 'msg' => $reason]);
            $this->cleanupEeprom($batchId);
            return true;
        });
    }

    public function allowRetry(string $batchId, string $serial, int $attempt): bool
    {
        return DB::transaction(function () use ($batchId, $serial, $attempt) {
            $batch = $this->batch();
            if (($batch['id'] ?? null) !== $batchId) return false;
            $board = UsbPrepBoard::whereKey($serial)->where('batch_id', $batchId)->where('attempt', $attempt)
                ->whereIn('state', ['done', 'failed', 'blocked', 'retry'])->first();
            if (!$board) return false;
            if ($reason = $this->batchProblem($batch)) throw new RuntimeException($reason);
            return $board->state === 'retry' || $board->update(['state' => 'retry', 'error' => null]);
        });
    }

    public function batchProblem(array $batch): ?string
    {
        try {
            $current = $this->reviewProject($batch['project_id']);
        } catch (RuntimeException $error) {
            return $error->getMessage();
        }
        return $current['fingerprint'] === $batch['fingerprint'] && $current['image'] === $batch['image']
            ? null : 'The approved USB project changed. Stop the batch and review it again.';
    }

    public function boards(string $batchId): Collection
    {
        return UsbPrepBoard::where('batch_id', $batchId)->orderByDesc('updated_at')->orderBy('serial')->get();
    }

    public function reviewProject(int $projectId): array
    {
        return $this->projectReview($projectId, $bytes);
    }

    private function projectReview(int $projectId, ?string &$bytes): array
    {
        $project = Project::with('image')->find($projectId);
        $image = $project?->image;
        if (!$image || strtolower((string) $project->device) !== 'cm4' || $project->storage !== '/dev/mmcblk0') {
            throw new RuntimeException('Choose a CM4 project with an image for eMMC.');
        }
        if ($reason = $image->notReadyReason()) throw new RuntimeException($reason);
        $split = $project->split_image && $image->splitReady();
        $source = $split ? $image->splitPath() : $image->imagepath();
        clearstatcache(true, $source);
        $stat = is_file($source) && is_readable($source) ? stat($source) : false;
        if (!$stat || !$stat['size']) {
            throw new RuntimeException('The selected image file is missing or unreadable.');
        }
        if ($split) {
            $offsets = $image->splitOffsets();
            if ($stat['size'] !== (int) end($offsets)) throw new RuntimeException('The split image length does not match its stored offsets.');
        }
        if (!preg_match('/\A[0-9a-f]{64}\z/', (string) $image->uncompressed_sha256)
            || !$image->uncompressed_size || $image->uncompressed_size % 512 !== 0) {
            throw new RuntimeException('The uncompressed image size and SHA-256 must be ready for verification.');
        }
        if ($project->getRawOriginal('station_setup') !== null) {
            throw new RuntimeException('Use enrolled USB boot with an image-only project to preserve the station boot key.');
        }
        $firmware = $project->eeprom_firmware ?: (string) $this->firmware();
        $bytes = EepromImage::forFirmware($firmware, (string) ($project->eeprom_firmware ? $project->eeprom_settings : $this->settings()));
        $sha = hash('sha256', $bytes);
        return [
            'project_id' => $project->id, 'project' => $project->name, 'image' => $image->filename,
            'image_sha' => $image->uncompressed_sha256, 'firmware' => $firmware, 'eeprom_sha' => $sha,
            'fingerprint' => hash('sha256', ReprovisionIntent::fingerprint($project, $sha)
                .json_encode([$project->orderedScripts()->pluck('scripts.id'), basename($source), $offsets ?? [],
                    $stat['dev'], $stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime']], JSON_THROW_ON_ERROR)),
        ];
    }

    /** A board came: the hour starts again (a stopped mode stays stopped). */
    public function touch(): void
    {
        $this->locked(function () {
            if (($this->until() ?? 0) > now()->timestamp) $this->extend();
        });
    }

    public function reconcileRpiboot(): void
    {
        // Backups, updates and role changes can temporarily stop USB boot. Let them finish.
        app(NetworkChangeGate::class)->start(function () {
            $this->expireInterruptedWrites();
            if (!$this->active() && !$this->boot->owned()) return;

            $this->locked(function () {
                if ($this->active()) {
                    $this->ensureBoot();
                } else {
                    $this->boot->restore();
                }
            });
        });
    }

    private function expireInterruptedWrites(): void
    {
        $cutoff = now()->subHours(Cm::ACTIVE_HOURS);
        DB::transaction(function () use ($cutoff) {
            // An unplugged board cannot poll to discover a rejected retry.
            if ($batch = $this->batch()) {
                $pending = UsbPrepBoard::where('batch_id', $batch['id'])->where('state', 'retry');
                if ($pending->exists() && ($reason = $this->batchProblem($batch))) {
                    $pending->update(['state' => 'blocked', 'error' => $reason]);
                }
            }
            $boards = UsbPrepBoard::whereIn('state', ['issued', 'running'])->where('updated_at', '<', $cutoff)->get();
            foreach ($boards as $board) {
                $cm = Cm::where('serial', $board->serial)->first();
                if ($cm?->report_token && hash_equals($board->run, hash('sha256', $cm->report_token))
                    && $cm->isActive() && $cm->progress_updated_at?->gte($cutoff)) continue;
                $this->cancelBoard($board, 'The USB board stopped reporting. Check its power and USB connection before retrying.');
                $this->cleanupEeprom($board->batch_id);
            }
        });
    }

    private function ensureBoot(): void
    {
        try {
            $this->boot->ensureRunning();
        } catch (RuntimeException $error) {
            DB::transaction(fn () => $this->endMode());
            try {
                $this->boot->restore();
            } catch (RuntimeException $cleanup) {
                report($cleanup);
            }
            throw $error;
        }
    }

    private function extend(): void
    {
        $this->put('usb_prep_until', (string) now()->addMinutes(self::IDLE_MINUTES)->getTimestamp());
    }

    private function change(callable $action): void
    {
        $changed = app(NetworkChangeGate::class)->start(function () use ($action) {
            $this->locked($action);
            return true;
        });
        if ($changed !== true) {
            throw new RuntimeException('The stand is busy with maintenance. Try again shortly.');
        }
    }

    private function locked(callable $action): void
    {
        try {
            Cache::lock('usb-prep', 90)->block(12, $action);
        } catch (LockTimeoutException $error) {
            throw new RuntimeException('USB Prep is changing. Try again shortly.', 0, $error);
        }
    }

    /** The firmware it writes: the one saved, or the newest of the default channel. */
    public function firmware(): ?string
    {
        return $this->get('usb_prep_firmware') ?: (Firmware::allOfChannel('default')[0]->path ?? null);
    }

    public function settings(): string
    {
        $settings = $this->get('usb_prep_settings');

        return $settings === null || trim($settings) === '' ? self::DEFAULT_SETTINGS : $settings;
    }

    public function imageSha(): ?string
    {
        return $this->get('usb_prep_sha256');
    }

    /** What stops it from serving, or null. */
    public function problem(): ?string
    {
        $firmware = $this->firmware();
        if ($firmware === null) {
            return 'There is no EEPROM firmware in the store: get one on the Firmware page.';
        }
        if (!in_array($firmware, array_map(fn ($f) => $f->path, Firmware::all()), true)) {
            return "The EEPROM firmware '$firmware' is no longer in the store: choose another one in Settings → Provisioning.";
        }

        return null;
    }

    /** Saves the firmware and the settings, and makes the image the boards download. The image comes first: what the store
     *  does not have, or what does not fit the bootloader, is refused with the saved ones left as they were. */
    public function save(string $firmware, string $settings): void
    {
        $settings = EepromImage::normalizeConfig($settings);
        $this->write($firmware, $settings);
        $this->put('usb_prep_firmware', $firmware);
        $this->put('usb_prep_settings', $settings);
    }

    /** The image of the firmware and the settings as they are now (a firmware nobody chose is the newest of the store);
     *  its checksum goes with the script. */
    public function build(): void
    {
        $this->write((string) $this->firmware(), $this->settings());
    }

    protected function write(string $firmware, string $settings): void
    {
        $data = EepromImage::forFirmware($firmware, $settings);
        $target = public_path(self::IMAGE);
        $tmp = $target.'.'.bin2hex(random_bytes(4)).'.part';   // one file per writer: two boards cannot share a half-written one
        if (@file_put_contents($tmp, $data) === false || !rename($tmp, $target)) {
            @unlink($tmp);
            throw new RuntimeException("Error writing '$target'");
        }
        $this->put('usb_prep_sha256', hash('sha256', $data));
        $this->put('usb_prep_built', $this->key($firmware, $settings));
    }

    protected function key(string $firmware, string $settings): string
    {
        return $firmware.'|'.hash('sha256', EepromImage::normalizeConfig($settings));
    }

    /** The image is there for the board that asks, and is the one of the firmware and the settings now: a restore without
     *  the uploads loses the file, and a newer firmware may have come into the store since. */
    public function ensureImage(): void
    {
        if (!is_file(public_path(self::IMAGE)) || $this->imageSha() === null
            || $this->get('usb_prep_built') !== $this->key((string) $this->firmware(), $this->settings())) {
            $this->build();
        }
    }

    /** The boards prepared lately, the last first. */
    public function recent(int $limit = 8)
    {
        return Cm::whereNotNull('usb_prep_at')->orderByDesc('usb_prep_at')->limit($limit)->get();
    }
}
