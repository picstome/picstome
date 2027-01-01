<?php

use App\Jobs\BuildGalleryArchive;
use App\Jobs\DeleteGalleryArchive;
use App\Models\Gallery;
use App\Models\GalleryArchive;
use App\Models\User;
use App\Services\GalleryArchiveService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('s3');
    Queue::fake();

    $this->user = User::factory()->withPersonalTeam()->create();
    $this->team = $this->user->currentTeam;
});

function panelGallery(User $user, array $attributes = []): Gallery
{
    $gallery = Gallery::factory()->for($user->currentTeam)->create($attributes);
    $gallery->addPhoto(UploadedFile::fake()->image('photo1.jpg'));
    $gallery->photos()->update(['status' => 'processed']);

    return $gallery;
}

function panelArchive(Gallery $gallery): GalleryArchive
{
    $service = app(GalleryArchiveService::class);
    $archive = $service->findOrCreate($gallery, 'all');
    $service->build($archive->refresh());

    return $archive->refresh();
}

it('shows the owner the contents and does not prepare an archive on mount', function () {
    $gallery = panelGallery($this->user);

    Livewire::actingAs($this->user)
        ->test('gallery-download-panel', [
            'gallery' => $gallery,
            'count' => 1,
            'size' => '1 MB',
            'imagesCount' => 1,
        ])
        ->assertSee('This ZIP includes processed images, videos and PDFs.')
        ->assertSee('1 image')
        ->assertSee('0 videos')
        ->assertSee('1 MB')
        ->assertSee('Prepare download');

    $this->assertDatabaseCount('gallery_archives', 0);
    Queue::assertNothingPushed();
});

it('shows filtered selection counts and prepares only matching photos', function () {
    $gallery = panelGallery($this->user);
    $first = $gallery->photos()->firstOrFail();
    $first->update(['rating' => 5, 'favorited_at' => now()]);

    $gallery->addPhoto(UploadedFile::fake()->image('other.jpg'));
    $gallery->photos()->update(['status' => 'processed']);

    $component = Livewire::actingAs($this->user)
        ->test('gallery-download-panel', [
            'gallery' => $gallery,
            'count' => 2,
            'size' => '2 MB',
            'imagesCount' => 2,
            'selection' => ['rating' => 5, 'favorites' => true],
        ])
        ->assertSee('Filtered selection')
        ->assertSee('1 photo matches your filters')
        ->assertSee('Favorites')
        ->assertSee('5 stars')
        ->assertSeeHtml('data-download-whole-gallery')
        ->call('prepare');

    $archive = GalleryArchive::query()->latest('id')->firstOrFail();

    expect($archive->variant)->toBe('selection')
        ->and($archive->selection)->toBe(['favorites' => true, 'rating' => 5]);

    app(GalleryArchiveService::class)->build($archive->refresh());

    expect($archive->refresh()->photos_total)->toBe(1)
        ->and($archive->photos_processed)->toBe(1);
});

it('prepares an owner archive only when asked', function () {
    $gallery = panelGallery($this->user);

    $component = Livewire::actingAs($this->user)
        ->test('gallery-download-panel', [
            'gallery' => $gallery,
            'count' => 1,
            'size' => '1 MB',
            'imagesCount' => 1,
        ])
        ->call('prepare');

    $this->assertDatabaseHas('gallery_archives', [
        'gallery_id' => $gallery->id,
        'variant' => 'all',
        'status' => 'pending',
    ]);

    Queue::assertPushed(BuildGalleryArchive::class);
    $component->assertSee('Waiting to start');
});

it('lets the user choose between the whole gallery and the filtered selection', function () {
    $gallery = panelGallery($this->user);
    $first = $gallery->photos()->firstOrFail();
    $first->update(['rating' => 5, 'favorited_at' => now()]);
    $gallery->addPhoto(UploadedFile::fake()->image('other.jpg'));
    $gallery->photos()->update(['status' => 'processed']);

    $service = app(GalleryArchiveService::class);
    $allArchive = $service->findOrCreate($gallery, 'all');
    $allArchive->update(['status' => 'ready', 'path' => 'archives/all.zip', 'photos_total' => 2, 'expires_at' => now()->addDay()]);

    $component = Livewire::actingAs($this->user)
        ->test('gallery-download-panel', [
            'gallery' => $gallery,
            'count' => 2,
            'size' => '2 MB',
            'imagesCount' => 2,
            'selection' => ['favorites' => true, 'rating' => 5],
        ])
        ->assertSee('What do you want to download?')
        ->assertSee('Whole gallery')
        ->assertSee('Filtered selection (1 photo)')
        ->assertSee('Favorites · 5 stars')
        ->assertSee('Available downloads')
        ->assertSeeHtml('data-available-download')
        ->call('chooseScope', 'all')
        ->assertSee('Download gallery')
        ->call('prepare')
        ->assertSee('Filtered selection (1 photo)')
        ->call('chooseScope', 'selection')
        ->assertSee('Download selection')
        ->call('prepare');

    $selectionArchive = GalleryArchive::query()
        ->where('gallery_id', $gallery->id)
        ->where('variant', 'selection')
        ->latest('id')
        ->first();

    expect($selectionArchive)->not->toBeNull()
        ->and($selectionArchive->selection)->toBe(['favorites' => true, 'rating' => 5]);
});

it('never lists rating-filtered archives in the shared download panel', function () {
    $gallery = panelGallery($this->user, [
        'is_shared' => true,
        'is_share_downloadable' => true,
        'is_share_selectable' => true,
    ]);

    $service = app(GalleryArchiveService::class);
    $service->findOrCreate($gallery, 'all');
    $service->findOrCreate($gallery, ['favorites' => true]);
    $service->findOrCreate($gallery, ['rating' => 5]);

    $component = Livewire::test('gallery-download-panel', [
        'gallery' => $gallery,
        'count' => 1,
        'size' => '1 MB',
        'imagesCount' => 1,
        'shared' => true,
    ])
        ->assertSee('Available downloads')
        ->assertSee('Whole gallery')
        ->assertSee('Favorites')
        ->assertDontSee('5 stars');

    expect($component->instance()->availableDownloads->pluck('label')->all())
        ->toContain('Whole gallery')
        ->toContain('Favorites')
        ->not->toContain('5 stars');
});

it('strips rating and disabled filters from a shared selection even when tampered with', function () {
    $gallery = panelGallery($this->user, [
        'is_shared' => true,
        'is_share_downloadable' => true,
        'is_share_selectable' => true,
        'are_comments_enabled' => false,
    ]);
    $first = $gallery->photos()->firstOrFail();
    $first->update(['rating' => 5, 'favorited_at' => now()]);

    $service = app(GalleryArchiveService::class);
    $ratingArchive = $service->findOrCreate($gallery, ['rating' => 5, 'favorites' => true, 'comments' => true]);

    $component = Livewire::test('gallery-download-panel', [
        'gallery' => $gallery,
        'count' => 1,
        'size' => '1 MB',
        'imagesCount' => 1,
        'shared' => true,
        'selection' => ['rating' => 5, 'favorites' => true, 'comments' => true],
    ])
        ->assertSee('Filtered selection (1 photo)')
        ->assertSee('Favorites')
        ->assertDontSee('5 stars')
        ->assertDontSee('With comments');

    expect($component->instance()->selection)->toBe(['favorites' => true]);

    $component->set('selection', ['rating' => 5])
        ->assertDontSeeHtml('data-download-scope-chooser')
        ->call('prepare');

    $allArchive = GalleryArchive::query()
        ->where('variant', 'all')
        ->latest('id')
        ->firstOrFail();

    expect($allArchive->selection)->toBeNull();

    $component->set('archiveId', $ratingArchive->id)
        ->set('variant', 'selection');

    expect($component->instance()->archive)->toBeNull()
        ->and($component->instance()->downloadUrl)->toBeNull();
});

it('strips favorites from a shared selection when the gallery is not selectable', function () {
    $gallery = panelGallery($this->user, [
        'is_shared' => true,
        'is_share_downloadable' => true,
        'is_share_selectable' => false,
    ]);
    $first = $gallery->photos()->firstOrFail();
    $first->update(['favorited_at' => now()]);

    $component = Livewire::test('gallery-download-panel', [
        'gallery' => $gallery,
        'count' => 1,
        'size' => '1 MB',
        'imagesCount' => 1,
        'shared' => true,
        'selection' => ['favorites' => true],
    ])
        ->assertDontSeeHtml('data-download-scope-chooser')
        ->call('prepare');

    $archive = GalleryArchive::query()->sole();

    expect($archive->variant)->toBe('all')
        ->and($archive->selection)->toBeNull();
});

it('asks for confirmation before generating an archive', function () {
    $gallery = panelGallery($this->user);

    $component = Livewire::actingAs($this->user)
        ->test('gallery-download-panel', [
            'gallery' => $gallery,
            'count' => 1,
            'size' => '1 MB',
            'imagesCount' => 1,
        ])
        ->call('openPrepareModal', 'prepare')
        ->assertDispatched('modal:download-confirm-open')
        ->assertSee('Nothing is generated until you confirm.');

    $this->assertDatabaseCount('gallery_archives', 0);
    Queue::assertNothingPushed();

    $component->call('confirmPrepare');

    $this->assertDatabaseHas('gallery_archives', [
        'gallery_id' => $gallery->id,
        'variant' => 'all',
        'status' => 'pending',
    ]);

    Queue::assertPushed(BuildGalleryArchive::class);
});

it('shows packing progress when all photos have been processed', function () {
    $gallery = panelGallery($this->user);
    $archive = app(GalleryArchiveService::class)->findOrCreate($gallery, 'all');
    $archive->update([
        'status' => 'building',
        'photos_total' => 1,
        'photos_processed' => 1,
    ]);

    Livewire::actingAs($this->user)
        ->test('gallery-download-panel', [
            'gallery' => $gallery,
            'count' => 1,
            'size' => '1 MB',
            'imagesCount' => 1,
        ])
        ->assertSee('Packing and uploading the ZIP…')
        ->assertSee('Packing')
        ->assertSee('You can come back in a few minutes or close the browser and return later; the download will be ready.')
        ->assertDontSee('1 / 1');
});

it('shows the owner the archive details and can delete the zip', function () {

    $gallery = panelGallery($this->user);
    $archive = panelArchive($gallery);

    $component = Livewire::actingAs($this->user)
        ->test('gallery-download-panel', [
            'gallery' => $gallery,
            'count' => 1,
            'size' => '1 MB',
            'imagesCount' => 1,
        ])
        ->assertSee('1 image')
        ->assertSee('0 videos')
        ->assertSee('Generated')
        ->assertSee('Expires')
        ->assertSee('Downloads')
        ->assertSee('Delete ZIP')
        ->assertSee('Regenerate')
        ->call('delete');

    $this->assertDatabaseMissing('gallery_archives', ['id' => $archive->id]);
    Queue::assertPushed(DeleteGalleryArchive::class, 1);
    Queue::pushed(DeleteGalleryArchive::class)->first()->handle();
    Storage::disk('s3')->assertMissing($archive->path);
    $component->assertSee('Not generated')
        ->assertDontSee('Delete ZIP')
        ->assertDontSee('Regenerate');
});

it('regenerates an owner archive and removes the previous object', function () {
    $gallery = panelGallery($this->user);
    $archive = panelArchive($gallery);
    $oldPath = $archive->path;

    Livewire::actingAs($this->user)
        ->test('gallery-download-panel', [
            'gallery' => $gallery,
            'count' => 1,
            'size' => '1 MB',
            'imagesCount' => 1,
        ])
        ->call('regenerate');

    Queue::assertPushed(DeleteGalleryArchive::class, 1);
    Queue::pushed(DeleteGalleryArchive::class)->first()->handle();
    Storage::disk('s3')->assertMissing($oldPath);

    $this->assertDatabaseHas('gallery_archives', [
        'gallery_id' => $gallery->id,
        'variant' => 'all',
        'status' => 'pending',
    ]);

    Queue::assertPushed(BuildGalleryArchive::class, 2);
});

it('uses the current gallery counts when the archive is expired', function () {
    $gallery = Gallery::factory()->for($this->user->currentTeam)->create();
    $first = $gallery->addPhoto(UploadedFile::fake()->image('first.jpg'));
    $gallery->addPhoto(UploadedFile::fake()->image('second.jpg'));

    $archive = panelArchive($gallery);
    $first->delete();

    Livewire::actingAs($this->user)
        ->test('gallery-download-panel', [
            'gallery' => $gallery,
            'count' => 1,
            'size' => '1 MB',
            'imagesCount' => 1,
        ])
        ->assertSee('Expired')
        ->assertSee('1 image')
        ->assertSee('0 videos')
        ->assertSee('Prepare download')
        ->assertDontSee('Regenerate')
        ->assertDontSee('Delete ZIP');

    expect($archive->refresh()->status)->toBe('expired');
});

it('does not include the sync action in the download panel', function () {
    $gallery = panelGallery($this->user, ['name' => 'Mi Boda']);

    Livewire::actingAs($this->user)
        ->test('gallery-download-panel', [
            'gallery' => $gallery,
            'count' => 1,
            'size' => '1 MB',
            'imagesCount' => 1,
        ])
        ->assertDontSee('Sync this gallery')
        ->assertDontSeeHtml('picstome://sync');
});

it('hides owner actions from the shared panel', function () {
    $gallery = panelGallery($this->user, [
        'is_shared' => true,
        'is_share_downloadable' => true,
        'is_share_selectable' => true,
    ]);

    Livewire::test('gallery-download-panel', [
        'gallery' => $gallery,
        'count' => 1,
        'size' => '1 MB',
        'imagesCount' => 1,
        'shared' => true,
    ])
        ->assertDontSee('Delete ZIP')
        ->assertDontSee('Regenerate')
        ->assertSee('Prepare download');
});

it('shows a toast to the requester when the archive becomes ready', function () {
    $gallery = panelGallery($this->user);
    $archive = app(GalleryArchiveService::class)->findOrCreate($gallery, 'all');
    $archive->update([
        'status' => 'building',
        'started_at' => now(),
    ]);

    $component = Livewire::actingAs($this->user)
        ->test('gallery-download-panel', [
            'gallery' => $gallery,
            'count' => 1,
            'size' => '1 MB',
            'imagesCount' => 1,
        ]);

    $archive->update([
        'status' => 'ready',
        'path' => 'teams/'.$gallery->team_id.'/galleries/'.$gallery->ulid.'/archives/'.$archive->ulid.'.zip',
        'size_bytes' => 1024,
        'completed_at' => now(),
        'expires_at' => now()->addDay(),
    ]);

    $component->call('refreshArchive')
        ->assertDispatched('ts-ui:toast');
});
