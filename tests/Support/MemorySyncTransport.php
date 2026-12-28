<?php

namespace Tests\Support;

use App\Services\Configuration\SyncTransport;
use App\Services\Configuration\ProjectRotation;
use RuntimeException;

class MemorySyncTransport extends SyncTransport
{
    public array $records = [];
    public array $markers = [];
    public bool $failDelete = false;
    public bool $delayDelete = false;
    public ?string $deferred = null;
    public bool $denyReadRelease = false;
    public bool $loseResponse = false;
    public bool $delayCommit = false;
    public array $pending = [];
    public array $reads = [];
    public array $writes = [];
    public string $bucket = 'projects';
    public ?string $failPut = null;
    public ?string $interrupt = null;

    public function scope(): string
    {
        return hash('sha256', $this->bucket);
    }

    public function inventory(array $channel, int $count): array
    {
        $parts = [];
        foreach ($this->records as $path => $record) {
            if (str_starts_with($path, ProjectRotation::blob($channel['key']).'/')) {
                $parts[(int) substr($path, strrpos($path, '-') + 1)] = [strlen($record), hash('sha256', $record)];
            }
        }
        return $parts;
    }

    private function paths(): array
    {
        $paths = [];
        foreach (array_keys($this->records) as $path) {
            if (preg_match('~^([a-f0-9]{64})/[a-f0-9]{64}-(\d+)$~', $path, $parts)) {
                $paths['project-sync/blobs/v2/'.$parts[1].'/'.$parts[2]] = $path;
            }
        }
        return $paths;
    }

    public function listing(array $channel, string $prefix): array
    {
        return array_filter($this->markers + $this->paths(), fn ($key) => str_starts_with($key, $prefix), ARRAY_FILTER_USE_KEY);
    }

    public function marker(array $channel, string $path, bool $remove = false): void
    {
        if ($remove && $this->denyReadRelease && str_contains($path, '/busy/read/')) throw new RuntimeException('Denied.');
        if (!$remove) $this->markers[$path] = true;
        elseif ($record = $this->paths()[$path] ?? null) {
            if ($this->delayDelete) {
                $this->deferred = $record;
                throw new \App\Services\Configuration\UncertainRemoval('Timeout.');
            }
            if ($this->failDelete) throw new RuntimeException('Delete unavailable.');
            unset($this->records[$record]);
        } else unset($this->markers[$path]);
    }

    public function request(array $channel, string $member, int $limit, ?string $upload = null): string
    {
        $path = (!empty($channel['blob']) ? ProjectRotation::blob($channel['key']) : ($channel['slot'] ?? $channel['publication'])).'/'.$member;
        if ($upload !== null) {
            if ($member === $this->failPut) {
                $this->failPut = null;
                throw new RuntimeException('Interrupted upload.');
            }
            $this->writes[] = $member;
            if ($member === 'manifest' && $this->delayCommit) {
                $this->pending[$path] = $upload;
                throw new \App\Services\Configuration\UncertainCommit();
            }
            $this->records[$path] = $upload;
            if ($member === 'manifest' && $this->loseResponse) {
                $this->loseResponse = false;
                throw new \App\Services\Configuration\UncertainCommit();
            }
            return hash('sha256', $upload);
        }
        $this->reads[] = $member;
        if ($member === $this->interrupt) {
            $this->interrupt = null;
            throw new RuntimeException('Simulated interruption.');
        }
        return $this->records[$path] ?? (($channel['check_commit'] ?? false) ? '' : throw new RuntimeException('Missing part.'));
    }
}
