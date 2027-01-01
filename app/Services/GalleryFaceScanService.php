<?php

namespace App\Services;

use App\Models\Gallery;
use App\Models\GalleryPerson;
use App\Models\Photo;
use App\Models\PhotoFace;
use App\Models\PhotoFaceScan;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Coordinates resumable, browser-driven face analysis for a gallery.
 *
 * The server never runs the models. It hands out leased batches of eligible
 * photos, validates and stores the embeddings the browser sends back, and
 * exposes counts so a reloaded tab can resume at the right photo.
 */
class GalleryFaceScanService
{
    public function __construct(private readonly GalleryPeopleService $people) {}

    /**
     * Photos that can be analysed: processed images currently visible in the
     * gallery (archived photos are skipped until restored).
     *
     * @return Builder<Photo>
     */
    public function eligibleQuery(Gallery $gallery): Builder
    {
        return Photo::query()
            ->where('gallery_id', $gallery->id)
            ->images()
            ->where('status', Photo::STATUS_PROCESSED)
            ->notArchived();
    }

    public function versionKey(Photo $photo): string
    {
        return $photo->faceVersionKey().'|'.config('faces.model_version');
    }

    /**
     * Progress and clustering readiness for the persistent dock.
     *
     * @return array{total: int, done: int, failed: int, processing: int, pending: int, resolved: int, percent: int, unassigned_faces: int, people_count: int, has_faces: bool, can_cluster: bool, finished: bool}
     */
    public function state(Gallery $gallery): array
    {
        $photos = $this->eligibleQuery($gallery)
            ->toBase()
            ->get(['id', 'version_count', 'current_version_id']);
        $scans = PhotoFaceScan::query()
            ->where('gallery_id', $gallery->id)
            ->toBase()
            ->get(['photo_id', 'status', 'version_key', 'claimed_until'])
            ->keyBy('photo_id');

        $now = now();
        $total = $photos->count();
        $done = 0;
        $failed = 0;
        $processing = 0;
        $modelVersion = (string) config('faces.model_version');

        foreach ($photos as $photo) {
            $key = sprintf(
                'v%d-%d|%s',
                (int) ($photo->version_count ?: 1),
                (int) ($photo->current_version_id ?? 0),
                $modelVersion,
            );
            $scan = $scans->get($photo->id);

            if (! $scan || $scan->version_key !== $key) {
                continue;
            }

            if ($scan->status === PhotoFaceScan::STATUS_DONE) {
                $done++;
            } elseif ($scan->status === PhotoFaceScan::STATUS_FAILED) {
                $failed++;
            } elseif ($scan->status === PhotoFaceScan::STATUS_PROCESSING
                && $scan->claimed_until !== null
                && Carbon::parse($scan->claimed_until)->isFuture()) {
                $processing++;
            }
        }

        $pending = max(0, $total - $done - $failed - $processing);
        $resolved = $done + $failed;
        $faceStats = PhotoFace::query()
            ->where('gallery_id', $gallery->id)
            ->where('is_ignored', false)
            ->selectRaw('COUNT(DISTINCT person_id) as people_count, COALESCE(SUM(CASE WHEN person_id IS NULL THEN 1 ELSE 0 END), 0) as unassigned_faces')
            ->toBase()
            ->first();
        $unassigned = (int) ($faceStats->unassigned_faces ?? 0);
        $peopleCount = (int) ($faceStats->people_count ?? 0);
        $hasFaces = $unassigned > 0 || $peopleCount > 0;
        $quiet = $pending === 0 && $processing === 0;

        return [
            'total' => $total,
            'done' => $done,
            'failed' => $failed,
            'processing' => $processing,
            'pending' => $pending,
            'resolved' => $resolved,
            'percent' => $total > 0 ? (int) floor(($resolved / $total) * 100) : 0,
            'unassigned_faces' => $unassigned,
            'people_count' => $peopleCount,
            'has_faces' => $hasFaces,
            'can_cluster' => $total > 0 && $quiet && $unassigned > 0 && $done > 0,
            'finished' => $quiet,
        ];
    }

    /**
     * Lease the next pending photos to one browser scan token.
     *
     * @return array{photos: list<array{id: int, name: string, version_key: string, image_url: string}>, state: array<string, mixed>}
     */
    public function claim(Gallery $gallery, string $token, ?int $limit = null): array
    {
        $limit = max(1, min(20, $limit ?? (int) config('faces.batch_size', 5)));

        DB::transaction(function () use ($gallery, $token, $limit): void {
            // Serialising claims on the gallery row prevents two tabs from
            // receiving the same batch at the same instant.
            Gallery::query()->whereKey($gallery->id)->lockForUpdate()->first();

            $photos = $this->eligibleQuery($gallery)
                ->orderBy('id')
                ->get(['id', 'name', 'path', 'thumb_path', 'size', 'stored_size', 'version_count', 'current_version_id']);

            $scans = PhotoFaceScan::query()
                ->where('gallery_id', $gallery->id)
                ->get()
                ->keyBy('photo_id');

            $now = now();
            $claimed = 0;

            foreach ($photos as $photo) {
                if ($claimed >= $limit) {
                    break;
                }

                $key = $this->versionKey($photo);
                $scan = $scans->get($photo->id);

                if (! $this->isPending($scan, $key, $now, $token)) {
                    continue;
                }

                if (! $scan) {
                    $scan = new PhotoFaceScan([
                        'gallery_id' => $gallery->id,
                        'photo_id' => $photo->id,
                        'attempts' => 0,
                    ]);
                }

                // A new file/model version starts its own attempt counter.
                $previousVersion = $scan->version_key;
                $scan->fill([
                    'status' => PhotoFaceScan::STATUS_PROCESSING,
                    'version_key' => $key,
                    'claim_token' => $token,
                    'claimed_until' => $now->copy()->addSeconds((int) config('faces.lease_seconds', 90)),
                    'error' => null,
                    'completed_at' => null,
                ]);
                $scan->attempts = $previousVersion === $key ? $scan->attempts + 1 : 1;
                $scan->save();

                $claimed++;
            }
        });

        return [
            'photos' => $this->pendingPayload($gallery, $token),
            'state' => $this->state($gallery),
        ];
    }

    /**
     * Store the browser's result batch and advance the scan state.
     *
     * @param  list<array<string, mixed>>  $results
     * @return array<string, mixed>
     */
    public function storeResults(Gallery $gallery, string $token, array $results): array
    {
        $changed = DB::transaction(function () use ($gallery, $token, $results): bool {
            Gallery::query()->whereKey($gallery->id)->lockForUpdate()->first();

            $changed = false;
            $affectedPeople = [];

            foreach ($results as $index => $result) {
                $photo = Photo::query()
                    ->where('gallery_id', $gallery->id)
                    ->whereKey((int) $result['photo_id'])
                    ->first();

                if (! $photo) {
                    continue;
                }

                $key = $this->versionKey($photo);

                if (($result['version_key'] ?? null) !== $key) {
                    continue;
                }

                $scan = PhotoFaceScan::query()
                    ->where('gallery_id', $gallery->id)
                    ->where('photo_id', $photo->id)
                    ->lockForUpdate()
                    ->first();

                // Only the live claim that still owns the photo may write.
                if (! $scan
                    || $scan->status !== PhotoFaceScan::STATUS_PROCESSING
                    || $scan->claim_token !== $token
                    || $scan->version_key !== $key) {
                    continue;
                }

                $affectedPeople = array_merge(
                    $affectedPeople,
                    PhotoFace::query()
                        ->where('photo_id', $photo->id)
                        ->whereNotNull('person_id')
                        ->pluck('person_id')
                        ->all(),
                );

                PhotoFace::query()->where('photo_id', $photo->id)->delete();
                $changed = true;

                if (! empty($result['error'])) {
                    $scan->forceFill([
                        'status' => PhotoFaceScan::STATUS_FAILED,
                        'claim_token' => null,
                        'claimed_until' => null,
                        'completed_at' => now(),
                        'error' => mb_substr((string) $result['error'], 0, 255),
                    ])->save();

                    continue;
                }

                foreach (($result['faces'] ?? []) as $faceIndex => $face) {
                    $this->assertValidEmbedding(
                        (string) $face['embedding'],
                        "results.{$index}.faces.{$faceIndex}.embedding",
                    );

                    PhotoFace::create([
                        'gallery_id' => $gallery->id,
                        'photo_id' => $photo->id,
                        'person_id' => null,
                        'x' => (float) $face['x'],
                        'y' => (float) $face['y'],
                        'width' => (float) $face['width'],
                        'height' => (float) $face['height'],
                        'detection_score' => isset($face['score']) ? (float) $face['score'] : null,
                        'quality' => isset($face['quality']) ? (float) $face['quality'] : null,
                        'embedding' => base64_decode((string) $face['embedding'], true),
                        'model_version' => (string) config('faces.model_version'),
                        'is_ignored' => false,
                    ]);
                }

                $scan->forceFill([
                    'status' => PhotoFaceScan::STATUS_DONE,
                    'claim_token' => null,
                    'claimed_until' => null,
                    'completed_at' => now(),
                    'error' => null,
                ])->save();
            }

            if ($changed) {
                $this->people->refreshPeopleAfterFaceChanges($gallery, $affectedPeople);
                Photo::invalidateGalleryQueryCache($gallery->id);
            }

            return $changed;
        });

        if ($changed) {
            app(GalleryArchiveService::class)->invalidate($gallery, ['selection']);
        }

        return $this->state($gallery);
    }

    /**
     * Make previously failed photos claimable again. Completed photos are
     * untouched, so a retry never repeats successful work.
     */
    public function retryFailed(Gallery $gallery): array
    {
        PhotoFaceScan::query()
            ->where('gallery_id', $gallery->id)
            ->where('status', PhotoFaceScan::STATUS_FAILED)
            ->delete();

        return $this->state($gallery);
    }

    /**
     * Existing people and every embedding needed by the browser clusterer.
     *
     * @return array{model_version: string, people: list<array{id: int, name: string|null}>, faces: list<array{id: int, person_id: int|null, quality: float, embedding: string}>}
     */
    public function clusterData(Gallery $gallery): array
    {
        return [
            'model_version' => (string) config('faces.model_version'),
            ...$this->people->clusteringPayload($gallery),
        ];
    }

    // Note: one photo id per face lets the browser clusterer enforce that a
    // person appears at most once in the same photo.

    /**
     * Faces for the current token's still-leased photos, in stable id order.
     *
     * @return list<array{id: int, name: string, version_key: string, image_url: string}>
     */
    /**
     * Faces already stored by the People scanner for one photo, when the scan
     * is finished and still matches the current photo version and model.
     *
     * The Closeup panel reuses these boxes to avoid loading/running YuNet
     * again, and attaches the person name/assignment for inline display.
     *
     * @return list<array{id: int, x: float, y: float, w: float, h: float, personId: int|null, personName: string|null, ignored: bool}>
     */
    public function storedFacesForPhoto(Photo $photo): array
    {
        if (! $photo->gallery_id) {
            return [];
        }

        $scan = PhotoFaceScan::query()
            ->where('photo_id', $photo->id)
            ->where('gallery_id', $photo->gallery_id)
            ->first();

        if (! $scan instanceof PhotoFaceScan
            || $scan->status !== PhotoFaceScan::STATUS_DONE
            || $scan->version_key !== $this->versionKey($photo)) {
            return [];
        }

        return PhotoFace::query()
            ->where('photo_id', $photo->id)
            ->where('gallery_id', $photo->gallery_id)
            ->with('person.customer:id,name')
            ->orderBy('id')
            ->get()
            ->map(function (PhotoFace $face): array {
                $person = ! $face->is_ignored && $face->person instanceof GalleryPerson
                    ? $face->person
                    : null;

                return [
                    'id' => (int) $face->id,
                    'x' => (float) $face->x,
                    'y' => (float) $face->y,
                    'w' => (float) $face->width,
                    'h' => (float) $face->height,
                    'personId' => $person ? (int) $person->id : null,
                    'personName' => $person?->displayName(),
                    'ignored' => (bool) $face->is_ignored,
                ];
            })
            ->values()
            ->all();
    }

    protected function pendingPayload(Gallery $gallery, string $token): array
    {
        $scans = PhotoFaceScan::query()
            ->where('gallery_id', $gallery->id)
            ->where('claim_token', $token)
            ->where('status', PhotoFaceScan::STATUS_PROCESSING)
            ->where('claimed_until', '>', now())
            ->orderBy('photo_id')
            ->with('photo')
            ->get();

        $payload = [];

        foreach ($scans as $scan) {
            $photo = $scan->photo;

            if (! $photo instanceof Photo) {
                continue;
            }

            $payload[] = [
                'id' => (int) $photo->id,
                'name' => $photo->name,
                'version_key' => $scan->version_key,
                'image_url' => PhotoUrlService::make($photo, $gallery)->scanImage(),
            ];
        }

        return $payload;
    }

    protected function isPending(?PhotoFaceScan $scan, string $key, CarbonInterface $now, string $token): bool
    {
        if (! $scan) {
            return true;
        }

        if ($scan->version_key !== $key) {
            return true;
        }

        if ($scan->status === PhotoFaceScan::STATUS_PROCESSING && $scan->claim_token === $token) {
            // The same browser session returned (reload, resume after a lost
            // response): reclaim its own batch immediately instead of waiting
            // for the lease to expire.
            return true;
        }

        return match ($scan->status) {
            PhotoFaceScan::STATUS_DONE, PhotoFaceScan::STATUS_FAILED => false,
            PhotoFaceScan::STATUS_PROCESSING => ! $this->hasActiveLease($scan, $now),
            default => true,
        };
    }

    protected function hasActiveLease(PhotoFaceScan $scan, ?CarbonInterface $now = null): bool
    {
        $claimedUntil = $scan->getAttribute('claimed_until');

        if (! $claimedUntil instanceof CarbonInterface) {
            return false;
        }

        return $now === null
            ? $claimedUntil->isFuture()
            : $claimedUntil->greaterThan($now);
    }

    protected function assertValidEmbedding(string $encoded, string $errorKey): void
    {
        $binary = base64_decode($encoded, true);
        $dimensions = (int) config('faces.embedding_dimensions', 128);

        if ($binary === false || strlen($binary) !== $dimensions * 4) {
            throw ValidationException::withMessages([
                $errorKey => __('The face data is invalid.'),
            ]);
        }

        $floats = unpack('g*', $binary);

        if ($floats === false) {
            throw ValidationException::withMessages([$errorKey => __('The face data is invalid.')]);
        }

        foreach ($floats as $value) {
            if (! is_finite((float) $value)) {
                throw ValidationException::withMessages([$errorKey => __('The face data is invalid.')]);
            }
        }
    }
}
