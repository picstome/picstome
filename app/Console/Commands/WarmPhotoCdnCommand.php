<?php

namespace App\Console\Commands;

use App\Enums\MediaType;
use App\Jobs\WarmPhotoCdn;
use App\Models\Photo;
use Illuminate\Console\Command;

/**
 * Queues CDN warming for already processed photos.
 *
 * New uploads warm their variants from ProcessPhoto -> WarmPhotoCdn; this
 * command backfills existing galleries after the variant list changes (for
 * example when a new viewer size is added) so the first visit is a CDN hit.
 */
class WarmPhotoCdnCommand extends Command
{
    protected $signature = 'photos:warm-cdn
                            {--gallery= : Only queue photos in this gallery id}
                            {--dry-run : Report how many photos would be queued without dispatching jobs}';

    protected $description = 'Queue CDN warming for all image variants of processed photos.';

    public function handle(): int
    {
        $galleryId = $this->option('gallery');

        if ($galleryId !== null && filter_var($galleryId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            $this->error('The --gallery option must be a positive integer.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $queued = 0;

        Photo::query()
            ->where('status', Photo::STATUS_PROCESSED)
            ->where(function ($query) {
                foreach (MediaType::IMAGE_EXTENSIONS as $extension) {
                    $query->orWhere('path', 'like', '%.'.$extension);
                }
            })
            ->when($galleryId !== null, fn ($query) => $query->where('gallery_id', (int) $galleryId))
            ->select(['id'])
            ->chunkById(100, function ($photos) use ($dryRun, &$queued): void {
                foreach ($photos as $photo) {
                    if (! $dryRun) {
                        WarmPhotoCdn::dispatch($photo->id);
                    }

                    $queued++;
                }
            });

        if ($dryRun) {
            $this->info("{$queued} photos would be queued for CDN warming. Dry run only.");

            return self::SUCCESS;
        }

        $this->info("Queued {$queued} photos for CDN warming.");

        return self::SUCCESS;
    }
}
