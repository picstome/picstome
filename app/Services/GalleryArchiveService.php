<?php

namespace App\Services;

use App\Enums\MediaType;
use App\Jobs\BuildGalleryArchive;
use App\Jobs\DeleteGalleryArchive;
use App\Models\Gallery;
use App\Models\GalleryArchive;
use App\Models\GalleryPerson;
use App\Models\Photo;
use App\Models\User;
use App\Support\ContentDisposition;
use App\Traits\Archives\BuildsArchiveZip;
use App\Traits\Archives\EstimatesArchiveSize;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Builds and manages on-demand gallery ZIP archives.
 *
 * A ZIP is only created when a download is explicitly requested. The archive
 * contains the current processed images, videos and PDFs; RAW files are never
 * included because the processed JPEG already exists on the photo row. Stored
 * archives are invalidated as soon as the gallery content changes.
 */
class GalleryArchiveService
{
    use BuildsArchiveZip;
    use EstimatesArchiveSize;

    public const VARIANTS = ['all', 'favorites', 'selection'];

    public function disk(): string
    {
        return (string) (config('picstome.gallery_archives.disk') ?: config('picstome.disk', 's3'));
    }

    public function ttlDays(): int
    {
        return max(1, (int) config('picstome.gallery_archives.ttl_days', 7));
    }

    public function urlTtlMinutes(): int
    {
        return max(1, (int) config('picstome.gallery_archives.url_ttl_minutes', 60));
    }

    /**
     * Find or create an archive for the current gallery or a filtered
     * selection. The selection accepts the same criteria as the photo grid:
     * favorites, rating, comments and people (AND).
     *
     * @param  string|array<string, mixed>  $selection
     */
    public function findOrCreate(Gallery $gallery, string|array $selection = 'all', ?User $user = null): GalleryArchive
    {
        $criteria = $this->normalizeSelection($selection);
        $variant = $this->variantFor($criteria);
        $fingerprint = $this->fingerprint($gallery, $criteria);
        $filename = $this->filename($gallery, $criteria);

        $archive = GalleryArchive::query()->createOrFirst(
            [
                'gallery_id' => $gallery->id,
                'variant' => $variant,
                'fingerprint' => $fingerprint,
            ],
            [
                'team_id' => $gallery->team_id,
                'status' => 'pending',
                'disk' => $this->disk(),
                'filename' => $filename,
                'selection' => $criteria === [] ? null : $criteria,
                'requested_by' => $user?->id,
            ],
        );

        if ($archive->wasRecentlyCreated) {
            $this->dispatchBuild($archive);

            return $archive;
        }

        if ($archive->isReady()) {
            return $archive;
        }

        if (($archive->isPending() || $archive->isBuilding()) && ! $this->isStale($archive)) {
            return $archive;
        }

        if ($archive->path) {
            DeleteGalleryArchive::dispatch($archive->id, $archive->path, $archive->disk ?: $this->disk());
        }

        $archive->update($this->resetAttributes($gallery, $criteria, $user));
        $this->dispatchBuild($archive->refresh());

        return $archive->refresh();
    }

    public function regenerate(GalleryArchive $archive, ?User $user = null): GalleryArchive
    {
        $gallery = $archive->gallery;

        $this->expire($archive);

        return $this->findOrCreate($gallery, $this->selectionForArchive($archive), $user);
    }

    /**
     * @param  string|array<string, mixed>  $selection
     */
    public function fingerprint(Gallery $gallery, string|array $selection = 'all'): string
    {
        $criteria = $this->normalizeSelection($selection);
        $variant = $this->variantFor($criteria);
        $tracksFavorites = $variant === 'favorites' || ! empty($criteria['favorites']);

        $photos = $this->photosQuery($gallery, $criteria)
            ->select(['id', 'name', 'path', 'raw_path', 'disk', 'size', 'stored_size', 'status', 'updated_at', 'favorited_at'])
            ->orderBy('id')
            ->get()
            ->map(function (Photo $photo) use ($tracksFavorites): array {
                $data = [
                    'id' => $photo->id,
                    'name' => $photo->name,
                    'path' => $photo->path,
                    'raw_path' => $photo->raw_path,
                    'disk' => $photo->disk,
                    'size' => (int) $photo->size,
                    'stored_size' => (int) $photo->stored_size,
                    'status' => $photo->status,
                    'updated_at' => $photo->updated_at?->toIso8601String(),
                ];

                if ($tracksFavorites) {
                    $data['favorited_at'] = $photo->favorited_at?->toIso8601String();
                }

                return $data;
            })
            ->all();

        $payload = [
            'content_version' => (int) config('picstome.gallery_archives.content_version', 1),
            'gallery' => [
                'name' => $gallery->name,
                'keep_original_size' => (bool) $gallery->keep_original_size,
            ],
            'photos' => $photos,
        ];

        // Keep legacy all/favorites hashes stable for already stored archives.
        if ($variant === 'selection') {
            $payload['selection'] = $criteria;
        }

        return hash('sha256', json_encode($payload));
    }

    public function temporaryUrl(GalleryArchive $archive): string
    {
        $disk = Storage::disk($archive->disk ?: $this->disk());

        return $disk->temporaryUrl($archive->path, now()->addMinutes($this->urlTtlMinutes()), [
            'ResponseContentType' => 'application/zip',
            'ResponseContentDisposition' => ContentDisposition::attachment($archive->filename, 'download.zip'),
        ]);
    }

    public function delete(GalleryArchive $archive, bool $deleteNow = false): bool
    {
        if ($archive->path) {
            if ($deleteNow) {
                if (! $this->deleteObject($archive)) {
                    return false;
                }
            } else {
                DeleteGalleryArchive::dispatch($archive->id, $archive->path, $archive->disk ?: $this->disk());
            }
        }

        $archive->delete();

        return true;
    }

    public function expire(GalleryArchive $archive, bool $deleteNow = false): void
    {
        $archive->update([
            'status' => 'expired',
            'expires_at' => now(),
            'superseded_at' => $archive->superseded_at ?? now(),
        ]);

        if (! $archive->path) {
            return;
        }

        if ($deleteNow) {
            if (! $this->deleteObject($archive)) {
                DeleteGalleryArchive::dispatch($archive->id, $archive->path, $archive->disk ?: $this->disk());
            }

            return;
        }

        DeleteGalleryArchive::dispatch($archive->id, $archive->path, $archive->disk ?: $this->disk());
        $archive->updateQuietly(['path' => null]);
    }

    /**
     * @param  array<int, string>  $variants
     */
    public function invalidate(Gallery $gallery, array $variants = ['all']): void
    {
        $variants = array_values(array_intersect($variants, self::VARIANTS));

        if ($variants === []) {
            return;
        }

        $archives = $gallery->archives()
            ->whereIn('variant', $variants)
            ->whereIn('status', ['pending', 'building', 'ready'])
            ->get();

        foreach ($archives as $archive) {
            try {
                $this->expire($archive);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    public function deleteForGallery(Gallery $gallery): void
    {
        $archives = $gallery->archives()->get();

        foreach ($archives as $archive) {
            try {
                if ($archive->path) {
                    DeleteGalleryArchive::dispatch($archive->id, $archive->path, $archive->disk ?: $this->disk());
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    public function archivePath(GalleryArchive $archive): string
    {
        return "teams/{$archive->team_id}/galleries/{$archive->gallery->ulid}/archives/{$archive->ulid}.zip";
    }

    /**
     * @param  string|array<string, mixed>  $selection
     */
    public function filename(Gallery $gallery, string|array $selection = 'all'): string
    {
        $base = Str::slug($gallery->name) ?: 'gallery-'.$gallery->ulid;
        $variant = $this->variantFor($this->normalizeSelection($selection));
        $suffix = match ($variant) {
            'favorites' => '-favorites',
            'selection' => '-selection',
            default => '',
        };

        return $base.$suffix.'.zip';
    }

    /**
     * Archived photos are never shipped: the customer ZIP is exactly the
     * selection the photographer wants them to see through
     * `Gallery::downloadablePhotos()`, narrowed by the same filters as the
     * grid.
     *
     * @param  string|array<string, mixed>  $selection
     */
    public function photosQuery(Gallery $gallery, string|array $selection = 'all'): HasMany
    {
        $query = $gallery->downloadablePhotos();
        $this->queryForSelection($this->normalizeSelection($selection))->applyFilters($query);

        return $query;
    }

    /**
     * @param  string|array<string, mixed>  $selection
     */
    public function variantForSelection(string|array $selection = 'all'): string
    {
        return $this->variantFor($this->normalizeSelection($selection));
    }

    /**
     * @param  string|array<string, mixed>  $selection
     * @return array<string, mixed>
     */
    public function normalizeSelection(string|array $selection = 'all'): array
    {
        if (is_string($selection)) {
            $selection = match ($selection) {
                'favorites' => ['favorites' => true],
                default => [],
            };
        }

        return GalleryPhotoQuery::fromArray($selection)->downloadCriteria();
    }

    /**
     * Remove filters a shared gallery cannot expose from already-normalized
     * criteria without re-querying the database. Request validation uses this
     * after it verifies the selected people belong to the gallery.
     *
     * @param  array<string, mixed>  $selection
     * @return array<string, mixed>
     */
    public function restrictSharedSelection(Gallery $gallery, array $selection): array
    {
        $criteria = $this->normalizeSelection($selection);
        unset($criteria['rating']);

        if (! $gallery->is_share_selectable) {
            unset($criteria['favorites']);
        }

        if (! $gallery->are_comments_enabled) {
            unset($criteria['comments']);
        }

        if (! empty($criteria['people']) && ! $gallery->ownerCanSeePeopleFeature()) {
            unset($criteria['people']);
        }

        return $this->normalizeSelection($criteria);
    }

    /**
     * Remove criteria a shared gallery visitor is not allowed to use and
     * verify that selected people still belong to the gallery with visible
     * faces. Request validation runs before this for download links; this
     * method is the safety net for Livewire payloads.
     *
     * @param  array<string, mixed>  $selection
     * @return array<string, mixed>
     */
    public function normalizeSharedSelection(Gallery $gallery, array $selection): array
    {
        $criteria = $this->restrictSharedSelection($gallery, $selection);

        if (empty($criteria['people'])) {
            return $criteria;
        }

        $criteria['people'] = app(GalleryPeopleService::class)
            ->validPersonIds($gallery, $criteria['people']);

        if ($criteria['people'] === []) {
            unset($criteria['people']);
        }

        return $this->normalizeSelection($criteria);
    }

    /**
     * Whether a selection may be exposed or served on a shared gallery.
     *
     * @param  array<string, mixed>  $selection
     */
    public function isSelectionVisibleToShared(Gallery $gallery, array $selection): bool
    {
        $criteria = $this->normalizeSelection($selection);

        if (array_key_exists('rating', $criteria)) {
            return false;
        }

        if (! empty($criteria['favorites']) && ! $gallery->is_share_selectable) {
            return false;
        }

        if (! empty($criteria['comments']) && ! $gallery->are_comments_enabled) {
            return false;
        }

        if (! empty($criteria['people']) && ! $gallery->ownerCanSeePeopleFeature()) {
            return false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $criteria
     */
    protected function variantFor(array $criteria): string
    {
        if ($criteria === []) {
            return 'all';
        }

        if ($criteria === ['favorites' => true]) {
            return 'favorites';
        }

        return 'selection';
    }

    /**
     * @param  array<string, mixed>  $criteria
     */
    protected function queryForSelection(array $criteria): GalleryPhotoQuery
    {
        return GalleryPhotoQuery::fromArray($criteria);
    }

    public function selectionForArchive(GalleryArchive $archive): array
    {
        if (is_array($archive->selection)) {
            return $this->normalizeSelection($archive->selection);
        }

        return match ($archive->variant) {
            'favorites' => ['favorites' => true],
            default => [],
        };
    }

    /**
     * Human-readable label for a selection, used by the download chooser and
     * the list of available archives ("Whole gallery", "Favorites · 5 stars").
     *
     * @param  string|array<string, mixed>  $selection
     */
    public function selectionLabel(Gallery $gallery, string|array $selection = 'all'): string
    {
        $criteria = $this->normalizeSelection($selection);

        if ($criteria === []) {
            return __('Whole gallery');
        }

        $people = null;

        if (! empty($criteria['people'])) {
            $people = $gallery->people()
                ->with('customer:id,name')
                ->whereKey($criteria['people'])
                ->get()
                ->keyBy('id');
        }

        return $this->selectionLabelForCriteria($criteria, $people);
    }

    /**
     * @param  array<string, mixed>  $criteria
     * @param  Collection<int, GalleryPerson>|null  $people
     */
    protected function selectionLabelForCriteria(array $criteria, ?Collection $people = null): string
    {
        if ($criteria === []) {
            return __('Whole gallery');
        }

        $parts = [];

        if (! empty($criteria['favorites'])) {
            $parts[] = __('Favorites');
        }

        if (isset($criteria['rating'])) {
            $parts[] = trans_choice(':count star|:count stars', (int) $criteria['rating']);
        }

        if (! empty($criteria['comments'])) {
            $parts[] = __('With comments');
        }

        if (! empty($criteria['people']) && $people !== null) {
            $names = collect($criteria['people'])
                ->map(fn (int $id) => $people->get($id)?->displayName())
                ->filter()
                ->values()
                ->all();

            if ($names !== []) {
                $parts[] = __('People: :names', ['names' => implode(', ', $names)]);
            }
        }

        return implode(' · ', $parts);
    }

    /**
     * Latest active archive per distinct selection, ordered with the whole
     * gallery first. Shared galleries never expose archives with internal
     * rating filters.
     *
     * @return Collection<int, array{archive: GalleryArchive, selection: array<string, mixed>, label: string}>
     */
    public function availableArchives(Gallery $gallery, bool $forShared = false): Collection
    {
        $archives = $gallery->archives()
            ->whereIn('status', ['pending', 'building', 'ready'])
            ->where(fn ($query) => $query
                ->whereNull('expires_at')
                ->orWhere('expires_at', '>', now()))
            ->orderByDesc('id')
            ->get();

        $seen = [];
        /** @var list<array{archive: GalleryArchive, selection: array<string, mixed>}> $candidates */
        $candidates = [];

        foreach ($archives as $archive) {
            $criteria = $this->selectionForArchive($archive);

            if ($forShared && ! $this->isSelectionVisibleToShared($gallery, $criteria)) {
                continue;
            }

            $key = $this->variantFor($criteria).':'.json_encode($criteria);

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $candidates[] = ['archive' => $archive, 'selection' => $criteria];
        }

        $personIds = collect($candidates)
            ->flatMap(fn (array $candidate) => $candidate['selection']['people'] ?? [])
            ->unique()
            ->values()
            ->all();

        $people = $personIds === []
            ? collect()
            : $gallery->people()->with('customer:id,name')->whereKey($personIds)->get()->keyBy('id');

        /** @var list<array{archive: GalleryArchive, selection: array<string, mixed>, label: string}> $available */
        $available = array_map(fn (array $candidate): array => [
            'archive' => $candidate['archive'],
            'selection' => $candidate['selection'],
            'label' => $this->selectionLabelForCriteria($candidate['selection'], $people),
        ], $candidates);

        usort($available, fn (array $a, array $b): int => [
            $a['selection'] === [] ? 0 : 1,
            $a['label'],
        ] <=> [
            $b['selection'] === [] ? 0 : 1,
            $b['label'],
        ]);

        return collect($available);
    }

    /**
     * Latest archive matching the exact current selection fingerprint.
     *
     * @param  string|array<string, mixed>  $selection
     */
    public function latestForSelection(Gallery $gallery, string|array $selection = 'all'): ?GalleryArchive
    {
        $criteria = $this->normalizeSelection($selection);
        $variant = $this->variantFor($criteria);

        // Fingerprinting loads every photo in the selection, so skip it when
        // the gallery has never produced an archive for this variant.
        $hasArchives = GalleryArchive::query()
            ->where('gallery_id', $gallery->id)
            ->where('variant', $variant)
            ->exists();

        if (! $hasArchives) {
            return null;
        }

        return GalleryArchive::query()
            ->where('gallery_id', $gallery->id)
            ->where('variant', $variant)
            ->where('fingerprint', $this->fingerprint($gallery, $criteria))
            ->latest('id')
            ->first();
    }

    /**
     * Counts and estimated bytes for a selection in a single aggregate query,
     * matching the grid filters.
     *
     * @param  string|array<string, mixed>  $selection
     * @return array{count: int, images: int, videos: int, pdfs: int, bytes: int}
     */
    public function summary(Gallery $gallery, string|array $selection = 'all'): array
    {
        $query = $this->photosQuery($gallery, $selection);
        $images = $this->extensionExpression(MediaType::IMAGE_EXTENSIONS);
        $videos = $this->extensionExpression(MediaType::VIDEO_EXTENSIONS);
        $pdfs = $this->extensionExpression(MediaType::PDF_EXTENSIONS);
        $bytes = $this->estimatedBytesExpression();

        $row = (array) ($query->toBase()->selectRaw(
            'COUNT(*) as aggregate_count,'
            ." COALESCE(SUM(CASE WHEN {$images} THEN 1 ELSE 0 END), 0) as images_count,"
            ." COALESCE(SUM(CASE WHEN {$videos} THEN 1 ELSE 0 END), 0) as videos_count,"
            ." COALESCE(SUM(CASE WHEN {$pdfs} THEN 1 ELSE 0 END), 0) as pdfs_count,"
            ." COALESCE(SUM({$bytes}), 0) as bytes_sum"
        )->first() ?? []);

        return [
            'count' => (int) ($row['aggregate_count'] ?? 0),
            'images' => (int) ($row['images_count'] ?? 0),
            'videos' => (int) ($row['videos_count'] ?? 0),
            'pdfs' => (int) ($row['pdfs_count'] ?? 0),
            'bytes' => (int) ($row['bytes_sum'] ?? 0),
        ];
    }

    /**
     * @param  array<int, string>  $extensions
     */
    protected function extensionExpression(array $extensions): string
    {
        return collect($extensions)
            ->map(fn (string $extension) => "LOWER(path) LIKE '%.{$extension}'")
            ->implode(' OR ');
    }

    protected function isStale(GalleryArchive $archive): bool
    {
        $timeout = max(60, (int) config('picstome.gallery_archives.timeout', 3600));
        $threshold = now()->subSeconds($timeout + 300);

        if ($archive->isBuilding()) {
            return $archive->started_at !== null && $archive->started_at->lt($threshold);
        }

        return $archive->created_at !== null && $archive->created_at->lt($threshold);
    }

    /**
     * @param  array<string, mixed>  $criteria
     * @return array<string, mixed>
     */
    protected function resetAttributes(Gallery $gallery, array $criteria, ?User $user): array
    {
        return [
            'status' => 'pending',
            'disk' => $this->disk(),
            'filename' => $this->filename($gallery, $criteria),
            'selection' => $criteria === [] ? null : $criteria,
            'path' => null,
            'size_bytes' => null,
            'photos_total' => 0,
            'photos_processed' => 0,
            'photos_skipped' => 0,
            'images_count' => 0,
            'videos_count' => 0,
            'pdfs_count' => 0,
            'requested_by' => $user?->id,
            'started_at' => null,
            'completed_at' => null,
            'expires_at' => null,
            'superseded_at' => null,
            'storage_deleted_at' => null,
            'failure_reason' => null,
        ];
    }

    protected function dispatchBuild(GalleryArchive $archive): void
    {
        BuildGalleryArchive::dispatch($archive->id)
            ->onQueue((string) config('picstome.gallery_archives.queue', 'default'));
    }

    protected function markFailed(GalleryArchive $archive, string $reason): void
    {
        GalleryArchive::query()
            ->whereKey($archive->id)
            ->whereIn('status', ['pending', 'building'])
            ->update([
                'status' => 'failed',
                'failure_reason' => $reason,
                'completed_at' => now(),
            ]);
    }

    protected function deleteObject(GalleryArchive $archive): bool
    {
        if (! $archive->path) {
            return true;
        }

        $disk = Storage::disk($archive->disk ?: $this->disk());
        $path = $archive->path;
        $deleted = false;

        try {
            $deleted = ! $disk->exists($path) || $disk->delete($path);
        } catch (Throwable $exception) {
            report($exception);
        }

        if ($deleted) {
            $archive->updateQuietly([
                'path' => null,
                'storage_deleted_at' => now(),
            ]);
        }

        return $deleted;
    }
}
