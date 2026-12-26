<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class StationUpdates
{
    const COMPONENTS = ['application', 'utility-os'];
    const TTL = 600;
    private const TICKET_PREFIX = 'station-update-reviewed:';
    public function __construct(private StationUpdatesControl $control) {}
    public function preferences(): array
    {
        return array_combine(self::COMPONENTS, array_map(fn ($part) => Setting::find('updates_check_'.$part)?->value === '1', self::COMPONENTS));
    }
    public function savePreferences(bool $application, bool $utility): void
    {
        foreach (array_combine(self::COMPONENTS, [$application, $utility]) as $part => $enabled)
            Setting::updateOrCreate(['key' => 'updates_check_'.$part], ['value' => $enabled ? '1' : '0']);
    }
    public function check(?array $components = null): array
    {
        $components ??= self::COMPONENTS;
        return $this->control->request(['action' => 'check', 'nonce' => bin2hex(random_bytes(32)), 'components' => $components]);
    }
    public function timer(): void
    {
        if (!$this->control->available() || $this->control->pending() || app(StationBackupsControl::class)->pending()) return;
        if (!empty($this->control->status()['schedule'])) {
            $tick = $this->control->request(['action' => 'tick']);
            if (isset($tick['id']) || !empty($tick['waiting'])) return;
        }
        // Keep cleanup hourly even though the installation window needs a finer timer.
        if (Cache::add('station-updates-hourly', true, 3600)) $this->scheduled();
    }

    public function scheduled(): void
    {
        if (!$this->control->available() || $this->control->pending() || app(StationBackupsControl::class)->pending()) return;
        Cache::lock('station-updates-schedule', 20)->get(function () {
            // The cached projection cannot expire files; use the fixed local root broker.
            $status = $this->control->request(['action' => 'status']);
            if (!empty($status['operation']) && !in_array($status['operation']['state'] ?? '', ['ready', 'succeeded', 'rolled-back', 'failed', 'canceled'], true)) return;
            $due = [];
            foreach ($this->preferences() as $part => $enabled) {
                $last = (int) (Setting::find('updates_last_attempt_'.$part)?->value ?? 0);
                if ($enabled && now()->timestamp - $last >= 86400) $due[] = $part;
            }
            if (!$due) return;
            $this->check($due);
            foreach ($due as $part) Setting::updateOrCreate(['key' => 'updates_last_attempt_'.$part], ['value' => (string) now()->timestamp]);
        });
    }
    public function download(string $component, string $tag): array
    {
        if (!in_array($component, self::COMPONENTS, true) || !preg_match('/\A(?:v[0-9]+\.[0-9]+\.[0-9]+|utility-os-[0-9]{4}\.[0-9]{2}(?:\.[0-9]+)?)\z/D', $tag))
            throw new \InvalidArgumentException('Choose a verified stable release.');
        return $this->control->request(['action' => 'download', 'nonce' => bin2hex(random_bytes(32)), 'component' => $component, 'tag' => $tag]);
    }
    public function prepare(string $action, string $target, string $actor): array
    {
        $status = $this->control->status();
        if ($this->control->pending()) throw new \RuntimeException('Another update is in maintenance or needs recovery.');
        $request = ['action' => $action, 'nonce' => bin2hex(random_bytes(32))];
        $spaceTarget = null;
        if ($action === 'apply') {
            $ready = collect($status['ready'] ?? [])->firstWhere('id', $target);
            if (!$ready) throw new \RuntimeException('Download and verify the selected update first.');
            $request += ['candidate' => $target, 'receipt' => $ready['receipt']];
            $description = $ready['release']['component'].' '.$ready['release']['version'];
            if ($ready['release']['component'] !== 'utility-os') $spaceTarget = ['candidate' => $target];
        } elseif ($action === 'rollback') {
            $previous = collect($status['recoveries'] ?? [])->firstWhere('id', $target);
            if (!$previous) throw new \RuntimeException('No retained recovery snapshot is available for this operation.');
            $request += ['operation' => $target];
            $version = $previous['previous_version'] ?? 'the recorded previous version';
            if ($previous['component'] === 'utility-os') {
                $description = 'Restore Utility OS '.$version.' for subsequent boots.';
                if ($previous['previous_bundled'] ?? false) {
                    $description .= ' This point requires the same bundled version in the installed cmprovision package.';
                }
            } else {
                $description = 'Restore cmprovision '.$version.', its data and the saved Utility OS selection. Changes after that snapshot will be lost.';
                if (version_compare($version, '2.31.5', '<') && collect($status['recoveries'])->contains('component', 'utility-os')) {
                    $description .= ' The older updater keeps one shared point and can remove the Utility OS recovery point.';
                }
                $spaceTarget = ['operation' => $target];
            }
        } elseif ($action === 'activate') {
            if (!preg_match('/\A(?:bundled-modern|managed:[0-9]{4}\.[0-9]{2}(?:\.[0-9]+)?)\z/D', $target)) throw new \InvalidArgumentException('Invalid Utility OS selection.');
            $request += ['selector' => $target];
            $description = 'Use Utility OS '.$target.' for subsequent boots.';
        } else throw new \InvalidArgumentException('Unknown update action.');
        $space = $spaceTarget === null ? null : $this->spaceEstimate($spaceTarget);
        $review = ['action' => $action, 'target' => $target, 'description' => $description, 'space' => $space,
            'token' => null, 'expires_at' => now()->timestamp + self::TTL];
        if ($space !== null && !$space['sufficient']) return $review;

        $review['token'] = bin2hex(random_bytes(32));
        Cache::put(self::TICKET_PREFIX.$review['token'], ['actor' => $actor, 'request' => $request, 'expires_at' => $review['expires_at']], self::TTL);
        return $review;
    }

    public function spaceEstimate(array $target = ['component' => 'application']): array
    {
        $unavailable = ['sufficient' => false, 'volumes' => [], 'error' => 'The local updater returned an incomplete estimate.'];
        try {
            $estimate = $this->control->request(['action' => 'space'] + $target);
        } catch (\RuntimeException $error) {
            $unavailable['error'] = $error->getMessage();
            return $unavailable;
        }
        $sufficient = $estimate['sufficient'] ?? null;
        $volumes = $estimate['volumes'] ?? null;
        if (!is_bool($sufficient) || !is_array($volumes) || !array_is_list($volumes) || !$volumes) return $unavailable;
        foreach ($volumes as $volume) {
            if (!is_string($volume['location'] ?? null) || trim($volume['location']) === '') return $unavailable;
            foreach (['required', 'free', 'reclaimable', 'shortfall'] as $field) {
                $bytes = $volume[$field] ?? null;
                // JSON integers beyond PHP_INT_MAX become floats on 32-bit systems.
                $whole = is_int($bytes) || (is_float($bytes) && is_finite($bytes) && floor($bytes) === $bytes);
                if (!$whole || $bytes < 0) return $unavailable;
            }
            if ($sufficient && $volume['shortfall'] > 0) return $unavailable;
        }
        return ['sufficient' => $sufficient, 'volumes' => $volumes];
    }
    public function confirm(string $token, string $actor): array
    {
        return Cache::lock('station-update-confirm', 20)->block(1, function () use ($token, $actor) {
            $ticket = preg_match('/\A[0-9a-f]{64}\z/D', $token) ? Cache::get(self::TICKET_PREFIX.$token) : null;
            if (!is_array($ticket) || !hash_equals($ticket['actor'], $actor) || $ticket['expires_at'] <= now()->timestamp)
                throw new \RuntimeException('The confirmation expired or belongs to another session. Review the update again.');
            // Keep the same nonce for a lost/retried reply: root decides if it has already run.
            $result = $this->control->request($ticket['request']);
            Log::notice('Station update requested', ['action' => $ticket['request']['action'], 'operation' => $result['id'] ?? null]);
            return $result;
        });
    }
    public function abandon(string $token, string $actor): void
    {
        Cache::lock('station-update-confirm', 20)->block(1, function () use ($token, $actor) {
            $ticket = preg_match('/\A[0-9a-f]{64}\z/D', $token) ? Cache::get(self::TICKET_PREFIX.$token) : null;
            if (!is_array($ticket) || !hash_equals($ticket['actor'], $actor))
                throw new \RuntimeException('The confirmation expired or belongs to another session.');
            Cache::forget(self::TICKET_PREFIX.$token);
        });
    }
    public function cancel(string $id): array { return $this->control->request(['action' => 'cancel', 'id' => $id]); }
}
