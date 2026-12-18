<?php

namespace App\Support;

use App\Models\Cm;
use App\Models\Project;

/** One estimate for the browser and the stand displays. Only Done can consume the last percent. */
final readonly class RunProgress
{
    private function __construct(public ?int $percent, public ?int $eta, public array $stages = []) {}

    /** A run replaces the previous timeline. Read it before the claim overwrites the module. */
    public static function history(?Cm $previous, ?Project $project): array
    {
        if (!$previous || $previous->phase !== 'done' || !$project || $previous->project_id != $project->id
            || !$previous->image_sha256 || $previous->image_sha256 !== $project->image?->sha256
            || $previous->provisioning_storage !== $project->storage)
            return [];

        $timeline = $previous->timeline ?? [];
        // A restart includes time without power. Never learn it as disk speed.
        if (array_column($timeline, 'from') || in_array('failed', array_column($timeline, 'phase'), true))
            return [];

        $starts = self::starts($timeline);
        $seconds = [];
        $keys = array_keys($starts);
        foreach (array_slice($keys, 1) as $index => $next) {
            $key = $keys[$index];
            $duration = $starts[$next] - $starts[$key];
            if ($duration > 0 && $duration < Cm::ACTIVE_HOURS * 3600)
                $seconds[$key] = $duration;
        }
        return $seconds;
    }

    /** Freeze weights at script issuance. A changing rate changes ETA, never the work already credited. */
    public static function plan(Cm $cm, Project $project, bool $pre, int $postScripts, array $history): array
    {
        $image = $project->image;
        $verify = $image && $project->verify;
        $boot = $cm->os_check === 'pending';
        $mib = (int) $cm->progress_total / 1048576;
        // Cold-start estimates in seconds, with 32 MiB/s write and 40 MiB/s read.
        $plan = array_filter([
            'preinstall' => $pre ? 3 : null,
            'write' => $image ? max(1, (int) ceil($mib / 32)) : null,
            'verify' => $verify ? max(1, (int) ceil($mib / 40)) : null,
            'postinstall' => $boot || $postScripts > (int) $verify || (!$pre && !$image) ? 3 : null,
            'firstboot' => $boot ? 110 : null,
        ]);

        return array_replace($plan, array_intersect_key($history, $plan));
    }

    /** A new script/detail within a phase doesn't restart the clock for that phase. */
    private static function starts(array $timeline): array
    {
        $starts = [];
        foreach ($timeline as $entry) {
            if (isset($entry['phase']) && is_int($entry['at'] ?? null))
                $starts[$entry['phase']] ??= $entry['at'];
        }
        return $starts;
    }

    public static function for(Cm $cm): self
    {
        $plan = $cm->progress_plan;
        $active = $cm->phase;
        if ($active === 'done')
            return new self(100, null);
        if (!$plan)
            return new self($cm->progressPercent(), $cm->silentFor() ? null : $cm->secondsLeft());

        $starts = self::starts($cm->timeline ?? []);
        $failed = $active === 'failed';
        if ($failed)
            $active = array_key_last(array_intersect_key($starts, $plan));
        if (!isset($plan[$active]))
            return new self(null, null);

        $now = $failed ? ($starts['failed'] ?? now()->timestamp) : now()->timestamp;
        $elapsed = max(0, $now - ($starts[$active] ?? $cm->phase_started_at?->timestamp ?? $now));
        if (in_array($active, ['write', 'verify'], true)) {
            $fraction = $cm->progress_total ? min(1, max(0, $cm->progress_bytes / $cm->progress_total)) : 0;
            $remaining = $cm->secondsLeft() ?? (int) ceil((1 - $fraction) * $plan[$active]);
        } else {
            // Timed stages have no byte reports. Wait for confirmation when their estimate expires.
            $fraction = min(0.99, $elapsed / $plan[$active]);
            $remaining = $plan[$active] - $elapsed;
            if ($remaining <= 0)
                $remaining = null;
        }
        if ($failed || $cm->silentFor())
            $remaining = null;

        $earned = 0;
        $eta = $remaining;
        $stages = [];
        $before = true;
        $keys = array_keys($plan);
        foreach ($keys as $index => $key) {
            $weight = $plan[$key];
            if ($key === $active) {
                $before = false;
                $earned += $fraction * $weight;
                $stages[$key] = ['state' => 'active', 'seconds' => $remaining];
            } elseif ($before) {
                $earned += $weight;
                $next = $keys[$index + 1];
                $duration = isset($starts[$key], $starts[$next]) ? max(0, $starts[$next] - $starts[$key]) : null;
                $stages[$key] = ['state' => 'complete', 'seconds' => $duration];
            } else {
                if ($eta !== null)
                    $eta += $weight;
                $stages[$key] = ['state' => 'next', 'seconds' => $weight];
            }
        }
        $percent = min(99, (int) floor(100 * $earned / array_sum($plan)));
        return new self($percent, $eta === null ? null : max(1, $eta), $stages);
    }
}
