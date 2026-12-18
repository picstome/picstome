<?php

use App\Models\Gallery;
use App\Models\Photo;
use App\Models\User;
use App\Services\YearInReviewService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

function yirPromoUser(array $attributes = [], bool $withStory = true): User
{
    $user = User::factory()->withPersonalTeam()->create([
        'created_at' => '2026-05-01 10:00:00',
        ...$attributes,
    ]);

    if ($withStory) {
        $gallery = Gallery::factory()->for($user->currentTeam)->create();
        $gallery->timestamps = false;
        $gallery->forceFill(['created_at' => '2026-02-01 10:00:00'])->saveQuietly();
        $gallery->timestamps = true;

        $photo = Photo::factory()->for($gallery)->create();
        $photo->timestamps = false;
        $photo->forceFill(['created_at' => '2026-06-01 10:00:00'])->saveQuietly();
        $photo->timestamps = true;
    }

    return $user;
}

it('promotes the year in review from December 1 to January 7', function () {
    $service = app(YearInReviewService::class);

    expect($service->promoYear(CarbonImmutable::create(2026, 11, 30, 23, 59)))->toBeNull()
        ->and($service->promoYear(CarbonImmutable::create(2026, 12, 1, 0, 0)))->toBe(2026)
        ->and($service->promoYear(CarbonImmutable::create(2026, 12, 31, 12, 0)))->toBe(2026)
        ->and($service->promoYear(CarbonImmutable::create(2027, 1, 7, 23, 59)))->toBe(2026)
        ->and($service->promoYear(CarbonImmutable::create(2027, 1, 8, 0, 0)))->toBeNull()
        ->and($service->promoYear(CarbonImmutable::create(2027, 6, 1, 12, 0)))->toBeNull();
});

it('shows the promo card on the dashboard and the banner across the app', function () {
    $this->travelTo(CarbonImmutable::create(2026, 12, 18, 10, 0));

    $user = yirPromoUser(['language' => 'en']);

    $response = actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-yir-promo-card', false)
        ->assertSee('data-yir-promo-banner', false)
        ->assertSee('Your 2026 in photos is ready')
        ->assertSee('See my story')
        ->assertSee('A story built with your photos, favorites, galleries and clients.')
        ->assertSee(route('year-in-review', ['year' => 2026]), false);

    preg_match('/<nav[^>]*aria-label="Sidebar".*?<\/nav>/s', $response->getContent(), $nav);

    expect($nav[0] ?? '')->not->toContain('year-in-review');

    actingAs($user)
        ->get(route('galleries'))
        ->assertOk()
        ->assertSee('data-yir-promo-banner', false)
        ->assertDontSee('data-yir-promo-card', false);
});

it('shows the promo in Spanish', function () {
    $this->travelTo(CarbonImmutable::create(2026, 12, 18, 10, 0));

    $user = yirPromoUser(['language' => 'es']);

    actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('Tu 2026 en fotos ya está listo')
        ->assertSee('Ver mi historia')
        ->assertSee('Una historia hecha con tus fotos, favoritas, galerías y clientes.');
});

it('hides the promo card after its dismiss cookie is stored for that year', function () {
    $this->travelTo(CarbonImmutable::create(2026, 12, 18, 10, 0));

    $user = yirPromoUser();

    actingAs($user)
        ->withUnencryptedCookie(YearInReviewService::PROMO_CARD_COOKIE, '2026')
        ->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('data-yir-promo-card', false)
        ->assertSee('data-yir-promo-banner', false);
});

it('hides the promo banner after its dismiss cookie is stored for that year', function () {
    $this->travelTo(CarbonImmutable::create(2026, 12, 18, 10, 0));

    $user = yirPromoUser();

    actingAs($user)
        ->withUnencryptedCookie(YearInReviewService::PROMO_BANNER_COOKIE, '2026')
        ->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('data-yir-promo-banner', false)
        ->assertSee('data-yir-promo-card', false);
});

it('shows the promo again when the stored cookie belongs to another year', function () {
    $this->travelTo(CarbonImmutable::create(2026, 12, 18, 10, 0));

    $user = yirPromoUser();

    actingAs($user)
        ->withUnencryptedCookie(YearInReviewService::PROMO_CARD_COOKIE, '2025')
        ->withUnencryptedCookie(YearInReviewService::PROMO_BANNER_COOKIE, '2025')
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-yir-promo-card', false)
        ->assertSee('data-yir-promo-banner', false);
});

it('hides the promo after the first week of January', function () {
    $this->travelTo(CarbonImmutable::create(2027, 1, 8, 9, 0));

    $user = yirPromoUser();

    actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('data-yir-promo-card', false)
        ->assertDontSee('data-yir-promo-banner', false);
});

it('keeps the previous year promo during the first week of January only for eligible accounts', function () {
    $this->travelTo(CarbonImmutable::create(2027, 1, 5, 9, 0));

    $existing = yirPromoUser();

    actingAs($existing)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-yir-promo-card', false)
        ->assertSee(route('year-in-review', ['year' => 2026]), false);

    $brandNew = yirPromoUser(['created_at' => '2027-01-02 10:00:00'], withStory: false);

    actingAs($brandNew)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('data-yir-promo-card', false)
        ->assertDontSee('data-yir-promo-banner', false);
});

it('hides the promo card and banner for accounts without photos or galleries in the year', function () {
    $this->travelTo(CarbonImmutable::create(2026, 12, 18, 10, 0));

    $galleryOnly = yirPromoUser(withStory: false);
    $gallery = Gallery::factory()->for($galleryOnly->currentTeam)->create();
    $gallery->timestamps = false;
    $gallery->forceFill(['created_at' => '2026-03-01 10:00:00'])->saveQuietly();
    $gallery->timestamps = true;

    actingAs($galleryOnly)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('data-yir-promo-card', false)
        ->assertDontSee('data-yir-promo-banner', false);

    $photoOnOldGallery = yirPromoUser(withStory: false);
    $oldGallery = Gallery::factory()->for($photoOnOldGallery->currentTeam)->create();
    $oldGallery->timestamps = false;
    $oldGallery->forceFill(['created_at' => '2025-03-01 10:00:00'])->saveQuietly();
    $oldGallery->timestamps = true;

    $photo = Photo::factory()->for($oldGallery)->create();
    $photo->timestamps = false;
    $photo->forceFill(['created_at' => '2026-06-01 10:00:00'])->saveQuietly();
    $photo->timestamps = true;

    actingAs($photoOnOldGallery)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('data-yir-promo-card', false)
        ->assertDontSee('data-yir-promo-banner', false);

    $unverified = yirPromoUser(['email_verified_at' => null]);

    actingAs($unverified)
        ->get(route('dashboard'))
        ->assertRedirect(route('verification.notice'));
});

it('does not render the promo banner inside the year in review story', function () {
    $this->travelTo(CarbonImmutable::create(2026, 12, 18, 10, 0));

    $user = yirPromoUser();

    actingAs($user)
        ->get(route('year-in-review', ['year' => 2026]))
        ->assertOk()
        ->assertDontSee('data-yir-promo-banner', false)
        ->assertDontSee('data-yir-promo-card', false);
});

it('lets the user dismiss the promo from the browser', function () {
    $this->travelTo(CarbonImmutable::create(2026, 12, 18, 10, 0));

    $user = yirPromoUser();

    $this->actingAs($user);

    $page = visit('/dashboard');

    $page->assertSee('Year in Review')
        ->assertNoJavaScriptErrors();

    waitForBrowserValue($page, "return document.querySelector('[data-yir-promo-card]') ? 1 : null;");

    $page->script("document.querySelector('[data-yir-promo-card] button').click()");
    $page->wait(0.3);

    expect($page->script("getComputedStyle(document.querySelector('[data-yir-promo-card]')).display"))
        ->toBe('none');

    expect($page->script("document.cookie.includes('yir_card_dismissed=2026')"))
        ->toBeTrue();

    $page->script("document.querySelector('[data-yir-promo-banner] button').click()");
    $page->wait(0.3);

    expect($page->script("getComputedStyle(document.querySelector('[data-yir-promo-banner]')).display"))
        ->toBe('none');

    expect($page->script("document.cookie.includes('yir_banner_dismissed=2026')"))
        ->toBeTrue();
})->group('browser');
