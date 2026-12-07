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

    public function proof(string $id): ?string
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/', $id)) {
            return null;
        }
        $value = @file_get_contents($this->probes.'/'.$id, false, null, 0, 66);
        return is_string($value) && preg_match('/\A[a-f0-9]{64}\n\z/', $value) ? trim($value) : null;
    }
}
