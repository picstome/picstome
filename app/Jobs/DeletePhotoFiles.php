<?php

namespace App\Jobs;

use App\Models\Photo;
use App\Models\PhotoVersion;
use App\Support\S3Disk;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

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

        $this->deletePaths($paths);
    }

    /**
     * @param  list<string>  $paths
     */
    protected function deletePaths(array $paths): void
    {
        $disk = Storage::disk($this->disk);

        if (! $disk instanceof AwsS3V3Adapter) {
            $disk->delete($paths);

            return;
        }

        $client = $disk->getClient();
        $bucket = S3Disk::bucket($disk);
        $errors = [];

        foreach (array_chunk($paths, 1000) as $chunk) {
            $objects = array_map(
                fn (string $path): array => ['Key' => S3Disk::key($disk, $path)],
                $chunk,
            );

            $result = $client->deleteObjects([
                'Bucket' => $bucket,
                'Delete' => [
                    'Objects' => $objects,
                    'Quiet' => true,
                ],
            ]);

            foreach ($result['Errors'] ?? [] as $error) {
                $errors[] = [
                    'Key' => $error['Key'] ?? null,
                    'Code' => $error['Code'] ?? null,
                    'Message' => $error['Message'] ?? null,
                ];
            }
        }

        if ($errors !== []) {
            Log::error('Some photo files could not be deleted from S3.', [
                'disk' => $this->disk,
                'bucket' => $bucket,
                'errors' => $errors,
            ]);

            throw new RuntimeException('Could not delete '.count($errors).' photo file(s) from S3.');
        }
    }
}
