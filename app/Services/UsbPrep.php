<?php

namespace App\Services;

use App\Models\Cm;
use App\Models\Cmlog;
use App\Models\Firmware;
use App\Models\Project;
use App\Models\Setting;
use App\Models\UsbPrepBoard;
use App\Services\Sensor\ReprovisionIntent;
use App\Services\Switch\{SnapshotCache, Stand};
use App\Support\StandMap;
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

    public function startDiagnostics(bool $full): void
    {
        $this->change(function () use ($full) {
            if ($this->active()) throw new RuntimeException('Stop USB Prep or USB → ETH before starting diagnostics.');
            if ($this->runningWrites()->isNotEmpty() || Cm::whereIn('phase', Cm::ACTIVE_PHASES)
                ->where('provisioning_started_at', '>=', now()->subHours(Cm::ACTIVE_HOURS))->exists()) {
                throw new RuntimeException('Wait for provisioning to finish before starting USB Diag.');
            }
            $this->boot->startDiagnostics($full);
        });
    }

    public function stopDiagnostics(string $id): void
    {
        $this->change(fn () => $this->boot->stopDiagnostics($id));
    }

    /** A local confirmation must still match the reviewed state inside the write transaction. */
    public function start(?array $review = null, ?callable $check = null): void
    {
        $this->change(function () use ($review, $check) {
            if ($this->boot->diagnostics()) throw new RuntimeException('Stop USB Diag before starting another USB mode.');
            DB::transaction(function () use ($review, $check) {
                if ($check) $check();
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

    public function stop(?string $expectedBatch = null, ?callable $check = null): void
    {
        $this->change(function () use ($expectedBatch, $check) {
            if ($this->boot->diagnostics()) throw new RuntimeException('USB Diag is active. Refresh the Dashboard.');
            DB::transaction(function () use ($expectedBatch, $check) {
                if ($check) $check();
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
        $oldRun = $board->run;
        $cm = Cm::where('serial', $board->serial)->first();
        if ($cm?->report_token && hash_equals($board->run, hash('sha256', $cm->report_token))) {
            if ($cm->isActive()) $cm->markFailed($reason);
            $cm->report_token = Str::random(40);
            $cm->diagnostics_token = null;
            $cm->diagnostics_requested_at = null;
            $cm->save();
            // Bind a possible automatic return to this closed row, never to a later run of the same serial.
            if ($state === 'interrupted') $board->run = hash('sha256', $cm->report_token);
        }
        $board->update(['state' => $state, 'error' => $reason]);
        Cache::forget('usb-project-script:'.$oldRun);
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
            ->with('module:serial,mac,cid,project_id,phase,progress_updated_at,report_token,provisioning_board,switch_id,switch_port,usb_fallback')
            ->get()->filter(fn (UsbPrepBoard $board) => $board->matchesAttempt())->keyBy('serial');
    }

    /** Recheck the displayed attempt and last progress under the same lock as module reports. */
    public function markInterrupted(string $batchId, string $serial, int $attempt, int $lastReport): bool
    {
        return DB::transaction(function () use ($batchId, $serial, $attempt, $lastReport) {
            $board = $this->silentWrites()->get($serial);
            if (!$board || $board->batch_id !== $batchId || $board->attempt !== $attempt
                || $board->module->progress_updated_at->timestamp !== $lastReport) return false;

            $this->interrupt($board, 'Operator marked the USB batch write as interrupted after the board stopped reporting.', false);
            return true;
        });
    }

    private function interrupt(UsbPrepBoard $board, string $reason, bool $automatic = true): void
    {
        $this->cancelBoard($board, $reason, $automatic ? 'interrupted' : 'failed');
        Cmlog::create(['cm' => $board->mac, 'board' => $board->module->provisioning_board,
            'loglevel' => 'warning', 'msg' => $reason]);
        $this->cleanupEeprom($board->batch_id);
    }

    /** Inside the start transaction, after checking the batch, attempt, transport and hardware identity. */
    public function recoverOnBoot(UsbPrepBoard $board, ?Cm $cm, mixed $boot): bool
    {
        if (!in_array($board->state, ['running', 'interrupted'], true) || !$cm
            || !Str::isUuid($board->boot_id) || !is_string($boot) || !Str::isUuid($boot)
            || strcasecmp($boot, $board->boot_id) === 0) return false;
        $board->setRelation('module', $cm);
        if (!$board->matchesAttempt()) return false;
        if ($board->state === 'running' ? !$cm->silentFor() : $cm->phase !== 'failed') return false;

        // A poll alone can be delayed, replayed or sent by a different machine on the stand.
        $observed = UsbDiagnostics::lastBoot($board->run);
        if (!$observed || $observed['id'] !== $boot || $observed['seen'] > now()->timestamp
            || $observed['seen'] <= now()->timestamp - Cm::STALE_AFTER_STREAMING) return false;

        if ($board->state === 'running') {
            $this->interrupt($board, 'USB batch write interrupted. The same board returned in a new USB boot.');
            $cm->refresh();
        }
        return true;
    }

    public function allowRetry(string $batchId, string $serial, int $attempt): bool
    {
        return DB::transaction(function () use ($batchId, $serial, $attempt) {
            $batch = $this->batch();
            if (($batch['id'] ?? null) !== $batchId) return false;
            $board = UsbPrepBoard::whereKey($serial)->where('batch_id', $batchId)->where('attempt', $attempt)->first();
            if (!$board || ($board->state !== 'retry' && !$board->canRetry())) return false;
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
        [$source, $stat, $offsets] = $image->provisioningSource((bool) $project->split_image);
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
                .json_encode([$project->orderedScripts()->pluck('scripts.id'), basename($source), $offsets,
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
            if ($this->boot->diagnostics()) return;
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
        $this->closeRemovedBoards();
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
                if ($board->state === 'running' && $board->batch_id === ($batch['id'] ?? null)
                    && Str::isUuid($board->boot_id) && $cm?->silentFor() && $board->setRelation('module', $cm)->matchesAttempt()) {
                    $this->interrupt($board, 'USB batch write interrupted after the reporting deadline expired.');
                    continue;
                }
                $this->cancelBoard($board, 'The USB board stopped reporting. Check its power and USB connection before retrying.');
                $this->cleanupEeprom($board->batch_id);
            }
        });
    }

    /** No new SNMP poll. Without reliable disconnect evidence, wait for a different USB boot instead. */
    private function closeRemovedBoards(): void
    {
        $batch = $this->batch();
        if (!$batch) return;
        $stand = null;
        foreach ($this->silentWrites() as $board) {
            if ($board->batch_id !== $batch['id'] || !Str::isUuid($board->boot_id)) continue;
            $seen = UsbDiagnostics::lastBoot($board->run);
            if (!$seen || $seen['id'] !== $board->boot_id || $seen['seen'] > now()->timestamp - Cm::STALE_AFTER_STREAMING
                || !app(UsbDiagnostics::class)->absent($board->serial)) continue;
            $cm = $board->module;
            if (!$cm->usb_fallback) {
                if (!$cm->switch_id || !$cm->switch_port) continue;
                $stand ??= Stand::current(observeOnly: true) ?? [];
                $switch = $stand['switches'][$cm->switch_id] ?? null;
                if (!$switch || !Stand::answering($switch) || $switch['same_as'] || Stand::tileOf($stand['map'], $cm)) continue;
                $age = now()->timestamp - $switch['checked_at'];
                if ($age < 0 || $age > 2 * SnapshotCache::FRESH_SECONDS) continue;
                $ports = array_filter($stand['map']['tiles'] ?? [], fn ($port) =>
                    $port['switch_id'] === $cm->switch_id && $port['board_port'] === $cm->switch_port);
                if (count($ports) !== 1) continue;
                $port = reset($ports);
                if ($port['sfp'] || !StandMap::idlePort($port)) continue;
            }

            DB::transaction(function () use ($board, $seen) {
                $current = UsbPrepBoard::with('module')->whereKey($board->serial)->where('state', 'running')
                    ->where('run', $board->run)->where('attempt', $board->attempt)->first();
                $location = ['switch_id', 'switch_port', 'usb_fallback'];
                if (!$current || $current->batch_id !== ($this->batch()['id'] ?? null)
                    || $current->boot_id !== $board->boot_id || !$current->matchesAttempt() || !$current->module->silentFor()
                    || $current->module->only($location) !== $board->module->only($location)
                    || UsbDiagnostics::lastBoot($current->run) !== $seen
                    || !$current->module->progress_updated_at->eq($board->module->progress_updated_at)) return;
                $this->interrupt($current, 'USB batch write interrupted. The board was disconnected.');
            });
        }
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
            return "The EEPROM firmware '$firmware' is no longer in the store: choose another one in Settings → USB Prep.";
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
