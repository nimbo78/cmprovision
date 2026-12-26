<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use App\Models\Image;
use App\Services\ImageVerification;
use App\Services\ImageRemoval;
use Illuminate\Support\Facades\DB;

class ComputeSHA256 implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * The Image for which the hash should be computed.
     *
     * @var \App\Models\Image
     */
    public $image;

    public $tries = 1;
    public $timeout = 7200;
    public $deleteWhenMissingModels = true;

    /**
     * Create a new job instance.
     *
     * @return void
     */
    public function __construct(Image $image)
    {
        $this->image = $image;
        $this->onQueue('images');   // minutes of hashing: a worker of its own (cmprovision-queue-images)
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle()
    {
        /* An image fetched from the internet (2.8.0) is checked here, last: it is ready only when what it is is what was published.
           An uploaded image has no source and none of this applies. */
        $fetched = $this->image->source_type !== null && $this->image->download_state === 'checking';
        $newFile = !$this->image->sha256;

        if (!$this->image->sha256)
        {
            $this->image->sha256 = hash_file("sha256", $this->image->imagepath());
            $this->image->save();
        }
        if ($fetched && $this->image->expected_sha256 && strtolower($this->image->expected_sha256) !== $this->image->sha256)
        {
            return $this->reject('The downloaded file is not the published one: its sha256 is '.$this->image->sha256.', the published one is '.strtolower($this->image->expected_sha256).'.');
        }
        if (!$this->image->uncompressed_sha256)
        {
            try {
                $verified = app(ImageVerification::class)->uncompressed($this->image->imagepath(), $this->image->filename_extension);
            } catch (\RuntimeException $error) {
                if ($fetched) return $this->reject('The image does not unpack (the download is damaged): '.$error->getMessage());
                throw $error;
            }
            $this->image->uncompressed_sha256 = $verified['sha256'];
            $this->image->uncompressed_size = $verified['size'];
            $this->image->save();
        }

        if ($fetched)
        {
            if ($this->image->expected_uncompressed_sha256 && strtolower($this->image->expected_uncompressed_sha256) !== $this->image->uncompressed_sha256)
            {
                return $this->reject('The unpacked image does not match the published checksum: its sha256 is '.$this->image->uncompressed_sha256.', the published one is '.strtolower($this->image->expected_uncompressed_sha256).'.');
            }
        }

        if ($newFile && $this->discardDuplicate()) return;

        if ($fetched) {
            $this->image->download_state = null;
            $this->image->download_error = null;
            $this->image->save();
        }
    }

    /** Uploads and URLs without checksums cannot be compared until the worker has checked them. */
    private function discardDuplicate(): bool
    {
        $incoming = $this->image;
        if (!$incoming->hasLocalFile()) return false;
        $revision = ImageRemoval::revision($incoming);
        $original = Image::ready()->where('id', '<', $incoming->id)->where('sha256', $incoming->sha256)
            ->where('uncompressed_sha256', $incoming->uncompressed_sha256)->orderBy('id')->get()
            ->first(fn ($other) => $other->hasLocalFile() && $other->filesize() === $incoming->filesize());
        if (!$original || $original->filename_on_server === $incoming->filename_on_server) return false;
        // Never discard good bytes in favour of a damaged file with a stale DB hash.
        $stamp = @stat($original->imagepath());
        if (!$stamp || @hash_file('sha256', $original->imagepath()) !== $incoming->sha256) return false;

        return DB::transaction(function () use ($original, $incoming, $stamp, $revision) {
            $kept = Image::ready()->find($original->id);
            $new = Image::find($incoming->id);
            if (!$kept || !$new || !$kept->hasLocalFile() || $kept->sha256 !== $incoming->sha256
                || $kept->uncompressed_sha256 !== $incoming->uncompressed_sha256
                || $kept->filename_on_server !== $original->filename_on_server || $revision !== ImageRemoval::revision($new)
                || $new->split_filename || ImageRemoval::linked($new) || ImageRemoval::blocker($new)) return false;
            $now = @stat($kept->imagepath());
            foreach (['dev','ino','size','mtime','ctime'] as $key) {
                if (!$now || $now[$key] !== $stamp[$key]) return false;
            }
            $kept->keepZipArchives($new);
            return (bool) $new->delete();
        });
    }

    /* A failed download can be retried from the start. */
    protected function reject(string $why)
    {
        @unlink($this->image->imagepath());
        $this->image->sha256 = '';
        $this->image->uncompressed_sha256 = null;
        $this->image->uncompressed_size = null;
        $this->image->download_state = 'failed';
        $this->image->download_error = $why;
        $this->image->save();
    }

    /* The job has only one try: an error in the checks (a corrupt archive, a full disk, a timeout) must not leave a fetched image "ready" without hashes */
    public function failed(\Throwable $e)
    {
        $image = Image::find($this->image->id ?? null);
        if ($image && $image->source_type !== null && $image->download_state === 'checking')
        {
            $image->download_state = 'failed';
            $image->download_error = 'Checking the image failed: '.mb_substr($e->getMessage(), 0, 300);
            $image->save();
        }
    }
}
