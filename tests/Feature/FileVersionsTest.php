<?php

use App\Models\Gallery;
use App\Models\Photo;
use App\Models\PhotoVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('s3');
    Queue::fake();
});

it('shows the owner version UI', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $gallery = Gallery::factory()->for($user->currentTeam)->create();
    $photo = Photo::factory()->for($gallery)->create(['version_count' => 2]);

    PhotoVersion::factory()->for($photo)->create([
        'version_number' => 1,
        'path' => 'galleries/old.jpg',
        'disk' => 's3',
    ]);

    actingAs($user)
        ->get(route('galleries.photos.show', [$gallery, $photo]))
        ->assertOk()
        ->assertSee('Versions (2)')
        ->assertSee('data-photo-versions', false);
});

it('shows version comparison in shared galleries when the setting is enabled', function () {
    $gallery = Gallery::factory()->shared()->create([
        'ulid' => '0123ABC',
        'is_share_versions_visible' => true,
    ]);
    $photo = Photo::factory()->for($gallery)->create(['version_count' => 2]);

    PhotoVersion::factory()->for($photo)->create([
        'version_number' => 1,
        'path' => 'galleries/old.jpg',
        'disk' => 's3',
    ]);

    get('/shares/0123ABC/photos/1')
        ->assertOk()
        ->assertSee('data-photo-versions', false);
});

it('creates versions at the model layer', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $gallery = Gallery::factory()->for($user->currentTeam)->create();
    $photo = Photo::factory()->for($gallery)->create([
        'name' => 'photo1.jpg',
        'source_name' => 'photo1.jpg',
        'path' => 'galleries/photo1.jpg',
        'version_count' => 1,
    ]);
    Storage::disk('s3')->put('galleries/photo1.jpg', 'old-version');

    $updated = $gallery->addVersion(
        UploadedFile::fake()->image('photo1.jpg'),
        $photo,
    );

    expect($updated->version_count)->toBe(2)
        ->and(PhotoVersion::where('photo_id', $photo->id)->count())->toBe(1);
});

it('persists the shared versions option', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $gallery = Gallery::factory()->for($user->currentTeam)->create();

    Livewire::actingAs($user)
        ->test('pages::galleries.show', ['gallery' => $gallery])
        ->submit([
            'shareForm.versionsVisible' => true,
        ], 'share')
        ->assertHasNoErrors();

    expect($gallery->fresh()->is_share_versions_visible)->toBeTrue();
});
