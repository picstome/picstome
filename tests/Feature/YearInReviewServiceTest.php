<?php

use App\Models\Contract;
use App\Models\Customer;
use App\Models\Gallery;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Photo;
use App\Models\Photoshoot;
use App\Models\Team;
use App\Models\User;
use App\Services\YearInReviewService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-12-31 12:00:00');
});

afterEach(function () {
    $this->travelBack();
});

function yirSetCreatedAt(Model $model, string $date): void
{
    $model->timestamps = false;
    $model->forceFill(['created_at' => $date])->saveQuietly();
    $model->timestamps = true;
}

function yirSlides(array $report): array
{
    return collect($report['slides'])->keyBy('type')->all();
}

it('counts the year activity of the current team and ignores other years and teams', function () {
    $user = User::factory()->withPersonalTeam()->create([
        'created_at' => '2025-03-10 10:00:00',
    ]);
    $team = $user->currentTeam;

    $gallery = Gallery::factory()->for($team)->shared()->create(['name' => '2026 shoots']);
    yirSetCreatedAt($gallery, '2026-02-10 10:00:00');

    $otherYearGallery = Gallery::factory()->for($team)->create();
    yirSetCreatedAt($otherYearGallery, '2025-05-10 10:00:00');

    $marchPhoto = Photo::factory()->for($gallery)->create();
    yirSetCreatedAt($marchPhoto, '2026-03-12 10:00:00');

    $octoberFavorite = Photo::factory()->for($gallery)->favorited()->create();
    yirSetCreatedAt($octoberFavorite, '2026-10-05 10:00:00');
    $octoberFavorite->forceFill(['favorited_at' => '2026-10-06 10:00:00'])->saveQuietly();

    $octoberSecond = Photo::factory()->for($gallery)->create();
    yirSetCreatedAt($octoberSecond, '2026-10-20 10:00:00');

    $oldPhotoFavoritedThisYear = Photo::factory()->for($otherYearGallery)->favorited()->create();
    yirSetCreatedAt($oldPhotoFavoritedThisYear, '2025-11-01 10:00:00');
    $oldPhotoFavoritedThisYear->forceFill(['favorited_at' => '2026-04-02 10:00:00'])->saveQuietly();

    $otherYearPhoto = Photo::factory()->for($gallery)->create();
    yirSetCreatedAt($otherYearPhoto, '2025-12-31 23:59:00');

    $otherTeam = Team::factory()->create();
    $otherGallery = Gallery::factory()->for($otherTeam)->create();
    Photo::factory()->for($otherGallery)->count(5)->create();

    Customer::factory()->for($team)->count(2)->create();
    Photoshoot::factory()->for($team)->count(1)->create(['date' => '2026-06-10 10:00:00']);
    Photoshoot::factory()->for($team)->count(1)->create(['date' => '2025-06-10 10:00:00']);

    app()->setLocale('en');

    $report = app(YearInReviewService::class)->report($user, 2026);

    expect($report['year'])->toBe(2026)
        ->and($report['stats']['photos'])->toBe(3)
        ->and($report['stats']['favorites'])->toBe(2)
        ->and($report['stats']['galleries'])->toBe(1)
        ->and($report['stats']['shared_galleries'])->toBe(1)
        ->and($report['stats']['customers'])->toBe(2)
        ->and($report['stats']['photoshoots'])->toBe(1)
        ->and($report['stats'])->not->toHaveKey('revenue')
        ->and($report['stats'])->not->toHaveKey('invoices')
        ->and($report['stats'])->not->toHaveKey('contracts_created')
        ->and($report['stats'])->not->toHaveKey('contracts_signed');

    $slides = yirSlides($report);

    expect(array_keys($slides))->toBe(['cover', 'months', 'photos', 'selected', 'galleries', 'work', 'finale'])
        ->and($slides['months']['top_month'])->toBe(10)
        ->and($slides['months']['count'])->toBe(2)
        ->and($slides['months']['footnote'])->toBe('October takes the crown with 2 photos.')
        ->and($slides['photos']['count'])->toBe(3)
        ->and($slides['photos']['unit'])->toBe('photos')
        ->and($slides['selected']['count'])->toBe(2)
        ->and($slides['galleries']['eyebrow'])->toBe('Galleries')
        ->and($slides['galleries']['count'])->toBe(1)
        ->and($slides['galleries']['unit'])->toBe('gallery delivered')
        ->and($slides['galleries']['subtitle'])->toBe('Shared with your clients in 2026')
        ->and($slides['galleries']['names'])->toBe(['2026 shoots'])
        ->and($slides['work']['eyebrow'])->toBe('A year of work')
        ->and($slides['work']['title_line1'])->toBe('Behind the')
        ->and($slides['work']['title_line2'])->toBe('camera')
        ->and(collect($slides['work']['stats'])->pluck('count', 'key')->all())->toMatchArray([
            'customers' => 2,
            'photoshoots' => 1,
        ])
        ->and(collect($slides['finale']['summary'])->pluck('label')->all())->toBe(['Photos', 'Favorites', 'Galleries', 'Customers'])
        ->and($slides['finale']['thank_you'])->toBe('Thank you for being with us!');

    $previousYear = app(YearInReviewService::class)->report($user, 2025);

    expect($previousYear['stats']['photos'])->toBe(2)
        ->and($previousYear['stats']['galleries'])->toBe(1)
        ->and($previousYear['stats']['favorites'])->toBe(0);
});

it('shows the beginning slide for an account without activity yet', function () {
    $user = User::factory()->withPersonalTeam()->create([
        'created_at' => '2026-11-01 10:00:00',
        'language' => 'es',
    ]);

    app()->setLocale('es');

    $report = app(YearInReviewService::class)->report($user, 2026);

    expect(array_column($report['slides'], 'type'))->toBe(['cover', 'beginning', 'finale'])
        ->and($report['member_since'])->toBe('Miembro desde noviembre de 2026')
        ->and($report['slides'][1]['title_line1'])->toBe('Tu historia')
        ->and($report['slides'][2]['summary'])->toHaveCount(2);
});

it('localises months, favorites and contracts in Spanish', function () {
    $user = User::factory()->withPersonalTeam()->create([
        'created_at' => '2026-01-15 10:00:00',
        'language' => 'es',
    ]);
    $team = $user->currentTeam;

    $gallery = Gallery::factory()->for($team)->create();
    yirSetCreatedAt($gallery, '2026-02-10 10:00:00');

    $photo = Photo::factory()->for($gallery)->favorited()->create();
    yirSetCreatedAt($photo, '2026-05-04 10:00:00');
    $photo->forceFill(['favorited_at' => '2026-05-05 10:00:00'])->saveQuietly();

    Customer::factory()->for($team)->create();

    app()->setLocale('es');

    $slides = yirSlides(app(YearInReviewService::class)->report($user, 2026));

    expect($slides['cover']['title_line1'])->toBe('Tu 2026')
        ->and($slides['cover']['title_line2'])->toBe('en fotos')
        ->and($slides['months']['month_name'])->toBe('mayo')
        ->and($slides['months']['footnote'])->toBe('Mayo se lleva la corona con 1 foto.')
        ->and($slides['photos']['unit'])->toBe('foto')
        ->and($slides['selected']['unit'])->toBe('favorita')
        ->and($slides['galleries']['eyebrow'])->toBe('Galerías')
        ->and($slides['galleries']['unit'])->toBe('galería creada')
        ->and($slides['galleries']['subtitle'])->toBe('Listas para compartir con tus clientes')
        ->and($slides['work']['eyebrow'])->toBe('Un año de trabajo')
        ->and($slides['work']['title_line1'])->toBe('Detrás de la')
        ->and($slides['work']['title_line2'])->toBe('cámara')
        ->and($slides['work']['stats'][0]['label'])->toBe('Clientes nuevos')
        ->and($slides['finale']['eyebrow'])->toBe('Eso fue tu 2026')
        ->and($slides['finale']['thank_you'])->toBe('¡Gracias por estar con nosotros!');
});

it('labels uploaded videos as photos and videos', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $team = $user->currentTeam;
    $gallery = Gallery::factory()->for($team)->create();

    Photo::factory()->for($gallery)->create();
    Photo::factory()->for($gallery)->video()->create();

    app()->setLocale('en');

    $slides = yirSlides(app(YearInReviewService::class)->report($user, (int) now()->year));

    expect($slides['photos']['count'])->toBe(2)
        ->and($slides['photos']['unit'])->toBe('photos and videos');
});

it('only offers years since the account was created', function () {
    $user = User::factory()->withPersonalTeam()->create([
        'created_at' => '2024-06-01 10:00:00',
    ]);

    expect(app(YearInReviewService::class)->availableYears($user))
        ->toBe(range((int) now()->year, 2024));
});

it('never shows financial data in the story', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $team = $user->currentTeam;
    $gallery = Gallery::factory()->for($team)->create();
    Photo::factory()->for($gallery)->create();
    Invoice::factory()->for($team)->issued()->create([
        'issue_date' => now()->toDateString(),
        'number' => 1,
        'total' => 250,
    ]);
    Contract::factory()->for($team)->executed()->create();
    Payment::factory()->for($team)->create([
        'amount' => 15000,
        'currency' => 'eur',
        'completed_at' => '2026-09-01 10:00:00',
    ]);

    app()->setLocale('en');

    $report = app(YearInReviewService::class)->report($user, (int) now()->year);
    $payload = json_encode($report['slides']);

    expect($report['stats'])->not->toHaveKey('revenue')
        ->and($report['stats'])->not->toHaveKey('invoices')
        ->and($report['stats'])->not->toHaveKey('contracts_created')
        ->and($report['stats'])->not->toHaveKey('contracts_signed')
        ->and($payload)->not->toContain('Collected')
        ->and($payload)->not->toContain('revenue')
        ->and($payload)->not->toContain('Invoice')
        ->and($payload)->not->toContain('Factura')
        ->and($payload)->not->toContain('Contract')
        ->and($payload)->not->toContain('Contrato')
        ->and($payload)->not->toContain('€')
        ->and($report['config']['audio'])->toBe('/audio/year-in-review.mp3')
        ->and($report['config']['ui']['enableSound'])->toBe('Unmute')
        ->and($report['config']['ui']['mute'])->toBe('Mute');
});

it('provides photo urls only for the team that owns them', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $team = $user->currentTeam;
    $gallery = Gallery::factory()->for($team)->create();
    $photo = Photo::factory()->for($gallery)->create();

    app()->setLocale('en');

    $report = app(YearInReviewService::class)->report($user, (int) now()->year);
    $slides = yirSlides($report);
    $expectedUrl = route('year-in-review.photo', ['photo' => $photo->id, 'v' => $photo->updated_at?->getTimestamp()]);

    expect($slides['photos']['photos'])->toContain($expectedUrl)
        ->and($report['config']['assets'])->toContain($expectedUrl);
});

it('features only the year favorites when there are any', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $team = $user->currentTeam;
    $gallery = Gallery::factory()->for($team)->create();

    $favoritedFirst = Photo::factory()->for($gallery)->rated(1)->create();
    yirSetCreatedAt($favoritedFirst, '2026-02-01 10:00:00');
    $favoritedFirst->forceFill(['favorited_at' => '2026-02-02 10:00:00'])->saveQuietly();

    $favoritedLater = Photo::factory()->for($gallery)->rated(0)->create();
    yirSetCreatedAt($favoritedLater, '2026-03-01 10:00:00');
    $favoritedLater->forceFill(['favorited_at' => '2026-03-02 10:00:00'])->saveQuietly();

    $topRated = Photo::factory()->for($gallery)->rated(5)->create();
    yirSetCreatedAt($topRated, '2026-04-01 10:00:00');

    $oldFavorite = Photo::factory()->for($gallery)->rated(5)->create();
    yirSetCreatedAt($oldFavorite, '2025-06-01 10:00:00');
    $oldFavorite->forceFill(['favorited_at' => '2026-05-02 10:00:00'])->saveQuietly();

    app()->setLocale('en');

    $slides = yirSlides(app(YearInReviewService::class)->report($user, 2026));

    $expectedUrls = collect([$favoritedLater, $favoritedFirst])
        ->map(fn (Photo $photo): string => route('year-in-review.photo', [
            'photo' => $photo->id,
            'v' => $photo->updated_at?->getTimestamp(),
        ]))
        ->all();

    expect($slides['photos']['photos'])->toBe($expectedUrls)
        ->and($slides['cover']['photos'])->toBe($expectedUrls)
        ->and($slides['cover']['photo'])->toBe($expectedUrls[0]);
});

it('falls back to the highest rated uploads when the year has no favorites', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $team = $user->currentTeam;
    $gallery = Gallery::factory()->for($team)->create();

    $lowRated = Photo::factory()->for($gallery)->rated(1)->create();
    yirSetCreatedAt($lowRated, '2026-04-01 10:00:00');

    $olderTopRated = Photo::factory()->for($gallery)->rated(5)->create();
    yirSetCreatedAt($olderTopRated, '2026-02-01 10:00:00');

    $newerTopRated = Photo::factory()->for($gallery)->rated(5)->create();
    yirSetCreatedAt($newerTopRated, '2026-03-01 10:00:00');

    $mediumRated = Photo::factory()->for($gallery)->rated(3)->create();
    yirSetCreatedAt($mediumRated, '2026-05-01 10:00:00');

    app()->setLocale('en');

    $slides = yirSlides(app(YearInReviewService::class)->report($user, 2026));

    $expectedUrls = collect([$newerTopRated, $olderTopRated, $mediumRated])
        ->map(fn (Photo $photo): string => route('year-in-review.photo', [
            'photo' => $photo->id,
            'v' => $photo->updated_at?->getTimestamp(),
        ]))
        ->all();

    expect($slides['photos']['photos'])->toBe($expectedUrls);
});
