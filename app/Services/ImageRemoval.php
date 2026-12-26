<?php

namespace App\Services;

use App\Models\Cm;
use App\Models\Image;
use App\Models\Project;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** One current-state policy for Images, Storage and model-level deletion. */
class ImageRemoval
{
    public static function linked(Image $image, bool $piecesOnly = false): bool
    {
        foreach ([$piecesOnly ? null : $image->imagepath(), $image->splitPath()] as $path) {
            if (!$path) continue;
            clearstatcache(true, $path);
            if ((@lstat($path)['nlink'] ?? 0) > 1) return true;
        }
        return false;
    }

    public static function blocker(Image $image, bool $piecesOnly = false): ?string
    {
        if (Cm::where(fn ($q) => $q->whereNull('phase')->orWhereNotIn('phase', ['done', 'failed']))
            ->where(fn ($q) => $q->where('durable_image_id', $image->id)->orWhere('image_filename', $image->filename))->exists())
            return 'This image is needed by a current module run. Wait until it finishes.';
        if ($piecesOnly ? $image->splitNeeded() : Project::where('image_id', $image->id)->exists())
            return $piecesOnly ? 'A project uses these pieces: they stay.' : 'This image is used by a project. Change or remove that reference first.';
        if ($image->splitPreparing()) return 'The image pieces are being prepared. Wait until that job finishes.';
        return null;
    }

    public function remove(int $id, bool $piecesOnly = false, bool $unusedOnly = false,
                           ?string $reviewed = null, ?int $copyOf = null): bool
    {
        if ($copyOf !== null) {
            $copy = Image::ready()->find($id);
            $keeper = Image::ready()->find($copyOf);
            if (!$copy || !$keeper || $reviewed !== self::revision($copy, $keeper)
                || !$keeper->matchesStoredHash() || !$copy->matchesStoredHash())
                throw new RuntimeException('The duplicate no longer matches a verified original.');
        }
        return DB::transaction(function () use ($id, $piecesOnly, $unusedOnly, $reviewed, $copyOf) {
            $image = Image::find($id);
            if (!$image) return false;
            $keeper = null;
            if ($copyOf !== null) {
                $keeper = Image::ready()->find($copyOf);
                if (!$keeper || $keeper->sha256 !== $image->sha256 || !$keeper->hasLocalFile()
                    || $keeper->filename_on_server === $image->filename_on_server || $keeper->filesize() !== $image->filesize())
                    throw new RuntimeException('The original copy is no longer available.');
            }
            if ($reviewed !== null && $reviewed !== self::revision($image, $keeper))
                throw new RuntimeException('An image changed after the review.');
            // Explicit removal unlinks the library name only. The recovery link
            // survives. Bulk cleanup cannot promise to reclaim that disk space.
            if ($unusedOnly && self::linked($image, $piecesOnly))
                throw new RuntimeException('Shared files are excluded from bulk cleanup.');
            if ($unusedOnly && ($image->uploadPending() || in_array($image->download_state, ImageSpace::IN_FLIGHT, true)))
                throw new RuntimeException('This image now has an active job and stays protected.');
            if ($reason = self::blocker($image, $piecesOnly)) throw new RuntimeException($reason);
            if ($keeper) $keeper->keepZipArchives($image);
            if ($piecesOnly) $image->removeSplit();
            else $image->delete();
            return true;
        });
    }

    public static function revision(Image $image, ?Image $keeper = null): string
    {
        $files = [];
        foreach ([$image->imagepath(), $image->splitPath(), $image->imagepath().'.part', $image->imagepath().'.gz.part'] as $path) {
            if (!$path) continue;
            clearstatcache(true, $path);
            $info = @lstat($path);
            $files[] = $info ? [$info['dev'], $info['ino'], $info['size'], $info['mtime'], $info['ctime']] : null;
        }
        return hash('sha256', serialize([$image->filename_on_server, $image->sha256, $image->split_filename,
            $image->download_state, $image->getRawOriginal('updated_at'), $files, $keeper ? self::revision($keeper) : null]));
    }
}
