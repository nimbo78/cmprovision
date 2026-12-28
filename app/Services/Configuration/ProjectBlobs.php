<?php

namespace App\Services\Configuration;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Reusable S3 files. Only a holder of the private publication code can open the signed file index. */
class ProjectBlobs
{
    public const PART = 4 * 1024 * 1024;

    public static function lookup(string $scope, string $digest): array
    {
        $cipher = DB::table('project_sync_blobs')->where(compact('scope', 'digest'))->value('descriptor');
        if ($cipher) {
            try {
                return json_decode(Crypt::decryptString($cipher), true, 8, JSON_THROW_ON_ERROR);
            } catch (DecryptException|\JsonException) {
                // A cache from a different installation must never block a fresh publication.
            }
        }
        return self::fresh();
    }

    public static function fresh(): array
    {
        return ['key' => bin2hex(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)), 'tags' => []];
    }

    public static function remember(string $scope, string $digest, #[\SensitiveParameter] array $descriptor, bool $readOnly = false): void
    {
        if ($readOnly) $descriptor['read_only'] = true;
        $row = compact('scope', 'digest') + [
            'descriptor' => Crypt::encryptString(json_encode($descriptor, JSON_THROW_ON_ERROR)),
        ];
        if ($readOnly) {
            // A reference accepted on a local match must not replace a verified local write key.
            DB::table('project_sync_blobs')->insertOrIgnore($row);
        } else {
            DB::table('project_sync_blobs')->upsert([$row], ['scope', 'digest'], ['descriptor']);
        }
    }

    public static function missing(array $tags, array $inventory, int $size): array
    {
        $missing = [];
        for ($offset = 0, $part = 0; $offset < $size; $offset += self::PART, $part++) {
            $length = min(self::PART, $size - $offset) + SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES;
            $tag = $tags[$part] ?? '';
            if ($tag === '' || ($inventory[$part] ?? null) !== [$length, $tag]) $missing[$part] = true;
        }
        return $missing;
    }

    public static function digest(#[\SensitiveParameter] array $index): string
    {
        return hash('sha256', TransferPreview::canonical($index));
    }

    /** Called after signature and master validation. Never accept paths or remote URLs in the index. */
    public static function validate(#[\SensitiveParameter] mixed $index, array $files, ?string $expected): array
    {
        $sizes = array_column($files, 'size', 'sha256');
        if (!is_array($index) || !$sizes || !$expected || count($index) !== count($sizes)
            || !hash_equals($expected, self::digest($index))) {
            throw new RuntimeException('Invalid signed S3 file index.');
        }
        foreach ($sizes as $sha => $size) {
            $file = $index[$sha] ?? null;
            if (!is_array($file) || count($file) !== 2 || !is_string($file['key'] ?? null)
                || !preg_match('/\A[a-f0-9]{64}\z/', $file['key'])
                || !is_array($file['tags'] ?? null) || !array_is_list($file['tags'])
                || count($file['tags']) !== intdiv($size - 1, self::PART) + 1) {
                throw new RuntimeException('Invalid S3 file reference.');
            }
            foreach ($file['tags'] as $tag) {
                if (!is_string($tag) || !preg_match('/\A[!-~]{0,128}\z/', $tag)) {
                    throw new RuntimeException('Invalid S3 part reference.');
                }
            }
        }
        return $index;
    }
}
