<?php

namespace Tests\Support;

use App\Models\Image;

trait ReprovisionImage
{
    private function reprovisionImage(string $filename = 'test.img.gz'): Image
    {
        static $archive, $digest;
        if ($archive === null) {
            $raw = str_repeat("\0", 8388608);
            $archive = gzencode($raw);
            $digest = hash('sha256', $raw);
        }
        $image = Image::forceCreate(['filename' => $filename, 'filename_extension' => 'gz',
            'filename_on_server' => uniqid('internal-').'.img.gz', 'sha256' => hash('sha256', $archive),
            'uncompressed_sha256' => $digest, 'uncompressed_size' => 8388608]);
        $path = $image->imagepath();
        file_put_contents($path, $archive);
        $this->beforeApplicationDestroyed(static fn () => is_file($path) && unlink($path));
        return $image;
    }
}
