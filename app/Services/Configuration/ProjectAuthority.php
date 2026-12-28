<?php

namespace App\Services\Configuration;

use App\Models\Project;
use App\Models\Setting;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Station signing identity and local publication policy. Never export the signing key with a project. */
class ProjectAuthority
{
    private const IDENTITY = 'project_sync_identity';

    private function pair(): string
    {
        $row = Setting::find(self::IDENTITY);
        if (!$row) {
            $row = Setting::firstOrCreate(['key' => self::IDENTITY],
                ['value' => Crypt::encryptString(base64_encode(sodium_crypto_sign_keypair()))]);
        }
        return base64_decode(Crypt::decryptString($row->value), true);
    }

    public function key(): string
    {
        return bin2hex(sodium_crypto_sign_publickey($this->pair()));
    }

    private function link(int $project): object
    {
        Project::findOrFail($project);
        DB::table('project_sync_links')->insertOrIgnore(['project_id' => $project, 'sync_id' => (string) Str::uuid(),
            'policy_revision' => (string) Str::uuid()]);
        return DB::table('project_sync_links')->where('project_id', $project)->firstOrFail();
    }

    public function setMaster(int $project, ?string $master): void
    {
        if ($master !== null && !preg_match('/\A[0-9a-f]{64}\z/', $master)) {
            throw new RuntimeException('Use the complete station public key shown in Project sync.');
        }
        DB::transaction(function () use ($project, $master) {
            if ($master === null && !DB::table('project_sync_links')->where('project_id', $project)->exists()) return;
            $link = $this->link($project);
            if ($link->master !== $master) {
                DB::table('project_sync_links')->where('project_id', $project)->update([
                    'master' => $master, 'policy_revision' => (string) Str::uuid(),
                ]);
            }
        });
    }

    public function publicationPolicy(int $project): array
    {
        $link = $this->link($project);
        $this->checkPublisher($project);
        return ['id' => $link->sync_id, 'master' => $link->master, 'revision' => $link->policy_revision];
    }

    public function checkPublisher(int $project, ?array $expected = null): void
    {
        Project::findOrFail($project);
        $link = DB::table('project_sync_links')->where('project_id', $project)->first();
        if ($link?->master !== null && $link->master !== $this->key()) {
            throw new RuntimeException('Only the designated master can publish this project.');
        }
        if ($expected && (!$link || $expected['id'] !== $link->sync_id || $expected['master'] !== $link->master
            || ($expected['revision'] ?? null) !== $link->policy_revision)) {
            throw new RuntimeException('The publishing policy changed. Create a fresh publication.');
        }
    }

    public function sign(int $project, array $manifest, ?string $blobDigest = null): array
    {
        $link = $this->link($project);
        $pair = $this->pair();
        $sender = bin2hex(sodium_crypto_sign_publickey($pair));
        if ($link->master !== null && $link->master !== $sender) {
            throw new RuntimeException('Only the designated master can publish this project.');
        }
        // A receiving copy may need a unique local name. Publish its original name back to peers.
        $aliases = self::aliases($link);
        foreach ($manifest['objects'] as &$object) {
            $name = $object['data']['name'] ?? null;
            if ($name !== null && isset($aliases[$object['type']])) {
                $original = array_search($name, $aliases[$object['type']], true);
                if ($original !== false) $object['data']['name'] = (string) $original;
            }
        }
        unset($object);
        $manifest['sync'] = ['id' => $link->sync_id, 'sender' => $sender, 'master' => $link->master !== null];
        if ($blobDigest !== null) $manifest['sync']['blobs_sha256'] = $blobDigest;
        $manifest['sync']['signature'] = base64_encode(sodium_crypto_sign_detached(
            TransferPreview::canonical($manifest), sodium_crypto_sign_secretkey($pair)));
        self::verify($manifest);
        return $manifest;
    }

    /** Require the exact dependency closure of one project. No unrelated settings, roots or saved passwords. */
    public static function verify(array $manifest): void
    {
        $sync = $manifest['sync'] ?? null;
        if (!is_array($sync)) throw new RuntimeException('Invalid project signature.');
        $signature = is_string($sync['signature'] ?? null) ? base64_decode($sync['signature'], true) : false;
        unset($manifest['sync']['signature']);
        if (isset($sync['blobs_sha256'])) {
            if (!is_string($sync['blobs_sha256']) || !preg_match('/\A[0-9a-f]{64}\z/', $sync['blobs_sha256'])) {
                throw new RuntimeException('Invalid project blob index.');
            }
            unset($sync['blobs_sha256']);
        }
        if (count($sync) !== 4 || !is_string($sync['id'] ?? null) || !Str::isUuid($sync['id']) || strtolower($sync['id']) !== $sync['id']
            || !is_bool($sync['master'] ?? null) || !is_string($sync['sender'] ?? null)
            || !preg_match('/\A[0-9a-f]{64}\z/', $sync['sender']) || strlen((string) $signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || !sodium_crypto_sign_verify_detached($signature, TransferPreview::canonical($manifest), hex2bin($sync['sender']))) {
            throw new RuntimeException('Invalid project signature. Request a fresh publication.');
        }
        $objects = array_column($manifest['objects'], null, 'ref');
        $root = $objects[$manifest['roots'][0]];
        if (count($manifest['roots']) !== 1 || $root['type'] !== 'project'
            || array_diff_key($objects, TransferCatalog::references($root), [$root['ref'] => true])) {
            throw new RuntimeException('Sync accepts exactly one project and its dependencies.');
        }
        foreach ($objects as $object) {
            foreach (TransferCatalog::secretPaths($object['type'], $object['data']) as $field) {
                if (!in_array(Arr::get($object['data'], $field), [null, ''], true)) {
                    throw new RuntimeException('Project sync excludes saved credentials.');
                }
            }
        }
        $link = self::receiver($sync);
        if ($link?->master !== null && $link->master !== $sync['sender']) {
            throw new RuntimeException('Only the designated master can update this project.');
        }
    }

    public static function receiver(array $sync): ?object
    {
        return DB::table('project_sync_links')->where('sync_id', $sync['id'])->first();
    }

    public static function aliases(?object $link): array
    {
        return $link?->aliases ? json_decode($link->aliases, true, 16, JSON_THROW_ON_ERROR) : [];
    }

    /** A generic transfer or another sync group must never overwrite a protected project or its dependencies. */
    public static function protects(string $type, mixed $target, ?array $sync): bool
    {
        if (!$target || !in_array($type, ['project', 'script', 'image', 'package', 'label'], true)) return false;
        $pins = DB::table('project_sync_links')->whereNotNull('master');
        if ($sync) $pins->where('sync_id', '!=', $sync['id']);
        $projects = Project::whereIn('id', $pins->select('project_id'));
        return match ($type) {
            'project' => $projects->whereKey($target)->exists(),
            'script' => $projects->whereHas('scripts', fn ($q) => $q->whereKey($target))->exists(),
            'package' => $projects->whereHas('packages', fn ($q) => $q->whereKey($target))->exists(),
            default => $projects->where($type.'_id', $target)->exists(),
        };
    }

    /** Called under the import transaction. A second project never silently steals a binding. */
    public static function record(array $manifest, array $objects): void
    {
        $sync = $manifest['sync'];
        $id = $objects[$manifest['roots'][0]]['id'];
        $link = self::receiver($sync);
        if (!$id || ($link && (int) $link->project_id !== (int) $id)
            || ($link?->master !== null && $link->master !== $sync['sender'])) {
            throw new RuntimeException('Project link changed. Review the project again.');
        }
        $aliases = [];
        foreach ($manifest['objects'] as $object) {
            $written = $objects[$object['ref']];
            if (in_array($object['type'], ['project', 'script', 'label'], true) && $written['action'] !== 'skip'
                && $object['data']['name'] !== $written['name']) {
                $aliases[$object['type']][$object['data']['name']] = $written['name'];
            }
        }
        $master = $link?->master ?? ($sync['master'] ? $sync['sender'] : null);
        DB::table('project_sync_links')->updateOrInsert(['sync_id' => $sync['id']], [
            'project_id' => $id, 'last_sender' => $sync['sender'],
            'aliases' => json_encode($aliases, JSON_THROW_ON_ERROR),
            'master' => $master, 'policy_revision' => $link && $master === $link->master ? $link->policy_revision : (string) Str::uuid(),
        ]);
    }
}
