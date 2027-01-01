<?php

use App\Models\Customer;
use App\Models\Gallery;
use App\Models\GalleryPerson;
use App\Models\Photo;
use App\Models\PhotoFace;
use App\Models\PhotoFaceScan;
use App\Models\User;
use App\Services\GalleryFaceScanService;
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

/**
 * Run the closeup sharpness function from the rendered script on a grey patch.
 *
 * @param  list<int>  $luminances  Row-major grey values.
 * @return array{score: float, ratio: float}
 */
function closeupSharpness(array $luminances, int $width, int $height, string $range = 'SHARPNESS_RANGE', ?float $faceHeightPx = null): array
{
    $script = view('partials.closeup-panel-script')->render();

    preg_match_all('/const (?:SHARPNESS_RANGE|FACE_SHARPNESS_RANGE|SHARPNESS_MIN_BLOCK_WIDTH|SHARPNESS_FACE_HEIGHT_FLOOR|SHARPNESS_FACE_HEIGHT_RANGE) = [^;\n]+/', $script, $constants);

    $start = strpos($script, 'const medianOf =');
    $exposureDoc = strpos($script, 'Exposure, judged by signs');
    $end = $exposureDoc === false ? false : strrpos(substr($script, 0, $exposureDoc), '/**');

    expect($start)->not->toBeFalse()
        ->and($exposureDoc)->not->toBeFalse()
        ->and($end)->not->toBeFalse();

    $pixels = [];

    foreach ($luminances as $value) {
        array_push($pixels, $value, $value, $value, 255);
    }

    $resolution = $faceHeightPx === null
        ? '1'
        : 'faceResolutionFactor('.json_encode($faceHeightPx).')';

    $program = implode("\n", $constants[0])."\n".substr($script, $start, $end - $start)."\n"
        .'const data = Uint8ClampedArray.from('.json_encode($pixels).");\n"
        .'console.log(JSON.stringify(sharpness({ getImageData: () => ({ data }) }, '.$width.', '.$height.', '.$range.', '.$resolution.')));';

    $file = tempnam(sys_get_temp_dir(), 'closeup-sharpness');
    file_put_contents($file, $program);

    $result = Process::run(['node', $file]);

    unlink($file);

    expect($result->successful())->toBeTrue($result->errorOutput());

    return json_decode(trim($result->output()), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * Crisp synthetic face-like texture with smooth fields and sharp features.
 *
 * @return list<int>
 */
function closeupSharpTexture(int $width, int $height): array
{
    $shapes = [[20, 14, 8, 5], [70, 14, 8, 5], [45, 26, 12, 3], [30, 8, 10, 2.5], [62, 8, 10, 2.5]];
    $pixels = [];

    for ($y = 0; $y < $height; $y++) {
        for ($x = 0; $x < $width; $x++) {
            $value = 130 + 15 * sin($x * 0.17) + 8 * cos($y * 0.23);

            foreach ($shapes as [$cx, $cy, $rx, $ry]) {
                $distance = (($x - $cx) / $rx) ** 2 + (($y - $cy) / $ry) ** 2;

                if ($distance < 1) {
                    $value = $distance < 0.55 ? 45 : 90;
                }
            }

            if ($x > 60 && $x < 66 && $y > 20 && $y < 24) {
                $value = 200;
            }

            $pixels[] = (int) round(max(0, min(255, $value)));
        }
    }

    return $pixels;
}

/**
 * Box-blur the texture, simulating an out-of-focus capture.
 *
 * @param  list<int>  $pixels
 * @return list<int>
 */
function closeupBlurTexture(array $pixels, int $width, int $height, int $passes = 2, int $radius = 2): array
{
    for ($pass = 0; $pass < $passes; $pass++) {
        $next = [];

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $sum = 0;
                $count = 0;

                for ($dy = -$radius; $dy <= $radius; $dy++) {
                    for ($dx = -$radius; $dx <= $radius; $dx++) {
                        $sampleY = max(0, min($height - 1, $y + $dy));
                        $sampleX = max(0, min($width - 1, $x + $dx));
                        $sum += $pixels[$sampleY * $width + $sampleX];
                        $count++;
                    }
                }

                $next[$y * $width + $x] = (int) round($sum / $count);
            }
        }

        $pixels = $next;
    }

    return $pixels;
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

it('scores sharpness as edge acutance that drops with blur', function () {
    $sharpPixels = closeupSharpTexture(96, 32);
    $blurredPixels = closeupBlurTexture($sharpPixels, 96, 32);

    $sharp = closeupSharpness($sharpPixels, 96, 32);
    $blurred = closeupSharpness($blurredPixels, 96, 32);

    expect($sharp['score'])->toBeGreaterThan(8.0)
        ->and($blurred['score'])->toBeLessThan(2.0)
        ->and($sharp['ratio'])->toBeGreaterThan($blurred['ratio'] * 2);
});

it('ignores one sharp foreground block in an out-of-focus sharpness sample', function () {
    $sharpPixels = closeupSharpTexture(96, 32);
    $contaminated = closeupBlurTexture($sharpPixels, 96, 32);

    // A sharp foreground strand covers one quarter of the strip; the rest of
    // the face is still out of focus and must not be rescued by that block.
    for ($y = 0; $y < 32; $y++) {
        for ($x = 0; $x < 24; $x++) {
            $contaminated[$y * 96 + $x] = $sharpPixels[$y * 96 + $x];
        }
    }

    expect(closeupSharpness($contaminated, 96, 32)['score'])->toBeLessThan(2.0);
});

it('scales sharpness by available face resolution', function () {
    $pixels = closeupSharpTexture(96, 32);

    // Photo 3277 (Rosa in red) face is 141 px tall; photo 3426 is 202 px.
    $small = closeupSharpness($pixels, 96, 32, 'SHARPNESS_RANGE', 141.4866465);
    $large = closeupSharpness($pixels, 96, 32, 'SHARPNESS_RANGE', 201.6056249);

    expect((float) $small['score'])->toBe(6.0)
        ->and((float) $large['score'])->toBe(9.0);
});

it('never upscales small sharpness samples before measuring', function () {
    $script = view('partials.closeup-panel-script')->render();

    expect($script)
        ->toContain('const scale = Math.min(target, sourceHeight) / sourceHeight')
        ->toContain('const targetWidth = Math.max(1, Math.min(target, pxW))')
        ->not->toContain('const scale = target / (face.h * srcH)');
});

function seedCloseupScan(Gallery $gallery, Photo $photo): void
{
    PhotoFaceScan::factory()->for($photo)->create([
        'gallery_id' => $gallery->id,
        'status' => PhotoFaceScan::STATUS_DONE,
        'version_key' => app(GalleryFaceScanService::class)->versionKey($photo),
    ]);
}

it('serves current stored faces and people to the closeup endpoint', function () {
    config(['picstome.faces_feature_admin_only' => false]);

    $gallery = Gallery::factory()->for($this->team)->create();
    $photo = Photo::factory()->for($gallery)->create(['status' => 'processed']);
    $person = GalleryPerson::factory()->for($gallery)->create(['name' => 'Ana']);
    $face = PhotoFace::factory()->for($photo)->create([
        'gallery_id' => $gallery->id,
        'person_id' => $person->id,
        'x' => 0.1,
        'y' => 0.2,
        'width' => 0.3,
        'height' => 0.4,
    ]);
    seedCloseupScan($gallery, $photo);

    $component = Livewire::actingAs($this->user)
        ->test('pages::galleries.photos.show', ['photo' => $photo]);

    $facesUrl = route('galleries.faces.photo', ['gallery' => $gallery, 'photo' => $photo]);

    expect($component->instance()->closeupFacesUrl)->toBe($facesUrl);

    $this->actingAs($this->user)
        ->getJson($facesUrl)
        ->assertOk()
        ->assertExactJson(['faces' => [[
            'id' => $face->id,
            'x' => 0.1,
            'y' => 0.2,
            'w' => 0.3,
            'h' => 0.4,
            'personId' => $person->id,
            'personName' => 'Ana',
            'ignored' => false,
        ]]]);

    $component->assertSeeHtml('data-closeup-person-bar')
        ->assertSeeHtml('closeup-people-updated')
        ->assertSeeHtml('data-person-editor');

    // A stale scan version is not reused: Closeup falls back to live detection.
    $photo->update(['version_count' => 2]);

    $this->actingAs($this->user)
        ->getJson($facesUrl)
        ->assertOk()
        ->assertExactJson(['faces' => []]);
});

it('shares rename merge and remove-face actions with the closeup person editor', function () {
    config(['picstome.faces_feature_admin_only' => false]);

    $gallery = Gallery::factory()->for($this->team)->create();
    $photo = Photo::factory()->for($gallery)->create(['status' => 'processed']);
    $ana = GalleryPerson::factory()->for($gallery)->create(['name' => 'Ana']);
    $bob = GalleryPerson::factory()->for($gallery)->create(['name' => 'Bob', 'position' => 2]);
    $anaFace = PhotoFace::factory()->for($photo)->create([
        'gallery_id' => $gallery->id,
        'person_id' => $ana->id,
    ]);
    $bobFace = PhotoFace::factory()->for($photo)->create([
        'gallery_id' => $gallery->id,
        'person_id' => $bob->id,
    ]);
    seedCloseupScan($gallery, $photo);

    $component = Livewire::actingAs($this->user)
        ->test('pages::galleries.photos.show', ['photo' => $photo]);

    $component->call('openPersonEditor', $ana->id)
        ->assertSet('editingPersonId', $ana->id)
        ->assertSet('personName', 'Ana');

    $component->set('personName', 'Ana María')
        ->call('savePerson')
        ->assertHasNoErrors()
        ->assertDispatched('closeup-people-updated');

    expect($ana->fresh()->name)->toBe('Ana María');

    $client = Customer::factory()->for($this->team)->create(['name' => 'Ana Cliente']);
    $component->call('openPersonEditor', $ana->id)
        ->assertSet('personCustomerId', '')
        ->set('personCustomerId', $client->id)
        ->call('savePerson')
        ->assertHasNoErrors()
        ->assertDispatched('closeup-people-updated');

    expect($component->instance()->customers->pluck('name')->all())->toContain('Ana Cliente')
        ->and($ana->fresh()->customer_id)->toBe($client->id)
        ->and(app(GalleryFaceScanService::class)->storedFacesForPhoto($photo->fresh())[0]['personName'])->toBe('Ana Cliente');

    $component->call('openPersonEditor', $bob->id)
        ->call('chooseMergeTarget', $ana->id)
        ->assertSet('mergePersonInto', $ana->id)
        ->call('mergePerson')
        ->assertDispatched('closeup-people-updated');

    expect(GalleryPerson::find($bob->id))->toBeNull()
        ->and($bobFace->fresh()->person_id)->toBe($ana->id);

    $component->call('openPersonEditor', $ana->id)
        ->call('removePersonFace', $anaFace->id)
        ->assertDispatched('closeup-people-updated');

    expect($anaFace->fresh()->is_ignored)->toBeTrue()
        ->and($anaFace->fresh()->person_id)->toBeNull();
});

it('hides closeup people data when the feature is admin-only for another user', function () {
    config([
        'picstome.faces_feature_admin_only' => true,
        'picstome.admin_emails' => ['admin@example.com'],
    ]);

    $gallery = Gallery::factory()->for($this->team)->create();
    $photo = Photo::factory()->for($gallery)->create(['status' => 'processed']);

    $component = Livewire::actingAs($this->user)
        ->test('pages::galleries.photos.show', ['photo' => $photo]);

    expect($component->instance()->closeupFacesUrl)->toBeNull();
    $component->assertDontSeeHtml('data-person-editor');

    $this->actingAs($this->user)
        ->getJson(route('galleries.faces.photo', ['gallery' => $gallery, 'photo' => $photo]))
        ->assertForbidden();
});
