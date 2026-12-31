<?php

use App\Models\Gallery;
use App\Models\GalleryPerson;
use App\Models\Photo;
use App\Models\PhotoFace;
use App\Models\PhotoFaceScan;
use App\Models\User;
use App\Services\GalleryFaceScanService;
use App\Services\GalleryPeopleService;
use App\Services\GalleryPhotoQuery;
use Database\Factories\PhotoFaceFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['picstome.faces_feature_admin_only' => false]);

    $this->user = User::factory()->withPersonalTeam()->create();
    $this->team = $this->user->currentTeam;
    $this->gallery = Gallery::factory()->for($this->team)->create();
});

function facePayload(array $vector, array $overrides = []): array
{
    $length = (int) config('faces.embedding_dimensions', 128);
    $vector = array_pad(array_slice($vector, 0, $length), $length, 0.0);

    return [
        'x' => 0.2,
        'y' => 0.2,
        'width' => 0.2,
        'height' => 0.2,
        'score' => 0.92,
        'quality' => 0.88,
        'embedding' => base64_encode(PhotoFaceFactory::packVector($vector)),
        ...$overrides,
    ];
}

function unitVector(int $index): array
{
    $vector = array_fill(0, (int) config('faces.embedding_dimensions', 128), 0.0);
    $vector[$index] = 1.0;

    return $vector;
}

it('reports state only for processed visible images', function () {
    Photo::factory()->for($this->gallery)->create(['status' => Photo::STATUS_PROCESSED]);
    Photo::factory()->for($this->gallery)->create(['status' => Photo::STATUS_PROCESSED, 'archived_at' => now()]);
    Photo::factory()->for($this->gallery)->create(['status' => Photo::STATUS_PENDING]);
    Photo::factory()->for($this->gallery)->video()->create();

    $state = app(GalleryFaceScanService::class)->state($this->gallery);

    expect($state['total'])->toBe(1)
        ->and($state['pending'])->toBe(1)
        ->and($state['done'])->toBe(0)
        ->and($state['percent'])->toBe(0);
});

it('claims batches with leases and reclaims them for the same token', function () {
    config(['picstome.photo_cdn_domain' => 'bunny']);

    $photos = Photo::factory()->count(3)->for($this->gallery)->create(['status' => Photo::STATUS_PROCESSED]);
    $tokenA = (string) Str::uuid();

    $first = $this->actingAs($this->user)
        ->postJson(route('galleries.faces.claim', $this->gallery), ['token' => $tokenA, 'limit' => 2])
        ->assertOk()
        ->assertJsonCount(2, 'photos')
        ->assertJsonPath('state.processing', 2)
        ->assertJsonPath('state.pending', 1);

    expect($first->json('photos.0'))->toHaveKeys(['id', 'name', 'version_key', 'image_url']);

    parse_str(parse_url($first->json('photos.0.image_url'), PHP_URL_QUERY), $imageQuery);

    expect($imageQuery['width'])->toBe((string) config('faces.scan_image_size', 1600))
        ->and($imageQuery['height'])->toBe((string) config('faces.scan_image_size', 1600))
        ->and($imageQuery['format'])->toBe('webp');

    $tokenB = (string) Str::uuid();
    $second = $this->actingAs($this->user)
        ->postJson(route('galleries.faces.claim', $this->gallery), ['token' => $tokenB, 'limit' => 5])
        ->assertOk()
        ->assertJsonCount(1, 'photos');

    // A new tab cannot steal unexpired leases, but the same token can resume
    // immediately after a reload.
    expect($second->json('photos.0.id'))->not->toBe($first->json('photos.0.id'));

    $resume = $this->actingAs($this->user)
        ->postJson(route('galleries.faces.claim', $this->gallery), ['token' => $tokenA, 'limit' => 2])
        ->assertOk()
        ->assertJsonCount(2, 'photos');

    expect(collect($resume->json('photos'))->pluck('id')->sort()->values()->all())
        ->toBe($photos->take(2)->pluck('id')->sort()->values()->all());
});

it('stores face results, marks failures and retries only failed photos', function () {
    $photo = Photo::factory()->for($this->gallery)->create(['status' => Photo::STATUS_PROCESSED]);
    $failedPhoto = Photo::factory()->for($this->gallery)->create(['status' => Photo::STATUS_PROCESSED]);
    $token = (string) Str::uuid();

    $claim = $this->actingAs($this->user)
        ->postJson(route('galleries.faces.claim', $this->gallery), ['token' => $token, 'limit' => 5])
        ->assertOk();

    $photos = collect($claim->json('photos'))->keyBy('id');

    $response = $this->actingAs($this->user)
        ->postJson(route('galleries.faces.results', $this->gallery), [
            'token' => $token,
            'model_version' => config('faces.model_version'),
            'results' => [
                [
                    'photo_id' => $photo->id,
                    'version_key' => $photos[$photo->id]['version_key'],
                    'faces' => [
                        facePayload(unitVector(0)),
                        facePayload([0.8, 0.6, ...array_fill(0, 126, 0.0)], ['x' => 0.5, 'y' => 0.5]),
                    ],
                ],
                [
                    'photo_id' => $failedPhoto->id,
                    'version_key' => $photos[$failedPhoto->id]['version_key'],
                    'faces' => [],
                    'error' => 'image-load-failed:404',
                ],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('state.done', 1)
        ->assertJsonPath('state.failed', 1)
        ->assertJsonPath('state.pending', 0)
        ->assertJsonPath('state.can_cluster', true)
        ->assertJsonPath('state.unassigned_faces', 2);

    expect($photo->faces()->count())->toBe(2)
        ->and($photo->faces()->first()->model_version)->toBe(config('faces.model_version'));

    // Reposting the same completed batch is a no-op (idempotent retry).
    $this->actingAs($this->user)
        ->postJson(route('galleries.faces.results', $this->gallery), [
            'token' => $token,
            'model_version' => config('faces.model_version'),
            'results' => [[
                'photo_id' => $photo->id,
                'version_key' => $photos[$photo->id]['version_key'],
                'faces' => [facePayload(unitVector(2))],
            ]],
        ])
        ->assertOk()
        ->assertJsonPath('state.done', 1);

    expect($photo->faces()->count())->toBe(2);

    $this->actingAs($this->user)
        ->postJson(route('galleries.faces.retry-failed', $this->gallery), ['token' => $token])
        ->assertOk()
        ->assertJsonPath('state.failed', 0)
        ->assertJsonPath('state.pending', 1);

    expect(PhotoFaceScan::where('photo_id', $failedPhoto->id)->exists())->toBeFalse();
});

it('rejects malformed embeddings and face boxes outside the photo', function () {
    $photo = Photo::factory()->for($this->gallery)->create(['status' => Photo::STATUS_PROCESSED]);
    $token = (string) Str::uuid();

    $claim = $this->actingAs($this->user)
        ->postJson(route('galleries.faces.claim', $this->gallery), ['token' => $token])
        ->assertOk();
    $versionKey = $claim->json('photos.0.version_key');

    $this->actingAs($this->user)
        ->postJson(route('galleries.faces.results', $this->gallery), [
            'token' => $token,
            'model_version' => config('faces.model_version'),
            'results' => [[
                'photo_id' => $photo->id,
                'version_key' => $versionKey,
                'faces' => [facePayload([1.0], ['embedding' => base64_encode('too-short')])],
            ]],
        ])
        ->assertUnprocessable();

    $this->actingAs($this->user)
        ->postJson(route('galleries.faces.results', $this->gallery), [
            'token' => $token,
            'model_version' => config('faces.model_version'),
            'results' => [[
                'photo_id' => $photo->id,
                'version_key' => $versionKey,
                'faces' => [facePayload(unitVector(0), ['x' => 0.9, 'width' => 0.3])],
            ]],
        ])
        ->assertUnprocessable();

    expect($photo->faces()->count())->toBe(0);
});

it('makes a replaced photo version pending again and ignores stale results', function () {
    $photo = Photo::factory()->for($this->gallery)->create([
        'status' => Photo::STATUS_PROCESSED,
        'version_count' => 1,
    ]);
    $token = (string) Str::uuid();

    $first = $this->actingAs($this->user)
        ->postJson(route('galleries.faces.claim', $this->gallery), ['token' => $token])
        ->assertOk();

    $this->actingAs($this->user)
        ->postJson(route('galleries.faces.results', $this->gallery), [
            'token' => $token,
            'model_version' => config('faces.model_version'),
            'results' => [[
                'photo_id' => $photo->id,
                'version_key' => $first->json('photos.0.version_key'),
                'faces' => [facePayload(unitVector(0))],
            ]],
        ])
        ->assertOk()
        ->assertJsonPath('state.done', 1);

    $photo->update(['version_count' => 2]);

    $state = app(GalleryFaceScanService::class)->state($this->gallery);

    expect($state['done'])->toBe(0)
        ->and($state['pending'])->toBe(1);

    // A late result for version 1 must not be saved.
    $this->actingAs($this->user)
        ->postJson(route('galleries.faces.results', $this->gallery), [
            'token' => $token,
            'model_version' => config('faces.model_version'),
            'results' => [[
                'photo_id' => $photo->id,
                'version_key' => $first->json('photos.0.version_key'),
                'faces' => [facePayload(unitVector(1))],
            ]],
        ])
        ->assertOk();

    expect($photo->faces()->count())->toBe(1);
});

it('clusters unassigned faces into people and preserves manual changes', function () {
    $photoA = Photo::factory()->for($this->gallery)->create(['status' => Photo::STATUS_PROCESSED]);
    $photoB = Photo::factory()->for($this->gallery)->create(['status' => Photo::STATUS_PROCESSED]);

    $faceA1 = PhotoFace::factory()->for($photoA)->create(['gallery_id' => $this->gallery->id]);
    $faceA2 = PhotoFace::factory()->for($photoB)->create(['gallery_id' => $this->gallery->id]);
    $faceB = PhotoFace::factory()->for($photoB)->create(['gallery_id' => $this->gallery->id]);

    $data = $this->actingAs($this->user)
        ->getJson(route('galleries.faces.cluster-data', $this->gallery))
        ->assertOk()
        ->assertJsonPath('model_version', config('faces.model_version'))
        ->assertJsonCount(3, 'faces');

    expect(strlen(base64_decode($data->json('faces.0.embedding'), true)))->toBe(128 * 4);
    expect($data->json('faces.0.photo_id'))->toBe($photoA->id);

    $this->actingAs($this->user)
        ->postJson(route('galleries.faces.clusters', $this->gallery), [
            'model_version' => config('faces.model_version'),
            'clusters' => [
                ['face_ids' => [$faceA1->id, $faceA2->id]],
                ['face_ids' => [$faceB->id]],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('created', 2)
        ->assertJsonPath('assigned', 3)
        ->assertJsonPath('ignored', 0)
        ->assertJsonPath('state.unassigned_faces', 0)
        ->assertJsonPath('state.people_count', 2);

    $people = app(GalleryPeopleService::class)->peopleForGallery($this->gallery);
    $alice = $people->firstWhere('photos_count', 2);
    $bob = $people->firstWhere('photos_count', 1);

    expect($alice->cover_face_id)->not->toBeNull()
        ->and($alice->position)->toBe(1);

    $service = app(GalleryPeopleService::class);
    $service->rename($alice, 'Ana');

    // Merging Bob into Ana keeps both photos and the explicit name.
    $merged = $service->merge($this->gallery, $bob->id, $alice->id);

    expect($merged->name)->toBe('Ana')
        ->and($alice->faces()->count())->toBe(3)
        ->and(GalleryPerson::where('gallery_id', $this->gallery->id)->count())->toBe(1);

    // Re-applying the same proposal is idempotent and never overwrites names.
    $this->actingAs($this->user)
        ->postJson(route('galleries.faces.clusters', $this->gallery), [
            'model_version' => config('faces.model_version'),
            'clusters' => [['person_id' => $alice->id, 'face_ids' => [$faceB->id]]],
        ])
        ->assertOk()
        ->assertJsonPath('assigned', 0);

    expect($alice->fresh()->name)->toBe('Ana');

    // Removing a face ignores it for future grouping without touching the rest.
    $service->ignoreFace($this->gallery, $faceB->id);

    expect($faceB->fresh()->is_ignored)->toBeTrue()
        ->and($faceB->fresh()->person_id)->toBeNull()
        ->and($alice->faces()->where('is_ignored', false)->count())->toBe(2);
});

it('lets the clusterer ignore low-confidence leftover faces', function () {
    $photo = Photo::factory()->for($this->gallery)->create(['status' => Photo::STATUS_PROCESSED]);
    $noise = PhotoFace::factory()->for($photo)->create(['gallery_id' => $this->gallery->id]);
    $grouped = PhotoFace::factory()->for($photo)->create(['gallery_id' => $this->gallery->id]);

    $this->actingAs($this->user)
        ->postJson(route('galleries.faces.clusters', $this->gallery), [
            'model_version' => config('faces.model_version'),
            'clusters' => [['face_ids' => [$grouped->id]]],
            'ignored_face_ids' => [$noise->id],
        ])
        ->assertOk()
        ->assertJsonPath('created', 1)
        ->assertJsonPath('assigned', 1)
        ->assertJsonPath('ignored', 1)
        ->assertJsonPath('state.unassigned_faces', 0)
        ->assertJsonPath('state.people_count', 1);

    expect($noise->fresh()->is_ignored)->toBeTrue()
        ->and($noise->fresh()->person_id)->toBeNull()
        ->and($grouped->fresh()->person_id)->not->toBeNull();
});

it('filters photos by person and combines with favorites and rating', function () {
    $ana = GalleryPerson::factory()->for($this->gallery)->create(['name' => 'Ana']);
    $bob = GalleryPerson::factory()->for($this->gallery)->create(['name' => 'Bob', 'position' => 2]);

    $photoA = Photo::factory()->for($this->gallery)->rated(5)->create(['name' => 'A.jpg', 'favorited_at' => now()]);
    $photoB = Photo::factory()->for($this->gallery)->rated(3)->create(['name' => 'B.jpg']);
    $photoC = Photo::factory()->for($this->gallery)->rated(5)->create(['name' => 'C.jpg', 'favorited_at' => now()]);

    PhotoFace::factory()->for($photoA)->create(['gallery_id' => $this->gallery->id, 'person_id' => $ana->id]);
    PhotoFace::factory()->for($photoB)->create(['gallery_id' => $this->gallery->id, 'person_id' => $ana->id]);
    PhotoFace::factory()->for($photoC)->create(['gallery_id' => $this->gallery->id, 'person_id' => $bob->id]);

    $anaIds = GalleryPhotoQuery::fromArray(['people' => [$ana->id]])->idsFor($this->gallery);
    expect($anaIds->all())->toBe([$photoA->id, $photoB->id]);

    $favoriteAna = GalleryPhotoQuery::fromArray(['people' => [$ana->id], 'favorites' => 1, 'rating' => 5])
        ->idsFor($this->gallery);
    expect($favoriteAna->all())->toBe([$photoA->id]);

    expect(GalleryPhotoQuery::fromArray(['people' => [$bob->id]])->idsFor($this->gallery)->all())
        ->toBe([$photoC->id]);

    // Multiple faces are ANDed: only photos containing every selected person.
    $both = Photo::factory()->for($this->gallery)->create(['name' => 'D.jpg']);
    PhotoFace::factory()->for($both)->create(['gallery_id' => $this->gallery->id, 'person_id' => $ana->id]);
    PhotoFace::factory()->for($both)->create(['gallery_id' => $this->gallery->id, 'person_id' => $bob->id]);
    Photo::invalidateGalleryQueryCache($this->gallery->id);

    expect(GalleryPhotoQuery::fromArray(['people' => [$ana->id, $bob->id]])->idsFor($this->gallery)->all())
        ->toBe([$both->id]);

    // Cache keys must not collide between people filters and plain lists.
    expect(GalleryPhotoQuery::fromArray(['people' => [$ana->id]])->toQuery())
        ->toBe(['people' => [$ana->id]]);
});

it('forbids other users from scanning or managing gallery faces', function () {
    $photo = Photo::factory()->for($this->gallery)->create(['status' => Photo::STATUS_PROCESSED]);
    $other = User::factory()->withPersonalTeam()->create();

    $this->actingAs($other)->getJson(route('galleries.faces.state', $this->gallery))->assertForbidden();
    $this->actingAs($other)->postJson(route('galleries.faces.claim', $this->gallery), ['token' => (string) Str::uuid()])
        ->assertForbidden();
});
