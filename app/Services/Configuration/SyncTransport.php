<?php

namespace App\Services\Configuration;

use App\Models\Setting;
use App\Services\TlsTrust;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/** Path-style S3 and read-only peer HTTPS. No redirects, ambient proxies, cookies or arbitrary object paths. */
class SyncTransport
{
    private const PROFILE = 'project_sync_s3';
    private const ORIGIN = '#\Ahttps://[a-zA-Z0-9][a-zA-Z0-9.-]*(?::[0-9]{1,5})?\z#';
    public const MEMBER = '/\A(?:manifest|[0-9a-f]{64}-[0-9]{1,6})\z/';

    public function profile(): ?array
    {
        $value = Setting::find(self::PROFILE)?->value;
        return $value ? Crypt::decrypt($value) : null;
    }

    public function save(#[\SensitiveParameter] array $input): void
    {
        $profile = Validator::make($input, [
            'endpoint' => ['required', 'string', 'max:255', 'regex:'.self::ORIGIN],
            'bucket' => ['required', 'string', 'regex:/\A[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]\z/'],
            'region' => ['required', 'string', 'regex:/\A[a-z0-9-]{1,63}\z/'],
            'access_key' => ['required', 'string', 'regex:/\A[A-Za-z0-9._-]{1,256}\z/'],
            'secret_key' => ['required', 'string', 'regex:/\A[!-~]{1,512}\z/'],
        ])->validate();
        self::origin($profile['endpoint']);
        Setting::updateOrCreate(['key' => self::PROFILE], ['value' => Crypt::encrypt($profile)]);
    }

    public function forget(): void
    {
        Setting::destroy(self::PROFILE);
    }

    /** Bound to storage, not to an access key. Peers have different credentials. */
    public function scope(): string
    {
        return $this->scopeOf($this->storage());
    }

    private function scopeOf(#[\SensitiveParameter] array $profile): string
    {
        return hash('sha256', 'v2/'.strtolower($profile['endpoint']).'/'.$profile['bucket'].'/'.$profile['region']);
    }

    private function storage(?string $scope = null): array
    {
        $p = $this->profile();
        if (!$p || !defined('CURLOPT_AWS_SIGV4')) throw new RuntimeException('Configure project S3 access on this station first.');
        if ($scope !== null && $scope !== $this->scopeOf($p)) throw new RuntimeException('Project storage changed. Start a new transfer.');
        return $p;
    }

    private function blobPrefix(#[\SensitiveParameter] array $channel): string
    {
        // A publication can only address the parts belonging to its file key.
        return (isset($channel['slot']) ? 'project-sync/blobs/v2/' : 'project-sync/blobs/v1/').ProjectRotation::blob($channel['key']).'/';
    }

    /** One bounded listing per 1,000 parts instead of one HEAD request per 4 MiB. */
    public function inventory(#[\SensitiveParameter] array $channel, int $count): array
    {
        $prefix = $this->blobPrefix($channel);
        $parts = [];
        foreach ($this->listing($channel, $prefix) as $key => $meta) {
            $index = substr($key, strlen($prefix));
            if (preg_match('/\A[0-9]{1,6}\z/', $index) && (int) $index < $count) $parts[$index] = $meta;
        }
        return $parts;
    }

    /** Never act on a partial listing. No arbitrary S3 key supplied by a peer may reach DELETE. */
    public function listing(#[\SensitiveParameter] array $channel, string $prefix): array
    {
        if ($channel['sync'] !== 's3' || !preg_match('~\Aproject-sync/(?:blobs/v[12]/[a-f0-9]{64}|v2/(?:busy|sweep|refs))/\z~', $prefix)) {
            throw new RuntimeException('Invalid project storage prefix.');
        }
        $query = ['list-type' => '2', 'prefix' => $prefix];
        $items = $seen = [];
        for ($page = 0; $page < 256; $page++) {
            ksort($query);
            $body = $this->transfer($channel, '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986), 2 * 1024 * 1024, null);
            $xml = str_contains($body, '<!DOCTYPE') ? false : @simplexml_load_string($body, \SimpleXMLElement::class, LIBXML_NONET);
            if ($xml === false || $xml->getName() !== 'ListBucketResult' || count($xml->CommonPrefixes)
                || (string) $xml->KeyCount !== (string) count($xml->Contents)
                || (string) $xml->Prefix !== $prefix || count($xml->IsTruncated) !== 1) break;
            foreach ($xml->Contents as $entry) {
                $key = (string) $entry->Key;
                if (!str_starts_with($key, $prefix) || isset($items[$key]) || count($items) >= 65536
                    || !ctype_digit((string) $entry->Size)) break 2;
                $items[$key] = [(int) $entry->Size, trim((string) $entry->ETag, '"')];
            }
            if ((string) $xml->IsTruncated === 'false' && !isset($xml->NextContinuationToken)) return $items;
            $token = (string) $xml->NextContinuationToken;
            if ((string) $xml->IsTruncated !== 'true' || $token === '' || strlen($token) > 4096
                || isset($seen[$token])) break;
            $seen[$token] = true;
            $query['continuation-token'] = $token;
        }
        throw new RuntimeException('Cannot verify the stored project parts. Check S3 list access.');
    }

    public function marker(#[\SensitiveParameter] array $channel, string $path, bool $remove = false): void
    {
        $marker = preg_match('~\Aproject-sync/v2/(?:refs/[a-f0-9]{64}/[a-f0-9]{64}|busy/(?:read|[a-f0-9]{64})/[a-f0-9]{64}|sweep/[a-f0-9]{32})\z~', $path);
        $part = $remove && preg_match('~\Aproject-sync/blobs/v2/[a-f0-9]{64}/(?:0|[1-9][0-9]{0,5})\z~', $path);
        if ($channel['sync'] !== 's3' || !isset($channel['slot'], $channel['scope']) || (!$marker && !$part)) {
            throw new RuntimeException('Invalid project storage marker.');
        }
        $this->transfer($channel, '/'.$path, 8192, $remove ? null : '1', $remove);
    }

    private static function origin(string $url): void
    {
        if (!preg_match(self::ORIGIN, $url) || !parse_url($url, PHP_URL_HOST) || parse_url($url, PHP_URL_PORT) === 0) {
            throw new RuntimeException('Enter an HTTPS origin without a path.');
        }
    }

    public function parse(#[\SensitiveParameter] string $invitation, #[\SensitiveParameter] string $pem = ''): array
    {
        if (strlen($invitation) <= 512 && trim($pem) === ''
            && preg_match('~\As3://project-sync/v2/([0-9a-f]{64})#([0-9a-f]{64})\z~', trim($invitation), $m)) {
            return ['sync' => 's3', 'slot' => $m[1], 'key' => $m[2]];
        }
        if (strlen($invitation) > 512 || !preg_match('~\A(https://[^/]+/project-sync/share|s3://project-sync)/([a-f0-9-]{36})#([0-9a-f]{64})\z~', trim($invitation), $m)
            || !\Illuminate\Support\Str::isUuid($m[2])) {
            throw new RuntimeException('Paste the complete project sharing code, including its private fragment.');
        }
        $sync = str_starts_with($m[1], 'https:') ? 'https' : 's3';
        if ($sync === 'https') self::origin(substr($m[1], 0, -strlen('/project-sync/share')));
        $options = ['sync' => $sync, 'base' => $m[1], 'publication' => $m[2], 'key' => $m[3]];
        if (trim($pem) !== '') {
            if ($sync !== 'https') throw new RuntimeException('An extra station certificate is only for direct HTTPS.');
            if (strlen($pem) > 65536 || !($certificate = TlsTrust::normalize($pem))) {
                throw new RuntimeException('Supply a trusted public PEM certificate without a private key.');
            }
            $options['certificate'] = $certificate;
        }
        return $options;
    }

    public function request(#[\SensitiveParameter] array $channel, string $member, int $limit, ?string $upload = null): string
    {
        $slot = $channel['slot'] ?? null;
        if (!preg_match(self::MEMBER, $member) || ($slot === null ? !\Illuminate\Support\Str::isUuid($channel['publication'] ?? '')
            : ($channel['sync'] !== 's3' || !preg_match('/\A[a-f0-9]{64}\z/', $slot)))) {
            throw new RuntimeException('Invalid sync object.');
        }
        $path = '/'.($slot ?? $channel['publication']).'/'.$member;
        if ($channel['sync'] === 's3') {
            $path = !empty($channel['blob']) && $member !== 'manifest'
                ? '/'.$this->blobPrefix($channel).substr($member, 65)
                : ($slot ? '/project-sync/v2/slots' : '/project-sync/v1').$path;
        }
        return $this->transfer($channel, $path, $limit, $upload);
    }

    private function transfer(#[\SensitiveParameter] array $channel, string $path, int $limit, ?string $upload, bool $delete = false): string
    {
        $options = [];
        if ($channel['sync'] === 's3') {
            $p = $this->storage($channel['scope'] ?? null);
            $url = $p['endpoint'].'/'.$p['bucket'].$path;
            $options[CURLOPT_AWS_SIGV4] = 'aws:amz:'.$p['region'].':s3';
            $options[CURLOPT_USERPWD] = $p['access_key'].':'.$p['secret_key'];
            $headers = ['x-amz-content-sha256: '.hash('sha256', $upload ?? '')];
            if ($delete) $options[CURLOPT_CUSTOMREQUEST] = 'DELETE';
            if ($upload !== null) {
                $options[CURLOPT_CUSTOMREQUEST] = 'PUT';
                $options[CURLOPT_POSTFIELDS] = $upload;
                $headers[] = 'Content-Type: application/octet-stream';
                $headers[] = 'Expect:';
            }
        } else {
            if ($upload !== null) throw new RuntimeException('Peer access is read-only.');
            $url = $channel['base'].$path;
            $headers = ['Authorization: Bearer '.hash('sha256', $channel['key'])];
        }
        $ca = config('cmprovision.project_sync_ca');
        if ($channel['sync'] === 'https' && !empty($channel['certificate'])) {
            $options += TlsTrust::options($channel['certificate'], false)['curl'];
        } elseif ($ca && is_file($ca)) {
            $options[CURLOPT_CAINFO] = $ca;
        }
        $data = '';
        $tag = '';
        if ($upload !== null) {
            $options[CURLOPT_HEADERFUNCTION] = static function ($handle, string $line) use (&$tag) {
                if (stripos($line, 'ETag:') === 0) $tag = trim(substr($line, 5), " \t\r\n\"");
                return strlen($line);
            };
        }
        $curl = curl_init($url);
        if (!curl_setopt_array($curl, $options + [
            CURLOPT_HTTPHEADER => $headers, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '', CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 120,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $part) use (&$data, $limit) {
                if (strlen($data) + strlen($part) > $limit) return 0;
                $data .= $part;
                return strlen($part);
            },
        ])) throw new RuntimeException('Cannot initialize secure project transfer.');
        $ok = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($delete && (!$ok || $status === 408 || $status >= 500)) {
            throw new UncertainRemoval('S3 deletion was not confirmed. Check storage before resuming transfers.');
        }
        if ($upload !== null && str_ends_with($path, '/manifest') && (!$ok || $status === 408 || $status >= 500)) {
            throw new UncertainCommit('S3 did not confirm the project manifest.');
        }
        if ($ok && $status === 404 && ($channel['check_commit'] ?? false)) return '';
        if (!$ok || ($status !== 200 && !($delete && $status === 204))) {
            if (!$ok && curl_errno($curl) === 60) {
                throw new RuntimeException('HTTPS verification failed. Check the station name and trusted CA.');
            }
            throw new RuntimeException('Sync request failed (HTTP '.$status.'). Check the endpoint, permissions and publication.');
        }
        // ETags are opaque cache validators. Secretbox, the signature and SHA-256 protect the data.
        return $upload === null ? $data : (preg_match('/\A[!-~]{1,128}\z/', $tag) ? $tag : '');
    }
}
