<?php

use App\Models\Gallery;
use App\Models\Photo;
use App\Models\Team;
use App\Models\User;
use App\Notifications\SubscriptionExpiredWarning;
use App\Notifications\SubscriptionExpiringSoon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\artisan;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->disk = config('picstome.disk');
    Storage::fake($this->disk);
    Notification::fake();
    $this->user = User::factory()->create();
    $this->team = Team::factory()->for($this->user, 'owner')->create();
});

it('sends warning email 15 days before subscription ends', function () {
    $this->team->subscriptions()->create([
        'type' => 'default',
        'stripe_id' => 'sub_test',
        'stripe_status' => 'active',
        'ends_at' => now()->addDays(15),
    ]);

    artisan('subscriptions:cleanup')->assertExitCode(0);

    Notification::assertSentTo($this->user, SubscriptionExpiringSoon::class);
});

it('sends warning email 7 days before subscription ends', function () {
    $this->team->subscriptions()->create([
        'type' => 'default',
        'stripe_id' => 'sub_test',
        'stripe_status' => 'active',
        'ends_at' => now()->addDays(7),
    ]);

    artisan('subscriptions:cleanup')->assertExitCode(0);

    Notification::assertSentTo($this->user, SubscriptionExpiringSoon::class);
});

it('sends warning email 1 day before subscription ends', function () {
    $this->team->subscriptions()->create([
        'type' => 'default',
        'stripe_id' => 'sub_test',
        'stripe_status' => 'active',
        'ends_at' => now()->addDay(),
    ]);

    artisan('subscriptions:cleanup')->assertExitCode(0);

    Notification::assertSentTo($this->user, SubscriptionExpiringSoon::class);
});

it('sends the expiration warning only once per day', function () {
    $this->team->subscriptions()->create([
        'type' => 'default',
        'stripe_id' => 'sub_test',
        'stripe_status' => 'active',
        'ends_at' => now()->addDays(15),
    ]);

    artisan('subscriptions:cleanup')->assertExitCode(0);
    artisan('subscriptions:cleanup')->assertExitCode(0);

    Notification::assertSentToTimes($this->user, SubscriptionExpiringSoon::class, 1);
});

it('sends deletion warning email 1 day after subscription expired', function () {
    $this->team->subscriptions()->create([
        'type' => 'default',
        'stripe_id' => 'sub_test',
        'stripe_status' => 'canceled',
        'ends_at' => now()->subDay(),
    ]);

    artisan('subscriptions:cleanup')->assertExitCode(0);

    Notification::assertSentTo($this->user, SubscriptionExpiredWarning::class);
});

it('does not repeat the deletion warning when the command runs again', function () {
    $this->team->subscriptions()->create([
        'type' => 'default',
        'stripe_id' => 'sub_test',
        'stripe_status' => 'canceled',
        'ends_at' => now()->subDay(),
    ]);

    artisan('subscriptions:cleanup')->assertExitCode(0);
    artisan('subscriptions:cleanup')->assertExitCode(0);

    Notification::assertSentToTimes($this->user, SubscriptionExpiredWarning::class, 1);
});

it('deletes private galleries after the warning and the grace period', function () {
    $this->team->subscriptions()->create([
        'type' => 'default',
        'stripe_id' => 'sub_test',
        'stripe_status' => 'canceled',
        'ends_at' => now()->subDays(8),
    ]);

    $gallery = Gallery::factory()->for($this->team)->create();
    $file = UploadedFile::fake()->image('photo.jpg');
    $path = $file->store('galleries/photos', ['disk' => $this->disk]);
    $photo = Photo::factory()->for($gallery)->create([
        'path' => $path,
        'disk' => $this->disk,
    ]);

    // First run warns and schedules the deletion.
    artisan('subscriptions:cleanup --force')->assertExitCode(0);

    expect(Gallery::find($gallery->id))->not->toBeNull();

    $this->travel(2)->days();

    artisan('subscriptions:cleanup --force')->assertExitCode(0);

    expect(Gallery::find($gallery->id))->toBeNull();
    expect(Photo::find($photo->id))->toBeNull();
    expect(Storage::disk($this->disk)->exists($path))->toBeFalse();
});

it('deletes public portfolio galleries too so the storage is freed', function () {
    $this->team->subscriptions()->create([
        'type' => 'default',
        'stripe_id' => 'sub_test',
        'stripe_status' => 'canceled',
        'ends_at' => now()->subDays(8),
    ]);

    $private = Gallery::factory()->for($this->team)->create();
    $public = Gallery::factory()->for($this->team)->public()->create();

    artisan('subscriptions:cleanup --force')->assertExitCode(0);

    $this->travel(2)->days();

    artisan('subscriptions:cleanup --force')->assertExitCode(0);

    expect(Gallery::find($private->id))->toBeNull();
    expect(Gallery::find($public->id))->toBeNull();
});

it('does not delete data while a past due renewal can still succeed', function () {
    $this->team->subscriptions()->create([
        'type' => 'default',
        'stripe_id' => 'sub_test',
        'stripe_status' => 'past_due',
        'ends_at' => null,
    ]);

    $this->team->forceFill(['payment_failed_at' => now()])->saveQuietly();

    $gallery = Gallery::factory()->for($this->team)->create();

    artisan('subscriptions:cleanup --force')->assertExitCode(0);

    expect(Gallery::find($gallery->id))->not->toBeNull();
    expect($this->team->fresh()->deletion_due_at)->toBeNull();
});

it('does not delete galleries when subscription expired less than 7 days ago', function () {
    $this->team->subscriptions()->create([
        'type' => 'default',
        'stripe_id' => 'sub_test',
        'stripe_status' => 'canceled',
        'ends_at' => now()->subDays(5),
    ]);

    $gallery = Gallery::factory()->for($this->team)->create();
    $file = UploadedFile::fake()->image('photo.jpg');
    $path = $file->store('galleries/photos', ['disk' => $this->disk]);
    $photo = Photo::factory()->for($gallery)->create([
        'path' => $path,
        'disk' => $this->disk,
    ]);

    artisan('subscriptions:cleanup --force')->assertExitCode(0);

    expect(Gallery::find($gallery->id))->not->toBeNull();
    expect(Photo::find($photo->id))->not->toBeNull();
    expect(Storage::disk($this->disk)->exists($path))->toBeTrue();
});

it('does not delete galleries for active subscriptions', function () {
    $this->team->subscriptions()->create([
        'type' => 'default',
        'stripe_id' => 'sub_test',
        'stripe_status' => 'active',
        'ends_at' => null,
    ]);

    $gallery = Gallery::factory()->for($this->team)->create();
    $file = UploadedFile::fake()->image('photo.jpg');
    $path = $file->store('galleries/photos', ['disk' => $this->disk]);
    $photo = Photo::factory()->for($gallery)->create([
        'path' => $path,
        'disk' => $this->disk,
    ]);

    artisan('subscriptions:cleanup --force')->assertExitCode(0);

    expect(Gallery::find($gallery->id))->not->toBeNull();
    expect(Photo::find($photo->id))->not->toBeNull();
    expect(Storage::disk($this->disk)->exists($path))->toBeTrue();
});

it('does not delete galleries without --force', function () {
    $this->team->subscriptions()->create([
        'type' => 'default',
        'stripe_id' => 'sub_test',
        'stripe_status' => 'canceled',
        'ends_at' => now()->subDays(8),
    ]);

    $gallery = Gallery::factory()->for($this->team)->create();

    artisan('subscriptions:cleanup')->assertExitCode(0);

    expect(Gallery::find($gallery->id))->not->toBeNull();
});

it('does not delete galleries in dry-run mode', function () {
    $this->team->subscriptions()->create([
        'type' => 'default',
        'stripe_id' => 'sub_test',
        'stripe_status' => 'canceled',
        'ends_at' => now()->subDays(8),
    ]);

    $gallery = Gallery::factory()->for($this->team)->create();

    artisan('subscriptions:cleanup --dry-run')->assertExitCode(0);

    expect(Gallery::find($gallery->id))->not->toBeNull();
});

it('does not email anyone in dry-run mode', function () {
    $this->team->subscriptions()->create([
        'type' => 'default',
        'stripe_id' => 'sub_test',
        'stripe_status' => 'active',
        'ends_at' => now()->addDays(15),
    ]);

    artisan('subscriptions:cleanup --dry-run')->assertExitCode(0);

    Notification::assertNothingSent();
});
