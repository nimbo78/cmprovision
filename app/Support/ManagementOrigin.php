<?php

namespace App\Support;

/** Published atomically by the root-owned management TLS helper. */
class ManagementOrigin
{
    public function __construct(private string $path = '/etc/cmprovision/management-origin') {}

    public function read(): ?string
    {
        $value = @file_get_contents($this->path, false, null, 0, 513);
        return is_string($value) && strlen($value) <= 512
            && preg_match('~\Ahttps://[a-z0-9.-]+(?::[0-9]{1,5})?\n?\z~D', $value) ? trim($value) : null;
    }
}
