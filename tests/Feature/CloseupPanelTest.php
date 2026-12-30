<?php

use App\Models\Gallery;
use App\Models\Photo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->withPersonalTeam()->create();
    $this->team = $this->user->currentTeam;
});

/*
 * The Closeup Panel is a photographer-only tool. Clients never see the trigger,
 * the panel or any of the scoring data, so there is no gallery flag to gate it
 * and nothing client-facing to configure.
 */

it('always renders the closeup panel on the owner viewer', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    $photo = Photo::factory()->for($gallery)->create();

    actingAs($this->user)
        ->get(route('galleries.photos.show', ['gallery' => $gallery, 'photo' => $photo]))
        ->assertOk()
        ->assertSeeHtml('data-closeup-panel')
        ->assertSeeHtml('data-closeup-open')
        ->assertSeeHtml('x-on:closeup-open.window="show()"')
        ->assertSeeHtml('x-on:closeup-close.window="close()"')
        ->assertSeeHtml('x-on:closeup-opened.window="active = true"')
        ->assertSeeHtml('x-on:closeup-closed.window="active = false"')
        ->assertSeeHtml('aria-pressed="true"')
        ->assertSeeHtml('aria-pressed="false"')
        ->assertSeeHtml('data-closeup-close')
        ->assertSee('PicstomeFaceDetectionModuleUrl', false);
});

it('never renders the closeup panel or its trigger on the shared viewer', function () {
    $gallery = Gallery::factory()->for($this->team)->shared()->create();
    $photo = Photo::factory()->for($gallery)->create();

    $this->get(route('shares.photos.show', ['gallery' => $gallery, 'photo' => $photo]))
        ->assertOk()
        ->assertDontSeeHtml('data-closeup-panel')
        ->assertDontSeeHtml('data-closeup-open')
        ->assertDontSee('Alpine.data(\'closeupPanel\'')
        ->assertDontSee('PicstomeFaceDetectionModuleUrl', false);
});

it('has no closeup option in the share form or the gallery model', function () {
    $gallery = Gallery::factory()->for($this->team)->shared()->create();

    $component = Livewire::actingAs($this->user)
        ->test('pages::galleries.show', ['gallery' => $gallery])
        ->assertDontSee('Enable Closeup Panel')
        ->assertDontSee('share-closeup-toggle');

    expect($component->instance()->shareForm)->not->toHaveProperty('closeupEnabled')
        ->and($gallery->getFillable())->not->toContain('is_closeup_enabled')
        ->and(array_keys($this->user->shareGalleryDefaults()))->not->toContain('closeup_enabled');
});

it('re-measures the rating when another face is selected in the closeup panel', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    $photo = Photo::factory()->for($gallery)->create();

    $html = actingAs($this->user)
        ->get(route('galleries.photos.show', ['gallery' => $gallery, 'photo' => $photo]))
        ->assertOk()
        ->getContent();

    expect($html)
        ->toContain('this.measureSelected(index)')
        ->toContain('measureSelected(this.selected, true)')
        ->not->toContain('this.measure(ratingFrom ?? source, faces[0])')
        ->not->toContain('this.rating = { sharp');
});

it('feeds the panel the untouched original url for sharpness and zoom', function () {
    // Pin the CDN so the assertions are deterministic: the local .env may use
    // Bunny (`width=`) while CI uses wsrv.nl (`w=`).
    config(['picstome.photo_cdn_domain' => 'bunny']);

    $gallery = Gallery::factory()->for($this->team)->create();
    $photo = Photo::factory()->for($gallery)->create([
        'path' => 'teams/1/photos/native.jpg',
        'disk' => 's3',
    ]);

    $component = Livewire::actingAs($this->user)
        ->test('pages::galleries.photos.show', ['photo' => $photo]);

    // The CDN preview carries resize params; the original must not, otherwise
    // sharpness would be measured on pixels the CDN invented. Check for the
    // query string itself instead of one vendor's parameter names.
    expect($photo->large_thumbnail_url)->toContain('?')
        ->and($photo->large_thumbnail_url)->toContain('width=')
        ->and($photo->original_url)->not->toContain('?')
        ->and($photo->original_url)->not->toContain('width=')
        ->and($photo->original_url)->not->toContain('format=')
        ->and($photo->original_url)->toContain('native.jpg');

    expect($component->html())->toContain('originalUrl:');
});

/**
 * Score a face core with the exposure function of the closeup script.
 *
 * The function is cut out of the rendered partial and run in Node on a fake
 * canvas context whose pixels are grey values, so the test exercises the real
 * scoring code without a browser, a detector model or a CDN.
 *
 * @param  list<int>  $luminances  One grey value per pixel of the face core.
 */
function closeupExposureScore(array $luminances): float
{
    $script = view('partials.closeup-panel-script')->render();

    preg_match_all('/const (HIGHLIGHT_[A-Z_]+) = [\d.]+/', $script, $constants);

    $start = strpos($script, 'const exposure = (context, w, h) => {');
    $end = strrpos(substr($script, 0, strpos($script, 'Weighted overall score')), '/**');

    expect($start)->not->toBeFalse()->and($end)->not->toBeFalse();

    $pixels = [];

    foreach ($luminances as $value) {
        array_push($pixels, $value, $value, $value, 255);
    }

    $program = implode("\n", $constants[0])."\n".substr($script, $start, $end - $start)."\n"
        .'const data = Uint8ClampedArray.from('.json_encode($pixels).");\n"
        .'console.log(exposure({ getImageData: () => ({ data }) }, '.count($luminances).', 1).score);';

    $file = tempnam(sys_get_temp_dir(), 'closeup-exposure');
    file_put_contents($file, $program);

    $result = Process::run(['node', $file]);

    unlink($file);

    expect($result->successful())->toBeTrue($result->errorOutput());

    return (float) trim($result->output());
}

/**
 * Grey values rising evenly from $low to $high, like a face from its shadows
 * to its highlights.
 *
 * @return list<int>
 */
function closeupTonalRamp(int $low, int $high, int $count = 2000): array
{
    return array_map(fn (int $i) => (int) round($low + ($high - $low) * $i / ($count - 1)), range(0, $count - 1));
}

it('does not take points off a correctly exposed face because its skin is dark', function () {
    // Median 85: far under the old fixed floor of 110, but the face reaches
    // real highlights and has no clipped pixels, so nothing is wrong with it.
    expect(closeupExposureScore(closeupTonalRamp(20, 150)))->toBe(10.0)
        ->and(closeupExposureScore(closeupTonalRamp(90, 235)))->toBe(10.0);
});

it('still takes points off a face that is under or overexposed', function () {
    $underexposed = closeupExposureScore(closeupTonalRamp(10, 95));
    $crushed = closeupExposureScore([...array_fill(0, 600, 0), ...closeupTonalRamp(20, 150, 1400)]);
    $blown = closeupExposureScore([...closeupTonalRamp(120, 235, 1400), ...array_fill(0, 600, 255)]);

    expect($underexposed)->toBeLessThan(7.0)
        ->and($crushed)->toBeLessThan(8.0)
        ->and($blown)->toBeLessThan(8.0);
});
