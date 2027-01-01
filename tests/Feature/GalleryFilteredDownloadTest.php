<?php

use App\Models\Gallery;
use App\Models\GalleryArchive;
use App\Models\GalleryPerson;
use App\Models\Photo;
use App\Models\PhotoComment;
use App\Models\PhotoFace;
use App\Models\User;
use App\Services\GalleryArchiveService;
use App\Services\GalleryPeopleService;
use App\Services\GalleryPhotoQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('s3');
    Queue::fake();
    config(['picstome.faces_feature_admin_only' => false]);

    $this->user = User::factory()->withPersonalTeam()->create();
    $this->team = $this->user->currentTeam;
});

function filteredFixture(Gallery $gallery): array
{
    $match = $gallery->addPhoto(UploadedFile::fake()->image('boda-ana.jpg'));
    $other = $gallery->addPhoto(UploadedFile::fake()->image('retrato.jpg'));
    $gallery->photos()->update(['status' => Photo::STATUS_PROCESSED]);

    $match->update(['rating' => 5, 'favorited_at' => now()]);
    $other->update(['rating' => 5, 'favorited_at' => now()]);

    PhotoComment::factory()->for($match)->create();

    $ana = GalleryPerson::factory()->for($gallery)->create(['name' => 'Ana']);
    $luis = GalleryPerson::factory()->for($gallery)->create(['name' => 'Luis', 'position' => 2]);

    $faceA = PhotoFace::factory()->for($match)->create([
        'gallery_id' => $gallery->id,
        'person_id' => $ana->id,
    ]);
    PhotoFace::factory()->for($match)->create([
        'gallery_id' => $gallery->id,
        'person_id' => $luis->id,
    ]);
    PhotoFace::factory()->for($other)->create([
        'gallery_id' => $gallery->id,
        'person_id' => $ana->id,
    ]);

    return compact('match', 'other', 'ana', 'luis', 'faceA');
}

function buildFilteredArchive(Gallery $gallery, array $selection): GalleryArchive
{
    $service = app(GalleryArchiveService::class);
    $archive = $service->findOrCreate($gallery, $selection);
    $service->build($archive->refresh());

    return $archive->refresh();
}

function filteredArchiveEntries(GalleryArchive $archive): array
{
    $contents = Storage::disk($archive->disk)->get($archive->path);
    $path = tempnam(sys_get_temp_dir(), 'filtered-archive-test-');
    file_put_contents($path, $contents);

    $zip = new ZipArchive;
    $zip->open($path);

    $entries = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $entries[] = $zip->getNameIndex($i);
    }

    $zip->close();
    unlink($path);

    return $entries;
}

it('combines every active grid filter with AND semantics', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    ['match' => $match, 'ana' => $ana, 'luis' => $luis] = filteredFixture($gallery);

    $query = GalleryPhotoQuery::fromArray([
        'favorites' => 1,
        'rating' => 5,
        'comments' => 1,
        'people' => [$luis->id, $ana->id, $ana->id],
        'sort' => 'date',
        'direction' => 'desc',
    ]);

    expect($query->idsFor($gallery)->all())->toBe([$match->id])
        ->and($query->downloadCriteria())->toBe([
            'favorites' => true,
            'rating' => 5,
            'comments' => true,
            'people' => [$ana->id, $luis->id],
        ]);
});

it('builds a zip containing only the photos matching the active filters', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    ['match' => $match, 'ana' => $ana, 'luis' => $luis] = filteredFixture($gallery);

    $selection = [
        'favorites' => true,
        'rating' => 5,
        'comments' => true,
        'people' => [$ana->id, $luis->id],
    ];

    $archive = buildFilteredArchive($gallery, $selection);

    expect($archive->status)->toBe('ready')
        ->and($archive->variant)->toBe('selection')
        ->and($archive->selection)->toBe($selection)
        ->and($archive->photos_total)->toBe(1)
        ->and(filteredArchiveEntries($archive))->toContain($match->name)
        ->and(filteredArchiveEntries($archive))->toHaveCount(1);
});

it('reuses a selection archive by criteria but keeps different selections separate', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    ['ana' => $ana, 'luis' => $luis] = filteredFixture($gallery);

    $service = app(GalleryArchiveService::class);
    $first = $service->findOrCreate($gallery, ['people' => [$ana->id], 'sort' => 'name']);
    $same = $service->findOrCreate($gallery, ['people' => [$ana->id], 'sort' => 'date', 'direction' => 'desc']);
    $different = $service->findOrCreate($gallery, ['people' => [$ana->id, $luis->id]]);

    expect($same->id)->toBe($first->id)
        ->and($different->id)->not->toBe($first->id)
        ->and($different->variant)->toBe('selection')
        ->and($different->selection)->toBe(['people' => [$ana->id, $luis->id]]);
});

it('invalidates a selection archive when a rating or face change affects it', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    ['match' => $match, 'ana' => $ana, 'faceA' => $faceA] = filteredFixture($gallery);

    $service = app(GalleryArchiveService::class);
    $ratingArchive = $service->findOrCreate($gallery, ['rating' => 5]);
    $match->update(['rating' => 4]);
    expect($ratingArchive->refresh()->status)->toBe('expired');

    $peopleArchive = $service->findOrCreate($gallery, ['people' => [$ana->id]]);
    app(GalleryPeopleService::class)->ignoreFace($gallery, $faceA->id);
    expect($peopleArchive->refresh()->status)->toBe('expired');
});

it('invalidates a comments-filter archive when comments change', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    ['match' => $match] = filteredFixture($gallery);

    $service = app(GalleryArchiveService::class);
    $archive = $service->findOrCreate($gallery, ['comments' => true]);
    $comment = $match->comments()->firstOrFail();

    $comment->delete();
    expect($archive->refresh()->status)->toBe('expired');

    $newArchive = $service->findOrCreate($gallery, ['comments' => true]);
    PhotoComment::factory()->for($match)->create();
    expect($newArchive->refresh()->status)->toBe('expired');
});

it('accepts combined filters on the owner download route and stores the selection', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    ['ana' => $ana, 'luis' => $luis] = filteredFixture($gallery);

    $response = actingAs($this->user)->get(route('galleries.download', [
        'gallery' => $gallery,
        'favorites' => 1,
        'rating' => 5,
        'comments' => 1,
        'people' => [$ana->id, $luis->id],
    ]));

    $location = $response->headers->get('Location');

    expect($location)->toContain('activeTab=download')
        ->toContain('favorites=1')
        ->toContain('rating=5')
        ->toContain('comments=1')
        ->toContain('people%5B0%5D='.$ana->id)
        ->toContain('people%5B1%5D='.$luis->id);

    $archive = GalleryArchive::query()->sole();

    expect($archive->variant)->toBe('selection')
        ->and($archive->selection)->toBe([
            'favorites' => true,
            'rating' => 5,
            'comments' => true,
            'people' => [$ana->id, $luis->id],
        ]);
});

it('accepts shared filters but never includes the internal rating', function () {
    $gallery = Gallery::factory()->for($this->team)->shared()->selectable()->downloadable()->create([
        'are_comments_enabled' => true,
    ]);
    ['ana' => $ana, 'luis' => $luis] = filteredFixture($gallery);

    get(route('shares.download', [
        'gallery' => $gallery,
        'favorites' => 1,
        'rating' => 5,
        'comments' => 1,
        'people' => [$ana->id, $luis->id],
    ]))->assertRedirect();

    $archive = GalleryArchive::query()->sole();

    expect($archive->variant)->toBe('selection')
        ->and($archive->selection)->toBe([
            'favorites' => true,
            'comments' => true,
            'people' => [$ana->id, $luis->id],
        ]);
});

it('rejects people that do not belong to the gallery', function () {
    $gallery = Gallery::factory()->for($this->team)->shared()->downloadable()->create();
    $otherGallery = Gallery::factory()->for($this->team)->create();
    $foreignPerson = GalleryPerson::factory()->for($otherGallery)->create();

    $this->get(route('shares.download', [
        'gallery' => $gallery,
        'people' => [$foreignPerson->id],
    ]))->assertSessionHasErrors('people');

    expect(GalleryArchive::query()->count())->toBe(0);
});

it('drops shared filters that are disabled on the share', function () {
    $gallery = Gallery::factory()->for($this->team)->shared()->downloadable()->create([
        'is_share_selectable' => false,
        'are_comments_enabled' => false,
    ]);
    filteredFixture($gallery);

    $response = get(route('shares.download', [
        'gallery' => $gallery,
        'favorites' => 1,
        'comments' => 1,
        'rating' => 5,
    ]));

    $location = $response->headers->get('Location');

    expect($location)->toContain('activeTab=download')
        ->not->toContain('favorites=')
        ->not->toContain('comments=')
        ->not->toContain('rating=');

    $archive = GalleryArchive::query()->sole();

    expect($archive->variant)->toBe('all')
        ->and($archive->selection)->toBeNull();
});

it('ignores shared grid and viewer filters when the share switches are off', function () {
    $gallery = Gallery::factory()->for($this->team)->shared()->create([
        'is_share_selectable' => false,
        'are_comments_enabled' => false,
    ]);
    $favorite = Photo::factory()->for($gallery)->favorited()->create([
        'name' => 'a.jpg',
        'status' => Photo::STATUS_PROCESSED,
    ]);
    $other = Photo::factory()->for($gallery)->create([
        'name' => 'b.jpg',
        'status' => Photo::STATUS_PROCESSED,
    ]);

    $component = Livewire::withQueryParams(['favorites' => 1, 'comments' => 1])
        ->test('pages::shares.show', ['gallery' => $gallery, 'slug' => $gallery->slug]);

    $component->set('favoritesOnly', true)->set('commentsOnly', true);

    expect($component->instance()->filteredPhotoIds)
        ->toHaveCount(2)
        ->toContain($favorite->id)
        ->toContain($other->id);

    $viewer = Livewire::withQueryParams(['favorites' => 1, 'comments' => 1])
        ->test('pages::shares.photos.show', ['gallery' => $gallery, 'photo' => $favorite]);

    expect($viewer->instance()->photoQuery->hasFilters())->toBeFalse()
        ->and($viewer->instance()->currentIds)
        ->toHaveCount(2)
        ->toContain($favorite->id)
        ->toContain($other->id);
});

it('refuses to serve rating or disabled-feature archives on the shared route', function () {
    $gallery = Gallery::factory()->for($this->team)->shared()->downloadable()->create([
        'is_share_selectable' => false,
        'are_comments_enabled' => false,
    ]);
    filteredFixture($gallery);

    $ratingArchive = buildFilteredArchive($gallery, ['rating' => 5]);
    $favoritesArchive = buildFilteredArchive($gallery, ['favorites' => true]);

    get(route('shares.archives.download', [$gallery, $ratingArchive]))->assertNotFound();
    get(route('shares.archives.download', [$gallery, $favoritesArchive]))->assertNotFound();
});

it('invalidates a selection archive when a matching photo is created', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    filteredFixture($gallery);

    $service = app(GalleryArchiveService::class);
    $archive = $service->findOrCreate($gallery, ['rating' => 5]);

    Photo::factory()->for($gallery)->create([
        'name' => 'nueva.jpg',
        'status' => Photo::STATUS_PROCESSED,
        'rating' => 5,
    ]);

    expect($archive->refresh()->status)->toBe('expired');
});

it('invalidates a selection archive after adding favorites in bulk', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    $gallery->addPhoto(UploadedFile::fake()->image('boda.jpg'));
    $gallery->photos()->update(['status' => Photo::STATUS_PROCESSED]);

    $archive = app(GalleryArchiveService::class)->findOrCreate($gallery, ['favorites' => true]);

    Livewire::actingAs($this->user)
        ->test('pages::galleries.show', ['gallery' => $gallery])
        ->set('favoriteFileNames', 'boda.jpg')
        ->call('markFavorites');

    expect($archive->refresh()->status)->toBe('expired');
});

it('refreshes cached comment-filtered ids when comments change', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    ['match' => $match, 'other' => $other] = filteredFixture($gallery);

    $query = GalleryPhotoQuery::fromArray(['comments' => true]);

    expect($query->idsFor($gallery)->all())->toBe([$match->id]);

    PhotoComment::factory()->for($other)->create();

    expect($query->idsFor($gallery)->all())
        ->toContain($match->id)
        ->toContain($other->id);
});
