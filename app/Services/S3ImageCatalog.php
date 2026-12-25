<?php

namespace App\Services;

use App\Models\Image;
use App\Support\ImageSourceException;

/** A private store chosen by the station administrator. The queue only keeps content addresses. */
class S3ImageCatalog extends ImageFetcher
{
    private const LIMIT = 131072;
    private const ROOT = 's3://catalog/';
    private const INVALID = 'Invalid S3 catalog. Check the signed list of image versions.';
    private const PROFILE = 'Check /etc/cmprovision/image-catalog.json and its read permissions.';

    public static function configured(): bool
    {
        return is_file(config('cmprovision.image_catalog'));
    }

    private function profile(): array
    {
        $file = config('cmprovision.image_catalog');
        if (!self::configured() || is_link($file) || !is_readable($file) || (@fileperms($file) & 0027)
            || (!app()->runningUnitTests() && @fileowner($file) !== 0)) {
            throw new ImageSourceException(self::PROFILE, true);
        }
        $p = json_decode((string) @file_get_contents($file, false, null, 0, 8192), true, 4);
        foreach (['endpoint', 'bucket', 'prefix', 'region', 'access_key', 'secret_key', 'public_key'] as $key) {
            if (!is_string($p[$key] ?? null) || !preg_match('/\A[!-~]{1,512}\z/', $p[$key])) {
                throw new ImageSourceException(self::PROFILE, true);
            }
        }
        if (!preg_match('#\Ahttps://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?\z#', $p['endpoint'])
            || !parse_url($p['endpoint'], PHP_URL_HOST)
            || !preg_match('/\A[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]\z/', $p['bucket'])
            || !preg_match('#\A[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*\z#', $p['prefix'])
            || !preg_match('/\A[a-z0-9-]{1,63}\z/', $p['region']) || str_contains($p['access_key'], ':')
            || strlen((string) base64_decode($p['public_key'], true)) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new ImageSourceException(self::PROFILE, true);
        }

        return $p;
    }

    /** Only the configured HTTPS origin can receive credentials, even when it points to a LAN NAS. */
    protected function target(string $url): array
    {
        if (!preg_match('#\As3://catalog/(catalog\.json|objects/[a-f0-9]{64})\z#', $url, $m)) {
            throw new ImageSourceException('Invalid S3 image reference.', true);
        }
        if (!defined('CURLOPT_AWS_SIGV4')) {
            throw new ImageSourceException('The installed PHP curl extension does not support S3 signing.', true);
        }
        $p = $this->profile();
        $options = [
            CURLOPT_AWS_SIGV4 => 'aws:amz:'.$p['region'].':s3',
            CURLOPT_USERPWD => $p['access_key'].':'.$p['secret_key'],
            CURLOPT_PROXY => '',
            CURLOPT_CONNECTTIMEOUT => 10,
        ];
        if ($m[1] === 'catalog.json') {
            $options[CURLOPT_TIMEOUT_MS] = 20000;
        }

        return [
            'scheme' => 'https', 'host' => parse_url($p['endpoint'], PHP_URL_HOST),
            'port' => parse_url($p['endpoint'], PHP_URL_PORT) ?? 443,
            'url' => $p['endpoint'].'/'.$p['bucket'].'/'.$p['prefix'].'/'.$m[1], 'options' => $options,
        ];
    }

    protected function redirect(string $from, array $r): ?string
    {
        if ($r['status'] >= 300 && $r['status'] < 400) {
            throw new ImageSourceException('S3 redirects are disabled. Configure the final HTTPS endpoint.', true);
        }

        return null;
    }

    public function entries(): array
    {
        $key = base64_decode($this->profile()['public_key'], true);
        $envelope = json_decode($this->text(self::ROOT.'catalog.json', self::LIMIT), true, 4);
        $body = is_string($envelope['payload'] ?? null) ? base64_decode($envelope['payload'], true) : false;
        $signature = is_string($envelope['signature'] ?? null) ? base64_decode($envelope['signature'], true) : false;
        if ($body === false || strlen((string) $signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || !sodium_crypto_sign_verify_detached($signature, $body, $key)) {
            throw new ImageSourceException('The S3 catalog signature is invalid. Check the publisher key.', true);
        }

        $index = json_decode($body, true, 6);
        $rows = $index['images'] ?? null;
        if (($index['schema'] ?? null) !== 1 || !is_array($rows) || !array_is_list($rows) || count($rows) > 200) {
            throw new ImageSourceException(self::INVALID, true);
        }
        $versions = [];
        foreach ($rows as $item) {
            if (!is_array($item) || count($item) !== 4
                || !is_string($item['filename'] ?? null) || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.+-]{0,179}\.(gz|xz|bz2|zip)\z/', $item['filename'])
                || !is_string($item['version'] ?? null) || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.+-]{0,63}\z/', $item['version'])
                || !is_int($item['size'] ?? null) || $item['size'] < 1
                || !is_string($item['sha256'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/', $item['sha256'])
                || isset($versions[$item['filename']][$item['version']])) {
                throw new ImageSourceException(self::INVALID, true);
            }
            $versions[$item['filename']][$item['version']] = true;
        }

        return $rows;
    }

    public function installed(array $entries): array
    {
        $hashes = array_column($entries, 'sha256');

        // ZIP conversion consumes expected_sha256. Keep the original archive identity in source.
        return Image::ready()->where('source_type', 's3')->whereIn('source->archive_sha256', $hashes)
            ->get(['source->archive_sha256 as archive_hash', 'filename_on_server', 'download_total'])
            ->filter(fn (Image $image) => $image->hasLocalFile())->pluck('archive_hash')->all();
    }

    public function queue(array $selection, ImageDownloads $downloads): void
    {
        if (!in_array($selection, $this->entries(), true)) {
            throw new ImageSourceException('The S3 catalog changed. Refresh the list and choose a version again.', true);
        }
        if ($this->installed([$selection])) {
            throw new ImageSourceException('This image is already on the station.', true);
        }
        $hash = $selection['sha256'];
        $downloads->start('s3', self::ROOT.'objects/'.$hash, $selection['filename'],
            ['version' => $selection['version'], 'archive_sha256' => $hash], $selection['size'],
            ['sha256' => $hash, 'source' => 's3'], false);
    }
}
