<?php

namespace App\Services\Switch;

use App\Services\Snmp\SnmpError;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The switch snapshot shared by every open Ports page: taken at most once per FRESH_SECONDS (twice
 * the poll's duration for a slow switch), one poll at a time; when the switch stops answering, the
 * last good snapshot stays together with the error and the time it began.
 */
class SnapshotCache
{
    const FRESH_SECONDS = 10;
    const SLOW_POLL = 2.5;
    const LOCK_WAIT = 1;
    const LOCK_SECONDS = 60;
    const KEEP_SECONDS = 86400;
    /* A switch whose last poll failed is asked again after this long: every page poll and module start would wait for its timeout */
    const ERROR_SECONDS = 30;

    protected $id, $take;

    /** @param callable $take takes a new snapshot and may update the private inventory passed by reference */
    public function __construct(string $id, callable $take)
    {
        $this->id = $id;
        $this->take = $take;
    }

    /** ['snapshot' => the last good one or null, 'error' => null or ['message', 'since'], 'checked_at' => unix time or null].
        $notOlderThan: request a newer snapshot, subject to the poll floor and failure backoff.
        $wait: time to wait for another request's poll before taking the stored state; $maxAge: seconds a
        stored snapshot stays good for this reader (a display that may be a little behind), at least the usual life */
    public function current(?int $notOlderThan = null, float $wait = self::LOCK_WAIT, ?int $maxAge = null): array
    {
        $state = $this->stored();
        $reused = $this->reuse($state, $notOlderThan, $maxAge);
        if ($reused !== null)
            return $reused;

        $lock = Cache::lock('switch-snapshot-lock:'.$this->id, self::LOCK_SECONDS);
        try
        {
            $lock->block($wait);
        }
        catch (LockTimeoutException $e)
        {
            return $state + ['busy' => true];   // another request is asking the switch right now
        }
        try
        {
            $state = $this->stored();
            return $this->reuse($state, $notOlderThan, $maxAge) ?? $this->poll($state);
        }
        finally
        {
            $lock->release();
        }
    }

    protected function poll(array $state): array
    {
        $started = Carbon::now();
        $now = $started->getTimestamp();
        $inventory = $state['error'] ? null : ($state['inventory'] ?? null);
        try
        {
            $snapshot = ($this->take)($inventory);
            if ($state['error'])
                Log::info('Switch '.$this->id.' answers again');
            $state = ['snapshot' => $snapshot, 'error' => null, 'checked_at' => $now, 'inventory' => $inventory];
        }
        catch (\Throwable $e)
        {
            // mostly SnmpError; php-snmp also warns outside it, e.g. about a host name it cannot resolve
            if (!$state['error'])
                Log::warning('Switch '.$this->id.' does not answer: '.$e->getMessage(), $e instanceof SnmpError ? [] : ['exception' => $e]);
            $state['error'] = ['message' => $e->getMessage(), 'since' => $state['error']['since'] ?? $now];
            $state['checked_at'] = $now;
            unset($state['inventory']);
        }
        // a poll that fails slowly holds the switch back as long as a slow good one
        $state['took'] = round((Carbon::now()->getPreciseTimestamp(3) - $started->getPreciseTimestamp(3)) / 1000, 3);
        $state['started_ms'] = (int) $started->getPreciseTimestamp(3);
        Cache::put('switch-snapshot:'.$this->id, $state, self::KEEP_SECONDS);
        return $state;
    }

    /** Resuming a saved switch starts without the old inventory, error or backoff. */
    public static function forget(string $host): void
    {
        Cache::forget('switch-snapshot:'.$host);
        Neighbors::forget($host);
    }

    /** The last poll's state without asking the switch (the settings page's list) */
    public function last(): array
    {
        return $this->stored();
    }

    protected function stored(): array
    {
        $state = Cache::get('switch-snapshot:'.$this->id);
        // File cache survives a reboot with an unset clock. A clock step during the poll can
        // also put the start outside the retention window before the cache TTL even starts.
        if (is_array($state) && isset($state['checked_at']))
        {
            $age = Carbon::now()->getTimestamp() - $state['checked_at'];
            // Tolerate small corrections so they cannot trigger a second poll inside the floor.
            if ($age >= -self::FRESH_SECONDS && $age < self::KEEP_SECONDS)
                return $state;
        }
        return ['snapshot' => null, 'error' => null, 'checked_at' => null];
    }

    /* A newer-reading request can shorten the slow-switch delay down to the common floor. */
    protected function reuse(array $state, ?int $notOlderThan, ?int $maxAge): ?array
    {
        if (!$state['checked_at'])
            return null;
        $age = (Carbon::now()->getPreciseTimestamp(3) - ($state['started_ms'] ?? $state['checked_at'] * 1000)) / 1000;
        $duration = max((float) ($state['snapshot']['duration'] ?? 0), (float) ($state['took'] ?? 0));
        $life = max(self::FRESH_SECONDS, $duration > self::SLOW_POLL ? 2 * $duration : 0, $maxAge ?? 0);
        if ($state['error'])
            return $age < max(self::ERROR_SECONDS, $life) ? $state : null;
        if ($notOlderThan !== null && $state['checked_at'] < $notOlderThan)
            return $age < self::FRESH_SECONDS ? $state + ['deferred' => true] : null;
        return $age < $life ? $state : null;
    }
}
