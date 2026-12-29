<?php

use App\Models\Gallery;
use App\Models\Photo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->withPersonalTeam()->create();
    $this->team = $this->user->currentTeam;
});

it('excludes pending and archived photos from downloads', function () {
    $gallery = Gallery::factory()->for($this->team)->create();

    $ready = Photo::factory()->for($gallery)->create(['status' => 'processed']);
    Photo::factory()->for($gallery)->create(['status' => 'pending']);
    Photo::factory()->for($gallery)->create([
        'status' => 'processed',
        'archived_at' => now(),
    ]);

    expect($gallery->downloadablePhotos()->pluck('id')->all())
        ->toBe([$ready->id]);
});

it('limits the favorites download variant to ready non-archived photos', function () {
    $gallery = Gallery::factory()->for($this->team)->create();

    $ready = Photo::factory()->for($gallery)->favorited()->create(['status' => 'processed']);
    Photo::factory()->for($gallery)->favorited()->create(['status' => 'pending']);
    Photo::factory()->for($gallery)->create([
        'status' => 'processed',
        'archived_at' => now(),
    ]);
    Photo::factory()->for($gallery)->create(['status' => 'processed']);

    expect($gallery->downloadablePhotos(favorites: true)->pluck('id')->all())
        ->toBe([$ready->id]);
});

it('queues an archive for a gallery download', function () {
    Queue::fake();

    $gallery = Gallery::factory()->for($this->team)->create(['name' => 'Example Gallery']);
    Photo::factory()->for($gallery)->create(['status' => 'processed']);

    $response = $this->actingAs($this->user)->get(route('galleries.download', $gallery));

    $response->assertRedirect(route('galleries.show', [
        'gallery' => $gallery,
        'activeTab' => 'download',
    ]));

    $this->assertDatabaseHas('gallery_archives', [
        'gallery_id' => $gallery->id,
        'variant' => 'all',
        'status' => 'pending',
    ]);
});
