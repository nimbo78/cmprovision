<?php

namespace App\Services;

use App\Models\Cm;
use App\Models\Project;
use App\Models\StationSetupRun;
use App\Services\Sensor\ProvisionerKey;
use Illuminate\Support\Facades\DB;

class StationSetup
{
    public function begin(Cm $cm, Project $project, ?array $settings = null): void
    {
        $generation = $cm->stationSetupGeneration();
        if (!$project->verify || !$project->image || !preg_match('#^/dev/mmcblk[0-9]+$#D', $project->storage)
            || !preg_match('/^[a-f0-9]{16}$/D', (string) $cm->serial) || !preg_match('/^[a-f0-9]{32}$/D', (string) $cm->cid)
            || $generation === null)
            throw new \RuntimeException('Station setup requires verification, eMMC/SD and a reported serial and storage CID.');
        self::prune();
        $settings ??= $project->station_setup;
        if (!is_array($settings)) throw new \RuntimeException('The installed OS access configuration is unavailable.');
        $settings['hostname'] = str_replace('{serial}', $cm->serial, (string) $settings['hostname']);
        $code = null;
        if (($settings['web_setup'] ?? false) === true) {
            $code = '';
            $alphabet = 'ABCDEFGHIJKLMNPQRSTUVWXYZ234567';
            for ($i = 0; $i < 16; ++$i) $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $run = StationSetupRun::updateOrCreate(['cm_id' => $cm->id], [
            'run' => $generation, 'settings' => $settings, 'state' => 'pending',
            'web_setup_code' => $code, 'target_serial' => $cm->serial, 'target_cid' => $cm->cid,
            'target_mac' => $cm->mac, 'target_project_id' => $project->id,
            'host_key' => null, 'approved_fingerprint' => null, 'expires_at' => now()->addHours(12),
        ]);
        \App\Jobs\ExpireStationSetup::dispatch($run->id)->delay($run->expires_at)->afterCommit();
    }

    public static function validFingerprint(string $fingerprint): bool
    {
        return preg_match('#^SHA256:([A-Za-z0-9+/]{43})$#D', $fingerprint, $match) === 1
            && rtrim(base64_encode(base64_decode($match[1], true)), '=') === $match[1];
    }

    public function target(string $generation): ?Cm
    {
        if (!preg_match('/^[A-Za-z0-9]{40}$/D', $generation)) return null;
        // A local operator can also retire a disconnected target after its temporary journal expires.
        $matches = Cm::where('station_setup_required', true)->whereIn('phase', Cm::ACTIVE_PHASES)
            ->cursor()->filter(fn (Cm $cm) => $cm->stationSetupGeneration() === $generation)->take(2)->collect();
        return $matches->count() === 1 ? $matches->first() : null;
    }

    public function cancel(Cm $target, string $generation): bool
    {
        return ModuleOperationLock::run([$target->serial], fn () => DB::transaction(function () use ($target, $generation) {
            $current = $this->target($generation);
            if (!$current || !$current->is($target)) return false;
            StationSetupRun::where('cm_id', $current->id)->where('run', $generation)->delete();
            $current->markFailed('Installed OS access canceled by the source operator.')->save();
            return true;
        }));
    }

    /** The caller obtains this fingerprint on an independent, trusted operator channel. */
    public function authorize(Cm $target, string $generation, string $fingerprint): bool
    {
        if (!self::validFingerprint($fingerprint)) return false;
        return ModuleOperationLock::run([$target->serial], fn () => DB::transaction(function () use ($target, $generation, $fingerprint) {
            $cm = $target->fresh();
            if (!$cm || !$cm->station_setup_required || $cm->phase !== 'postinstall' || $cm->serial !== $target->serial
                || $cm->mac !== $target->mac || $cm->cid !== $target->cid || $cm->project_id !== $target->project_id
                || $cm->stationSetupGeneration() !== $generation) return false;

            return StationSetupRun::forTarget($cm)->where('state', 'pending')->where('expires_at', '>', now())
                ->where(fn ($q) => $q->whereNull('approved_fingerprint')->orWhere('approved_fingerprint', $fingerprint))
                ->update(['approved_fingerprint' => $fingerprint]) === 1;
        }));
    }

    public function prepare(Cm $cm, Project $project, string $server): string
    {
        $run = StationSetupRun::forTarget($cm)->where('expires_at', '>', now())->first();
        if (!$run || !$cm->station_setup_required) throw new \RuntimeException('This installed OS setup has expired. Start a fresh run.');
        if ($run->state === 'applied' && $run->approved_fingerprint !== null)
            return "#!/bin/sh\necho 'OS setup already applied for this provisioning run'\n";
        if ($run->state !== 'pending' || $run->settings === null) throw new \RuntimeException('This installed OS setup is unavailable.');
        $profile = $run->settings['profile'] ?? 'station';
        return view('scriptexecute.station-setup', [
            'stationStorage' => $project->storage, 'stationSerial' => $cm->serial, 'stationCid' => $cm->cid,
            'stationRun' => $run->run, 'stationPublic' => app(ProvisionerKey::class)->ensure(),
            'stationUrl' => \App\Support\ModuleTransport::origin($server).'/station-setup',
            'stationProfile' => $profile,
            'requiresWebSetup' => ($run->settings['web_setup'] ?? false) === true,
            'stationHelperUrl' => \App\Support\ModuleTransport::origin($server).'/tools/image-access',
            'stationHelperSha256' => $profile === 'raspios' ? hash_file('sha256', public_path('tools/image-access')) : null,
        ])->render();
    }

    public static function prune(): void
    {
        StationSetupRun::where('expires_at', '<', now())->delete();
    }
}
