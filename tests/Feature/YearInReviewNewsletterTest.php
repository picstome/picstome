<?php

use App\Models\Gallery;
use App\Models\Photo;
use App\Models\User;
use App\Notifications\YearInReviewNewsletter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

function yirNewsletterUser(string $email, array $attributes = []): User
{
    return User::factory()->withPersonalTeam()->create([
        'email' => $email,
        'created_at' => '2026-05-01 10:00:00',
        ...$attributes,
    ]);
}

function yirNewsletterStory(User $user, string $year = '2026', int $photos = 1): void
{
    $gallery = Gallery::factory()->for($user->currentTeam)->create();
    $gallery->timestamps = false;
    $gallery->forceFill(['created_at' => "{$year}-02-01 10:00:00"])->saveQuietly();
    $gallery->timestamps = true;

    for ($i = 0; $i < $photos; $i++) {
        $photo = Photo::factory()->for($gallery)->create();
        $photo->timestamps = false;
        $photo->forceFill(['created_at' => "{$year}-06-01 10:00:00"])->saveQuietly();
        $photo->timestamps = true;
    }
}

it('requires dry-run or force before queueing the newsletter', function () {
    Notification::fake();

    $user = yirNewsletterUser('newsletter@example.com');

    $this->artisan('year-in-review:newsletter')
        ->expectsOutputToContain('Use --dry-run to preview the recipients or --force to queue the newsletter.')
        ->assertFailed();

    Notification::assertNothingSent();
    expect($user->fresh()->year_in_review_newsletter_year)->toBeNull();
});

it('previews only verified users with photos and galleries in the year', function () {
    $this->travelTo(CarbonImmutable::create(2026, 12, 18, 10, 0));
    Notification::fake();

    $withTwoPhotos = yirNewsletterUser('with-photos@example.com', ['language' => 'es']);
    yirNewsletterStory($withTwoPhotos, photos: 2);

    $withOnePhoto = yirNewsletterUser('one-photo@example.com');
    yirNewsletterStory($withOnePhoto);

    $withoutPhotos = yirNewsletterUser('without-photos@example.com');

    $galleryOnly = yirNewsletterUser('gallery-only@example.com');
    $gallery = Gallery::factory()->for($galleryOnly->currentTeam)->create();
    $gallery->timestamps = false;
    $gallery->forceFill(['created_at' => '2026-03-01 10:00:00'])->saveQuietly();
    $gallery->timestamps = true;

    $unverified = yirNewsletterUser('unverified@example.com', ['email_verified_at' => null]);
    yirNewsletterStory($unverified);

    $alreadyReceived = yirNewsletterUser('already@example.com', ['year_in_review_newsletter_year' => 2026]);
    yirNewsletterStory($alreadyReceived);

    $teamless = User::factory()->create(['email' => 'teamless@example.com', 'created_at' => '2026-05-01 10:00:00']);

    $newAccount = yirNewsletterUser('new@example.com');
    yirNewsletterStory($newAccount);
    $newAccount->timestamps = false;
    $newAccount->forceFill(['created_at' => '2027-01-02 10:00:00'])->saveQuietly();
    $newAccount->timestamps = true;

    $this->artisan('year-in-review:newsletter', ['--dry-run' => true, '--year' => 2026])
        ->expectsOutputToContain('DRY RUN')
        ->expectsOutputToContain('2 eligible user(s); 1 already received this year')
        ->expectsOutputToContain('3 candidate(s) skipped for having 0 photos or 0 galleries in 2026.')
        ->expectsOutputToContain('with-photos@example.com')
        ->expectsOutputToContain('one-photo@example.com')
        ->assertSuccessful();

    Notification::assertNothingSent();
    expect($withTwoPhotos->fresh()->year_in_review_newsletter_year)->toBeNull()
        ->and($withOnePhoto->fresh()->year_in_review_newsletter_year)->toBeNull()
        ->and($withoutPhotos->fresh()->year_in_review_newsletter_year)->toBeNull()
        ->and($galleryOnly->fresh()->year_in_review_newsletter_year)->toBeNull()
        ->and($unverified->fresh()->year_in_review_newsletter_year)->toBeNull()
        ->and($alreadyReceived->fresh()->year_in_review_newsletter_year)->toBe(2026)
        ->and($newAccount->fresh()->year_in_review_newsletter_year)->toBeNull()
        ->and($teamless->fresh()->year_in_review_newsletter_year)->toBeNull();
});

it('queues the newsletter once per eligible user and year', function () {
    $this->travelTo(CarbonImmutable::create(2026, 12, 18, 10, 0));
    Notification::fake();

    $spanishUser = yirNewsletterUser('spanish@example.com', ['language' => 'es']);
    yirNewsletterStory($spanishUser);
    $englishUser = yirNewsletterUser('english@example.com');
    yirNewsletterStory($englishUser);
    $unverified = yirNewsletterUser('unverified@example.com', ['email_verified_at' => null]);
    yirNewsletterStory($unverified);
    $noStory = yirNewsletterUser('no-story@example.com');
    $alreadyReceived = yirNewsletterUser('already@example.com', ['year_in_review_newsletter_year' => 2026]);
    yirNewsletterStory($alreadyReceived);

    $teamless = User::factory()->create(['email' => 'teamless@example.com', 'created_at' => '2026-05-01 10:00:00']);

    $this->artisan('year-in-review:newsletter', ['--force' => true, '--year' => 2026])
        ->expectsOutputToContain('Queued the 2026 Year in Review newsletter for 2 user(s).')
        ->assertSuccessful();

    Notification::assertSentToTimes($spanishUser, YearInReviewNewsletter::class, 1);
    Notification::assertSentToTimes($englishUser, YearInReviewNewsletter::class, 1);
    Notification::assertNotSentTo($unverified, YearInReviewNewsletter::class);
    Notification::assertNotSentTo($noStory, YearInReviewNewsletter::class);
    Notification::assertNotSentTo($alreadyReceived, YearInReviewNewsletter::class);

    Notification::assertSentTo(
        $spanishUser,
        YearInReviewNewsletter::class,
        fn (YearInReviewNewsletter $notification): bool => $notification->year === 2026
            && $notification->locale === 'es',
    );

    expect($spanishUser->fresh()->year_in_review_newsletter_year)->toBe(2026)
        ->and($spanishUser->fresh()->year_in_review_newsletter_sent_at)->not->toBeNull()
        ->and($englishUser->fresh()->year_in_review_newsletter_year)->toBe(2026)
        ->and($noStory->fresh()->year_in_review_newsletter_year)->toBeNull();

    $this->artisan('year-in-review:newsletter', ['--force' => true, '--year' => 2026])
        ->expectsOutputToContain('No eligible users for the 2026 Year in Review newsletter.')
        ->assertSuccessful();

    Notification::assertSentToTimes($spanishUser, YearInReviewNewsletter::class, 1);
    Notification::assertSentToTimes($englishUser, YearInReviewNewsletter::class, 1);

    $this->travelTo(CarbonImmutable::create(2027, 12, 2, 10, 0));
    yirNewsletterStory($spanishUser, year: '2027');

    $this->artisan('year-in-review:newsletter', ['--force' => true, '--year' => 2027])
        ->expectsOutputToContain('Queued the 2027 Year in Review newsletter for 1 user(s).')
        ->expectsOutputToContain('without photos or galleries in 2027.')
        ->assertSuccessful();

    Notification::assertSentToTimes($spanishUser, YearInReviewNewsletter::class, 2);
    Notification::assertSentTo(
        $spanishUser,
        YearInReviewNewsletter::class,
        fn (YearInReviewNewsletter $notification): bool => $notification->year === 2027,
    );
    Notification::assertSentToTimes($englishUser, YearInReviewNewsletter::class, 1);
    expect($spanishUser->fresh()->year_in_review_newsletter_year)->toBe(2027)
        ->and($englishUser->fresh()->year_in_review_newsletter_year)->toBe(2026);
});

it('honours the limit and single user options', function () {
    $this->travelTo(CarbonImmutable::create(2026, 12, 18, 10, 0));
    Notification::fake();

    $first = yirNewsletterUser('first@example.com');
    yirNewsletterStory($first);
    $second = yirNewsletterUser('second@example.com');
    yirNewsletterStory($second);

    $this->artisan('year-in-review:newsletter', ['--force' => true, '--year' => 2026, '--limit' => 1])
        ->expectsOutputToContain('for 1 user(s)')
        ->assertSuccessful();

    Notification::assertSentToTimes($first, YearInReviewNewsletter::class, 1);
    Notification::assertNotSentTo($second, YearInReviewNewsletter::class);

    $this->artisan('year-in-review:newsletter', ['--force' => true, '--year' => 2026, '--user' => 'second@example.com'])
        ->expectsOutputToContain('for 1 user(s): second@example.com')
        ->assertSuccessful();

    Notification::assertSentToTimes($first, YearInReviewNewsletter::class, 1);
    Notification::assertSentToTimes($second, YearInReviewNewsletter::class, 1);
});

it('keeps the same eligibility rules when targeting one user', function () {
    $this->travelTo(CarbonImmutable::create(2026, 12, 18, 10, 0));
    Notification::fake();

    $unverified = yirNewsletterUser('info@chemaphoto.com', [
        'email_verified_at' => null,
        'language' => 'es',
    ]);

    $this->artisan('year-in-review:newsletter', ['--dry-run' => true, '--year' => 2026, '--user' => 'INFO@chemaphoto.com'])
        ->expectsOutputToContain('DRY RUN')
        ->expectsOutputToContain('info@chemaphoto.com')
        ->expectsOutputToContain('Subject: Tu 2026 en fotos ya está listo')
        ->expectsOutputToContain('Not eligible: email not verified; no photos in 2026; no galleries in 2026.')
        ->assertSuccessful();

    $this->artisan('year-in-review:newsletter', ['--force' => true, '--year' => 2026, '--user' => 'info@chemaphoto.com'])
        ->expectsOutputToContain('Cannot send to info@chemaphoto.com: email not verified; no photos in 2026; no galleries in 2026.')
        ->assertFailed();

    Notification::assertNothingSent();
    expect($unverified->fresh()->year_in_review_newsletter_year)->toBeNull();

    $this->artisan('year-in-review:newsletter', ['--dry-run' => true, '--year' => 2026, '--user' => 'missing@example.com'])
        ->expectsOutputToContain('User [missing@example.com] not found.')
        ->assertFailed();

    $eligible = yirNewsletterUser('chema@example.com', ['language' => 'es']);
    yirNewsletterStory($eligible);

    $this->artisan('year-in-review:newsletter', ['--dry-run' => true, '--year' => 2026, '--user' => 'chema@example.com'])
        ->expectsOutputToContain('Eligible: yes.')
        ->expectsOutputToContain('Subject: Tu 2026 en fotos ya está listo')
        ->assertSuccessful();

    $this->artisan('year-in-review:newsletter', ['--force' => true, '--year' => 2026, '--user' => 'chema@example.com'])
        ->expectsOutputToContain('for 1 user(s): chema@example.com')
        ->assertSuccessful();

    Notification::assertSentToTimes($eligible, YearInReviewNewsletter::class, 1);
    expect($eligible->fresh()->year_in_review_newsletter_year)->toBe(2026);

    $this->artisan('year-in-review:newsletter', ['--force' => true, '--year' => 2026, '--user' => 'chema@example.com'])
        ->expectsOutputToContain('already received the 2026 Year in Review newsletter')
        ->assertFailed();

    Notification::assertSentToTimes($eligible, YearInReviewNewsletter::class, 1);
});

it('renders a personalised email in the user language', function () {
    $this->travelTo(CarbonImmutable::create(2026, 12, 18, 10, 0));

    $user = yirNewsletterUser('lucia@example.com', ['name' => 'Lucía Ferrer', 'language' => 'es']);
    yirNewsletterStory($user, photos: 2);

    app()->setLocale('es');

    $mail = (new YearInReviewNewsletter(2026))->toMail($user);

    expect($mail->subject)->toBe('Tu 2026 en fotos ya está listo')
        ->and($mail->greeting)->toBe('Hola Lucía Ferrer,')
        ->and($mail->introLines)->toContain('## Este año hiciste 2 fotos.')
        ->and($mail->actionText)->toBe('Ver mi historia')
        ->and($mail->actionUrl)->toBe(route('year-in-review', ['year' => 2026]))
        ->and($mail->outroLines)->toContain('¡Gracias por estar con nosotros!');

    $html = (string) $mail->render();

    expect($html)
        ->toContain('Este año hiciste 2 fotos.')
        ->toContain('Ver mi historia')
        ->toContain(route('year-in-review', ['year' => 2026]));
});
