<?php

use App\Models\Gallery;
use App\Models\Photo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->withPersonalTeam()->create();
    $this->team = $this->user->currentTeam;
});

it('renders the owner gallery as a masonry wall with full-width mobile tiles', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    $photo = Photo::factory()->for($gallery)->create(['status' => 'processed']);

    Livewire::actingAs($this->user)
        ->test('pages::galleries.show', ['gallery' => $gallery])
        ->assertSeeHtml('data-photo-masonry')
        ->assertSeeHtml('columns-1 sm:columns-3 xl:columns-4')
        ->assertSeeHtml('data-masonry-columns="1,3,4"')
        ->assertSeeHtml('break-inside-avoid');

    $html = Blade::render('<x-photo-tile :photo="$photo" :gallery="$gallery" />', [
        'photo' => $photo,
        'gallery' => $gallery,
    ]);

    expect($html)->toContain('sizes="(max-width: 640px) 100vw, (max-width: 1280px) 33vw, 25vw"');
});

it('renders the public shared gallery as a full-width masonry wall', function () {
    $gallery = Gallery::factory()->shared()->for($this->team)->create();
    Photo::factory()->for($gallery)->create(['status' => 'processed']);

    Livewire::test('pages::shares.show', ['gallery' => $gallery, 'slug' => $gallery->slug])
        ->assertSeeHtml('data-photo-masonry')
        ->assertSeeHtml('columns-1 sm:columns-2 md:columns-3 lg:columns-4 2xl:columns-5');
});

it('renders the public portfolio gallery as a masonry wall', function () {
    $gallery = Gallery::factory()->public()->for($this->team)->create();
    Photo::factory()->for($gallery)->create(['status' => 'processed']);

    $this->get(route('portfolio.show', ['handle' => $this->team->handle, 'gallery' => $gallery]))
        ->assertSuccessful()
        ->assertSee('data-photo-masonry', false)
        ->assertSee('columns-1 sm:columns-2 md:columns-3 lg:columns-4 2xl:columns-5', false);
});

it('passes the tab argument to the auto-load-more action', function () {
    $html = Blade::render('<x-auto-load-more method="loadMore" :args="[\'people\']" :has-more="true" />');

    expect(html_entity_decode($html))->toContain('$wire.loadMore(\'people\')');
});

it('uses full-width tiles on the owner gallery on mobile', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    Photo::factory()->count(2)->for($gallery)->create(['status' => 'processed']);

    $this->actingAs($this->user);

    $page = visit('/galleries/'.$gallery->id);

    foreach ([320, 375] as $width) {
        $page->resize($width, 900);
        $page->wait(0.1);

        expect($page->script('document.documentElement.scrollWidth <= document.documentElement.clientWidth'))
            ->toBeTrue();
    }

    expect($page->script(<<<'JS'
        (() => {
            const wall = document.querySelector('[data-photo-masonry]');

            if (! wall) {
                return false;
            }

            const tile = wall.querySelector(':scope > [data-photo-card]');

            if (! tile) {
                return false;
            }

            return Math.abs(tile.getBoundingClientRect().width - wall.getBoundingClientRect().width) < 2
                && getComputedStyle(wall).columnCount === '1';
        })()
    JS))->toBeTrue();
})->group('browser');

it('reserves a stable scrollbar gutter for the masonry wall', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    Photo::factory()->count(12)->for($gallery)->create(['status' => 'processed']);

    $this->actingAs($this->user);

    $page = visit('/galleries/'.$gallery->id);

    expect($page->script('getComputedStyle(document.documentElement).scrollbarGutter'))->toBe('stable');

    $widths = $page->script(<<<'JS'
        (() => {
            const before = document.documentElement.clientWidth;
            const previous = document.body.style.minHeight;

            document.body.style.minHeight = '200vh';
            const after = document.documentElement.clientWidth;

            document.body.style.minHeight = previous;

            return [before, after];
        })()
    JS);

    expect($widths[0])->toBe($widths[1]);

    $page->assertNoJavascriptErrors();
})->group('browser');

it('renders photo thumbnails at their natural aspect ratio', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    $photo = Photo::factory()->for($gallery)->create(['status' => 'processed']);

    $html = Blade::render('<x-photo-tile :photo="$photo" :gallery="$gallery" />', [
        'photo' => $photo,
        'gallery' => $gallery,
    ]);

    expect($html)
        ->toContain('data-photo-card')
        ->toContain('break-inside-avoid')
        ->toContain('h-auto w-full')
        ->not->toContain('aspect-square')
        ->not->toContain('object-cover');
});

it('reserves a stable aspect ratio for video tiles', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    $photo = Photo::factory()->for($gallery)->video()->create(['status' => 'processed']);

    $html = Blade::render('<x-photo-tile :photo="$photo" :gallery="$gallery" />', [
        'photo' => $photo,
        'gallery' => $gallery,
    ]);

    expect($html)
        ->toContain('data-photo-video')
        ->toContain('preload="metadata"')
        ->toContain('aspect-ratio: 16 / 9');
});
