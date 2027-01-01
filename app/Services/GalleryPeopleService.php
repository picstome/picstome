<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Gallery;
use App\Models\GalleryPerson;
use App\Models\Photo;
use App\Models\PhotoFace;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Domain operations for gallery-scoped people.
 *
 * The browser computes embeddings and proposes clusters; this service is the
 * only place that mutates person membership. Every operation keeps cover
 * faces, unnamed positions and the cached photo filter consistent.
 */
class GalleryPeopleService
{
    /**
     * Normalize a list of person ids and keep only people from this gallery
     * that still have at least one visible face. Shared by the owner/shared
     * filters and download validation so every entry point accepts the same
     * ids in the same canonical order.
     *
     * @param  array<int, mixed>  $ids
     * @return list<int>
     */
    public function validPersonIds(Gallery $gallery, array $ids): array
    {
        $requested = collect($ids)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->sort()
            ->values()
            ->all();

        if ($requested === []) {
            return [];
        }

        $valid = $gallery->people()
            ->whereKey($requested)
            ->whereHas('faces', fn ($query) => $query->where('is_ignored', false))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return array_values(array_intersect($requested, $valid));
    }

    /**
     * People that still have at least one face, ordered by how many photos
     * they appear in (most useful first) and then by stable gallery position.
     *
     * @return Collection<int, GalleryPerson>
     */
    public function peopleForGallery(Gallery $gallery): Collection
    {
        // One covering-index aggregate instead of two full face scans. Cache
        // the counts under the gallery version stamp: face/people writes bump
        // it, while filter clicks and Livewire re-renders hit the cache.
        $version = Photo::galleryCacheVersion($gallery->id);
        $counts = Cache::remember(
            "gallery:{$gallery->id}:people:counts:v{$version}",
            now()->addHours(1),
            fn () => PhotoFace::query()
                ->where('gallery_id', $gallery->id)
                ->where('is_ignored', false)
                ->whereNotNull('person_id')
                ->groupBy('person_id')
                ->selectRaw('person_id, COUNT(*) as faces_count, COUNT(DISTINCT photo_id) as photos_count')
                ->toBase()
                ->get()
                ->mapWithKeys(fn ($row) => [
                    (int) $row->person_id => [
                        'faces' => (int) $row->faces_count,
                        'photos' => (int) $row->photos_count,
                    ],
                ])
                ->all(),
        );

        if ($counts === []) {
            return new Collection;
        }

        $people = $gallery->people()
            ->with('customer:id,name')
            ->whereKey(array_keys($counts))
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        foreach ($people as $person) {
            // Counts are presentation-only, not columns: mark them as original
            // so a later save() (rename, cover refresh) never tries to write
            // them back to gallery_people.
            $person->setAttribute('faces_count', $counts[$person->id]['faces'] ?? 0);
            $person->setAttribute('photos_count', $counts[$person->id]['photos'] ?? 0);
            $person->syncOriginalAttributes(['faces_count', 'photos_count']);
        }

        // Most frequent faces first: appearances in photos, then raw face
        // count, then the stable unnamed position as the tie-breaker.
        $people = $people->sort(function (GalleryPerson $a, GalleryPerson $b): int {
            $byCount = [
                (int) $b->getAttribute('photos_count'),
                (int) $b->getAttribute('faces_count'),
            ] <=> [
                (int) $a->getAttribute('photos_count'),
                (int) $a->getAttribute('faces_count'),
            ];

            return $byCount !== 0
                ? $byCount
                : [$a->position, $a->id] <=> [$b->position, $b->id];
        })->values();

        GalleryPerson::coverFacesFor($people);

        // A cover face can disappear when its photo is deleted, or a person
        // can be created without one. Resolve all missing covers in one face
        // query and one CASE update instead of four queries per person.
        $uncovered = $people->filter(fn (GalleryPerson $person) => $person->coverFace === null)->values();

        if ($uncovered->isNotEmpty()) {
            $candidates = PhotoFace::query()
                ->where('gallery_id', $gallery->id)
                ->whereIn('person_id', $uncovered->modelKeys())
                ->where('is_ignored', false)
                ->orderByRaw('COALESCE(quality, 0) DESC')
                ->orderByDesc('width')
                ->orderBy('id')
                ->with('photo')
                ->get()
                ->groupBy('person_id');

            $covers = [];

            foreach ($uncovered as $person) {
                $face = $candidates->get($person->id)?->first();

                if (! $face) {
                    continue;
                }

                $covers[(int) $person->id] = (int) $face->id;
                $person->setAttribute('cover_face_id', (int) $face->id);
                $person->syncOriginalAttribute('cover_face_id');
                $person->setRelation('coverFace', $face);
            }

            if ($covers !== []) {
                $cases = collect($covers)
                    ->map(fn (int $faceId, int $personId) => "WHEN {$personId} THEN {$faceId}")
                    ->implode(' ');

                GalleryPerson::query()
                    ->whereIn('id', array_keys($covers))
                    ->update([
                        'cover_face_id' => DB::raw("CASE id {$cases} ELSE cover_face_id END"),
                    ]);
            }
        }

        return $people;
    }

    /**
     * Embeddings for the browser clusterer: existing people plus every
     * non-ignored face (assigned faces anchor the existing centroids, and
     * unassigned faces are grouped into new people or matched to one).
     *
     * @return array{people: list<array{id: int, name: string|null}>, faces: list<array{id: int, photo_id: int, person_id: int|null, quality: float, embedding: string}>}
     */
    public function clusteringPayload(Gallery $gallery): array
    {
        $faces = PhotoFace::query()
            ->where('gallery_id', $gallery->id)
            ->where('is_ignored', false)
            ->orderBy('id')
            ->get(['id', 'photo_id', 'person_id', 'quality', 'embedding']);

        return [
            'people' => $gallery->people()
                ->with('customer:id,name')
                ->whereIn('id', $faces->pluck('person_id')->filter()->unique()->values()->all())
                ->orderBy('id')
                ->get(['id', 'name', 'customer_id'])
                ->map(fn (GalleryPerson $person) => [
                    'id' => $person->id,
                    'name' => $person->displayName(),
                ])
                ->values()
                ->all(),
            'faces' => $faces->map(fn (PhotoFace $face) => [
                'id' => $face->id,
                'photo_id' => (int) $face->photo_id,
                'person_id' => $face->person_id !== null ? (int) $face->person_id : null,
                'quality' => (float) ($face->quality ?? 0.5),
                'embedding' => $face->embeddingBase64(),
            ])->values()->all(),
        ];
    }

    /**
     * Persist browser-proposed clusters.
     *
     * Only currently unassigned, non-ignored faces are touched. This makes
     * retries idempotent and guarantees a previous manual name, merge or
     * removal is never overwritten by a later grouping pass.
     *
     * @param  list<array{person_id?: int|null, face_ids: list<int>}>  $clusters
     * @param  list<int>  $ignoredFaceIds  Low-confidence leftovers the
     *                                     clusterer chose not to group.
     * @return array{created: int, assigned: int, ignored: int}
     */
    public function applyClusters(Gallery $gallery, array $clusters, array $ignoredFaceIds = []): array
    {
        $result = DB::transaction(function () use ($gallery, $clusters, $ignoredFaceIds) {
            Gallery::query()->whereKey($gallery->id)->lockForUpdate()->first();

            $unassigned = PhotoFace::query()
                ->where('gallery_id', $gallery->id)
                ->whereNull('person_id')
                ->where('is_ignored', false)
                ->get()
                ->keyBy('id');

            $existingPeople = $gallery->people()->get()->keyBy('id');
            $nextPosition = (int) $gallery->people()->max('position') + 1;
            $touchedPeople = [];
            $created = 0;
            $assigned = 0;

            foreach ($clusters as $cluster) {
                $faceIds = collect($cluster['face_ids'] ?? [])
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->filter(fn (int $id) => $unassigned->has($id))
                    ->values();

                if ($faceIds->isEmpty()) {
                    continue;
                }

                $personId = isset($cluster['person_id']) ? (int) $cluster['person_id'] : null;
                $person = $personId !== null ? $existingPeople->get($personId) : null;

                if (! $person) {
                    $person = GalleryPerson::create([
                        'gallery_id' => $gallery->id,
                        'position' => $nextPosition++,
                    ]);
                    $existingPeople->put($person->id, $person);
                    $created++;
                }

                PhotoFace::query()
                    ->where('gallery_id', $gallery->id)
                    ->whereIn('id', $faceIds->all())
                    ->whereNull('person_id')
                    ->where('is_ignored', false)
                    ->update(['person_id' => $person->id]);

                $faceIds->each(fn (int $id) => $unassigned->forget($id));
                $touchedPeople[$person->id] = $person;
                $assigned += $faceIds->count();
            }

            $ignoredIds = collect($ignoredFaceIds)
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->filter(fn (int $id) => $unassigned->has($id))
                ->values();

            $ignored = 0;

            if ($ignoredIds->isNotEmpty()) {
                $ignored = PhotoFace::query()
                    ->where('gallery_id', $gallery->id)
                    ->whereIn('id', $ignoredIds->all())
                    ->whereNull('person_id')
                    ->where('is_ignored', false)
                    ->update(['is_ignored' => true]);
            }

            foreach ($touchedPeople as $person) {
                $person->refreshCover();
            }

            $this->pruneEmptyPeople($gallery);

            if ($assigned > 0 || $ignored > 0) {
                Photo::invalidateGalleryQueryCache($gallery->id);
            }

            return ['created' => $created, 'assigned' => $assigned, 'ignored' => $ignored];
        });

        if ($result['assigned'] > 0 || $result['ignored'] > 0) {
            app(GalleryArchiveService::class)->invalidate($gallery, ['selection']);
        }

        return $result;
    }

    /**
     * Rename a person. An empty string returns the group to its unnamed,
     * numbered label.
     */
    public function rename(GalleryPerson $person, ?string $name): GalleryPerson
    {
        $name = trim((string) $name);
        $person->forceFill(['name' => $name === '' ? null : $name])->save();

        return $person;
    }

    /**
     * Merge everything from $source into $target and delete the old group.
     * Used when the clusterer split the same guest into two groups.
     */
    public function merge(Gallery $gallery, int $sourceId, int $targetId): ?GalleryPerson
    {
        if ($sourceId === $targetId) {
            return null;
        }

        $target = DB::transaction(function () use ($gallery, $sourceId, $targetId) {
            Gallery::query()->whereKey($gallery->id)->lockForUpdate()->first();

            $people = $gallery->people()->whereKey([$sourceId, $targetId])->get()->keyBy('id');
            $source = $people->get($sourceId);
            $target = $people->get($targetId);

            if (! $source || ! $target) {
                return null;
            }

            PhotoFace::query()
                ->where('gallery_id', $gallery->id)
                ->where('person_id', $source->id)
                ->update(['person_id' => $target->id]);

            $source->delete();
            $target->refreshCover();
            self::reposition($gallery);
            Photo::invalidateGalleryQueryCache($gallery->id);

            return $target->fresh();
        });

        if ($target) {
            app(GalleryArchiveService::class)->invalidate($gallery, ['selection']);
        }

        return $target;
    }

    /**
     * Remove one face from its person and ignore it for future grouping.
     * The person is deleted when that was its only face.
     */
    public function ignoreFace(Gallery $gallery, int $faceId): void
    {
        $changed = false;

        DB::transaction(function () use ($gallery, $faceId, &$changed) {
            Gallery::query()->whereKey($gallery->id)->lockForUpdate()->first();

            $face = PhotoFace::query()
                ->where('gallery_id', $gallery->id)
                ->whereKey($faceId)
                ->first();

            if (! $face) {
                return;
            }

            $changed = true;

            $personId = $face->person_id;
            $face->forceFill(['person_id' => null, 'is_ignored' => true])->save();

            if ($personId !== null) {
                $person = $gallery->people()->whereKey($personId)->first();
                if ($person) {
                    if ($person->faces()->where('is_ignored', false)->exists()) {
                        $person->refreshCover();
                    } else {
                        $person->delete();
                    }
                }
            }

            self::reposition($gallery);
            Photo::invalidateGalleryQueryCache($gallery->id);
        });

        if ($changed) {
            app(GalleryArchiveService::class)->invalidate($gallery, ['selection']);
        }
    }

    /**
     * Clean up after faces were replaced or deleted by a scan result.
     *
     * @param  list<int>  $personIds  People that may have lost faces.
     */
    public function refreshPeopleAfterFaceChanges(Gallery $gallery, array $personIds = []): void
    {
        if ($personIds === []) {
            return;
        }

        $peopleQuery = $gallery->people()
            ->whereKey(array_values(array_unique($personIds)));

        $people = $peopleQuery->get();

        if ($people->isEmpty()) {
            return;
        }

        $visibleFaces = PhotoFace::query()
            ->where('gallery_id', $gallery->id)
            ->whereIn('person_id', $people->modelKeys())
            ->where('is_ignored', false)
            ->orderByRaw('COALESCE(quality, 0) DESC')
            ->orderByDesc('width')
            ->orderBy('id')
            ->get(['id', 'person_id', 'quality', 'width'])
            ->groupBy('person_id');

        $deleted = false;

        foreach ($people as $person) {
            $faces = $visibleFaces->get($person->id);

            if (! $faces || $faces->isEmpty()) {
                $person->delete();
                $deleted = true;

                continue;
            }

            if (! $faces->contains('id', $person->cover_face_id)) {
                $person->forceFill(['cover_face_id' => $faces->first()->id])->save();
            }
        }

        $this->pruneEmptyPeople($gallery);

        if ($deleted) {
            self::reposition($gallery);
        }
    }

    public function pruneEmptyPeople(Gallery $gallery): void
    {
        $gallery->people()
            ->whereDoesntHave('faces', fn ($query) => $query->where('is_ignored', false))
            ->delete();
    }

    public static function reposition(Gallery $gallery): void
    {
        GalleryPerson::reposition($gallery);
    }

    /**
     * Save the owner-managed identity of a person: custom fallback name and
     * optional team client link. Client names take precedence in displayName().
     */
    public function updatePersonIdentity(Gallery $gallery, int $personId, ?string $name, ?int $customerId = null): GalleryPerson
    {
        $person = $gallery->people()->whereKey($personId)->firstOrFail();

        $name = trim((string) $name);

        if (mb_strlen($name) > 100) {
            throw ValidationException::withMessages([
                'personName' => __('The name may not be greater than 100 characters.'),
            ]);
        }

        $customer = null;

        if ($customerId !== null) {
            $customer = Customer::query()
                ->where('team_id', $gallery->team_id)
                ->whereKey($customerId)
                ->first();

            if (! $customer) {
                throw ValidationException::withMessages([
                    'personCustomerId' => __('The selected client does not belong to this team.'),
                ]);
            }
        }

        $person->forceFill([
            'name' => $name === '' ? null : $name,
            'customer_id' => $customer?->id,
        ])->save();

        return $person->load('customer');
    }
}
