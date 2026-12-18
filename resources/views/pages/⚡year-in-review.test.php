<?php

use App\Models\Customer;
use App\Models\Gallery;
use App\Models\Photo;
use App\Models\User;
use App\Services\YearInReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

uses(RefreshDatabase::class);

it('requires authentication and a verified email', function () {
    get(route('year-in-review'))->assertRedirect(route('login'));

    $unverified = User::factory()->withPersonalTeam()->unverified()->create();

    actingAs($unverified)
        ->get(route('year-in-review'))
        ->assertRedirect(route('verification.notice'));
});

it('shows the personalised story to an authenticated user', function () {
    $user = User::factory()->withPersonalTeam()->create(['name' => 'Lucía Ferrer']);
    $team = $user->currentTeam;

    $gallery = Gallery::factory()->for($team)->shared()->create();
    Photo::factory()->for($gallery)->favorited()->create();
    Photo::factory()->for($gallery)->create();
    Customer::factory()->for($team)->create();

    actingAs($user)
        ->get(route('year-in-review'))
        ->assertOk()
        ->assertSee('Year in Review')
        ->assertSee('Your '.now()->year.', in photos')
        ->assertSee('Hi, Lucía')
        ->assertSee('Photos uploaded')
        ->assertSee('Favorites')
        ->assertSee('gallery delivered')
        ->assertSee('A year of work')
        ->assertSee('New customers')
        ->assertSee('Thank you for being with us!')
        ->assertDontSee('Contracts created')
        ->assertDontSee('Contracts signed')
        ->assertDontSee('Invoices issued')
        ->assertDontSee('Collected this year')
        ->assertSee('data-year-in-review', false)
        ->assertSee('data-yir-frame', false)
        ->assertSee('data-yir-config', false)
        ->assertSee('data-yir-sound', false)
        ->assertSee('data-yir-video hidden', false)
        ->assertSee('audio/year-in-review.mp3', false)
        ->assertSee('Loyalty Freak Music', false)
        ->assertSee(route('dashboard'), false);
});

it('renders the page in Spanish when the user language is Spanish', function () {
    $user = User::factory()->withPersonalTeam()->create(['language' => 'es']);
    $gallery = Gallery::factory()->for($user->currentTeam)->create();
    Photo::factory()->for($gallery)->favorited()->create();

    actingAs($user)
        ->get(route('year-in-review'))
        ->assertOk()
        ->assertSee('Resumen del año')
        ->assertSee('Tu '.now()->year.', en fotos')
        ->assertSee('Fotos subidas')
        ->assertSee('Favoritas')
        ->assertSee('Galerías')
        ->assertSee('galería creada')
        ->assertSee('Listas para compartir con tus clientes')
        ->assertSee('¡Gracias por estar con nosotros!')
        ->assertSee('Descargar imagen')
        ->assertSee('Descargar vídeo')
        ->assertSee('Música')
        ->assertSee('data-yir-sound', false)
        ->assertDontSee('Facturas emitidas')
        ->assertDontSee('Contratos');
});

it('skips empty metric slides for a new account', function () {
    $user = User::factory()->withPersonalTeam()->create();

    Livewire::actingAs($user)
        ->test('pages::year-in-review')
        ->assertSee('Your story')
        ->assertSee('is just beginning')
        ->assertDontSee('Photos uploaded')
        ->assertDontSee('A year of work')
        ->assertDontSee('Invoices issued');
});

it('accepts a valid past year and ignores an invalid one', function () {
    $user = User::factory()->withPersonalTeam()->create([
        'created_at' => '2024-05-01 10:00:00',
    ]);

    $gallery = Gallery::factory()->for($user->currentTeam)->create();
    $photo = Photo::factory()->for($gallery)->create();
    $photo->timestamps = false;
    $photo->forceFill(['created_at' => '2025-04-10 10:00:00'])->saveQuietly();
    $photo->timestamps = true;

    actingAs($user)
        ->get(route('year-in-review', ['year' => 2025]))
        ->assertOk()
        ->assertSee('Your 2025')
        ->assertSee('1 photo');

    $report = app(YearInReviewService::class)->report($user, 1999);

    expect($report['year'])->toBe((int) now()->year);
});

it('serves photo thumbnails only to their own team', function () {
    Storage::fake('public');

    $user = User::factory()->withPersonalTeam()->create();
    $gallery = Gallery::factory()->for($user->currentTeam)->create();
    $photo = Photo::factory()->for($gallery)->create([
        'disk' => 'public',
        'path' => 'galleries/team/photo.jpg',
        'thumb_path' => 'galleries/team/photo.thumb.webp',
    ]);
    Storage::disk('public')->put($photo->thumb_path, 'thumb-bytes');

    get(route('year-in-review.photo', $photo))->assertRedirect(route('login'));

    actingAs($user)
        ->get(route('year-in-review.photo', $photo))
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Cache-Control', 'max-age=86400, private');

    $other = User::factory()->withPersonalTeam()->create();

    actingAs($other)
        ->get(route('year-in-review.photo', $photo))
        ->assertForbidden();

    actingAs($user)->get(route('year-in-review.photo', $photo))->assertOk();

    $pdf = Photo::factory()->for($gallery)->pdf()->create([
        'disk' => 'public',
        'path' => 'galleries/team/doc.pdf',
    ]);

    actingAs($user)
        ->get(route('year-in-review.photo', $pdf))
        ->assertNotFound();
});

it('renders the story on a real browser without javascript errors', function () {
    $user = User::factory()->withPersonalTeam()->create(['name' => 'Lucía Ferrer']);
    $team = $user->currentTeam;
    $gallery = Gallery::factory()->for($team)->shared()->create();
    Photo::factory()->for($gallery)->favorited()->create();
    Photo::factory()->for($gallery)->create();

    $this->actingAs($user);

    $page = visit('/year-in-review');

    $page->assertSee('Year in Review')
        ->assertSee('Month by month')
        ->assertNoJavaScriptErrors();

    waitForBrowserValue($page, "return document.querySelector('.yir-root')?.dataset.ready === 'true' ? 1 : null;");

    $page->script("document.querySelector('[data-yir-segment=\"1\"]').click()");
    $page->wait(0.4);

    expect($page->script("document.querySelector('[data-yir-slide][data-active=\"true\"]').dataset.index"))
        ->toBe('1');

    expect($page->script("document.querySelector('.yir-root').dataset.ready"))
        ->toBe('true');

    waitForBrowserValue($page, "return document.querySelector('.yir-root')?.dataset.videoExport === 'true' ? 1 : null;");

    expect($page->script("Array.from(document.querySelectorAll('[data-yir-video]')).every((button) => !button.hidden)"))
        ->toBe(true);
})->group('browser');
