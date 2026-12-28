<?php

namespace App\Services\Configuration;

use App\Jobs\PrepareConfigurationTransfer;
use App\Models\ConfigurationTransferOperation as Operation;
use App\Models\Project;
use RuntimeException;
use Throwable;

/** Publish one immutable project. Each station can publish and receive, never apply on another station. */
class ProjectExchange
{
    private const PART = ProjectBlobs::PART;
    private const RESERVE = 64 * 1024 * 1024;

    public function __construct(private TransferWorkspace $work, private TransferRequests $requests,
        private SyncTransport $transport, private TransferCatalog $catalog, private ProjectAuthority $authority,
        private ProjectRotation $rotation) {}

    public function publish(int $user, string $session, int $project, string $channel, #[\SensitiveParameter] ?string $password): Operation
    {
        Project::findOrFail($project);
        if (!in_array($channel, ['https', 's3', 'file'], true)) throw new RuntimeException('Choose a sync channel.');
        if ($channel === 'file') {
            $password = $password ?: app(TransferPassword::class)->read();
            TransferPassword::validate($password ?? '');
        }
        $storage = $channel === 's3' ? ['scope' => $this->transport->scope()] : [];
        $policy = $this->authority->publicationPolicy($project);
        if ($channel === 's3') $storage['slot'] = ProjectRotation::slot($this->authority->key(), $policy['id']);
        $op = $this->requests->create($user, $session, 'export');
        $options = ['sync' => $channel, 'publication' => $op->id, 'project' => $project, 'policy' => $policy];
        if ($channel === 'file') {
            $options += ['format' => 'archive', 'selection' => ['projects' => [$project], 'binaries' => ['images', 'packages', 'firmware']]];
            $op->secrets = ['password' => $password];
        } else {
            $options['key'] = bin2hex(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
        }
        return $this->enqueue($op, $options + $storage);
    }

    public function receive(int $user, string $session, #[\SensitiveParameter] string $invitation,
        #[\SensitiveParameter] string $certificate = ''): Operation
    {
        $options = $this->transport->parse($invitation, $certificate);
        if ($options['sync'] === 's3') $options['scope'] = $this->transport->scope();
        return $this->enqueue($this->requests->create($user, $session, 'import'), $options);
    }

    public function retry(Operation $op): void
    {
        $this->work->locked($op, function () use ($op) {
            if ($op->status !== 'failed' || !in_array($op->options['sync'] ?? null, ['https', 's3'], true)) {
                throw new RuntimeException('Only a failed network transfer can be retried.');
            }
            $op->update(['status' => 'queued', 'error' => null]);
        });
        PrepareConfigurationTransfer::dispatch($op->id);
    }

    private function enqueue(Operation $op, array $options): Operation
    {
        $op->update(['status' => 'queued', 'options' => $options, 'project_channel' => $options['sync']]);
        PrepareConfigurationTransfer::dispatch($op->id);
        return $op;
    }

    public function invitation(Operation $op): string
    {
        $options = $op->options;
        if ($op->direction !== 'export' || $op->status !== 'ready' || !$op->expires_at->isFuture()
            || !in_array($options['sync'] ?? null, ['https', 's3'], true)) throw new RuntimeException('No active publication.');
        $this->authority->checkPublisher($options['project'], $options['policy']);
        if (isset($options['slot'])) {
            if ($op->fresh()?->status !== 'ready') throw new RuntimeException('This code has been replaced. Open the latest publication.');
            return 's3://project-sync/v2/'.$options['slot'].'#'.$options['key'];
        }
        $base = $options['sync'] === 's3' ? 's3://project-sync' : secure_url('project-sync/share');
        return $base.'/'.$op->id.'#'.$options['key'];
    }

    /** Encrypt each independent part so a store can serve it without receiving the decryption key. */
    private function seal(#[\SensitiveParameter] array $options, #[\SensitiveParameter] string $bytes): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return $nonce.sodium_crypto_secretbox($bytes, $nonce, hex2bin($options['key']));
    }

    private function put(Operation $op, #[\SensitiveParameter] array $options, string $member, #[\SensitiveParameter] string $bytes): string
    {
        $record = $this->seal($options, $bytes);
        if ($options['sync'] === 's3') {
            return $this->transport->request($options, $member, 8192, $record);
        } else {
            $file = $this->work->path($op, $member);
            if (file_put_contents($file, $record, LOCK_EX) !== strlen($record)) throw new RuntimeException('Cannot write the publication.');
            return '';
        }
    }

    private function committed(#[\SensitiveParameter] array $options): bool
    {
        $limit = TransferCatalog::MAX_JSON_BYTES + SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES;
        $raw = $this->transport->request(['check_commit' => true] + $options, 'manifest', $limit);
        return hash_equals($options['receipt']['digest'], hash('sha256', $raw));
    }

    private function ready(Operation $op, #[\SensitiveParameter] array $options, array $result): void
    {
        unset($options['receipt']);
        \Illuminate\Support\Facades\DB::transaction(function () use ($op, $options, $result) {
            if (isset($options['slot'])) {
                $result['storage_slot'] = hash('sha256', $options['scope'].'/'.$options['slot']);
                Operation::where('direction', 'export')->where('project_channel', 's3')->where('status', 'ready')
                    ->where('result->storage_slot', $result['storage_slot'])->whereKeyNot($op->id)
                    ->update(['status' => 'superseded', 'options' => null]);
            }
            $op->update(['status' => 'ready', 'options' => $options, 'progress_bytes' => $result['bytes'], 'result' => $result]);
        });
    }

    private function get(#[\SensitiveParameter] array $options, string $member, int $limit): string
    {
        $len = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        $record = $this->transport->request($options, $member, $limit + $len + SODIUM_CRYPTO_SECRETBOX_MACBYTES);
        if (strlen($record) >= $len + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            $plain = sodium_crypto_secretbox_open(substr($record, $len), substr($record, 0, $len), hex2bin($options['key']));
            if ($plain !== false && strlen($plain) <= $limit) return $plain;
        }
        throw new RuntimeException('The project sharing code is incorrect, has been replaced or a transfer part is damaged.');
    }

    public function send(Operation $op): void
    {
        $this->work->locked($op, function () use ($op) {
            if (!in_array($op->status, ['queued', 'preparing'], true)) return;
            $options = $op->options;
            $mask = umask(0077);
            $claim = null;
            try {
                if ($options['sync'] === 's3') $options['scope'] ??= $this->transport->scope();
                $op->update(['status' => 'preparing']);
                $project = $options['project'];
                if (isset($options['receipt'])) {
                    // A mismatching GET cannot rule out a late PUT. Check before reclaiming a stale guard.
                    $previous = $options['receipt']['claim'];
                    if ($this->committed($options)) {
                        $this->ready($op, $options, $options['receipt']['result'] + ['rotation_pending' => true]);
                        $claim = $previous;
                        return;
                    }
                    if (isset($this->transport->listing($options, 'project-sync/v2/busy/')[$previous])) {
                        throw new RuntimeException('S3 has not confirmed the previous manifest. Check outstanding requests and the write guard before retrying.');
                    }
                    unset($options['receipt']);
                }
                $this->authority->checkPublisher($project, $options['policy']);
                $claim = $this->rotation->enter($options, $op->id, true);
                $manifest = $this->catalog->export(['projects' => [$project]], false, true);
                $sources = $this->catalog->fileSources();
                $files = $this->files($manifest);
                $total = array_sum(array_column($files, 'size'));
                if ($options['sync'] === 'https') $this->space($op, $total);
                $op->update(['total_bytes' => $total, 'progress_bytes' => 0]);
                $processed = $uploaded = 0;
                $blobs = [];
                foreach ($files as $ref => $file) {
                    $sha = $file['sha256'];
                    if (!isset($blobs[$sha])) {
                        [$written, $descriptor] = $this->sendFile($op, $options, $file, $sources[$ref], $this->catalog->partHashes($ref), $processed);
                        $uploaded += $written;
                        if ($descriptor) $blobs[$sha] = $descriptor;
                    }
                    $processed += $file['size'];
                }
                $this->authority->checkPublisher($project, $options['policy']);
                $manifest = $this->authority->sign($project, $manifest, $blobs ? ProjectBlobs::digest($blobs) : null);
                // Keep file keys out of the signed manifest saved for preview. Only its encrypted envelope carries them.
                $json = json_encode($blobs ? compact('manifest', 'blobs') : $manifest,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                if (strlen($json) > TransferCatalog::MAX_JSON_BYTES) throw new RuntimeException('The manifest exceeds 16 MiB.');
                $this->checkSlot($options, $manifest);
                // Publish the manifest last. Readers can never discover an incomplete set of parts.
                $result = ['channel' => $options['sync'], 'bytes' => $total, 'objects' => count($manifest['objects']),
                    'uploaded_bytes' => $uploaded, 'reused_bytes' => $total - $uploaded];
                if (isset($options['slot'])) {
                    $record = $this->seal($options, $json);
                    // A worker restart or a lost response must not strand the only valid private code.
                    $options['receipt'] = ['digest' => hash('sha256', $record), 'result' => $result, 'claim' => $claim];
                    $op->update(['options' => $options]);
                    try {
                        $this->transport->request($options, 'manifest', 8192, $record);
                    } catch (UncertainCommit) {
                        $claim = null;
                        if (!$this->committed($options)) {
                            throw new RuntimeException('S3 did not confirm the manifest. Retry this publication to check again. Its write guard remains active.');
                        }
                        $claim = $options['receipt']['claim'];
                    } catch (Throwable $error) {
                        unset($options['receipt']);
                        $op->update(['options' => $options]);
                        throw $error;
                    }
                    $result += $this->rotation->retire($options, $claim, $blobs);
                } else {
                    foreach ($files as $file) $options['parts'][$file['sha256']] = intdiv($file['size'] - 1, self::PART) + 1;
                    $this->put($op, $options, 'manifest', $json);
                }
                $this->ready($op, $options, $result);
            } catch (Throwable $error) {
                $message = get_class($error) === RuntimeException::class ? $error->getMessage() : 'Publication failed. Check project files and available storage.';
                $op->update(['status' => 'failed', 'error' => $message]);
                throw new RuntimeException($message);
            } finally {
                umask($mask);
                if (!$this->rotation->leave($options, $claim) && $op->status === 'ready') {
                    $op->update(['result' => ['rotation_pending' => true, 'storage_blocked' => true] + $op->result]);
                }
            }
        });
    }

    private function sendFile(Operation $op, #[\SensitiveParameter] array $options, array $file, string $source, array $hashes, int $processed): array
    {
        $sha = $file['sha256'];
        $size = $file['size'];
        $descriptor = null;
        $missing = null;
        if ($options['sync'] === 's3') {
            $descriptor = ProjectBlobs::lookup($options['scope'], $sha);
            $readOnly = $descriptor['read_only'] ?? false;
            unset($descriptor['read_only']);
            $options['blob'] = true;
            $options['key'] = $descriptor['key'];
            if ($descriptor['tags']) {
                $inventory = $this->transport->inventory($options, count($hashes));
                $missing = ProjectBlobs::missing($descriptor['tags'], $inventory, $size);
                if (!$missing) {
                    $this->rotation->pin($options);
                    $this->progress($op, $processed + $size);
                    return [0, $descriptor];
                }
                if ($readOnly) {
                    // We matched local bytes without opening the remote file. Never write using its supplied key.
                    $descriptor = ProjectBlobs::fresh();
                    $options['key'] = $descriptor['key'];
                    $missing = null;
                }
            }
            $this->rotation->pin($options);
        }
        $stream = fopen($source, 'rb');
        if (!$stream) throw new RuntimeException('A project dependency disappeared.');
        $written = $dirty = 0;
        try {
            for ($offset = 0, $part = 0; $offset < $size; $offset += self::PART, $part++) {
                $length = min(self::PART, $size - $offset);
                if ($missing === null || isset($missing[$part])) {
                    $bytes = stream_get_contents($stream, $length, $offset);
                    if (strlen($bytes) !== $length || !hash_equals($hashes[$part], hash('sha256', $bytes, true))) {
                        throw new RuntimeException('A dependency changed during publication.');
                    }
                    $etag = $this->put($op, $options, $sha.'-'.$part, $bytes);
                    $written += $length;
                    if ($descriptor) {
                        $descriptor['tags'][$part] = $etag;
                        if (++$dirty === 16) {
                            ProjectBlobs::remember($options['scope'], $sha, $descriptor);
                            $dirty = 0;
                        }
                    }
                }
                $this->progress($op, $processed + $offset + $length);
            }
        } finally {
            fclose($stream);
            if ($dirty) ProjectBlobs::remember($options['scope'], $sha, $descriptor);
        }
        return [$written, $descriptor];
    }

    private function files(array $manifest): array
    {
        $files = [];
        foreach ($manifest['objects'] as $object) {
            if (isset($object['file'])) $files[$object['ref']] = $object['file'];
        }
        if (array_sum(array_column($files, 'size')) > TransferCatalog::MAX_ARCHIVE_BYTES) {
            throw new RuntimeException('The project exceeds the transfer limit.');
        }
        return $files;
    }

    /** Reuse verified local bytes. A retry in the same operation resumes at the last complete chunk. */
    public function fetch(Operation $op, TransferReader $reader): array
    {
        $options = $op->options;
        if ($options['sync'] === 's3') $options['scope'] ??= $this->transport->scope();
        $claim = $this->rotation->enter($options, $op->id, false);
        try {
            $prepared = $this->download($op, $reader, $options);
        } finally {
            $released = $this->rotation->leave($options, $claim);
        }
        if (!$released) throw new RuntimeException('Cannot release the S3 read guard. Check delete access and resume this download.');
        return $prepared;
    }

    private function checkSlot(#[\SensitiveParameter] array $options, array $manifest): void
    {
        $sync = $manifest['sync'];
        if (isset($options['slot']) && ProjectRotation::slot($sync['sender'], $sync['id']) !== $options['slot']) {
            throw new RuntimeException('The signed project does not match the S3 publication.');
        }
    }

    private function download(Operation $op, TransferReader $reader, #[\SensitiveParameter] array $options): array
    {
        $raw = $this->get($options, 'manifest', TransferCatalog::MAX_JSON_BYTES);
        $payload = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        $wrapped = $options['sync'] === 's3' && isset($payload['manifest']);
        $manifest = $this->catalog->validate($wrapped ? $payload['manifest'] : $payload);
        if (!isset($manifest['sync'])) throw new RuntimeException('A signed project is required.');
        $this->checkSlot($options, $manifest);
        $all = $this->files($manifest);
        $digest = $manifest['sync']['blobs_sha256'] ?? null;
        $blobs = $wrapped || $digest ? ProjectBlobs::validate($wrapped ? ($payload['blobs'] ?? null) : null, $all, $digest) : [];
        $pending = array_diff_key($all, app(TransferPreview::class)->availableFiles($manifest));
        $total = array_sum(array_column($pending, 'size'));
        $op->update(['total_bytes' => $total, 'progress_bytes' => 0]);
        $objects = array_column($manifest['objects'], null, 'ref');
        $received = 0;
        $files = [];
        foreach ($pending as $ref => $file) {
            $channel = $blobs ? ['blob' => true, 'key' => $blobs[$file['sha256']]['key']] + $options : $options;
            $member = 'part-'.$file['sha256'].'.'.pathinfo($file['member'], PATHINFO_EXTENSION);
            $path = $this->work->path($op, $member);
            clearstatcache(true, $path);
            $size = is_file($path) ? filesize($path) : 0;
            $offset = $size === $file['size'] ? $size : intdiv(min($size, $file['size']), self::PART) * self::PART;
            $this->space($op, $file['size'] - $offset);
            $stream = fopen($path, 'c+b');
            if (!$stream) throw new RuntimeException('Cannot open a private transfer part.');
            try {
                if (!ftruncate($stream, $offset) || fseek($stream, $offset) !== 0) throw new RuntimeException('Cannot resume this file.');
                $received += $offset;
                while ($offset < $file['size']) {
                    $length = min(self::PART, $file['size'] - $offset);
                    $bytes = $this->get($channel, $file['sha256'].'-'.intdiv($offset, self::PART), $length);
                    if (strlen($bytes) !== $length || fwrite($stream, $bytes) !== $length) throw new RuntimeException('Incomplete project part.');
                    $offset += $length;
                    $received += $length;
                    $this->progress($op, $received);
                }
            } finally { fclose($stream); }
            if (!hash_equals($file['sha256'], hash_file('sha256', $path))) {
                unlink($path);
                throw new RuntimeException('SHA-256 mismatch. Retry to download a fresh copy.');
            }
            $files[$ref] = $reader->verified($objects[$ref], $member, $path);
        }
        $op->update(['progress_bytes' => $received]);
        $private = $blobs && isset($options['slot']) ? ['s3_cache' => ['scope' => $options['scope'], 'blobs' => $blobs,
            'verified' => array_column($pending, 'size', 'sha256')]] : [];
        return ['manifest' => $manifest, 'files' => $files, 'protected' => true, 'format' => 'json'] + $private;
    }

    private function progress(Operation $op, int $bytes): void
    {
        if ($bytes - $op->progress_bytes >= 32 * 1024 * 1024) $op->update(['progress_bytes' => $bytes]);
    }

    private function space(Operation $op, int $bytes): void
    {
        if (disk_free_space(dirname($this->work->path($op, 'manifest'))) < $bytes + self::RESERVE) {
            throw new RuntimeException('Not enough space to stage project files.');
        }
    }
}
