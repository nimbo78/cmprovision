<?php

namespace App\Console\Commands;

use App\Services\StationUpdatesControl;
use App\Services\Switch\Stand;
use App\Support\WallboardSnapshot;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

class Wallboard extends Command
{
    private const INTERVAL_SECONDS = 2;

    protected $signature = 'wallboard:snapshot {--watch : Keep producing a snapshot every two seconds}
        {--watch-switches : Refresh the switch cache for the watcher in a separate process}
        {--output= : Write each snapshot to this file (atomically, readable by everyone) instead of stdout}';
    protected $description = 'Shared local read-only data for HDMI and FPMS displays';

    public function handle(WallboardSnapshot $snapshots): int
    {
        if ($this->option('watch-switches'))
            return $this->watchSwitches();

        $output = $this->option('output');
        if ($output !== null && (!is_string($output) || !str_starts_with($output, '/') || !is_dir(dirname($output)) || !is_writable(dirname($output))))
        {
            $this->error('The output must be a file in an existing writable directory.');
            return 1;
        }
        $watch = (bool) $this->option('watch');
        // systemd stops the watcher and poller together. The foreground watcher also
        // releases the child on exit so it cannot keep polling without a display.
        $poller = $watch ? (new Process([PHP_BINARY, base_path('artisan'), 'wallboard:snapshot', '--watch-switches']))
            ->setTimeout(null)->disableOutput() : null;
        try {
            do {
                if (app(StationUpdatesControl::class)->pending()) {
                    if (!$watch) return 1;
                    sleep(self::INTERVAL_SECONDS);
                    continue;
                }
                try {
                    $json = json_encode($this->sample($snapshots, $watch), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
                    $output === null ? $this->line($json) : $this->store($output, $json);
                    if ($poller && !$poller->isRunning())
                        $poller->start();
                } catch (\Throwable $e) {
                    report($e);
                    // Keep the last good file and never write credentials or raw errors to stdout.
                    if ($output === null)
                        $this->line(json_encode(['version' => 1, 'error' => 'Snapshot unavailable']));
                    if (!$watch) return 1;
                }
                if ($watch) sleep(self::INTERVAL_SECONDS);
            } while ($watch);
        } finally {
            $poller?->stop(1);
        }
        return 0;
    }

    private function watchSwitches(): never
    {
        while (true) {
            if (!app(StationUpdatesControl::class)->pending()) {
                try {
                    Stand::refreshSnapshots(WallboardSnapshot::WALLBOARD_SECONDS);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
            sleep(self::INTERVAL_SECONDS);
        }
    }

    /** The same publisher keeps running across station time-zone changes. */
    public function sample(WallboardSnapshot $snapshots, bool $cacheOnly = false): array
    {
        config(['app.display_timezone' => app(\App\Support\SystemTimezone::class)->current()]);
        return $snapshots->current($cacheOnly);
    }

    /* The reader never sees a half-written file: write beside it, then rename over it. */
    protected function store(string $path, string $json): void
    {
        $temporary = tempnam(dirname($path), '.snapshot-');
        if ($temporary === false)
            throw new \RuntimeException('No temporary file for the snapshot.');
        try {
            file_put_contents($temporary, $json."\n");
            chmod($temporary, 0644);
            rename($temporary, $path);
        } finally {
            if (is_file($temporary))
                unlink($temporary);
        }
    }
}
