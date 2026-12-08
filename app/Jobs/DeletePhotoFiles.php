<?php

namespace App\Jobs;

use App\Models\Photo;
use App\Models\PhotoVersion;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;

/**
 * Removes a batch of photo files from storage.
 *
 * The paths arrive grouped by a gallery bulk delete because a gallery can hold
 * thousands of files and one job per file would fill the `jobs` table. A path
 * is kept when any surviving photo or version row still references it, so a
 * bulk delete never leaves a dangling reference behind.
 */
class DeletePhotoFiles implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [10, 60];

    /**
     * @param  list<string>  $paths
     */
    public function __construct(
        public array $paths,
        public string $disk = 'public',
    ) {
        //
    }

    public function handle(): void
    {
        $paths = array_values(array_unique(array_filter($this->paths)));

        if ($paths === []) {
            return;
        }

        $referenced = [];

        // One query per column instead of one per path. MySQL cannot use an
        // index for an `OR` across different columns, so each column keeps its
        // own lookup.
        foreach (['path', 'raw_path', 'thumb_path'] as $column) {
            $referenced = array_merge(
                $referenced,
                Photo::query()->whereIn($column, $paths)->pluck($column)->all(),
                PhotoVersion::query()->whereIn($column, $paths)->pluck($column)->all(),
            );
        }

        $paths = array_values(array_diff($paths, $referenced));

        if ($paths === []) {
            return;
        }

        Storage::disk($this->disk)->delete($paths);
    }
}
