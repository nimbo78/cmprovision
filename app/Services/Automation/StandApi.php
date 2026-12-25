<?php

namespace App\Services\Automation;

use App\Models\{Cm, Image, Project, User};
use App\Services\Switch\Stand;
use App\Services\UsbPrep;
use App\Support\{AppVersion, BatchSummary, ModuleDiagnostics, ModuleHardware, ShortCause, SwitchCard, SwitchDisplayOrder};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;

/** Explicit projections only. Models can contain credentials, script bodies, SSH output and signed URLs. */
final class StandApi
{
    public function run(Action $action, User $user, array $input): array
    {
        abort_unless($action->allowed($user), 403, 'Missing stand token permission.');
        $args = $action->validate($input);

        return match ($action) {
            Action::Station => $this->station(),
            Action::Modules => $this->modules($args),
            Action::Module => $this->details($args['serial']),
            Action::Switches => $this->switches(),
            Action::Ports => $this->switches((int) $args['switch_id']),
            Action::Projects => $this->projects($args),
            Action::Images => $this->page(Image::query(), $args, fn (Image $image) =>
                $image->only(['id', 'filename', 'sha256', 'uncompressed_sha256', 'uncompressed_size', 'download_state'])
                    + ['ready' => $image->isReady() && $image->hasLocalFile()]),
            Action::UsbStatus, Action::StartPrep, Action::StartEth, Action::StopUsb, Action::FlashAgain, Action::MarkInterrupted =>
                app(StandUsb::class)->run($action, $args),
            Action::Prepare, Action::Confirm, Action::Operation =>
                app(StandReprovision::class)->run($action, $user, $args),
        };
    }

    private function station(): array
    {
        $usb = app(UsbPrep::class);
        $batch = BatchSummary::forDashboard();
        return [
            'api_version' => 1, 'app_version' => AppVersion::text(), 'hostname' => gethostname(),
            'observed_at' => now()->toISOString(),
            'active_project' => Project::getActive()?->only(['id', 'name', 'device', 'image_id', 'verify', 'os_check']),
            'usb_mode' => $usb->batch() !== null ? 'usb_eth' : ($usb->active() ? 'usb_prep' : 'off'),
            'batch' => $batch ? ['open' => $batch->open, 'counts' => $batch->counts,
                'silent' => $batch->silent, 'eta_seconds' => $batch->leftSeconds] : null,
        ];
    }

    private function page(Builder $query, array $args, callable $map): array
    {
        $limit = (int) ($args['limit'] ?? Action::PAGE_SIZE);
        $rows = $query->where('id', '>', (int) ($args['after'] ?? 0))->orderBy('id')->limit($limit + 1);
        $items = [];
        // A module can carry several MiB of logs. Keep only the public projection of each row.
        foreach ($rows->cursor() as $row) {
            if (count($items) === $limit) return ['items' => $items, 'next_after' => $lastId];
            $items[] = $map($row);
            $lastId = $row->id;
        }
        return ['items' => $items, 'next_after' => null];
    }

    private function projects(array $args): array
    {
        $active = Project::getActiveId();
        return $this->page(Project::query(), $args, fn (Project $p) =>
            $p->only(['id', 'name', 'device', 'storage', 'image_id', 'verify', 'os_check', 'reprovision'])
                + ['active' => $p->id === $active]);
    }

    private function modules(array $args): array
    {
        $query = Cm::query();
        foreach (['phase', 'project_id'] as $key)
            if (isset($args[$key]))
                $query->where($key, $args[$key]);
        if (isset($args['q'])) {
            // SQLite instr treats wildcard characters as ordinary text.
            $query->where(function ($q) use ($args) {
                foreach (['hostname', 'serial', 'mac'] as $column)
                    $q->orWhereRaw("instr(lower($column), lower(?)) > 0", [$args['q']]);
            });
        }
        return $this->page($query, $args, $this->module(...));
    }

    private function module(Cm $cm): array
    {
        $progress = $cm->runProgress();
        $cause = ShortCause::for($cm)['cause'] ?? null;
        // The writer's "Codes" suffix may contain arbitrary text from a module.
        if ($cause && str_starts_with((string) $cm->phase_detail, 'Error during dd'))
            $cause = explode(' (', $cause, 2)[0];
        if ($cm->phase === 'failed' && ModuleDiagnostics::eepromFailure($cm) === 'no-spi')
            $cause = ShortCause::webFailure($cm)['label'];
        return $cm->only(['id', 'serial', 'mac', 'hostname', 'project_id', 'image_filename', 'switch_id',
            'switch_port', 'phase', 'os_state', 'usb_fallback']) + [
            'usb_prep' => $cm->usb_prep_at !== null,
            'outcome' => match ($cm->phase) {
                'done' => $cm->usb_prep_at ? 'prepared' : 'done',
                'failed' => 'failed',
                default => null,
            },
            'started_at' => $cm->provisioning_started_at?->toISOString(),
            'finished_at' => $cm->finishedAt()?->toISOString(),
            'running' => $cm->isRunning(), 'silent_seconds' => $cm->silentFor(), 'cause' => $cause,
            'progress' => ['percent' => $progress->percent, 'eta_seconds' => $progress->eta,
                'phase_percent' => $cm->progressPercent(), 'bytes_per_second' => $cm->bytesPerSecond(),
                'updated_at' => $cm->progress_updated_at?->toISOString(), 'slow_write' => $cm->slowWrite()],
        ];
    }

    private function details(string $serial): array
    {
        $cm = Cm::where('serial', $serial)->first();
        abort_unless($cm, 404, 'Unknown module serial.');
        $report = ModuleDiagnostics::summary($cm->storage_diagnostics);
        return $this->module($cm) + [
            'image_sha256' => $cm->image_sha256, 'utility_os' => $cm->utility_os,
            'hardware' => Arr::only(ModuleHardware::forModule($cm), ['model', 'revision', 'ram', 'emmc', 'wifi',
                'sku', 'reserve', 'wear_level', 'wear_warning', 'wear', 'wear_saved', 'emmc_chip', 'flash']),
            'diagnostics_at' => $cm->storage_diagnostics_at?->toISOString(),
            'issues' => array_map(fn ($issue) => Arr::only($issue, ['code', 'severity', 'title', 'advice']), $report['issues'] ?? []),
            'stages' => $cm->runProgress()->stages,
        ];
    }

    private function switches(?int $only = null): array
    {
        $stand = Stand::current(observeOnly: true);
        $items = [];
        foreach (SwitchDisplayOrder::all() as $switch) {
            $id = $switch->id;
            if ($only !== null && $id !== $only)
                continue;
            $state = $stand['switches'][$id] ?? null;
            $panel = $stand['map']['switches'][$id]['panel'] ?? null;
            $card = $state ? SwitchCard::fromState($state, $panel, now()->getTimestamp()) : [];
            $status = ['id' => $id, 'name' => $switch->hostname(), 'enabled' => $switch->enabled,
                'model' => $card['model'] ?? null, 'serial' => $card['serial'] ?? null,
                'poll' => !$switch->enabled ? 'disabled' : ($card['poll'] ?? 'waiting'),
                'checked_at' => $state['checked_at'] ?? null, 'same_as' => $state['same_as'] ?? null];
            if ($only === null) {
                $items[] = $status;
                continue;
            }

            // Do not present an offline switch's saved MAC table as live cabling.
            if ($switch->enabled && $state && Stand::answering($state) && !$state['same_as']) {
                foreach ($stand['map']['tiles'] ?? [] as $tile)
                    if ($tile['switch_id'] === $id)
                        $items[] = $this->port($tile);
            }
            return ['switch' => $status, 'items' => $items];
        }
        abort_if($only !== null, 404, 'Unknown switch ID.');
        return ['items' => $items];
    }

    private function port(array $tile): array
    {
        $state = $tile['filter'] === 'recognized' ? 'recognized' : $tile['state'];
        return [
            'id' => $tile['key'], 'name' => $tile['name'], 'if_index' => $tile['ifIndex'],
            'state' => $state === 'foreign' ? 'unrecognized' : $state,
            'link_up' => $tile['link_up'], 'speed_mbps' => $tile['speed'],
            'poe_state' => $tile['poe']['state'] ?? null, 'watts' => $tile['poe']['watts'] ?? null,
            'peer_switch' => $tile['link'], 'serials' => array_column($tile['modules'], 'serial'),
        ];
    }
}
