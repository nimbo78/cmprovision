<?php

namespace App\Services\Configuration;

use RuntimeException;
use Throwable;

/** One replaceable manifest per publisher and signed project. No file or project names in the index. */
final class ProjectRotation
{
    private const BUSY = 'project-sync/v2/busy/';
    private const SWEEP = 'project-sync/v2/sweep/';
    private const REFS = 'project-sync/v2/refs/';

    public function __construct(private SyncTransport $store) {}

    public static function slot(string $sender, string $project): string
    {
        return hash('sha256', $sender.'/'.$project);
    }

    public static function blob(#[\SensitiveParameter] string $key): string
    {
        return hash('sha256', hex2bin($key));
    }

    // Register before checking the other side of the barrier. A reader must not open the old
    // manifest while its files are being retired. This requires strongly consistent PUT/LIST.
    public function enter(#[\SensitiveParameter] array $channel, string $operation, bool $write): ?string
    {
        if (!isset($channel['slot'])) return null;
        $prefix = self::BUSY.($write ? $channel['slot'] : 'read').'/';
        // The workspace lock serializes retries of this operation. Reclaim its own interrupted
        // transfer marker without ever releasing a different operation's guard.
        $owner = $prefix.str_replace('-', '', $operation);
        $claim = $owner.bin2hex(random_bytes(16));
        try {
            $this->store->marker($channel, $claim);
            $busy = $this->store->listing($channel, self::BUSY);
            if (!isset($busy[$claim]) || $this->store->listing($channel, self::SWEEP)) {
                throw new RuntimeException('Project storage is being cleaned. Retry shortly. If this persists, check for abandoned S3 guards.');
            }
            foreach ($busy as $key => $_) {
                if ($key === $claim) continue;
                if (str_starts_with($key, $owner)) {
                    $this->store->marker($channel, $key, true);
                } elseif ($write && str_starts_with($key, $prefix)) {
                    throw new RuntimeException('This project already has a publication in progress. Retry later.');
                }
            }
            return $claim;
        } catch (Throwable $e) {
            $this->leave($channel, $claim);
            throw $e;
        }
    }

    public function leave(#[\SensitiveParameter] array $channel, ?string $claim): bool
    {
        if ($claim === null) return true;
        try {
            $this->store->marker($channel, $claim, true);
            return true;
        } catch (Throwable) {
            // A stranded guard can only defer collection. Do not mask the original transfer result.
            return false;
        }
    }

    /** Pin before writing even the first part. A failed PUT cannot retire the previous manifest. */
    public function pin(#[\SensitiveParameter] array $channel): void
    {
        if (isset($channel['slot'])) {
            $this->store->marker($channel, self::REFS.$channel['slot'].'/'.self::blob($channel['key']));
        }
    }

    /** Only after committing the new manifest. Keep obsolete pins until the last DELETE succeeds. */
    public function retire(#[\SensitiveParameter] array $channel, ?string $claim, #[\SensitiveParameter] array $blobs): array
    {
        if ($claim === null) return [];
        $live = [];
        foreach ($blobs as $file) $live[self::blob($file['key'])] = true;
        $barrier = self::SWEEP.bin2hex(random_bytes(16));
        $result = ['rotation_pending' => true, 'removed_parts' => 0];
        try {
            $this->store->marker($channel, $barrier);
            if (array_keys($this->store->listing($channel, self::SWEEP)) !== [$barrier]
                || array_keys($this->store->listing($channel, self::BUSY)) !== [$claim]) return $result;
            $own = $others = [];
            foreach ($this->store->listing($channel, self::REFS) as $path => $_) {
                if (!preg_match('~\Aproject-sync/v2/refs/([a-f0-9]{64})/([a-f0-9]{64})\z~', $path, $parts)) return $result;
                if ($parts[1] === $channel['slot']) $own[$parts[2]] = $path;
                else $others[$parts[2]] = true;
            }
            if (array_diff_key($live, $own)) return $result;
            foreach (array_diff_key($own, $live) as $blob => $path) {
                if (!isset($others[$blob])) {
                    $prefix = 'project-sync/blobs/v2/'.$blob.'/';
                    $items = $this->store->listing($channel, $prefix);
                    foreach ($items as $part => $_) {
                        if (!preg_match('~\A'.preg_quote($prefix, '~').'(?:0|[1-9][0-9]{0,5})\z~', $part)) return $result;
                    }
                    foreach ($items as $part => $_) {
                        $this->store->marker($channel, $part, true);
                        $result['removed_parts']++;
                    }
                }
                $this->store->marker($channel, $path, true);
            }
            $result['rotation_pending'] = false;
        } catch (UncertainRemoval) {
            // A late DELETE could destroy a part or pin reused by the next publisher.
            $barrier = null;
            $result['storage_blocked'] = true;
        } catch (Throwable) {
            // The new share is already valid. Its next publication will retry leftover pins.
        } finally {
            if (!$this->leave($channel, $barrier)) $result['storage_blocked'] = $result['rotation_pending'] = true;
        }
        return $result;
    }
}
