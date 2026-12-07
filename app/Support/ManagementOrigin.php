<?php

namespace App\Support;

/** Published atomically by the root-owned management TLS helper. */
class ManagementOrigin
{
    public function __construct(private string $path = '/etc/cmprovision/management-origin',
        private string $probes = '/run/cmprovision-https-probes') {}

    public function read(): ?string
    {
        $value = @file_get_contents($this->path, false, null, 0, 513);
        return is_string($value) && strlen($value) <= 512
            && preg_match('~\Ahttps://[a-z0-9.-]+(?::[0-9]{1,5})?\n?\z~D', $value) ? trim($value) : null;
    }

    public function proof(string $id, string $origin): ?string
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/', $id)) {
            return null;
        }
        $value = @file_get_contents($this->probes.'/'.$id, false, null, 0, 580);
        $fields = is_string($value) ? explode("\n", $value) : [];
        return count($fields) === 3 && $fields[0] === $origin && $fields[2] === ''
            && preg_match('/\A[a-f0-9]{64}\z/', $fields[1]) ? $fields[1] : null;
    }
}
